<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);
/*
 * The optional WebSocket service (Linux; the Docker image starts it, on a server it runs as a service):
 *   php tools/ws-server.php
 * It listens on 127.0.0.1:8091 (config.php: websocket_listen), behind the web server, which passes <public>/ws to it with
 * the Upgrade headers, the site's Host, X-Forwarded-For and X-Forwarded-Proto (docs/HOSTING.md, WebSocket). Each connection
 * is one session, run by rdp.php itself in a process of its own (a copy of this one, or tools/ws-session.php: see FORK), so
 * a session is the same with the WebSocket or without it:
 *  - the browser's first message (text): {"csrf": ..., "body": what rdp.php?a=stream takes}; the session's output, its
 *    frames, goes back as binary messages as it comes (or, refused before its first frame, its answer as one text message);
 *  - then a text message {"token": ...}, the session's input token from its first state frame, and binary messages, each
 *    what rdp.php?a=send takes, taken the same way (Sessions::tokenOk, Sessions::browserOk), in order;
 *  - the browser leaving closes the session's standard input: it ends as over HTTP when the browser goes (its end audited,
 *    its files removed); one that does not end within 15 s is stopped. So does the service stopping (SIGTERM).
 * Guests, files, recordings and everything else stay HTTP. A connection whose Origin is not the site's is refused. Nothing a
 * connection sends or leaves unread is kept past a few MB, and nothing waits on one session.
 */
use MuDesk\{Config, Secret, Sessions, WebSocket};

if (PHP_SAPI !== 'cli') {
    exit;
}
ini_set('display_errors', 'stderr');
require_once __DIR__ . '/../src/bootstrap.php';

const HANDSHAKE_MAX = 8192;          // bytes of the opening request
const HANDSHAKE_TIME = 10;           // seconds for it
const FIRST_TIME = 30;               // seconds for the session's request after it
const FIRST_MAX = 65536;             // bytes of a message before the session is open (its request is small)
const OUT_HIGH = 8 << 20;            // bytes waiting for the browser past which neither the session nor the browser is read
const IN_HIGH = 8 << 20;             // bytes of the browser's waiting for the session past which the browser is not read
const RDG_MESSAGE_MAX = 262144;      // bytes of a native client's message through the gateway (its data packets are 64 KB at most)
const RDG_PRE_PER_IP = 10;           // native clients from one address not yet past their identifier, at once
const CLOSE_TIME = 5;                // seconds a closing connection has to take its last bytes
const DRAIN_MAX = 16 << 20;          // bytes read and dropped from a closing connection, at most
const STOP_AFTER = 15;               // seconds a session has to end once its browser left
const MAX_CONNS = 240;               // connections at once: each holds up to 4 descriptors, and select() sees only 1024
const PER_IP = 60;                   // of them from one client address (an office behind one address: the rest go over HTTP)

if (Config::get('websocket') === false) {          // (turned off: ended as done, so that what starts it does not again)
    fwrite(STDERR, "MuDeskClient WebSocket: off (config.php: websocket => false)\n");
    exit(0);
}
// Each session a copy of this process (pcntl_fork) where PHP has it: the code, compiled here once at the start, is shared
// with every session (some 5 to 8 MB a session less than a PHP started for each, as Apache's processes share it through
// OPcache); else tools/ws-session.php, a PHP started for it. Code changed since (an update without a restart): a PHP
// started for each session, which reads it anew, until the service is restarted.
const FORK = PHP_OS_FAMILY === 'Linux';
// Windows: each session a PHP started by the spawner (tools/ws-session.php --spawner, started before any socket of the
// service exists: a process Windows starts holds every socket its parent can pass on, PHP's included, and a session would
// hold the other browsers' connections), which connects back on a port of this computer only, with a token of one use
const WINDOWS = PHP_OS_FAMILY === 'Windows';
const BACK_TIME = 30;                // seconds a session's PHP has to connect back (Windows)
$forking = FORK && function_exists('pcntl_fork') && function_exists('pcntl_waitpid') && function_exists('posix_kill') && is_dir('/proc/self/fd');
$codeAt  = codePrint();                    // (before it says it listens: a change after that is seen)
$spawner = null;
if (WINDOWS) {
    $spawner = @proc_open([PHP_BINARY, __DIR__ . '/ws-session.php', '--spawner'], [0 => ['pipe', 'r'], 1 => ['file', 'NUL', 'w'], 2 => STDERR],
        $spawnerPipes, null, null, ['bypass_shell' => true, 'create_process_group' => true]);
    if (!is_resource($spawner)) {
        fwrite(STDERR, "MuDeskClient WebSocket: its sessions' spawner could not be started\n");
        exit(1);
    }
    $spawnerIn = $spawnerPipes[0];
}
if ($forking) {
    foreach (array_merge(glob(dirname(__DIR__) . '/src/*.php') ?: [], glob(dirname(__DIR__) . '/src/Rdp/*.php') ?: []) as $f) {
        $class = 'MuDesk\\' . (basename(dirname($f)) === 'Rdp' ? 'Rdp\\' : '') . basename($f, '.php');
        preg_match('/^[A-Z]\w*$/', basename($f, '.php')) && (class_exists($class) || interface_exists($class));   // (compiled now, shared)
    }
}

$listen = (string)(Config::get('websocket_listen') ?: '127.0.0.1:8091');
$srv    = @stream_socket_server("tcp://$listen", $en, $es);
if ($srv === false) {
    fwrite(STDERR, "MuDeskClient WebSocket: cannot listen on $listen ($es)\n");
    exit(1);
}
stream_set_blocking($srv, false);
// (Windows) where the sessions connect back: this computer only; whatever connects there must say a session's token first
$back     = null;
$backPort = 0;
/** @var array<int, array{0: resource, 1: string, 2: int}> connections back not yet identified: [socket, bytes, since] */
$backs = [];
if (WINDOWS) {
    $back = @stream_socket_server('tcp://127.0.0.1:0', $en, $es);
    if ($back === false) {
        fwrite(STDERR, "MuDeskClient WebSocket: cannot listen for its sessions ($es)\n");
        exit(1);
    }
    stream_set_blocking($back, false);
    $backPort = (int)substr((string)strrchr((string)stream_socket_get_name($back, false), ':'), 1);
}
fwrite(STDERR, "MuDeskClient WebSocket: listening on $listen\n");

/** @var array<int, array> $conns by the id of their socket */
$conns = [];

// stopped (systemd, a new install): every session's standard input closed, as when its browser goes, so that each ends
// as over HTTP (audited, its files removed); then this process ends (143: stopped, not done, so it is started again)
$stopping = false;
if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT] as $sig) {
        pcntl_signal($sig, static function () use (&$stopping): void {
            $stopping = true;
        });
    }
}
// Windows: Ctrl+Break (the Windows service stopping it, see tools/windows) or Ctrl+C, the same
if (WINDOWS && function_exists('sapi_windows_set_ctrl_handler')) {
    @sapi_windows_set_ctrl_handler(static function (int $event) use (&$stopping): void {
        $stopping = true;
    });
}

/** Whether the gateway for native clients is on (read anew: the administrator may turn it on or off while the service runs). */
function gatewayOn(): bool
{
    \MuDesk\Settings::forget();
    return (bool)\MuDesk\Settings::get('rdg_enabled');
}

/** (Windows) A message to the spawner: a session to start or to stop; false when it is gone. */
function spawner(array $m): bool
{
    global $spawner, $spawnerIn;
    if (!is_resource($spawner) || !(proc_get_status($spawner)['running'] ?? false)) {
        return false;
    }
    $line = json_encode($m) . "\n";
    return @fwrite($spawnerIn, $line) === strlen($line);
}

/** What the code is now (the names, sizes and dates of src/ and rdp.php): a copy of this process runs the code it compiled. */
function codePrint(): string
{
    clearstatcache();
    $h = '';
    foreach (array_merge(glob(dirname(__DIR__) . '/src/*.php') ?: [], glob(dirname(__DIR__) . '/src/Rdp/*.php') ?: [], [dirname(__DIR__) . '/public/rdp.php']) as $f) {
        $h .= $f . ':' . (int)@filesize($f) . ':' . (int)@filemtime($f) . "\n";
    }
    return md5($h);
}

/**
 * The browser's first message, its frame's text ($frame) and its JSON ($msg), and the request made of it ($body) overwritten
 * (a password typed on a page without WebCrypto comes in the clear: see Secret): in the session's copy of the service, before
 * rdp.php runs, and in the service once the session has it. Before, those copies stayed in the session's memory for as long
 * as it lasted, and only the gateway's own one was overwritten.
 */
function forgetRequest(string &$frame, array &$msg, string &$body): void
{
    Secret::wipe($frame);
    foreach (['password', 'password_sealed'] as $k) {
        if (is_string($msg['body'][$k] ?? null)) {
            Secret::wipe($msg['body'][$k]);
        }
    }
    Secret::wipe($body);
}

/** A session's process for connection $c, given its request (see forgetRequest). */
function startSession(array &$c, string $csrf, string &$body, string &$frame, array &$msg): void
{
    global $forking, $codeAt;
    static $told = false;
    $in = json_decode($body, true);
    $c['sid'] = is_array($in) && is_string($in['sid'] ?? null) ? $in['sid'] : '';
    foreach (['password', 'password_sealed'] as $k) {   // (only its id is wanted here)
        is_array($in) && is_string($in[$k] ?? null) && Secret::wipe($in[$k]);
    }
    unset($in);
    $mem    = WebSocket::sessionMemory((string)ini_get('memory_limit'));   // (the command line's PHP has no limit by default)
    $server = $c['server'] + ['HTTP_X_CSRF' => $csrf];
    $copy   = $forking && codePrint() === $codeAt;
    if ($forking && !$copy && !$told) {
        $told = true;
        fwrite(STDERR, "MuDeskClient WebSocket: the code changed since it started: each session in a PHP of its own until it is restarted\n");
    }
    if ($copy) {
        $pin  = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);   // its "standard input" (the browser
        $pout = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);   // leaving closes it) and its output
        $pid  = $pin && $pout ? pcntl_fork() : -1;
        if ($pid === 0) {                             // the session: nothing of the service's kept, then rdp.php
            fclose($pin[0]);
            fclose($pout[0]);
            forgetService();
            runForked($server, $body, $mem, $pin[1], $pout[1], $frame, $msg);
        }
        if ($pid > 0) {
            fclose($pin[1]);
            fclose($pout[1]);
            stream_set_blocking($pout[0], false);
            [$c['proc'], $c['pid'], $c['pipes'], $c['mode']] = [true, $pid, [$pin[0], $pout[0]], null];
            forgetRequest($frame, $msg, $body);
            return;
        }
        foreach ([$pin, $pout] as $pair) {            // (no copy made: a PHP started for it, below)
            foreach ($pair ?: [] as $p) {
                fclose($p);
            }
        }
    }
    if (WINDOWS) {
        // the spawner starts it; its request waits here (in memory only) until it connects back with its token
        global $backPort;
        $token = bin2hex(random_bytes(16));
        if (!spawner(['start' => $token, 'port' => $backPort, 'mem' => $mem])) {
            fwrite(STDERR, "MuDeskClient WebSocket: its sessions' spawner is gone\n");
            closeWith($c, WebSocket::frame(WebSocket::TEXT, '{"error":"internal"}') . WebSocket::frame(WebSocket::CLOSE, pack('n', 1011)));
            forgetRequest($frame, $msg, $body);
            return;
        }
        $c['req'] = json_encode(['server' => $server, 'body' => $body], JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        [$c['proc'], $c['pid'], $c['pipes'], $c['mode'], $c['back'], $c['stopToken'], $c['asked']] = ['spawned', null, null, null, $token, $token, time()];
        forgetRequest($frame, $msg, $body);
        return;
    }
    $proc = startPhp($mem, $pipes);
    if (!is_resource($proc)) {
        closeWith($c, WebSocket::frame(WebSocket::TEXT, '{"error":"internal"}') . WebSocket::frame(WebSocket::CLOSE, pack('n', 1011)));
        return;
    }
    // (bytes of the browser's headers that are not UTF-8, a cookie or a user agent: replaced, never the request lost)
    $line = json_encode(['server' => $server, 'body' => $body], JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    fwrite($pipes[0], $line);
    Secret::wipe($line);
    stream_set_blocking($pipes[1], false);
    [$c['proc'], $c['pid'], $c['pipes'], $c['mode']] = [$proc, null, $pipes, null];
    forgetRequest($frame, $msg, $body);
}

/**
 * A tunnel of the gateway for native clients (MuDesk\RdGateway::serve) for connection $c, whose identifier the service
 * found usable: a process of its own, as a session's (a copy of the service, the spawner's PHP on Windows, or a PHP started
 * for it), given the client's address and agent; the client's bytes so far ($c['rbuf']) and those that follow go to its
 * input ($c['toProc']), its output to the client as binary messages. It checks everything again itself.
 */
function startGateway(array &$c): void
{
    global $forking, $codeAt, $backPort;
    $ctx = ['ip' => (string)($c['server']['REMOTE_ADDR'] ?? ''), 'agent' => (string)($c['server']['HTTP_USER_AGENT'] ?? '')];
    $mem = WebSocket::sessionMemory((string)ini_get('memory_limit'));
    [$c['toProc'], $c['rbuf'], $c['mode']] = [$c['rbuf'], '', 'rdg'];
    if ($forking && codePrint() === $codeAt) {
        $pin  = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);   // the client's bytes (its end: the
        $pout = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);   // client left) and the tunnel's
        $pid  = $pin && $pout ? pcntl_fork() : -1;
        if ($pid === 0) {
            fclose($pin[0]);
            fclose($pout[0]);
            forgetService();
            takeStdout($pout[1]);
            asNewProcess($mem);
            stream_set_blocking($pin[1], false);
            \MuDesk\RdGateway::serve($pin[1], $ctx);
            exit(0);
        }
        if ($pid > 0) {
            fclose($pin[1]);
            fclose($pout[1]);
            stream_set_blocking($pin[0], false);
            stream_set_blocking($pout[0], false);
            [$c['proc'], $c['pid'], $c['pipes']] = [true, $pid, [$pin[0], $pout[0]]];
            return;
        }
        foreach ([$pin, $pout] as $pair) {
            foreach ($pair ?: [] as $p) {
                fclose($p);
            }
        }
    }
    $line = json_encode(['rdg' => $ctx], JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    if (WINDOWS) {
        $token = bin2hex(random_bytes(16));
        if (!spawner(['start' => $token, 'port' => $backPort, 'mem' => $mem])) {
            fwrite(STDERR, "MuDeskClient WebSocket: its sessions' spawner is gone\n");
            closeWith($c, WebSocket::frame(WebSocket::CLOSE, pack('n', 1011)));
            return;
        }
        [$c['req'], $c['proc'], $c['pid'], $c['pipes'], $c['back'], $c['stopToken'], $c['asked']] = [$line, 'spawned', null, null, $token, $token, time()];
        return;
    }
    $proc = startPhp($mem, $pipes);
    if (!is_resource($proc)) {
        closeWith($c, WebSocket::frame(WebSocket::CLOSE, pack('n', 1011)));
        return;
    }
    fwrite($pipes[0], $line);
    stream_set_blocking($pipes[0], false);
    stream_set_blocking($pipes[1], false);
    [$c['proc'], $c['pid'], $c['pipes']] = [$proc, null, $pipes];
}

/**
 * A native client's WebSocket messages (the gateway's path): before its identifier, only its handshake and tunnel request
 * are read (RdGateway::opening, at most PRE_MAX bytes, PRE_TIME seconds), the identifier looked up (never a name, nothing
 * reached), and a refusal answered as MS-TSGU says; with one usable, a tunnel of its own (startGateway). Only binary
 * messages: a text one ends it.
 */
function gatewayFrames(array &$c, int $now): void
{
    try {
        $frames = WebSocket::read($c['buf'], $c['frag'], $c['proc'] === null ? \MuDesk\RdGateway::PRE_MAX : RDG_MESSAGE_MAX);
        foreach ($frames as [$op, $data]) {
            if ($c['closing']) {
                break;
            }
            if ($op === WebSocket::PING) {
                $c['out'] .= WebSocket::frame(WebSocket::PONG, $data);
            } elseif ($op === WebSocket::CLOSE) {
                closeWith($c, WebSocket::frame(WebSocket::CLOSE, substr($data, 0, 2)));
            } elseif ($op === WebSocket::TEXT) {
                closeWith($c, WebSocket::frame(WebSocket::CLOSE, pack('n', 1003)));
            } elseif ($op === WebSocket::BINARY) {
                $c['proc'] === null ? $c['rbuf'] .= $data : $c['toProc'] .= $data;
            }
        }
    } catch (RuntimeException) {
        closeWith($c, WebSocket::frame(WebSocket::CLOSE, pack('n', 1002)));
    }
    if ($c['proc'] !== null || $c['closing']) {
        return;
    }
    $refuse = static function (string $answer) use (&$c): void {
        closeWith($c, ($answer !== '' ? WebSocket::frame(WebSocket::BINARY, $answer) : '') . WebSocket::frame(WebSocket::CLOSE, pack('n', 1008)));
    };
    $o = \MuDesk\RdGateway::opening($c['rbuf']);
    if ($o[0] === 'refuse') {
        $refuse($o[1]);
    } elseif ($o[0] === 'ok') {
        $ip  = (string)($c['server']['REMOTE_ADDR'] ?? '');
        $rec = \MuDesk\RdGateway::blocked($ip) ? null : \MuDesk\RdGateway::find($o[1]);
        if ($rec === null || \MuDesk\RdGateway::refusedBecause($rec, time()) !== null) {
            \MuDesk\RdGateway::failed($ip);           // (a guess, a copy used up, an old file: counted for its address)
            $refuse(\MuDesk\RdGateway::refusal(\MuDesk\RdGateway::E_COOKIE_DENIED, false));
        } else {
            startGateway($c);
        }
    } elseif ($now - $c['since'] > \MuDesk\RdGateway::PRE_TIME) {
        $refuse('');
    }
}

/**
 * In a copy of the service (pcntl_fork), before it runs anything: nothing of the service's kept, neither its listening sockets
 * nor the other connections (their sockets, their sessions' pipes, their buffers and cookies).
 */
function forgetService(): void
{
    global $srv, $back, $conns;
    if (function_exists('pcntl_signal')) {
        pcntl_signal(SIGTERM, SIG_DFL);               // (stopped as any process: the service's way of stopping is not its own)
        pcntl_signal(SIGINT, SIG_DFL);
    }
    is_resource($srv) && fclose($srv);
    is_resource($back) && fclose($back);
    foreach ($conns as $o) {
        $o['sock'] !== null && @fclose($o['sock']);
        foreach ([...($o['pipes'] ?? []), ...array_filter($o['inq'], 'is_array')] as $p) {
            $p = is_array($p) ? $p[0] : $p;
            is_resource($p) && @fclose($p);
        }
    }
    $conns = [];
}

/**
 * A PHP started for a session or a tunnel (tools/ws-session.php), where the service cannot copy itself and is not on
 * Windows: its pipes in $pipes (0 its input, 1 its output, not blocking), or false.
 * PHP marks none of its sockets and files to be closed when a program starts (only its own ends of proc_open's pipes): so
 * that it does not hold the others' browsers and the listening port (a browser that left not let go, a service started
 * again unable to listen), each of them is /dev/null in it (one handle for all, put at those numbers by proc_open). Before, a
 * shell closed them, but Debian's sh cannot name a descriptor past 9: with a few connections open, none started at all.
 */
function startPhp(string $mem, ?array &$pipes): mixed
{
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR];
    $null = fopen('/dev/null', 'r');
    foreach (scandir('/proc/self/fd') ?: [] as $n) {
        if (ctype_digit($n) && (int)$n > 2 && !str_starts_with((string)@readlink("/proc/self/fd/$n"), 'pipe:')) {
            $spec[(int)$n] = $null;
        }
    }
    $proc = proc_open([PHP_BINARY, '-d', "memory_limit=$mem", __DIR__ . '/ws-session.php'], $spec, $pipes);
    is_resource($null) && fclose($null);
    return $proc;
}

/** In a copy of the service: $out made its standard output (descriptor 1), what rdp.php and the gateway's tunnel write to. */
function takeStdout(mixed $out): void
{
    $ino = (int)(fstat($out)['ino'] ?? 0);
    fclose(STDOUT);                                   // (fd 1 free: the next opened takes it)
    foreach (scandir('/proc/self/fd') ?: [] as $fd) {
        if (ctype_digit($fd) && (int)(@stat("/proc/self/fd/$fd")['ino'] ?? -1) === $ino && $ino > 0) {
            $one = fopen("php://fd/$fd", 'w');        // (a copy of the output's descriptor: number 1, the standard output)
            break;
        }
    }
    if (!isset($one) || (int)(@stat('/proc/self/fd/1')['ino'] ?? -1) !== $ino) {
        fwrite(STDERR, "MuDeskClient WebSocket: a session's output could not be set\n");
        exit(1);
    }
    fclose($out);
}

/** In a copy of the service: its own memory limit, random sequence, configuration and settings, as a PHP started anew has. */
function asNewProcess(string $mem): void
{
    gc_collect_cycles();
    if (ini_set('memory_limit', $mem) === false) {
        fwrite(STDERR, "MuDeskClient WebSocket: a session's memory limit could not be set to $mem\n");
        exit(1);
    }
    mt_srand();                                       // (its own sequence, not the service's)
    Config::load(dirname(__DIR__) . '/config.php');   // (read now, as a session started anew reads them)
    \MuDesk\Settings::forget();
}

/**
 * The session in the copy of the service (see FORK): its output to $out (made the standard output, which rdp.php writes
 * to), its input's end said by $in closing, the request given to rdp.php as tools/ws-session.php gives it; never returns.
 *
 * @param resource $in
 * @param resource $out
 */
function runForked(array $server, string &$body, string $mem, mixed $in, mixed $out, string &$frame, array &$msg): never
{
    takeStdout($out);
    asNewProcess($mem);
    WebSocket::asRequest($server, $body, $in);
    forgetRequest($frame, $msg, $body);              // (the gateway's own copy: Http::takePassword overwrites it)
    unset($frame, $msg, $body);
    require __DIR__ . '/../public/rdp.php';
    exit(0);
}

/** A session's process ended: reaped (a copy) or closed (a PHP started for it; on Windows the spawner closes it). */
function ended(array &$c): void
{
    if ($c['pid'] !== null) {
        pcntl_waitpid($c['pid'], $status);            // (its output closed: it is ending)
    } elseif (is_resource($c['proc'])) {
        proc_close($c['proc']);
    }
    [$c['proc'], $c['pid'], $c['pipes']] = [false, null, null];
}

/** A session whose browser left 15 s ago and that did not end: stopped. */
function stop(array $c): void
{
    static $told = [];                                // (Windows: the spawner told once a session)
    if ($c['proc'] === 'spawned') {
        $key = $c['sid'] . '|' . (int)$c['asked'];
        if (!isset($told[$key])) {
            $told[$key] = true;
            count($told) > 4096 && $told = [$key => true];
            spawner(['stop' => $c['stopToken'] ?? '']);
        }
        return;
    }
    $c['pid'] !== null ? posix_kill($c['pid'], 15) : proc_terminate($c['proc']);
}

/** (Windows) A session's PHP connected back, saying its token: its request given to it, its connection its input and output. */
function backFor(array &$c, $sock): void
{
    stream_set_blocking($sock, true);
    stream_set_timeout($sock, 10);
    if ($c['sock'] === null || $c['req'] === '') {    // (its browser left before: nothing to run, it ends at once)
        fclose($sock);
        $c['proc'] = false;
        return;
    }
    $ok = @fwrite($sock, $c['req']) === strlen($c['req']);
    Secret::wipe($c['req']);
    $c['req'] = '';
    stream_set_blocking($sock, false);
    if (!$ok) {
        fclose($sock);
        $c['proc'] = false;
        $c['sock'] !== null && closeWith($c, WebSocket::frame(WebSocket::TEXT, '{"error":"internal"}') . WebSocket::frame(WebSocket::CLOSE, pack('n', 1011)));
        return;
    }
    $c['pipes'] = [$sock, $sock];                     // (one connection both ways: its input ending is a shutdown, see leave())
}

/** Frames that end the connection: nothing more is sent after them, and it is left once they went (or CLOSE_TIME passed). */
function closeWith(array &$c, string $frames): void
{
    if (!$c['closing']) {
        $c['out']      .= $frames;
        $c['closing']   = true;
        $c['closingAt'] = time();
    }
}

/** The browser left (or the connection broke): the session's standard input closed, as over HTTP; stopped later if it does not end. */
function leave(array &$c): void
{
    if ($c['sock'] !== null) {
        @fclose($c['sock']);
        $c['sock'] = null;
    }
    $c['out'] = '';                                   // (nobody to send it to: the session's output is read on, and dropped)
    foreach ($c['inq'] as $m) {                       // (nor input to give it)
        is_array($m) && @fclose($m[0]);
    }
    [$c['inq'], $c['toProc'], $c['rbuf']] = [[], '', ''];
    if ($c['pipes'] !== null && is_resource($c['pipes'][0])) {
        // (Windows: its connection back, which also brings its output: only its input ends)
        $c['pipes'][0] === $c['pipes'][1] ? @stream_socket_shutdown($c['pipes'][0], STREAM_SHUT_WR) : fclose($c['pipes'][0]);
    }
    if ($c['proc'] === 'spawned' && $c['pipes'] === null && $c['req'] !== '') {
        Secret::wipe($c['req']);                      // (not connected back yet: it is told the end when it does)
        $c['req'] = '';
    }
    $c['left'] ??= time();
}

/** The browser's input waiting for the session, in bytes. */
function waiting(array $c): int
{
    $n = 0;
    foreach ($c['inq'] as $m) {
        $n += strlen(is_array($m) ? $m[1] : $m);
    }
    return $n;
}

/**
 * The browser's input given to its session, in order, never waiting for it: each message on a connection of its own (as
 * an HTTP request gives it), the next once it is taken whole; one the session cannot take (it ended) left out, as over HTTP.
 */
function deliver(array &$c): void
{
    while ($c['inq'] !== []) {
        if (!is_array($c['inq'][0])) {
            $to = Sessions::sendLater($c['sid'], $c['inq'][0]);
            if (!$to) {                               // (delivered at once, or not to be)
                array_shift($c['inq']);
                continue;
            }
            $c['inq'][0] = $to;
        }
        [$s, $bytes] = $c['inq'][0];
        $n = @fwrite($s, $bytes);
        if ($n !== false && $n < strlen($bytes)) {
            $c['inq'][0][1] = (string)substr($bytes, $n);   // (the rest when the session takes it)
            return;
        }
        @fclose($s);
        array_shift($c['inq']);
    }
}

$stopAt = null;
for (;;) {
    $now = time();
    if ($stopping && $stopAt === null) {
        $stopAt = $now;
        fclose($srv);                                 // (no new connection)
        foreach ($conns as &$c) {
            leave($c);
        }
        unset($c);
    }
    if ($stopAt !== null && ($conns === [] || $now - $stopAt > STOP_AFTER + 2)) {
        foreach ($conns as $c) {                      // (one that did not end in time)
            $c['proc'] !== null && $c['proc'] !== false && stop($c);
        }
        exit(143);
    }
    $r = $stopAt === null && count($conns) < MAX_CONNS ? [$srv] : [];
    $w = [];
    foreach ($conns as $c) {
        if ($c['sock'] !== null) {
            if ((!$c['closing'] && strlen($c['out']) < OUT_HIGH && strlen($c['buf']) < IN_HIGH && waiting($c) < IN_HIGH && strlen($c['toProc']) < IN_HIGH) || $c['shut']) {
                $r[] = $c['sock'];                    // (closing, its sending side closed: read until it ends, see below)
            }
            if ($c['out'] !== '') {
                $w[] = $c['sock'];
            }
        }
        if ($c['inq'] !== [] && is_array($c['inq'][0])) {
            $w[] = $c['inq'][0][0];
        }
        if ($c['pipes'] !== null && is_resource($c['pipes'][1]) && strlen($c['out']) < OUT_HIGH) {
            $r[] = $c['pipes'][1];
        }
        if ($c['toProc'] !== '' && $c['pipes'] !== null && is_resource($c['pipes'][0])) {
            $w[] = $c['pipes'][0];                    // (a native client's bytes for its tunnel)
        }
    }
    if ($back !== null) {
        count($backs) < 64 && $r[] = $back;
        foreach ($backs as $b) {
            $r[] = $b[0];
        }
    }
    $e = null;
    if (($r === [] && $w === []) || @stream_select($r, $w, $e, 1) === false) {
        usleep(100000);                               // (nothing to wait on, or a signal came: the next round)
        $r = $w = [];
    }
    $now = time();
    if ($stopAt === null && in_array($srv, $r, true)) {
        while (count($conns) < MAX_CONNS && ($s = @stream_socket_accept($srv, 0, $peer)) !== false) {
            stream_set_blocking($s, false);
            $conns[(int)$s] = ['sock' => $s, 'peer' => (string)$peer, 'buf' => '', 'up' => false, 'frag' => null, 'since' => $now, 'out' => '',
                'closing' => false, 'closingAt' => null, 'server' => [], 'proc' => null, 'pid' => null, 'pipes' => null, 'mode' => null, 'text' => '',
                'sid' => '', 'token' => '', 'verified' => false, 'inq' => [], 'left' => null, 'req' => '', 'back' => '', 'asked' => 0,
                'shut' => false, 'drained' => 0, 'kind' => null, 'rbuf' => '', 'toProc' => ''];
        }
    }
    // (Windows) the sessions connecting back: each must say a session's token (32 hex and a new line) within 5 s, or is let go
    if ($back !== null) {
        if (in_array($back, $r, true)) {
            while (count($backs) < 64 && ($s = @stream_socket_accept($back, 0)) !== false) {
                stream_set_blocking($s, false);
                $backs[(int)$s] = [$s, '', $now];
            }
        }
        foreach ($backs as $bk => [$s, $got, $since]) {
            $d = @fread($s, 33 - strlen($got));
            $got .= (string)$d;
            $backs[$bk][1] = $got;
            if (strlen($got) < 33 && !($d === false || ($d === '' && feof($s))) && $now - $since <= 5) {
                continue;
            }
            unset($backs[$bk]);
            $owner = null;
            if (strlen($got) === 33 && $got[32] === "\n" && preg_match('/^[0-9a-f]{32}$/', substr($got, 0, 32))) {
                foreach ($conns as $ck => $o) {
                    if ($o['proc'] === 'spawned' && $o['pipes'] === null && $o['back'] !== '' && hash_equals($o['back'], substr($got, 0, 32))) {
                        $owner = $ck;
                        break;
                    }
                }
            }
            if ($owner === null) {
                fclose($s);                           // (no session's: a process of this computer guessing)
                continue;
            }
            $conns[$owner]['back'] = '';              // (one use)
            backFor($conns[$owner], $s);
        }
        // a session's PHP that never connected back: stopped, its browser told
        foreach ($conns as &$c) {
            if ($c['proc'] === 'spawned' && $c['pipes'] === null && $now - $c['asked'] > BACK_TIME) {
                spawner(['stop' => $c['back']]);
                Secret::wipe($c['req']);
                [$c['req'], $c['back'], $c['proc']] = ['', '', false];
                fwrite(STDERR, "MuDeskClient WebSocket: a session's PHP did not connect back\n");
                $c['sock'] !== null && closeWith($c, WebSocket::frame(WebSocket::TEXT, '{"error":"internal"}') . WebSocket::frame(WebSocket::CLOSE, pack('n', 1011)));
            }
        }
        unset($c);
        // the spawner gone (it should never end before the service): no new session can start, so the service ends once
        // those it has did, and is started again (a new spawner here would hold every socket of the service)
        if ($conns === [] && !(proc_get_status($spawner)['running'] ?? false)) {
            fwrite(STDERR, "MuDeskClient WebSocket: its sessions' spawner ended: the service ends, to be started again\n");
            exit(1);
        }
    }
    foreach ($conns as $id => &$c) {
        // the browser's bytes: the opening request, then frames
        if ($c['sock'] !== null && in_array($c['sock'], $r, true)) {
            $d = @fread($c['sock'], 1 << 20);
            if ($d === false || ($d === '' && feof($c['sock']))) {
                leave($c);
            } elseif ($c['shut']) {
                $c['drained'] += strlen($d);          // (closing: what still comes is read and dropped, see below)
            } else {
                $c['buf'] .= $d;
            }
        }
        if ($c['sock'] !== null && !$c['up'] && !$c['closing']) {
            $end = strpos($c['buf'], "\r\n\r\n");
            if ($end === false && (strlen($c['buf']) > HANDSHAKE_MAX || $now - $c['since'] > HANDSHAKE_TIME)) {
                leave($c);
            } elseif ($end !== false) {
                // the gateway's path (native clients, or the page checking it reaches here: RdGateway::handshake), else a page's
                $head = substr($c['buf'], 0, $end);
                $g    = \MuDesk\RdGateway::handshake($head, $c['peer'], stripos($head, \MuDesk\RdGateway::PATH) !== false && gatewayOn());
                [$server, $answer] = $g !== null ? [$g[0] === false ? false : $g[1], $g[2]] : WebSocket::handshake($head, $c['peer']);
                $c['kind'] = $g !== null && $g[0] !== false ? $g[0] : null;
                // one client address takes PER_IP connections at most (before, one could take all MAX_CONNS: everybody else
                // went over HTTP); refused as busy: its page goes over HTTP. Native clients not past their identifier yet:
                // RDG_PRE_PER_IP of them from one address, and none from one refused too often
                $ip   = $server !== false ? ($server['REMOTE_ADDR'] ?? '') : '';
                $from = static fn(array $o): bool => $o['up'] && ($o['server']['REMOTE_ADDR'] ?? '') === $ip;
                if ($server !== false && (count(array_filter($conns, $from)) >= PER_IP || ($c['kind'] === 'rdg'
                    && (count(array_filter($conns, static fn(array $o): bool => $from($o) && $o['kind'] === 'rdg' && $o['proc'] === null)) >= RDG_PRE_PER_IP
                        || \MuDesk\RdGateway::blocked($ip))))) {
                    [$server, $answer] = [false, "HTTP/1.1 503 Service Unavailable\r\nConnection: close\r\nContent-Length: 0\r\n\r\n"];
                }
                $c['buf']    = (string)substr($c['buf'], $end + 4);
                $c['up']     = $server !== false;
                $c['server'] = $server ?: [];
                if ($server === false) {
                    closeWith($c, $answer);
                } else {
                    $c['out'] .= $answer;
                    $c['kind'] === 'probe' && closeWith($c, WebSocket::frame(WebSocket::CLOSE, pack('n', 1000)));   // (it answered: that is all)
                }
            }
        }
        if ($c['sock'] !== null && $c['up'] && !$c['closing'] && $c['kind'] === 'rdg') {
            gatewayFrames($c, $now);
        } elseif ($c['sock'] !== null && $c['up'] && !$c['closing']) {
            try {
                // (walked by key, not by value: a copy of the list kept by foreach would keep the frame's text from being
                // overwritten in place, see forgetRequest)
                $frames = WebSocket::read($c['buf'], $c['frag'], $c['proc'] === null ? FIRST_MAX : WebSocket::MAX_MESSAGE);
                foreach (array_keys($frames) as $fk) {
                    [$op, $data] = $frames[$fk];
                    if ($c['closing']) {
                        break;                        // (nothing after its close)
                    }
                    if ($op === WebSocket::PING) {
                        $c['out'] .= WebSocket::frame(WebSocket::PONG, $data);
                    } elseif ($op === WebSocket::CLOSE) {
                        closeWith($c, WebSocket::frame(WebSocket::CLOSE, substr($data, 0, 2)));
                    } elseif ($op === WebSocket::TEXT) {
                        $m = json_decode($data, true);
                        if ($c['proc'] === null && is_array($m) && is_string($m['csrf'] ?? null) && is_array($m['body'] ?? null)) {
                            if (!WebSocket::hasSession((string)($c['server']['HTTP_COOKIE'] ?? ''))) {
                                // no web session for its cookie: nothing started (its page goes over HTTP, which says why)
                                closeWith($c, WebSocket::frame(WebSocket::CLOSE, pack('n', 1008)));
                                break;
                            }
                            $body = (string)json_encode($m['body']);
                            unset($data);             // (the frame's text overwritten in place: see forgetRequest)
                            startSession($c, $m['csrf'], $body, $frames[$fk][1], $m);
                            unset($body);
                        } elseif (is_array($m) && is_string($m['token'] ?? null)) {
                            [$c['token'], $c['verified']] = [$m['token'], false];
                        }
                    } elseif ($op === WebSocket::BINARY && $c['token'] !== ''
                        && ($c['verified'] || ($c['verified'] = Sessions::tokenOk($c['sid'], $c['token'])))) {
                        $c['inq'][] = $data;          // (the token checked once: the session's file read once)
                    }
                }
            } catch (RuntimeException) {                 // (a frame a browser does not send: the connection ends)
                closeWith($c, WebSocket::frame(WebSocket::CLOSE, pack('n', 1002)));
            }
            if ($c['proc'] === null && !$c['closing'] && $now - $c['since'] > FIRST_TIME) {
                closeWith($c, WebSocket::frame(WebSocket::CLOSE, pack('n', 1008)));
            }
        }
        deliver($c);
        // a native client's bytes to its tunnel, as it takes them (one that cannot take any: its tunnel ended)
        if ($c['toProc'] !== '' && $c['pipes'] !== null && is_resource($c['pipes'][0]) && in_array($c['pipes'][0], $w, true)) {
            $n = @fwrite($c['pipes'][0], $c['toProc']);
            $c['toProc'] = $n === false ? '' : (string)substr($c['toProc'], $n);
        }
        // the session's output: its frames as binary messages, or a refusal before them as one text message (a tunnel's: its
        // bytes as binary messages, always)
        if ($c['pipes'] !== null && is_resource($c['pipes'][1]) && in_array($c['pipes'][1], $r, true)) {
            $d = (string)@fread($c['pipes'][1], 1 << 20);
            if ($d !== '') {
                $c['mode'] ??= $d[0] === "\0" ? 'frames' : 'text';   // (a stream's first frame is its padding, type 0)
                if ($c['mode'] === 'frames' || $c['mode'] === 'rdg') {
                    $c['sock'] !== null && !$c['closing'] && $c['out'] .= WebSocket::frame(WebSocket::BINARY, $d);
                } else {
                    $c['text'] .= substr($d, 0, 65536 - strlen($c['text']));
                }
            } elseif (feof($c['pipes'][1])) {           // the session ended
                fclose($c['pipes'][1]);
                if (is_resource($c['pipes'][0])) {
                    fclose($c['pipes'][0]);
                }
                ended($c);
                if ($c['sock'] !== null) {
                    closeWith($c, ($c['mode'] === 'text' ? WebSocket::frame(WebSocket::TEXT, $c['text']) : '') . WebSocket::frame(WebSocket::CLOSE, pack('n', 1000)));
                }
            }
        }
        if ($c['sock'] !== null && $c['out'] !== '' && in_array($c['sock'], $w, true)) {
            $n = @fwrite($c['sock'], $c['out']);
            if ($n === false) {
                leave($c);
            } else {
                $c['out'] = (string)substr($c['out'], $n);
            }
        }
        // a closing connection: once its last frames went, only its sending side is closed, and what the browser still sends
        // is read and dropped until it closes too (or CLOSE_TIME, or DRAIN_MAX bytes). Before, it was closed at once with
        // that unread: the system then resets the connection, and the browser could lose the close frame it had been sent
        if ($c['sock'] !== null && $c['closing'] && $c['out'] === '' && !$c['shut']) {
            @stream_socket_shutdown($c['sock'], STREAM_SHUT_WR);
            $c['shut'] = true;
        }
        if ($c['sock'] !== null && $c['closing'] && ($now - (int)$c['closingAt'] > CLOSE_TIME || $c['drained'] > DRAIN_MAX)) {
            leave($c);
        }
        if ($c['sock'] === null && $c['proc'] !== null && $c['proc'] !== false && $now - (int)$c['left'] > STOP_AFTER) {
            stop($c);                                 // (its browser left 15 s ago and it did not end)
        }
        if ($c['sock'] === null && ($c['proc'] === null || $c['proc'] === false)) {
            unset($conns[$id]);
        }
    }
    unset($c);
}
