<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);
/*
 * The optional WebSocket service (Linux, Windows and macOS; the Docker image starts it, on a server it runs as a service):
 *   php tools/ws-server.php
 * It listens on 127.0.0.1:8091 (config.php: websocket_listen), behind the web server, which passes <public>/ws to it with
 * the Upgrade headers, the site's Host, X-Forwarded-For and X-Forwarded-Proto (docs/HOSTING.md, WebSocket). Each connection
 * is one session, run by rdp.php itself in a process of its own (a copy of this one, or tools/ws-session.php: see FORK), so
 * a session is the same with the WebSocket or without it:
 *  - the browser's first message (text): {"csrf": ..., "body": what rdp.php?a=stream takes}; the session's output, its
 *    frames, goes back as binary messages as it comes (or, refused before its first frame, its answer as one text message);
 *  - then a text message {"token": ...}, the session's input token from its first state frame, and binary messages, each
 *    what rdp.php?a=send takes, taken the same way (Sessions::tokenOk, Sessions::browserOk), in order, given to the session
 *    on its standard input (Http::serviceRead);
 *  - the browser leaving closes the session's standard input: it ends as over HTTP when the browser goes (its end audited,
 *    its files removed); one that does not end within 15 s is told to end, and ends audited all the same (see stop()). So
 *    does the service stopping (SIGTERM), or config.php turning it off while it runs ('websocket' => false: see turnedOff).
 * Guests, files, recordings and everything else stay HTTP. A connection whose Origin is not the site's is refused. Nothing
 * waits on one session, and the memory of all connections together has a ceiling of its own (see BUFFERS).
 * On Windows its service (tools/windows) runs several of these, each with --shard: it takes the connections itself and gives
 * each one to one of them, starting another when they are full (PHP for Windows sees 256 sockets at most in one wait).
 */
use MuDesk\{Config, Secret, Sessions, WebSocket, WsDirect};

if (PHP_SAPI !== 'cli') {
    exit;
}
ini_set('display_errors', 'stderr');
require_once __DIR__ . '/../src/bootstrap.php';
// no core file of it or of its sessions (they would hold the users' cookies, passwords and screens: see forgetService)
function_exists('posix_setrlimit') && defined('POSIX_RLIMIT_CORE') && posix_setrlimit(POSIX_RLIMIT_CORE, 0, 0);

const FIRST_TIME = 10;               // seconds for the session's request after the answer (the page sends it as soon as it opened)
const STARTS_TURN = 8;               // sessions started in one turn of the loop at most (each a process: the rest at the next)
const SECRETS = ['password', 'password_sealed', 'gw_password', 'gw_password_sealed'];   // a session's request: overwritten once used
const FIRST_MAX = 65536;             // bytes of a message before the session is open (its request is small)
const COPY_MAX = 2 << 20;            // bytes the others' connections may hold for a session to be a copy of this process there: see mayCopy
// bytes waiting for the browser past which neither the session nor the browser is read: 2 MB (twice READ_MAX). Before, 8 MB:
// a slow browser was kept up to seconds behind its desktop, and each megabyte sent copied the rest waiting
const OUT_HIGH = 2 << 20;
const IN_HIGH = 8 << 20;             // bytes of the browser's waiting for the session past which the browser is not read
const RDG_MESSAGE_MAX = 262144;      // bytes of a native client's message through the gateway (its data packets are 64 KB at most)
const RDG_PRE_FRAMES = 16;           // messages and control frames of one before its tunnel (its handshake and request: two)
const STOP_AFTER = 15;               // seconds a session has to end once its browser left
const STOP_KILL = 10;                // and once it was told to (see stop()): then it is ended
const STOP_TERM = 5;                 // a tunnel told its client left (see stop()): told to end this much later
// connections at once in this process: each holds up to 4 descriptors, and select() sees only 1024 (Linux); PHP for Windows
// sees 256 sockets of each kind in one wait (fixed when PHP is built), two of each connection's: its service runs as many of
// these processes as its connections need (tools/windows)
const MAX_CONNS = PHP_OS_FAMILY === 'Windows' ? 110 : 240;
const PER_IP = 60;                   // of them from one client address (an office behind one address: the rest go over HTTP);
                                     // counted in each process (Linux's workers, Windows' PHPs), not across them
const SPAWN_PER_IP = 120;            // sessions and tunnels one client address starts in a minute, at most (the rest: HTTP)
const SPAWN_MAX = 600;               // and all addresses together, in each of the service's processes (each one is a process)
const BACKS_MAX = 64;                // (Windows) connections back from sessions not yet identified, at once
const BACK_SAY = 1.0;                // (Windows) seconds one has to say its token
const READ_MAX = 1 << 20;            // bytes read or written at once
const WRITE_STALL = 90;              // seconds a browser may take nothing of what waits for it before it is taken as gone
                                     // (a native client of the gateway: RdGateway::WRITE_STALL)
const FRAMES_TURN = 256;             // frames of one connection read each turn of the loop (the rest at the next ones)
const CHUNKS_TURN = 1000;            // (the gateway's older transport) chunks of one client's read each turn of the loop
const PRE_FRAMES = 32;               // frames a page may send before its session's request (it sends that first)
const WORKERS_MAX = 64;              // (Linux) this service's processes at most (240 connections each)
// (Linux) another process started once every one has this many connections: each turn of a loop walks all its connections,
// so 60 a process turn in about a quarter of the time of 240, on as many processors as there are. Before, at 180
const WORKER_TARGET = 60;
const PAIRS_MAX = 64;                // (the gateway's older transport) IN channels relayed to this process not yet identified
const PAIR_SAY = 2.0;                // seconds one has to say whose it is
const UNPROVED_MAX = 16;            // (--shard) connections at once not past their service's challenge
const MEM_RESERVE = 64 << 20;        // (Linux) bytes of memory (or 2 % of it, the larger) below which new connections are busy
const TLS_RETRY = 10;                // (Linux, macOS) seconds before the gateway's HTTPS port's process is started again (see tlsTurn)

if (Config::get('websocket') === false) {          // (turned off: ended as done, so that what starts it does not again)
    fwrite(STDERR, "MuDeskClient WebSocket: off (config.php: websocket => false)\n");
    exit(0);
}

/**
 * Whether config.php turned the service off ('websocket' => false) since it was last looked at: its details (date, size,
 * file) looked at once a second by the main loop (one stat), the file read only when they changed; one that cannot be read
 * as it is (being written, a typing error) changes nothing. Before, only at the start: turned off while it ran, it went on
 * taking pages' connections and the gateway's tunnels until it was started again.
 */
function turnedOff(): bool
{
    static $file = null, $seen = null;
    $file ??= dirname(__DIR__) . '/config.php';
    clearstatcache(true, $file);
    $st  = @stat($file);
    $now = $st === false ? '' : $st['mtime'] . ':' . $st['size'] . ':' . $st['ino'];
    if ($seen === null || $now === $seen) {
        $seen = $now;
        return false;
    }
    $seen = $now;
    try {
        function_exists('opcache_invalidate') && @opcache_invalidate($file, true);   // (never an older copy of it)
        $c = $now === '' ? [] : (static fn(string $f): mixed => require $f)($file);
    } catch (Throwable) {
        return false;
    }
    return is_array($c) && ($c['websocket'] ?? true) === false;
}
turnedOff();                                          // (as it is now: what follows is a change)

/**
 * config.php and the server key as they are now, in each of the service's processes once a second: a changed config.php
 * read again, a replaced data/secret.php too (a backup restored). Before, the service kept the key it started with: after a
 * restore it found no page's session (their cookies' names come from the key), so every one went over HTTP, and the audit
 * lines it wrote were signed with the old key, until it was started again. One missing, half-written or with a wrong value:
 * as it was, looked at again once it changes (or a second later, when it could not be read).
 */
function freshFiles(): void
{
    static $seen = [];
    $is = static function (string $f): string {
        clearstatcache(true, $f);
        $st = @stat($f);
        return $st === false || $st['size'] === 0 ? '' : $st['mtime'] . ':' . $st['size'] . ':' . $st['ino'];
    };
    $file = dirname(__DIR__) . '/config.php';
    $now  = $is($file);
    if ($now !== '' && $now !== ($seen['config'] ?? $now)) {
        try {
            function_exists('opcache_invalidate') && @opcache_invalidate($file, true);
            if (!is_array((static fn(string $f): mixed => require $f)($file))) {
                return;
            }
            Config::load($file, true);
        } catch (RuntimeException $e) {
            error_log('MuDeskClient: ' . $e->getMessage() . ': the WebSocket service goes on with the config.php it had');
        } catch (Throwable) {
            return;
        }
    }
    $seen['config'] = $now === '' ? ($seen['config'] ?? '') : $now;
    $now = $is(Config::dir('secret.php'));
    $now !== '' && $now !== ($seen['key'] ?? $now) && \MuDesk\Crypto::forgetAppKey();
    $seen['key'] = $now === '' ? ($seen['key'] ?? '') : $now;
}
// --shard (Windows: one of the PHPs of its service, tools/windows): it listens on a port of this computer of its own (the
// service takes the connections at websocket_listen and gives each to one of them) and says so on its standard error, with
// the address it stands for and how many it takes. The service's secret for it comes first on its standard input; each
// connection the service gives it starts with 32 random bytes of the service's, and this one answers them first with their
// HMAC-SHA256 under that secret: so the service knows it gives the connection to its own PHP, never to a process of this
// computer that took that port meanwhile, and the secret itself never goes on a connection (before, it was sent as it was
// to whatever connected, which could then pass for this PHP)
$shard  = in_array('--shard', $argv ?? [], true);
$secret = '';
if ($shard) {
    $line = trim((string)fgets(STDIN, 256));
    if (!preg_match('/^[0-9a-f]{64}$/D', $line)) {
        fwrite(STDERR, "MuDeskClient WebSocket: --shard without its service's secret\n");
        exit(1);
    }
    $secret = (string)hex2bin($line);
}
// The memory all the connections of this process hold at once (what waits for a browser or for a session, what is being
// read): never past BUFFERS, a third of what its memory_limit leaves (the copies made as the bytes move need the rest).
// Past half of it, a connection holding more than its share is not read until it gave some away (the others go on); at it,
// each one holds up to OWN only, which no other can take. Before, many slow browsers at once could take the service past its
// memory_limit: a fatal error, which ended all its sessions at once.
define('BUFFERS', WebSocket::buffers((string)ini_get('memory_limit'), memory_get_usage()));
define('OWN', WebSocket::own(BUFFERS, MAX_CONNS));
// Each session a copy of this process (pcntl_fork) where PHP has it: the code, compiled here once at the start, is shared
// with every session (some 5 to 8 MB a session less than a PHP started for each, as Apache's processes share it through
// OPcache); else tools/ws-session.php, a PHP started for it. Code changed since (an update without a restart): a PHP
// started for each session, which reads it anew, until the service is restarted.
const FORK = PHP_OS_FAMILY === 'Linux';
// Windows: each session a PHP started by the spawner (tools/ws-session.php --spawner, started before any socket of the
// service exists: a process Windows starts holds every socket its parent can pass on, PHP's included, and a session would
// hold the other browsers' connections), which connects back on a port of this computer only, with a token of one use
const WINDOWS = PHP_OS_FAMILY === 'Windows';
// (Windows) a page's session may hold its browser's connection itself, duplicated for its process (see backFor): with PHP's
// sockets extension, which the installer turns on
define('WIN_DIRECT', WINDOWS && function_exists('socket_wsaprotocol_info_export'));
const BACK_TIME = 30;                // seconds a session's PHP has to connect back (Windows)
// the php.ini the service runs with, given to every PHP it starts (-c): one started without it would look for its own,
// and run without the settings the administrator gave the service (Windows: the service's -PhpIni)
define('PHP_INI', is_string($ini = php_ini_loaded_file()) && $ini !== '' ? ['-c', $ini] : []);
$forking = FORK && function_exists('pcntl_fork') && function_exists('pcntl_waitpid') && function_exists('posix_kill') && is_dir('/proc/self/fd');
$codeAt  = codePrint();                    // (before it says it listens: a change after that is seen)
$spawner = null;
if (WINDOWS) {
    // (its requests over a socket, written without waiting, what it has not taken yet kept in $spawnerOut: before, over a
    // pipe, which PHP for Windows writes waiting, a burst of starts filled it while the spawner started PHPs, and the whole
    // loop, every connection with it, waited)
    $spawner = @proc_open([PHP_BINARY, ...PHP_INI, __DIR__ . '/ws-session.php', '--spawner'], [0 => ['socket'], 1 => ['pipe', 'w'], 2 => STDERR],
        $spawnerPipes, null, null, ['bypass_shell' => true, 'create_process_group' => true]);
    if (!is_resource($spawner)) {
        fwrite(STDERR, "MuDeskClient WebSocket: its sessions' spawner could not be started\n");
        exit(1);
    }
    $spawnerIn = $spawnerPipes[0];
    // (PHP for Windows makes that pair of sockets by accepting the first connection to a port it opened on every interface,
    // whoever made it: a process quick enough, of this computer or of the network, could have it in its place, and be sent
    // the sessions' tokens. The spawner proves the pair is its own before anything is sent on it: what was written there,
    // sent back on its standard output, a pipe no other process can reach)
    $proof = bin2hex(random_bytes(16)) . "\n";
    $said  = @fwrite($spawnerIn, $proof) === strlen($proof) ? (string)fgets($spawnerPipes[1], 64) : '';
    fclose($spawnerPipes[1]);
    if (!hash_equals($proof, $said)) {
        fwrite(STDERR, "MuDeskClient WebSocket: its sessions' spawner did not get what it was sent (another process may have taken its connection)\n");
        proc_terminate($spawner);
        exit(1);
    }
    unset($proof, $said);
    stream_set_blocking($spawnerIn, false);
}
[$spawnerOut, $spawnerAt] = ['', 0];
const SPAWNER_MAX = 1 << 20;         // (Windows) bytes of requests waiting for the spawner, at most (past them: refused, HTTP)

/**
 * A listening socket on $at, not blocking (sharing its port with this service's other workers: $share), or false (why: $es).
 * Its connections without Nagle's delay (TCP_NODELAY, given to each one it accepts): a small frame written while the one
 * before is not yet acknowledged went out up to 40 ms later (Linux's delayed ACK), the web server in front acknowledging late.
 */
function listenOn(string $at, bool $share, ?string &$es = null): mixed
{
    $ctx = stream_context_create(['socket' => ['tcp_nodelay' => true] + ($share ? ['so_reuseport' => true] : [])]);
    $s   = @stream_socket_server("tcp://$at", $en, $es, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
    $s !== false && stream_set_blocking($s, false);
    return $s;
}

/**
 * (Windows) A listening socket on a port of this computer of this service's own (a --shard's, its sessions' way back), not
 * blocking, or false (why: $es). With PHP's sockets extension no other process can bind it (Sessions::listenLocal); without
 * it, as PHP binds it (the installer says so).
 */
function listenHere(?string &$es = null): mixed
{
    if (WINDOWS && extension_loaded('sockets')) {
        return Sessions::listenLocal(512, true, $es) ?? false;
    }
    $l = @stream_socket_server('tcp://127.0.0.1:0', $en, $es, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
        stream_context_create(['socket' => ['backlog' => 512, 'tcp_nodelay' => true]]));
    $l !== false && stream_set_blocking($l, false);
    return $l;
}
if ($forking) {
    foreach (array_merge(glob(dirname(__DIR__) . '/src/*.php') ?: [], glob(dirname(__DIR__) . '/src/Rdp/*.php') ?: []) as $f) {
        $class = 'MuDesk\\' . (basename(dirname($f)) === 'Rdp' ? 'Rdp\\' : '') . basename($f, '.php');
        preg_match('/^[A-Z]\w*$/', basename($f, '.php')) && (class_exists($class) || interface_exists($class));   // (compiled now, shared)
    }
}

// Linux (where it copies itself): one process waits on 1024 descriptors at most, so when this one has WORKER_TARGET
// connections it starts another copy of itself (its workers: see workersTurn), listening on the same address (SO_REUSEPORT: the system
// gives each new connection to one of them; only processes of this same user may join it), and one that is full stops
// listening until it has room again. No number of connections of its own: as many workers as are needed.
$listen  = (string)(Config::get('websocket_listen') ?: '127.0.0.1:8091');
$sharing = $forking && !$shard;
$srv     = $shard ? listenHere($es) : listenOn($listen, $sharing, $es);
if ($srv === false) {
    fwrite(STDERR, 'MuDeskClient WebSocket: cannot listen on ' . ($shard ? 'a port of this computer' : $listen) . " ($es)\n");
    exit(1);
}
stream_set_blocking($srv, false);
// (Windows) where the sessions connect back: this computer only; whatever connects there must say a session's token first
$back     = null;
$backPort = 0;
/** @var array<int, array{0: resource, 1: string, 2: int}> connections back not yet identified: [socket, bytes, since] */
$backs = [];
if (WINDOWS) {
    $back = listenHere($es);
    if ($back === false) {
        fwrite(STDERR, "MuDeskClient WebSocket: cannot listen for its sessions ($es)\n");
        exit(1);
    }
    stream_set_blocking($back, false);
    $backPort = (int)substr((string)strrchr((string)stream_socket_get_name($back, false), ':'), 1);
}
fwrite(STDERR, 'MuDeskClient WebSocket: listening on ' . ($shard ? '127.0.0.1:' . substr((string)strrchr((string)stream_socket_get_name($srv, false), ':'), 1)
    . " for its service at $listen, " . MAX_CONNS . ' connections at most' : $listen) . "\n");

/** @var array<int, array> $conns by the id of their socket */
$conns = [];
$busy  = false;                     // (a connection has frames left to read: see FRAMES_TURN, STARTS_TURN)
$again = INF;                       // (when a page's request that waits for its web session is next looked at: see 'first')
$starts = 0;                        // (sessions started in this turn of the loop)
// (the gateway's older transport, see legacyOut) this process's port for the IN channels another of the service's processes
// relays here, made when first needed, and those relayed not yet identified: [socket, bytes, since]
$pairSrv = null;
$pairs   = [];
foreach (glob(Config::dir('run') . '/rdgpair-*') ?: [] as $f) {
    (int)@filemtime($f) < time() - \MuDesk\RdGateway::PAIR_TIME && @unlink($f);   // (left by a process that ended without removing them)
}
/** @var array<int, array> (Linux, in the first process) its workers by pid: [pipe, n (their connections), idle (since), buf, ready, retiring, told] */
$workers = [];
$up      = null;                                    // (Linux, in a worker) its pipe to the first process
$upSaid  = -1;                                      // (in a worker) the count it last told the first
// (Linux and macOS, the first process) the gateway's HTTPS port: see tlsTurn
$tlsFront = ['proc' => null, 'in' => null, 'conf' => '', 'endAt' => null, 'at' => 0, 'fails' => 0];
WINDOWS && \MuDesk\RdGateway::tls() !== null && !$shard
    && fwrite(STDERR, "MuDeskClient gateway: gateway_tls is for Linux and macOS (OpenLiteSpeed and LiteSpeed): on Windows the web server takes the gateway\n");

// stopped (systemd, a new install): every session's standard input closed, as when its browser goes, so that each ends
// as over HTTP (audited, its files removed); then this process ends (143: stopped, not done, so it is started again; 0 when
// config.php turned it off, see turnedOff: done, so that what starts it does not again)
$stopping = false;
$stopCode = 143;
$cfgSeen  = 0;                                      // (when config.php was last looked at)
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

/**
 * (Linux) This service's workers (see $sharing), each turn. In a worker: its count of connections told to the first process
 * as it changes, and when the first is gone, it stops as when it is told to. In the first: what each said, those that ended
 * let go; another started when every one, this one too, has WORKER_TARGET connections (one at a time); one with no connection for
 * five minutes stopped (the first is always there).
 */
function workersTurn(int $now): void
{
    global $workers, $up, $upSaid, $conns, $stopping;
    if ($up !== null) {
        $n = count($conns);
        if ($n !== $upSaid && @fwrite($up, "$n\n") !== false) {
            $upSaid = $n;
        }
        $d = @fread($up, 64);
        if ($d === false || ($d === '' && feof($up))) {
            $stopping = true;
        }
        return;
    }
    foreach ($workers as $pid => &$w) {
        while (($d = @fread($w['pipe'], 4096)) !== false && $d !== '' && strlen($w['buf']) < 4096) {
            $w['buf'] .= $d;
        }
        while (($nl = strpos($w['buf'], "\n")) !== false) {
            [$w['n'], $w['buf'], $w['ready']] = [(int)substr($w['buf'], 0, $nl), (string)substr($w['buf'], $nl + 1), true];
            $w['idle'] = $w['n'] > 0 ? null : ($w['idle'] ?? $now);
        }
        if (pcntl_waitpid($pid, $st, WNOHANG) === $pid) {
            $code = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
            $w['retiring'] || $code === 143 || fwrite(STDERR, "MuDeskClient WebSocket: one of its processes ($pid) ended by itself ($code)\n");
            fclose($w['pipe']);
            unset($workers[$pid]);
        }
    }
    unset($w);
    if ($stopping) {
        return;
    }
    $full = static fn(int $n): bool => $n >= WORKER_TARGET;
    $more = $full(count($conns)) && count($workers) < WORKERS_MAX
        && array_filter($workers, static fn(array $w): bool => !$w['retiring'] && (!$w['ready'] || !$full($w['n']))) === [];
    if ($more) {
        startWorker();
        if ($up !== null) {
            return;                                   // (the new worker: it goes on as one)
        }
    }
    foreach ($workers as $pid => &$w) {
        if (!$w['retiring'] && $w['idle'] !== null && $now - $w['idle'] > 300) {
            $w['retiring'] = true;                    // (given nothing more by the system once it stopped listening)
            posix_kill($pid, SIGTERM);
            break;
        }
    }
    unset($w);
}

/**
 * (Linux, the first process) Another worker: a copy of this process (fork) with none of its connections (forgetService),
 * listening on the same address, its pipe to this one; in the copy it returns as that worker.
 */
function startWorker(): void
{
    global $workers, $up, $srv, $listen, $stopping;
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $pid  = $pair ? pcntl_fork() : -1;
    if ($pid === 0) {
        fclose($pair[0]);
        forgetService();                              // (its listening socket too: its own, below)
        foreach ([SIGTERM, SIGINT] as $sig) {         // (stopped as the first is: see $stopping)
            pcntl_signal($sig, static function (): void {
                $GLOBALS['stopping'] = true;
            });
        }
        [$up, $srv] = [$pair[1], listenOn($listen, true, $es)];
        stream_set_blocking($up, false);
        if ($srv === false) {
            fwrite(STDERR, "MuDeskClient WebSocket: another of its processes cannot listen on $listen ($es)\n");
            exit(1);
        }
        fwrite(STDERR, "MuDeskClient WebSocket: one more process listening on $listen\n");
        return;
    }
    if ($pid < 0) {
        foreach ($pair ?: [] as $p) {
            fclose($p);
        }
        fwrite(STDERR, "MuDeskClient WebSocket: another of its processes could not be started\n");
        return;
    }
    fclose($pair[1]);
    stream_set_blocking($pair[0], false);
    $workers[$pid] = ['pipe' => $pair[0], 'n' => 0, 'idle' => null, 'buf' => '', 'ready' => false, 'retiring' => false, 'told' => false];
}

/** Whether the gateway for native clients is on (read anew: the administrator may turn it on or off while the service runs). */
function gatewayOn(): bool
{
    \MuDesk\Settings::forget();
    return (bool)\MuDesk\Settings::get('rdg_enabled');
}

/**
 * What $s has, up to $len bytes, without waiting: '' for nothing yet, false at its end (or an error) with nothing left. A
 * socket gives 8 KB a read: before, that was all a connection got each turn of the loop, and every session's output was
 * paced by the turns.
 */
function readUpTo(mixed $s, int $len, bool $once = false): string|false
{
    $d = '';
    while (strlen($d) < $len) {
        // ($once: what a browser says before its session, its cookie and its password, in one place of this process's memory
        // only, which is overwritten once used. fread() reads into a block as large as asked for, then copies what came to
        // one of its size and leaves the first as it is; this reads the same way, and gives that block. The first 16 KB, where
        // a page's requests fit: what comes after them, as ever)
        $x = $once && $d === '' ? @stream_socket_recvfrom($s, $ask = min(16384, $len)) : @fread($s, $ask = min(65536, $len - strlen($d)));
        if ($x === false || $x === '') {
            return $d !== '' ? $d : ($x === false || feof($s) ? false : '');
        }
        $d .= $x;
        if (strlen($x) < $ask) {
            break;                                    // (all there was: the rest, if any, in the next turn; no empty recv)
        }
    }
    return $d;
}

/**
 * (Linux) Whether this computer, or the group of processes it runs in (a container's or a systemd service's memory limit),
 * has less than MEM_RESERVE (or 2 %) of its memory available: new connections are then refused as busy (their pages go
 * over HTTP), as the Windows service does, instead of starting sessions the kernel would end processes to make room for.
 * The page cache that can be given back counts as available (WebSocket::memory: cgroup v2, or v1 on older hosts). Read once
 * a second at most; never where it cannot be read.
 */
function memoryShort(int $now): bool
{
    static $at = 0, $short = false;
    if (PHP_OS_FAMILY !== 'Linux' || $now === $at) {
        return $short;
    }
    $at  = $now;
    $mem = WebSocket::memory();
    return $short = $mem !== null && $mem[1] < max(MEM_RESERVE, intdiv($mem[0], 50));
}

/** The bytes connection $c holds in this process (see BUFFERS). */
function held(array $c): int
{
    return strlen($c['out']) + strlen($c['buf']) + strlen($c['toProc']) + strlen($c['rbuf']) + strlen($c['text']) + strlen($c['req'])
        + strlen((string)($c['frag'][1] ?? '')) + strlen($c['first']) + strlen($c['ibuf']) + strlen($c['rout']);
}

/** The bytes connection $c may take now, $most at most: the $room BUFFERS leaves, and no less than what is left of its own part (OWN). */
function mayTake(array $c, int $room, int $most = READ_MAX): int
{
    return $room >= $most ? $most : min($most, max($room, OWN - held($c)));
}

/**
 * The connections still sending the rest of a session or tunnel that ended CLOSE_TIME ago let go (all, or those from address
 * $key: see RdGateway::addrKey), and which: called when others need their place or their memory, which such ones, no user's any more in
 * any limit, would hold for as long as their browser takes it, or WRITE_STALL. Its end is its process's, or, not seen while
 * what waits keeps that one's output unread, its registration's (made before it sends more than PRE_MAX bytes).
 */
function leaveEnded(array &$conns, int $now, ?string $key = null): array
{
    $left = [];
    foreach ($conns as $id => &$c) {
        if ($c['sock'] === null || ($key !== null && \MuDesk\RdGateway::addrKey($c['server']['REMOTE_ADDR'] ?? '') !== $key)) {
            continue;
        }
        $ended      = $c['closing'] || (strlen($c['out']) > \MuDesk\RdGateway::PRE_MAX && Sessions::info($c['sid']) === null);
        $c['endAt'] = $ended ? $c['endAt'] ?? $now : null;
        if ($ended && $now - $c['endAt'] > WebSocket::CLOSE_TIME && ($c['closing'] || !Sessions::registered($c['sid']))) {
            leave($c);
            $left[$id] = true;
        }
    }
    return $left;
}

/**
 * What connection $o, its opening request answered, has not brought yet: 'page' (its session's request), 'id' (a native
 * client's identifier, by either transport), 'in' (the older transport's next request, after its IN channel's sign-in), or
 * null: nothing. It counts for its address and for the total for as long as it waits, whatever its state. Before (1.5.0), a
 * sign-in answered did not until its next request came: one address held as many as it liked, each HEAD_TIME.
 */
function waits(array $o): ?string
{
    return $o['proc'] === null && $o['server'] !== [] ? (['' => 'page', 'rdg' => 'id', 'rdg-out' => 'id', 'rdg-in-auth' => 'in'][(string)$o['kind']] ?? null) : null;
}

/**
 * Whether connection $c's client address may start one more session or tunnel now (noted if so): SPAWN_PER_IP a minute,
 * SPAWN_MAX of all addresses together. Each is a process; if not, $c closed so (1013): a page goes over HTTP, which has its
 * own limits (session_starts_per_minute), a native client tries again.
 */
function mayStart(array &$c, int $now): bool
{
    static $at = [];
    $ip = \MuDesk\RdGateway::addrKey((string)($c['server']['REMOTE_ADDR'] ?? ''));   // (an IPv6 address by its /64)
    $at = array_filter(array_map(static fn(array $ts): array => array_filter($ts, static fn(int $t): bool => $t > $now - 60), $at));
    if (count($at[$ip] ?? []) >= SPAWN_PER_IP || array_sum(array_map('count', $at)) >= SPAWN_MAX) {
        closeWith($c, WebSocket::frame(WebSocket::CLOSE, pack('n', 1013)));
        return false;
    }
    $at[$ip][] = $now;
    return true;
}

/**
 * The bytes of $buf from $at on, written to $s as it takes them, READ_MAX at most at once: what went is skipped by $at, and
 * $buf cut only every READ_MAX bytes (before, what was left was copied after every write: up to 8 MB each time). False:
 * the other end is gone.
 */
function sendFrom(mixed $s, string &$buf, int &$at): bool
{
    $n = @fwrite($s, $at === 0 && strlen($buf) <= READ_MAX ? $buf : substr($buf, $at, READ_MAX));
    if ($n === false) {
        return false;
    }
    $at += $n;
    if ($at >= strlen($buf)) {
        [$buf, $at] = ['', 0];
    } elseif ($at >= READ_MAX) {
        [$buf, $at] = [(string)substr($buf, $at), 0];
    }
    return true;
}

/**
 * (Windows) A message to the spawner: a session to start or to stop, sent as it takes it (see $spawnerOut); false when it is
 * gone, or SPAWNER_MAX bytes already wait for it.
 */
function spawner(array $m): bool
{
    global $spawner, $spawnerIn, $spawnerOut, $spawnerAt;
    if (!is_resource($spawner) || !(proc_get_status($spawner)['running'] ?? false) || strlen($spawnerOut) - $spawnerAt > SPAWNER_MAX) {
        return false;
    }
    $spawnerOut .= json_encode($m) . "\n";
    return sendFrom($spawnerIn, $spawnerOut, $spawnerAt);
}

/** (Windows) A PHP for a session asked of the spawner: the token it connects back with, null when the spawner is gone. */
function spawnPhp(string $mem): ?string
{
    global $backPort;
    $token = bin2hex(random_bytes(16));
    if (!spawner(['start' => $token, 'port' => $backPort, 'mem' => $mem])) {
        fwrite(STDERR, "MuDeskClient WebSocket: its sessions' spawner is gone\n");
        return null;
    }
    return $token;
}

/** The input of a session's process ($pipes: [in, out]) ended. Windows: one connection both ways, only its input ends. */
function endInput(array $pipes): void
{
    $pipes[0] === $pipes[1] ? @stream_socket_shutdown($pipes[0], STREAM_SHUT_WR) : fclose($pipes[0]);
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
    Secret::wipe($frame, Secret::SAID_MAX);
    foreach (SECRETS as $k) {                           // (the gateway's own account's too: before, left as it was)
        if (is_string($msg['body'][$k] ?? null)) {
            Secret::wipe($msg['body'][$k], Secret::SAID_MAX >> 2);
        }
    }
    Secret::wipe($body, Secret::SAID_MAX);
}

/**
 * What connection $c said and nobody reads any more, overwritten (see Secret::wipe, $most too) and let go: a request not read
 * yet or not whole, a message begun and never ended, the request that waited. Before, a connection that ended left the first
 * two as they were in the service's memory, its password in them, and so in the copy of it that the next session is.
 */
function forgetSaid(array &$c, int $most = Secret::SAID_MAX): void
{
    Secret::wipe($c['buf'], $most);
    Secret::wipe($c['first'], $most);
    if ($c['frag'] !== null) {
        Secret::wipe($c['frag'][1], $most);
        $c['frag'] = null;
    }
}

/**
 * Whether a session or a tunnel can be a copy of this process: its code the same as when it started, and what the others'
 * connections hold little enough to be overwritten there at once (see forgetService; at once always with sodium). Else a PHP
 * started for it, which has nothing of theirs.
 */
function mayCopy(): bool
{
    global $forking, $codeAt, $conns;
    static $told = false;
    if ($forking && codePrint() !== $codeAt) {
        $told || fwrite(STDERR, "MuDeskClient WebSocket: the code changed since it started: each session in a PHP of its own until it is restarted\n");
        $told = true;
        return false;
    }
    return $forking && (function_exists('sodium_memzero') || array_sum(array_map('held', $conns)) <= COPY_MAX);
}

/** A session's process for connection $c, given its request (see forgetRequest). */
function startSession(array &$c, string $csrf, string &$body, string &$frame, array &$msg): void
{
    if (!mayStart($c, time())) {
        forgetRequest($frame, $msg, $body);
        return;
    }
    $in = json_decode($body, true);
    $c['sid'] = is_array($in) && is_string($in['sid'] ?? null) ? $in['sid'] : '';
    foreach (SECRETS as $k) {                           // (only its id is wanted here)
        is_array($in) && is_string($in[$k] ?? null) && Secret::wipe($in[$k]);
    }
    unset($in);
    $mem    = WebSocket::sessionMemory((string)ini_get('memory_limit'));   // (the command line's PHP has no limit by default)
    $server = $c['server'] + ['HTTP_X_CSRF' => $csrf];
    if (mayCopy()) {
        // the session holds its browser's connection itself (WsDirect): its frames go straight to the browser, and the
        // browser's messages straight to it, with no turn of this process between them (before, each one crossed it: a
        // read, a copy and a write here, each time the system woke it). Only a pipe is kept between them, to see it end.
        // (its request is the last frame this process read of it: none read past it, see the main loop)
        $direct = $c['sock'] !== null && !$c['closing'];
        $pin    = $direct ? [] : stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);   // its "standard input"
        $pout   = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);   // (the browser leaving closes it) and its output
        $pid    = $pin !== false && $pout ? pcntl_fork() : -1;
        if ($pid === 0) {                             // the session: nothing of the service's kept, then rdp.php
            $pin && fclose($pin[0]);
            fclose($pout[0]);
            if ($direct) {
                // (what this process had not sent yet: the end of its opening answer, a pong; what it read after the request)
                $sock    = $c['sock'];
                $pending = (string)substr($c['out'], $c['outAt']) . ($c['pong'] !== null ? WebSocket::frame(WebSocket::PONG, $c['pong']) : '');
                [$buf, $sid] = [$c['buf'], $c['sid']];
                forgetService($sock);
                runDirect($server, $body, $mem, $sock, $buf, $pending, $sid, $pout[1], $frame, $msg);
            }
            forgetService();
            runForked($server, $body, $mem, $pin[1], $pout[1], $frame, $msg);
        }
        if ($pid > 0) {
            fclose($pout[1]);
            stream_set_blocking($pout[0], false);
            stream_set_read_buffer($pout[0], 0);
            if ($direct) {
                holdDirect($c);
                [$c['proc'], $c['pid'], $c['pipes']] = [true, $pid, [null, $pout[0]]];
            } else {
                fclose($pin[1]);
                stream_set_blocking($pin[0], false);
                [$c['proc'], $c['pid'], $c['pipes'], $c['mode']] = [true, $pid, [$pin[0], $pout[0]], null];
            }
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
        $token = spawnPhp($mem);
        if ($token === null) {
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
        forgetRequest($frame, $msg, $body);           // (before, left as it was on this way out alone)
        return;
    }
    // (bytes of the browser's headers that are not UTF-8, a cookie or a user agent: replaced, never the request lost)
    $line = json_encode(['server' => $server, 'body' => $body], JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    fwrite($pipes[0], $line);
    Secret::wipe($line);
    stream_set_blocking($pipes[0], false);              // (then the browser's input, as the session takes it)
    stream_set_blocking($pipes[1], false);
    stream_set_read_buffer($pipes[1], 0);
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
    $c['sid'] = bin2hex(random_bytes(16));           // (its registration's: see leaveEnded)
    $ctx = ['ip' => (string)($c['server']['REMOTE_ADDR'] ?? ''), 'agent' => (string)($c['server']['HTTP_USER_AGENT'] ?? ''),
            'shook' => !empty($c['shook']),            // (its handshake answered already: see gatewayOpening)
            'sid' => $c['sid'], 'from' => $c['peer']];   // (what connected to this service: see Sessions::tunnelsFrom)
    $mem = WebSocket::sessionMemory((string)ini_get('memory_limit'));
    [$c['toProc'], $c['rbuf'], $c['mode']] = [$c['rbuf'], '', $c['kind'] === 'rdg-out' ? 'rdg-http' : 'rdg'];
    if (mayCopy()) {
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
            \MuDesk\RdGateway::serve($pin[1], $ctx, fopen('php://stdout', 'w'));
            exit(0);
        }
        if ($pid > 0) {
            fclose($pin[1]);
            fclose($pout[1]);
            stream_set_blocking($pin[0], false);
            stream_set_blocking($pout[0], false);
            stream_set_read_buffer($pout[0], 0);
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
        $token = spawnPhp($mem);
        if ($token === null) {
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
    stream_set_read_buffer($pipes[1], 0);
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
        global $busy;
        $had    = $c['proc'] === null ? strlen($c['buf']) : 0;
        $frames = WebSocket::read($c['buf'], $c['frag'], $c['proc'] === null ? \MuDesk\RdGateway::PRE_MAX : RDG_MESSAGE_MAX, FRAMES_TURN, false, $c['imore']);
        $c['imore'] && $busy = true;
        // before its tunnel, RDG_PRE_FRAMES at most (and its socket not read past 2 * PRE_MAX waiting: see the main loop).
        // Before, empty messages and pings, which add nothing toward PRE_MAX, were taken without end, and each turn copied
        // the rest of what it had sent, up to 8 MB. And all it sent before its tunnel, 2 * PRE_MAX at most: the frames of a
        // message never ended (no FIN) count for nothing above, and an endless stream of them kept the service busy for the
        // 10 s it waits (60 such connections: every other session's answer 100 times slower)
        if ($c['proc'] === null && (($c['pre'] += count($frames)) > RDG_PRE_FRAMES
            || ($c['preBytes'] += $had - strlen($c['buf'])) + strlen($c['buf']) > 2 * \MuDesk\RdGateway::PRE_MAX)) {
            closeWith($c, WebSocket::frame(WebSocket::CLOSE, pack('n', 1008)));
            $frames = [];
        }
        foreach ($frames as [$op, $data]) {
            if ($c['closing']) {
                break;
            }
            if ($op === WebSocket::PING) {
                $c['pong'] = $data;                   // (answered once it can be: see the main loop)
            } elseif ($op === WebSocket::CLOSE) {
                closeWith($c, WebSocket::closeAnswer($data));
            } elseif ($op === WebSocket::TEXT) {
                closeWith($c, WebSocket::frame(WebSocket::CLOSE, pack('n', 1003)));
            } elseif ($op === WebSocket::BINARY) {
                $c['proc'] === null ? $c['rbuf'] .= $data : $c['toProc'] .= $data;
            }
        }
    } catch (RuntimeException) {
        closeWith($c, WebSocket::frame(WebSocket::CLOSE, pack('n', 1002)));
    }
    gatewayOpening($c, $now);
}

/**
 * Before its tunnel, a native client's first bytes ($c['rbuf'], of either transport): its handshake and tunnel request
 * (RdGateway::opening, at most PRE_MAX bytes, PRE_TIME seconds), its identifier looked up (never a name, nothing reached),
 * a refusal answered as MS-TSGU says (a binary message, or the older transport's stream); with one usable, a tunnel of its
 * own (startGateway).
 */
function gatewayOpening(array &$c, int $now): void
{
    if ($c['proc'] !== null || $c['closing']) {
        return;
    }
    $refuse = static function (string $answer) use (&$c): void {
        if ($c['kind'] === 'rdg-out') {
            $c['out'] .= \MuDesk\RdGateway::chunk($answer);   // (its packets in a chunk; then the end of them, and of the connections)
            closeWith($c, '');
            return;
        }
        closeWith($c, ($answer !== '' ? WebSocket::frame(WebSocket::BINARY, $answer) : '') . WebSocket::frame(WebSocket::CLOSE, pack('n', 1008)));
    };
    if (strlen($c['rbuf']) > \MuDesk\RdGateway::PRE_MAX) {
        $refuse('');                                  // (the older transport: no messages to bound it, so bound here)
        return;
    }
    $o = \MuDesk\RdGateway::opening($c['rbuf'], !empty($c['shook']));
    if ($o[0] === 'shake') {
        // its handshake whole and good: answered now (the client waits for it before asking for its tunnel), once
        $c['shook'] = true;
        $c['out'] .= $c['kind'] === 'rdg-out' ? \MuDesk\RdGateway::chunk(\MuDesk\RdGateway::handshakeOk())
            : WebSocket::frame(WebSocket::BINARY, \MuDesk\RdGateway::handshakeOk());
    } elseif ($o[0] === 'refuse') {
        $refuse($o[1]);
    } elseif ($o[0] === 'ok') {
        $ip = (string)($c['server']['REMOTE_ADDR'] ?? '');
        try {
            // the identifier first: an address refused for its guesses (counted in this process's memory: see
            // RdGateway::failed) is refused only those, never a good one. Before, 20 made-up identifiers from an office's or
            // a carrier's shared address (an IPv6 /64) kept every user of the gateway there out, renewed at will; and the
            // identifiers are 256-bit, no number of guesses finds one
            $rec = \MuDesk\RdGateway::find($o[1], true);
            $why = $rec === null ? (\MuDesk\RdGateway::blocked($ip, true) ? 'too_many_refused' : 'identifier_unknown')
                : ((($r = \MuDesk\RdGateway::refusedBecause($rec, time(), $ip)) !== null) ? "identifier_$r" : null);
            // a process for it, within its address's starts (mayStart), counted before what it is for is asked again here for
            // one its tunnel refused for it (its client's network, its user's hours: see RdGateway::refused). Before (1.5.0),
            // a process for each try, to be refused there: 120 a minute from an address
            if ($why === null && !mayStart($c, time())) {
                return;
            }
            $why ??= isset($rec['d']) ? \MuDesk\RdGateway::policy($rec, $ip) : null;
        } catch (Throwable $e) {
            // its data could not be read (a full disk, a damaged file): this one refused, the service goes on (before, it ended,
            // and every session with it)
            fwrite(STDERR, 'MuDeskClient WebSocket: the gateway could not check an identifier (' . $e->getMessage() . ")\n");
            $refuse(\MuDesk\RdGateway::refusal(\MuDesk\RdGateway::E_INTERNAL, false, !empty($c['shook'])));
            return;
        }
        if ($why !== null) {
            // (a guess counted for its address; not a copy used up, an old file or a reconnection from another address,
            // whose client tries again by itself and would keep its network out: refused, as RdGateway::serve does)
            $why === 'identifier_unknown' && \MuDesk\RdGateway::failed($ip, true);
            gatewayDenied($ip, $why, $rec, substr((string)($c['server']['HTTP_USER_AGENT'] ?? ''), 0, 400));
            $refuse(\MuDesk\RdGateway::refusal(\MuDesk\RdGateway::E_COOKIE_DENIED, false, !empty($c['shook'])));
        } else {
            startGateway($c);
        }
    } elseif ($now - $c['since'] > \MuDesk\RdGateway::PRE_TIME) {
        $refuse('');
    }
}

/**
 * The gateway's older transport (Windows 7 with RDP 8, 8, 8.1, Server 2012 and 2012 R2), two connections of one client: its
 * OUT channel, whose connection ($c, kind 'rdg-out') was answered 200 and is sent the tunnel's packets as they are, and its
 * IN channel (RDG_IN_DATA, after a sign-in of its own on the same connection), whose body brings the client's packets,
 * chunked or of a length. Told by their RDG-Connection-Id (the client's GUID): the OUT waits PAIR_TIME for its IN, and only
 * one (then PRE_TIME for its handshake and tunnel request, from the IN). The IN may come to another of the service's processes (the Windows service's PHPs, Linux's workers, each takes its
 * own connections): that one relays it here, as it comes, through this process's port of this computer (pairPort), with the
 * secret of one use this process wrote for it in the data folder (pairFile, which only the service and the web server can
 * read). Each turn: what the IN brought, its body read (legacyIn) and handled as a WebSocket client's binary messages are.
 */
function legacyOut(array &$c, int $now): void
{
    $c['buf'] = '';                                   // (nothing is sent on the OUT channel: what comes is dropped)
    if (!$c['paired']) {
        $now - $c['since'] > \MuDesk\RdGateway::PAIR_TIME && closeWith($c, '');   // (no IN channel came for it)
        return;
    }
    $d = legacyIn($c);
    if ($d === false) {
        $c['iend'] = true;                            // (not a body: what came before it is all it gives)
        $c['ibuf'] = '';
    } elseif ($d !== '') {
        $c['proc'] === null ? $c['rbuf'] .= $d : $c['toProc'] .= $d;
    }
    if ($c['proc'] === null) {
        gatewayOpening($c, $now);
        $c['iend'] && $c['proc'] === null && closeWith($c, '');   // (its IN ended before its tunnel)
        return;
    }
    // its IN ended (the client closed it, or its body did): the tunnel's input ends once what came before reached it; its
    // output still goes out on the OUT until it ends
    if ($c['iend'] && !$c['inClosed'] && $c['toProc'] === '' && $c['pipes'] !== null && is_resource($c['pipes'][0])) {
        endInput($c['pipes']);
        $c['inClosed'] = true;
        $c['left'] ??= $now;
    }
    if ($c['inClosed'] && $c['proc'] !== false && $now - (int)$c['left'] > STOP_AFTER) {
        stop($c);                                     // (its input ended STOP_AFTER seconds ago and it did not end)
    }
}

/**
 * The client's packets in its IN channel's body, so far ($c['ibuf']): '' for none yet, false when it is not a body
 * (a chunk's size that is no hex number of 8 digits at most, a chunk not ended by CRLF). Its end (the last chunk, the
 * length said) sets $c['iend']. CHUNKS_TURN of them a turn, the rest ($c['imore']) at the next ones: before, a megabyte of
 * one-byte chunks was read in one turn, every other session waiting.
 */
function legacyIn(array &$c): string|false
{
    global $busy;
    [$b, $at, $out, $n2] = [$c['ibuf'], 0, '', 0];
    $len = strlen($b);
    $c['imore'] = false;
    if (!$c['ichunked']) {
        $n          = min($len, $c['ileft']);
        $out        = (string)substr($b, 0, $n);
        $c['ileft'] -= $n;
        $c['iend']  = $c['iend'] || $c['ileft'] === 0;
        $c['ibuf']  = '';                             // (past its length: nothing more is taken)
        return $out;
    }
    while ($at < $len && !$c['iend']) {
        if ($c['ichunk'] > 0) {                       // its data
            $n            = min($len - $at, $c['ichunk']);
            $out         .= substr($b, $at, $n);
            [$at, $c['ichunk']] = [$at + $n, $c['ichunk'] - $n];
            $c['ichunk'] === 0 && $c['ichunk'] = -2;
        } elseif ($c['ichunk'] === -2) {              // the CRLF after it
            if ($len - $at < 2) {
                break;
            }
            if (substr($b, $at, 2) !== "\r\n") {
                return false;
            }
            [$at, $c['ichunk']] = [$at + 2, -1];
        } else {                                      // its size (extensions after ";" left out)
            if (++$n2 > CHUNKS_TURN) {
                $c['imore'] = $busy = true;
                break;
            }
            $nl = strpos($b, "\r\n", $at);
            if ($nl === false) {
                if ($len - $at > 80) {
                    return false;
                }
                break;
            }
            $size = trim(explode(';', substr($b, $at, $nl - $at), 2)[0]);
            if (!preg_match('/^[0-9a-fA-F]{1,8}$/D', $size)) {
                return false;
            }
            [$at, $c['ichunk']] = [$nl + 2, (int)hexdec($size)];
            $c['ichunk'] === 0 && $c['iend'] = true;  // (the last one: what may follow, its trailer, is not read)
        }
    }
    $c['ibuf'] = $c['iend'] ? '' : (string)substr($b, $at);
    return $out;
}

/** An IN channel ($sock, its body so far $have) given to the OUT channel $o it belongs to. */
function attachIn(array &$o, mixed $sock, string $have, bool $chunked, int $length): void
{
    stream_set_blocking($sock, false);
    [$o['in'], $o['paired'], $o['ibuf'], $o['ichunked'], $o['ileft'], $o['ichunk']] = [$sock, true, $have, $chunked, $length, -1];
    $o['since'] = time();                             // (PRE_TIME for its handshake and tunnel request from now: they come on the IN)
    $o['pair'] !== '' && @unlink($o['pair']);
    $o['pair'] = '';
}

/** Where another process of the service learns where the OUT channel of RDG-Connection-Id $cid waits. */
function pairFile(string $cid): string
{
    return Config::dir('run') . '/rdgpair-' . hash('sha256', $cid);
}

/** This process's port for IN channels relayed to it (see legacyOut), made the first time one is needed; 0 if it cannot. */
function pairPort(): int
{
    global $pairSrv;
    if ($pairSrv === null) {
        $l = listenHere($es);
        if ($l === false) {
            fwrite(STDERR, "MuDeskClient WebSocket: no port for the gateway's two connections ($es)\n");
            return 0;
        }
        $pairSrv = $l;
    }
    return (int)substr((string)strrchr((string)stream_socket_get_name($pairSrv, false), ':'), 1);
}

/**
 * IN channel $c, whose OUT channel is not in this process: relayed to the one that has it (its pairFile), as it comes;
 * false when no process of the service waits for it.
 */
function relayIn(array &$c, array $in): bool
{
    $p = json_decode((string)@file_get_contents(pairFile($in['cid'])), true);
    if (!is_array($p) || (int)($p['until'] ?? 0) < time() || ($p['pid'] ?? 0) === getmypid() || !is_int($p['port'] ?? null) || $p['port'] < 1
        || $p['port'] > 65535 || !preg_match('/^[0-9a-f]{64}$/D', (string)($p['secret'] ?? ''))) {
        return false;
    }
    // (without Nagle's delay: it carries the client's small packets one way, and the other side never answers on it, so each
    // one after the first waited for a delayed acknowledgement: up to 40 ms on Linux)
    $r = @stream_socket_client('tcp://127.0.0.1:' . $p['port'], $en, $es, 1, STREAM_CLIENT_CONNECT, stream_context_create(['socket' => ['tcp_nodelay' => true]]));
    if ($r === false) {
        return false;
    }
    stream_set_blocking($r, false);
    $head = hash('sha256', $in['cid']) . ' ' . $p['secret'] . ' ' . ($in['chunked'] ? 1 : 0) . ' ' . $in['length'] . "\n";
    [$c['relay'], $c['rout'], $c['routAt'], $c['kind'], $c['buf']] = [$r, $head . $c['buf'], 0, 'rdg-relay', ''];
    return true;
}

/** A relayed IN channel's turn (see relayIn): what its client sent, to the process that has its OUT; that one's end, its end. */
function relayTurn(array &$c, array $rs, array $ws): void
{
    $idle = $c['rout'] === '';                        // (nothing waited: not asked of the select, written in this turn)
    if (strlen($c['rout']) - $c['routAt'] < IN_HIGH) {
        $c['rout'] .= $c['buf'];
        $c['buf']   = '';
    }
    if ($c['rout'] !== '' && ($idle || isset($ws[get_resource_id($c['relay'])])) && !sendFrom($c['relay'], $c['rout'], $c['routAt'])) {
        leave($c);
        return;
    }
    if (isset($rs[get_resource_id($c['relay'])])) {
        $d = @fread($c['relay'], 4096);              // (nothing is said back: only its end)
        if ($d === false || ($d === '' && feof($c['relay']))) {
            leave($c);
        }
    }
}

/**
 * A native client refused by the service before its tunnel ($why; $rec: its identifier's record, if any; $agent: its program),
 * in the audit (RdGateway::denied: within the audit's limits, which all the processes share). The first of a user, or of an
 * identifier of nobody, from an address is written at once, 30 a minute of each; those after it once the minute is over, how
 * many they were ('count'): a line for each user and address, and one for each reason with the identifiers of nobody, and
 * all that went past the 30 ('from', 'users': the first 20). The files are written from the service's loop, which every
 * connection through it waits on: a flood gets there some 60 times a minute, or 90 with 30 users in it, whatever its size.
 * Without $why (each second, and as it ends): what is due, and what a restore putting a backup in place kept back (looked at
 * then only, not at each refusal); $end null, in a copy of the service: forgotten, its original says them (before 1.6.0 was
 * released, both did). Before, one line an address a minute, the rest not said, and one user's hid another's of the same
 * office; in 1.5.0 a process for each try.
 */
function gatewayDenied(string $ip = '', string $why = '', ?array $rec = null, string $agent = '', ?bool $end = false): void
{
    static $said = [], $rest = [], $minute = 0, $left = [30, 30], $held = false;
    if ($end === null) {
        [$said, $rest, $left, $held] = [[], [], [30, 30], false];
        return;
    }
    $log = static function (string $ip, string $agent, string $why, array $more, ?string $user): bool {   // (false: kept back by a restore)
        $keep = $_SERVER;
        [$_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_USER_AGENT']] = [$ip, '', $agent];
        try {
            // as a request does (Http::guard): not written while a restore puts a backup in place, and with the key there is now.
            // Before, those of the second after a restore were signed with the key it had replaced (see freshFiles), and the
            // restored audit never passed its check again: anybody could cause it, sending identifiers while one ran
            if (!\MuDesk\Backup::enter(false)) {
                return false;
            }
            \MuDesk\Crypto::forgetAppKey();
            \MuDesk\RdGateway::denied($why, $more, $user);
        } catch (Throwable) {
            // (the audit could not be written: the refusal stands)
        } finally {
            \MuDesk\Backup::leave();
            $_SERVER = $keep;
        }
        return true;
    };
    $now = intdiv(time(), 60);
    if ($end || ($held ? $why === '' : $now !== $minute)) {
        foreach ($said as $k => [$i, $a, $w, $conn, $user, $n]) {
            if ($n > 0 && !$log($i, $a, $w, $conn + ['count' => $n], $user)) {
                break;
            }
            unset($said[$k]);
        }
        foreach ($said === [] ? $rest : [] as $w => $of) {
            if (!$log('', '', (string)$w, array_filter($of), null)) {
                break;
            }
            unset($rest[$w]);
        }
        // (a restore: the minute goes on until it is done, those refused meanwhile counted. Before 1.6.0 was released, all lost)
        $held = $said !== [] || $rest !== [];
        if (!$held) {
            [$minute, $left] = [$now, [30, 30]];
        }
    }
    if ($why === '') {
        return;
    }
    $user = $rec['n'] ?? null;
    $addr = \MuDesk\Auth::addressKey($ip);
    $key  = "$addr $why $user";
    if ($user !== null && isset($said[$key])) {
        $said[$key][5]++;
    } elseif (!isset($said[$key]) && $left[(int)($user !== null)]-- > 0) {
        $said[$key] = [$ip, $agent, $why, $rec !== null ? ['conn' => $rec['name']] : [], $user, 0];
        if (!$log(...array_slice($said[$key], 0, 5))) {
            [$said[$key][5], $held] = [1, true];
        }
    } else {
        $rest[$why] ??= ['count' => 0, 'from' => [], 'users' => []];
        $rest[$why]['count']++;
        foreach (['from' => $addr, 'users' => $user] as $k => $v) {
            if ($v !== null && (isset($rest[$why][$k][$v]) || count($rest[$why][$k]) < 20)) {
                $rest[$why][$k][$v] = ($rest[$why][$k][$v] ?? 0) + 1;
            }
        }
    }
}

/**
 * In a copy of the service (pcntl_fork), before it runs anything: nothing of the service's kept, neither its listening sockets
 * nor the other connections (their sockets, their sessions' pipes, their buffers and cookies), nor the pipes between its
 * processes (the first's to its workers, a worker's to the first), nor the refusals it counted and has not said yet.
 */
function forgetService(mixed $keep = null): void
{
    global $srv, $back, $conns, $workers, $up, $pairSrv, $pairs, $tlsFront;
    gatewayDenied(end: null);
    // (the gateway's HTTPS port's pipe: held here, it would not end when the first process does. Its handle let go without
    // waiting for it, which is not this copy's)
    is_resource($tlsFront['in']) && fclose($tlsFront['in']);
    $tlsFront = ['proc' => null, 'in' => null, 'conf' => '', 'endAt' => null, 'at' => PHP_INT_MAX, 'fails' => 0];
    if (function_exists('pcntl_signal')) {
        pcntl_signal(SIGTERM, SIG_DFL);               // (stopped as any process: the service's way of stopping is not its own)
        pcntl_signal(SIGINT, SIG_DFL);
    }
    is_resource($srv) && fclose($srv);
    is_resource($back) && fclose($back);
    // what the other connections said (their requests, cookies, tokens) zeroed where this process alone holds it, then let
    // go: a fork has a copy of the service's memory, and a session that went wrong had other users' cookies in it
    foreach (array_keys($conns) as $i) {
        if ($keep === null || $conns[$i]['sock'] !== $keep) {
            forgetSaid($conns[$i], PHP_INT_MAX);
            foreach (['req', 'token', 'psecret', 'rbuf', 'ibuf', 'text', 'toProc', 'back'] as $k) {
                Secret::wipe($conns[$i][$k]);
            }
            foreach (array_keys($conns[$i]['server']) as $h) {
                Secret::wipe($conns[$i]['server'][$h]);
            }
        }
    }
    foreach ($conns as $o) {
        // (its own browser's connection kept, $keep: see runDirect. Each other one closed, also those other sessions hold
        // themselves: a copy kept here would keep their browser's connection open after their session ended)
        $o['sock'] !== null && $o['sock'] !== $keep && @fclose($o['sock']);
        is_resource($o['held']) && @fclose($o['held']);
        foreach ($o['pipes'] ?? [] as $p) {
            is_resource($p) && @fclose($p);
        }
        is_resource($o['in']) && @fclose($o['in']);
        is_resource($o['relay']) && @fclose($o['relay']);
    }
    is_resource($pairSrv) && fclose($pairSrv);
    foreach ($pairs as [$p]) {
        is_resource($p) && @fclose($p);
    }
    [$pairSrv, $pairs] = [null, []];
    foreach ($workers as $w) {
        is_resource($w['pipe']) && fclose($w['pipe']);
    }
    is_resource($up) && fclose($up);
    [$conns, $workers, $up, $srv] = [[], [], null, null];
}

/**
 * A PHP started for a session or a tunnel (tools/ws-session.php), where the service cannot copy itself and is not on
 * Windows: its pipes in $pipes (0 its input, 1 its output, not blocking), or false.
 * It holds none of the others' browsers nor the listening port (WebSocket::startBare).
 */
function startPhp(string $mem, ?array &$pipes): mixed
{
    return WebSocket::startBare([PHP_BINARY, ...PHP_INI, '-d', "memory_limit=$mem", __DIR__ . '/ws-session.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
}

/**
 * (Linux and macOS, the first process) The gateway over HTTPS on a port of its own, config.php's gateway_tls or by itself
 * with LiteSpeed (see RdGateway::tls: that web server refuses the native clients' requests), looked at once a second: started
 * with the service; started again after it ended (its reason in the service's log, as its own message says it), TLS_RETRY
 * seconds later, twice as long each time it ends again within a minute (5 minutes at most: a certificate it cannot read is
 * said that often, not every 10 s); stopped and started again when it changes, stopped when it goes, the gateway is turned
 * off or the service stops (killed 5 s after being told). It holds none of the service's sockets (WebSocket::startBare), and ends by itself when
 * the service ends however it ends: its standard input is this process's pipe, closed then (a copy of the service closes
 * its own: forgetService).
 */
function tlsTurn(int $now): void
{
    global $tlsFront, $stopping;
    try {
        $want = $stopping ? null : \MuDesk\RdGateway::tls();
        $want = $want !== null && gatewayOn() ? $want : null;
    } catch (Throwable) {
        return;                                       // (the settings cannot be read now: as it was)
    }
    $conf = $want === null ? '' : (string)json_encode($want);
    $f    = &$tlsFront;
    if ($f['proc'] !== null) {
        $st = proc_get_status($f['proc']);
        if ($st['running'] && $f['endAt'] === null && $conf !== $f['conf']) {
            proc_terminate($f['proc']);
            $f['endAt'] = $now;
        } elseif ($st['running'] && $f['endAt'] !== null && $now - $f['endAt'] > 5) {
            proc_terminate($f['proc'], 9);
        }
        if (!$st['running']) {
            is_resource($f['in']) && fclose($f['in']);
            proc_close($f['proc']);
            $told  = $f['endAt'] !== null;
            $fails = $told || $now - $f['at'] > 60 ? 0 : $f['fails'] + 1;
            $f = ['proc' => null, 'in' => null, 'conf' => '', 'endAt' => null, 'at' => $told ? 0 : $now, 'fails' => $fails];
        }
        return;
    }
    if ($conf !== '' && $now - $f['at'] >= min(300, TLS_RETRY << min($f['fails'], 5))) {
        $proc = WebSocket::startBare([PHP_BINARY, ...PHP_INI, __DIR__ . '/ws-tls.php', '--parent'], [0 => ['pipe', 'r'], 1 => STDERR, 2 => STDERR], $pipes);
        if (!is_resource($proc)) {
            fwrite(STDERR, "MuDeskClient gateway: its HTTPS port's process could not be started (gateway_tls)\n");
            $f['at'] = $now;
            return;
        }
        $f = ['proc' => $proc, 'in' => $pipes[0], 'conf' => $conf, 'endAt' => null, 'at' => $now, 'fails' => $f['fails']];
    }
}

/**
 * In a copy of the service: $out made its standard output (descriptor 1), what rdp.php and the gateway's tunnel write to.
 * The stream that holds descriptor 1 is kept for as long as the process lives: before, it was this function's own, closed
 * when it returned, and with it descriptor 1; the first thing the copy wrote then ended it in silence (PHP takes a write
 * that fails on its standard output for a browser that left).
 */
function takeStdout(mixed $out): void
{
    static $one = null;
    $ino = (int)(fstat($out)['ino'] ?? 0);
    fclose(STDOUT);                                   // (fd 1 free: the next opened takes it)
    foreach (scandir('/proc/self/fd') ?: [] as $fd) {
        if ((string)(int)$fd === $fd && (int)(@stat("/proc/self/fd/$fd")['ino'] ?? -1) === $ino && $ino > 0) {
            $one = fopen("php://fd/$fd", 'w');        // (a copy of the output's descriptor: number 1, the standard output)
            break;
        }
    }
    if ($one === null || $one === false || (int)(@stat('/proc/self/fd/1')['ino'] ?? -1) !== $ino) {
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
    \MuDesk\Crypto::forgetAppKey();
    \MuDesk\Settings::forget();
    \MuDesk\Access::forget();                         // (no name as the service found it, hours ago maybe)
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
    WebSocket::endOnStop();                           // (told to end by stop(): through rdp.php's end, audited)
    WebSocket::asRequest($server, $body, $in);
    forgetRequest($frame, $msg, $body);              // (the gateway's own copy: Http::takePassword overwrites it)
    unset($frame, $msg, $body);
    require __DIR__ . '/../public/rdp.php';
    exit(0);
}

/**
 * The session in the copy of the service holding its browser's connection itself (see startSession, WsDirect): the browser's
 * bytes the service read after the request ($buf) and those it had not sent yet ($pending) given to it; $life, a pipe the
 * service keeps the other end of, held open for as long as the process lives (nothing is written to it: its end says the
 * session ended); the request given to rdp.php as runForked gives it; never returns.
 *
 * @param resource $sock
 * @param resource $life
 */
function runDirect(array $server, string &$body, string $mem, mixed $sock, string $buf, string $pending, string $sid, mixed $life, string &$frame, array &$msg): never
{
    holdOpen($life);                                  // (not in a variable here: rdp.php runs in this function's scope, with its own)
    unset($life);
    asNewProcess($mem);
    WebSocket::endOnStop();                           // (told to end by stop(): through rdp.php's end, audited)
    WebSocket::asRequest($server, $body, $sock);
    WsDirect::take($sock, $buf, $pending, $sid);
    forgetRequest($frame, $msg, $body);               // (the gateway's own copy: Http::takePassword overwrites it)
    unset($frame, $msg, $body, $sock, $buf, $pending, $sid);   // (rdp.php has a $sid of its own)
    require __DIR__ . '/../public/rdp.php';
    exit(0);
}

/** $r kept open for as long as this process lives (see runDirect). */
function holdOpen(mixed $r): void
{
    static $held = [];
    $held[] = $r;
}

/**
 * Whether bytes the browser sent, not yet read by its session ($p, looked at without taking them), end with its close: a
 * session that holds its browser itself and does not read it (see the main loop). Bytes from the middle of a frame: no.
 */
function closeIn(string $p): bool
{
    $frag = null;
    try {
        foreach (WebSocket::read($p, $frag) as [$op]) {
            if ($op === WebSocket::CLOSE) {
                return true;
            }
        }
    } catch (RuntimeException) {
    }
    return false;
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

/**
 * A session or tunnel whose browser or client left STOP_AFTER seconds ago and that did not end, or one the service stopping
 * ends: told to end, which it does through its own end (a session: rdp.php's, audited, its files removed, its recording
 * closed, see WebSocket::endOnStop; a tunnel: RdGateway::serve's), and ended if it still did not STOP_KILL seconds later
 * ($end: at once, the service going out). A session: SIGTERM, then SIGKILL (Windows: Ctrl+Break to it, the spawner's
 * 'break', then the spawner's 'stop'). A tunnel: SIGUSR1 (its client left), SIGTERM STOP_TERM seconds later (at once when the
 * service stops: audited as stopped by the service), then SIGKILL (Windows: 'break', then 'stop' STOP_TERM seconds later).
 * Each once. Before, SIGTERM (Windows: the spawner's 'stop', which ends a process at once) every turn of the loop: a session
 * ended with no end audited and its files left, and a tunnel whose client left audited as stopped by the service.
 */
function stop(array &$c, bool $end = false): void
{
    global $stopAt;
    if ($c['proc'] === null || $c['proc'] === false) {
        return;
    }
    $now  = time();
    $tun  = $c['kind'] === 'rdg' || $c['kind'] === 'rdg-out';
    $step = $c['stopStep'] ?? 0;                      // 0: not told; 1: told its client left (a tunnel); 2: told to end; 3: ended
    $next = match (true) {
        $end => 3,
        $step === 0 => $tun && ($stopAt === null || WINDOWS) ? 1 : 2,
        $step === 1 && ((!WINDOWS && $stopAt !== null) || $now - $c['stopped'] >= STOP_TERM) => WINDOWS ? 3 : 2,
        $step === 2 && $now - $c['stopped'] > STOP_KILL => 3,
        default => $step,
    };
    if ($next <= $step) {
        return;                                       // (told: it has its seconds; ended: nothing more)
    }
    [$c['stopStep'], $c['stopped']] = [$next, $now];
    if ($c['proc'] === 'spawned') {
        // (Windows: Ctrl+Break, which a session and a tunnel take as their end; then ended)
        ($key = (string)($c['stopToken'] ?? '')) !== '' && spawner([$next === 3 ? 'stop' : 'break' => $key]);
    } elseif ($c['pid'] !== null) {
        posix_kill($c['pid'], [1 => SIGUSR1, 2 => SIGTERM, 3 => SIGKILL][$next]);
    } elseif (is_resource($c['proc'])) {
        // (a PHP started for it: where there is no pcntl, it has no way to end on its own, and SIGTERM ends it as before)
        proc_terminate($c['proc'], [1 => defined('SIGUSR1') ? SIGUSR1 : 15, 2 => 15, 3 => 9][$next]);
    }
}

/**
 * (Windows) A session's PHP connected back, saying its token (and its process id, where it can take a connection): its
 * request given to it, its connection its input and output; a page's session then told on a second line whether it holds
 * its browser's connection itself (see handOver).
 */
function backFor(array &$c, $sock, int $pid = 0): void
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
    [$line, $id, $so] = $ok && $c['kind'] === null ? handOver($c, $pid) : ['', null, null];
    $ok = $ok && @fwrite($sock, $line) === strlen($line);
    stream_set_blocking($sock, false);
    if (!$ok) {
        $id !== null && @socket_wsaprotocol_info_release($id);
        fclose($sock);
        $c['proc'] = false;
        $c['sock'] !== null && closeWith($c, WebSocket::frame(WebSocket::TEXT, '{"error":"internal"}') . WebSocket::frame(WebSocket::CLOSE, pack('n', 1011)));
        return;
    }
    $c['pipes'] = [$sock, $sock];                     // (one connection both ways: its input ending is a shutdown, see leave())
    if ($id !== null) {
        holdDirect($c);
        $c['wsa'] = [$id, $so];
    }
}

/**
 * A session that has its browser's connection itself: the one here kept, never read nor shut down (that would end it for the
 * session too; on Windows, letting it go as well): only looked at to see whether the browser left (see the main loop), and
 * closed once the session ended.
 */
function holdDirect(array &$c): void
{
    [$c['held'], $c['sock'], $c['buf'], $c['frag'], $c['out'], $c['outAt'], $c['pong']] = [$c['sock'], null, '', null, '', 0, null];
    [$c['mode'], $c['peekAt']] = ['direct', time()];
}

/**
 * (Windows) A page's session given its browser's connection (see MuDesk\WsDirect): the line that says so to it, the
 * connection duplicated for its process (WSADuplicateSocket), with the browser's bytes read here after its request and
 * those not sent to the browser yet; {"direct":null} where it cannot be (its frames then go through here, as before).
 *
 * @return array{0:string,1:?string,2:mixed} [the line, the duplicate's id (released once the session ended), its socket]
 */
function handOver(array $c, int $pid): array
{
    if ($pid > 0 && WIN_DIRECT && $c['sock'] !== null && !$c['closing'] && $c['frag'] === null) {
        $so = @socket_import_stream($c['sock']);
        $id = $so !== false && $so !== null ? @socket_wsaprotocol_info_export($so, $pid) : false;
        if (is_string($id)) {
            $pending = (string)substr($c['out'], $c['outAt']) . ($c['pong'] !== null ? WebSocket::frame(WebSocket::PONG, $c['pong']) : '');
            // (its two ends too, for the session to check it got this connection: the duplicate's name, php_wsa_for_<n>,
            // is the same in every shard, which another process could have taken first; and the session's id, which the
            // session then need not read again from its request, a password in it)
            return [json_encode(['direct' => ['id' => $id, 'buf' => base64_encode($c['buf']), 'pending' => base64_encode($pending),
                'at' => (string)stream_socket_get_name($c['sock'], false), 'peer' => (string)stream_socket_get_name($c['sock'], true), 'sid' => $c['sid']]]) . "\n", $id, $so];
        }
        static $said = false;                         // (said once: the sessions' frames then go through the service, slower)
        $said || fwrite(STDERR, "MuDeskClient WebSocket: a page's session could not be given its browser's connection (WSADuplicateSocket): its frames go through the service\n");
        $said = true;
    }
    return [$c['kind'] === null ? "{\"direct\":null}\n" : '', null, null];
}

/**
 * (Windows) A page's session started, not connected back yet: its browser's bytes left unread here meanwhile, for it to
 * take with its connection (see backFor).
 */
function waitsBack(array $c): bool
{
    return WIN_DIRECT && $c['proc'] === 'spawned' && $c['pipes'] === null && $c['kind'] === null;
}

/** Frames that end the connection: nothing more is sent after them, and it is left once they went (CLOSE_TIME later, unless it closes first) or when it does not take them (WRITE_STALL). */
function closeWith(array &$c, string $frames): void
{
    if (!$c['closing']) {
        $c['out']    .= $c['kind'] === 'rdg-out' ? "0\r\n\r\n" : $frames;   // (the older transport: no frames, the end of its chunks)
        $c['closing'] = true;
        $c['endAt'] ??= time();
        // (what it sent is not read any more: before, kept until it left)
        [$c['ibuf'], $c['rbuf']] = ['', ''];
        forgetSaid($c);
    }
}

/** The browser left (or the connection broke): the session's standard input closed, as over HTTP; stopped later if it does not end. */
function leave(array &$c): void
{
    if ($c['sock'] !== null) {
        @fclose($c['sock']);
        $c['sock'] = null;
    }
    // (the gateway's older transport: its IN channel, or the one it relays to another process, and where it was waited for)
    is_resource($c['in']) && @fclose($c['in']);
    is_resource($c['relay']) && @fclose($c['relay']);
    [$c['in'], $c['relay'], $c['ibuf'], $c['rout'], $c['routAt']] = [null, null, '', '', 0];
    $c['pair'] !== '' && @unlink($c['pair']);
    $c['pair'] = '';
    // (nobody to send it to: the session's output is read on, and dropped; nor input to give it)
    [$c['out'], $c['outAt'], $c['toProc'], $c['toAt'], $c['rbuf'], $c['pong']] = ['', 0, '', 0, '', null];
    if ($c['pipes'] !== null && is_resource($c['pipes'][0])) {
        endInput($c['pipes']);
    }
    if ($c['proc'] === 'spawned' && $c['pipes'] === null && $c['req'] !== '') {
        Secret::wipe($c['req']);                      // (not connected back yet: it is told the end when it does)
        $c['req'] = '';
    }
    forgetSaid($c);
    $c['left'] ??= time();
}

$stopAt      = null;
$freshSeen   = 0;                                   // (when config.php and the server key were last looked at: see freshFiles)
$accepting   = true;                                // (false once stopping, or once the spawner ended: no session could start)
$spawnerSeen = 0;
$endedAt     = 0;                                   // when leaveEnded was last asked for the service's own needs
for (;;) {
    $now = time();
    // config.php turning it off while it runs, looked at once a second (the first process: its workers are told by it)
    if ($now !== $freshSeen) {
        $freshSeen = $now;
        freshFiles();
        gatewayDenied();
        !WINDOWS && !$shard && $up === null && tlsTurn($now);   // (the first process: see tlsTurn)
    }
    if ($stopAt === null && $up === null && $now !== $cfgSeen) {
        $cfgSeen = $now;
        if (turnedOff()) {
            fwrite(STDERR, "MuDeskClient WebSocket: turned off in config.php (websocket => false): it ends once its sessions did\n");
            [$stopping, $stopCode] = [true, 0];
        }
    }
    if ($stopping && $stopAt === null) {
        $stopAt = $now;
        gatewayDenied(end: true);
        $srv !== null && fclose($srv);                // (no new connection)
        [$srv, $accepting] = [null, false];
        foreach ($conns as &$c) {
            leave($c);
        }
        unset($c);
        foreach (array_keys($workers) as $pid) {      // (its other processes stopped too: see workersTurn)
            posix_kill($pid, SIGTERM);
        }
    }
    $sharing && workersTurn($now);
    // out once every connection and worker ended, or past the time they have: told STOP_AFTER seconds after their browser
    // left, ended STOP_KILL seconds later (see stop()), its workers 2 s more (told a moment later). Before, out at STOP_AFTER
    // + 2, with the sessions still there told at that moment, and ended by what stopped the service before they could end
    if ($stopAt !== null && (($conns === [] && $workers === []) || $now - $stopAt > STOP_AFTER + STOP_KILL + ($workers !== [] ? 4 : 2))) {
        foreach ($conns as &$c) {                     // (one that did not end in time: ended)
            if ($c['proc'] !== null && $c['proc'] !== false) {
                stop($c, true);
            }
        }
        unset($c);
        foreach (array_keys($workers) as $pid) {
            posix_kill($pid, SIGKILL);
        }
        $tlsFront['proc'] !== null && proc_terminate($tlsFront['proc']);   // (it ends with its connections at once)
        exit($stopCode);
    }
    // (Linux) full: it stops listening, the system gives the new connections to its other processes, until it has room again
    if ($sharing && $stopAt === null && $accepting) {
        if ($srv !== null && count($conns) >= MAX_CONNS) {
            fclose($srv);
            $srv = null;
        } elseif ($srv === null && count($conns) * 10 < MAX_CONNS * 9) {
            $srv = listenOn($listen, true) ?: null;
        }
    }
    // what each connection holds, and all of them (see BUFFERS): past half of it, only those under their share are read
    $total = 0;
    $holds = [];
    foreach ($conns as $k => $c) {
        $total += $holds[$k] = held($c);
    }
    $share = $total < intdiv(BUFFERS, 2) ? PHP_INT_MAX : intdiv(BUFFERS, 2 * max(1, count($conns)));
    $room  = BUFFERS - $total;
    $r = $accepting && $srv !== null && count($conns) < MAX_CONNS ? [$srv] : [];
    $w = [];
    // the port the sessions call back on, and those that called, first (Windows' select looks at so many sockets at most:
    // before, they came last, after every connection's, and past that number they were not looked at)
    if ($back !== null) {
        $r[] = $back;
        foreach ($backs as $b) {
            $r[] = $b[0];
        }
    }
    // the sockets asked whether they take more (they had something waiting): the others, given something in this turn, are
    // written in it (a full one takes nothing and waits in the next select, as before). Before, what a session gave went out
    // only in the next turn: two turns a message, each a walk of every connection
    [$wantW, $wantP] = [[], []];
    foreach ($workers as $wk) {
        $r[] = $wk['pipe'];                           // (what they say of their connections)
    }
    $up !== null && !$stopping && $r[] = $up;         // (the first gone: see workersTurn)
    $spawnerOut !== '' && $w[] = $spawnerIn;          // (requests the spawner has not taken yet)
    $pairSrv !== null && count($pairs) < PAIRS_MAX && $r[] = $pairSrv;
    foreach ($pairs as [$ps]) {
        $r[] = $ps;
    }
    foreach ($conns as $k => $c) {
        $more = ($room > 4096 && $holds[$k] < $share) || $holds[$k] < OWN - 4096;   // (it may take more now)
        // (the gateway's older transport: its IN channel, read as its OUT's; one relayed to another process)
        // (not while its OUT closes, nor while chunks of it wait for the next turn: see legacyIn)
        if ($c['in'] !== null && $more && !$c['closing'] && !$c['imore'] && strlen($c['ibuf']) < IN_HIGH && strlen($c['toProc']) < IN_HIGH && strlen($c['out']) < OUT_HIGH) {
            $r[] = $c['in'];
        }
        if ($c['relay'] !== null) {
            $r[] = $c['relay'];
            $c['rout'] !== '' && $w[] = $c['relay'];
        }
        if ($c['sock'] !== null) {
            // (a native client before its tunnel: no more than 2 * PRE_MAX waiting, see gatewayFrames)
            // (nor while frames of it wait for the next turn, see FRAMES_TURN. Before, up to IN_HIGH of them piled up here,
            // copied at each turn: users signed in who sent empty ones without end slowed every other's session or tunnel)
            if (($more && !$c['closing'] && !$c['imore'] && strlen($c['out']) < OUT_HIGH && strlen($c['toProc']) < IN_HIGH && !waitsBack($c)
                && strlen($c['buf']) < ($c['proc'] === null && $c['kind'] === 'rdg' ? 2 * \MuDesk\RdGateway::PRE_MAX
                    : ($c['proc'] === null && $c['kind'] === null ? 2 * FIRST_MAX : IN_HIGH))) || $c['shut']) {
                $r[] = $c['sock'];                    // (closing, its sending side closed: read until it ends, see below)
            }
            if ($c['out'] !== '' || ($c['pong'] !== null && !$c['closing'])) {
                $w[]         = $c['sock'];
                $wantW[$k]   = true;
            }
        }
        // (a session whose browser left: its output read on, and dropped)
        if (($more || $c['sock'] === null) && $c['pipes'] !== null && is_resource($c['pipes'][1]) && strlen($c['out']) < OUT_HIGH) {
            $r[] = $c['pipes'][1];
        }
        if ($c['toProc'] !== '' && $c['pipes'] !== null && is_resource($c['pipes'][0])) {
            $w[]       = $c['pipes'][0];              // (the browser's input for its session, a native client's for its tunnel)
            $wantP[$k] = true;
        }
    }
    $e = null;
    // (frames left from the last turn, see FRAMES_TURN: what is ready taken without waiting, then those frames)
    if ($r === [] && $w === []) {
        $busy || usleep(100000);                      // (nothing to wait on: the next round)
    } elseif (@stream_select($r, $w, $e, 0, $busy ? 0 : (int)(1e6 * min(1, max(0, $again - microtime(true))))) === false) {
        usleep(100000);                               // (a signal came: the next round)
        $r = $w = [];
    }
    [$busy, $again, $starts] = [false, INF, 0];
    $now  = time();
    // (half of its memory or all its places taken: looked at each second)
    if ($now !== $endedAt && ($total >= intdiv(BUFFERS, 2) || count($conns) >= MAX_CONNS)) {
        $endedAt = $now;
        leaveEnded($conns, $now);
    }
    // the ready ones by their id (before, each connection looked itself up in them: the square of their number each round)
    $rs = $ws = [];
    foreach ($r as $s) {
        $rs[get_resource_id($s)] = true;
    }
    foreach ($w as $s) {
        $ws[get_resource_id($s)] = true;
    }
    // (Windows) the requests the spawner had not taken, as it takes them (gone: see below, where its end is seen)
    if ($spawnerOut !== '' && isset($ws[get_resource_id($spawnerIn)]) && !sendFrom($spawnerIn, $spawnerOut, $spawnerAt)) {
        [$spawnerOut, $spawnerAt] = ['', 0];
    }
    // (the gateway's older transport) IN channels relayed here by another of the service's processes: each must say, within
    // PAIR_SAY, whose OUT it is and that OUT's secret (see legacyOut), then it is that OUT's; else let go
    if ($pairSrv !== null && isset($rs[get_resource_id($pairSrv)])) {
        for ($i = 0; $i < 16 && count($pairs) < PAIRS_MAX && ($s = @stream_socket_accept($pairSrv, 0)) !== false; $i++) {
            stream_set_blocking($s, false);
            stream_set_read_buffer($s, 0);
            $pairs[get_resource_id($s)] = [$s, '', microtime(true)];
        }
    }
    foreach ($pairs as $pk => [$ps, $pb, $pt]) {
        $d   = isset($rs[get_resource_id($ps)]) ? @fread($ps, 256 - strlen($pb)) : '';
        $pb .= (string)$d;
        $nl  = strpos($pb, "\n");
        if ($nl === false) {
            if ($d === false || ($d === '' && feof($ps)) || strlen($pb) >= 256 || microtime(true) - $pt > PAIR_SAY) {
                fclose($ps);
                unset($pairs[$pk]);
            } else {
                $pairs[$pk][1] = $pb;
            }
            continue;
        }
        unset($pairs[$pk]);
        $f     = explode(' ', substr($pb, 0, $nl));
        $owner = null;
        if (count($f) === 4 && preg_match('/^[0-9a-f]{64}$/D', $f[0]) && preg_match('/^[0-9a-f]{64}$/D', $f[1]) && ($f[2] === '0' || $f[2] === '1')
            && preg_match('/^\d{1,12}$/D', $f[3])) {
            foreach ($conns as $ok => $o) {
                if ($o['kind'] === 'rdg-out' && !$o['paired'] && $o['sock'] !== null && !$o['closing'] && hash_equals(hash('sha256', $o['cid']), $f[0])
                    && hash_equals($o['psecret'], $f[1])) {
                    $owner = $ok;
                    break;
                }
            }
        }
        if ($owner === null) {
            fclose($ps);                              // (none waits for it here: a guess, or one that came too late)
            continue;
        }
        attachIn($conns[$owner], $ps, (string)substr($pb, $nl + 1), $f[2] === '1', (int)$f[3]);
    }
    if ($accepting && $srv !== null && isset($rs[get_resource_id($srv)])) {
        while (count($conns) < MAX_CONNS && ($s = @stream_socket_accept($srv, 0, $peer)) !== false) {
            stream_set_blocking($s, false);
            stream_set_read_buffer($s, 0);
            if ($shard && ($waiting = array_filter($conns, static fn(array $o): bool => !$o['proved'] && $o['sock'] !== null)) !== [] && count($waiting) >= UNPROVED_MAX) {
                leave($conns[array_key_first($waiting)]);   // (--shard: its service answers at once; the oldest silent one let go)
            }
            unset($waiting);                                // (no copy of what they said left for a forked session: see forgetService)
            $conns[get_resource_id($s)] = ['sock' => $s, 'peer' => (string)$peer, 'buf' => '', 'grew' => 0, 'up' => false, 'frag' => null, 'since' => $now,
                'out' => '', 'outAt' => 0, 'proved' => !$shard, 'closing' => false, 'shutAt' => 0, 'server' => [], 'proc' => null, 'pid' => null, 'pipes' => null,
                'mode' => null, 'text' => '', 'sid' => '', 'token' => '', 'verified' => false, 'left' => null, 'req' => '', 'back' => '', 'asked' => 0,
                'shut' => false, 'drained' => 0, 'kind' => null, 'rbuf' => '', 'toProc' => '', 'toAt' => 0, 'pong' => null, 'stall' => null, 'took' => 0, 'pre' => 0, 'preBytes' => 0, 'first' => '', 'firstAt' => 0.0, 'tries' => 0,
                'cid' => '', 'in' => null, 'paired' => false, 'ibuf' => '', 'ichunked' => false, 'ileft' => 0, 'ichunk' => -1, 'iend' => false, 'imore' => false,
                'inClosed' => false, 'pair' => '', 'psecret' => '', 'relay' => null, 'rout' => '', 'routAt' => 0, 'rounds' => 0, 'skip' => 0,
                'endAt' => null, 'held' => null, 'peekAt' => 0, 'peeked' => '', 'stillAt' => 0, 'wsa' => null];
        }
    }
    // (Windows) the sessions connecting back: each must say a session's token (32 hex and a new line) within BACK_SAY, or is
    // let go (a process of this computer holding them would keep the sessions from connecting back)
    if ($back !== null) {
        if (isset($rs[get_resource_id($back)])) {
            for ($i = 0; $i < 32 && ($s = @stream_socket_accept($back, 0)) !== false; $i++) {
                stream_set_blocking($s, false);
                stream_set_read_buffer($s, 0);   // (read as it comes: no 8 KB buffer, one recv a message)
                if (count($backs) >= BACKS_MAX) {     // (the oldest one, silent so far, let go: a session says its token at once)
                    $old = array_key_first($backs);
                    fclose($backs[$old][0]);
                    unset($backs[$old]);
                }
                $backs[get_resource_id($s)] = [$s, '', microtime(true)];
            }
        }
        foreach ($backs as $bk => [$s, $got, $since]) {
            // (its token, and its process id where it can take its browser's connection: see backFor)
            $d = @fread($s, 44 - strlen($got));
            $got .= (string)$d;
            $backs[$bk][1] = $got;
            if (!str_contains($got, "\n") && strlen($got) < 44 && !($d === false || ($d === '' && feof($s))) && microtime(true) - $since <= BACK_SAY) {
                continue;
            }
            unset($backs[$bk]);
            $owner = null;
            $hm    = [];
            if (preg_match('/^([0-9a-f]{32})(?: ([1-9]\d{0,9}))?\n$/D', $got, $hm)) {
                foreach ($conns as $ck => $o) {
                    if ($o['proc'] === 'spawned' && $o['pipes'] === null && $o['back'] !== '' && hash_equals($o['back'], $hm[1])) {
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
            backFor($conns[$owner], $s, (int)($hm[2] ?? 0));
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
        // the spawner gone (it should never end before the service): no session can start, so no connection is taken any
        // more (the page goes over HTTP), and the service ends once those it has did, to be started again (a new spawner
        // started here would hold every socket of the service). Before, it took connections on, each refused at once
        if ($stopAt === null && $now !== $spawnerSeen) {
            $spawnerSeen = $now;
            if ($accepting && !(proc_get_status($spawner)['running'] ?? false)) {
                fwrite(STDERR, "MuDeskClient WebSocket: its sessions' spawner ended: no new connection is taken, and the service ends once its sessions did, to be started again\n");
                $srv !== null && fclose($srv);
                [$srv, $accepting] = [null, false];
            }
            if (!$accepting && $conns === []) {
                exit(1);
            }
        }
    }
    foreach ($conns as $id => &$c) {
        // the browser's bytes: the opening request, then frames (no more than BUFFERS leaves: see above)
        if ($c['sock'] !== null && isset($rs[get_resource_id($c['sock'])]) && ($len = $c['shut'] ? READ_MAX : mayTake($c, $room)) > 0) {
            $d = readUpTo($c['sock'], $len, $c['proc'] === null && !$c['shut']);
            if ($d === false) {
                leave($c);
            } elseif ($c['shut']) {
                $c['drained'] += strlen($d);          // (closing: what still comes is read and dropped, see below)
            } else {
                $room -= strlen($d);
                if ($c['proc'] === null && strlen($c['buf']) <= FIRST_MAX) {
                    Secret::append($c['buf'], $d, Secret::SAID_MAX, $c['grew']);   // (its cookie and its password: nothing of them left behind)
                } else {
                    $c['buf'] .= $d;
                }
                unset($d);                            // (held by 'buf' alone, which can then be overwritten in place: see Secret)
            }
        }
        // (--shard) its service's challenge, before anything: answered (see $secret)
        if ($c['sock'] !== null && !$c['proved'] && !$c['closing']) {
            if (strlen($c['buf']) >= 32) {
                $c['out']   .= hash_hmac('sha256', substr($c['buf'], 0, 32), $secret, true);
                $c['buf']    = (string)substr($c['buf'], 32);
                $c['proved'] = true;
            } elseif ($now - $c['since'] > WebSocket::HEAD_TIME) {
                leave($c);
            }
        }
        if ($c['sock'] !== null && $c['proved'] && !$c['up'] && !$c['closing']) {
            if ($c['skip'] > 0) {                     // (the older transport: its sign-in's byte of body, left out)
                $n         = min($c['skip'], strlen($c['buf']));
                $c['buf']  = (string)substr($c['buf'], $n);
                $c['skip'] -= $n;
            }
            $end = strpos($c['buf'], "\r\n\r\n");
            if (($end === false && (strlen($c['buf']) > WebSocket::HEAD_MAX || $now - $c['since'] > WebSocket::HEAD_TIME)) || ($end !== false && $end > WebSocket::HEAD_MAX)) {
                leave($c);
            } elseif ($end !== false) {
                // the gateway's path (native clients, or the page checking it reaches here: RdGateway::handshake), else a page's
                // (its cookie apart, nowhere but in its own 'server' then, which a copy of the service overwrites: see
                // forgetService. Before, copies of the last ones' stayed in memory, and so in other users' sessions)
                [$head, $cookie] = WebSocket::head($c['buf'], $end);
                try {
                    $on = stripos($head, \MuDesk\RdGateway::PATH) !== false && gatewayOn();
                } catch (Throwable) {
                    $on = false;                      // (its settings unreadable: as off, the service goes on)
                }
                $g    = \MuDesk\RdGateway::handshake($head, $c['peer'], $on);
                [$server, $answer] = $g !== null ? [$g[0] === false ? false : $g[1], $g[2]] : WebSocket::handshake($head, $c['peer']);
                if ($server !== false && $cookie !== '') {
                    $server['HTTP_COOKIE'] = $cookie;
                }
                $c['kind'] = $g !== null && $g[0] !== false ? $g[0] : null;
                // one client address takes PER_IP connections at most (before, one could take all MAX_CONNS: everybody else
                // went over HTTP); refused as busy: its page goes over HTTP. Native clients not past their identifier yet:
                // RdGateway::PRE_PER_IP of them from one address, a quarter of what this process takes at most (and as many of
                // the older transport's IN channels past their sign-in only: each client has one of each), and only good
                // identifiers from one refused too often
                // (an IPv6 address counted by its /64, which one host may have whole: see RdGateway::addrKey)
                $c['server'] = [];                    // (its sign-in, answered before this one: not counted against it)
                $key  = \MuDesk\RdGateway::addrKey($server !== false ? ($server['REMOTE_ADDR'] ?? '') : '');
                $from = array_filter($conns, static fn(array $o): bool => $o['server'] !== [] && \MuDesk\RdGateway::addrKey($o['server']['REMOTE_ADDR'] ?? '') === $key);
                if (count($from) >= PER_IP) {         // (its ended ones' places first)
                    $from = array_diff_key($from, leaveEnded($conns, $now, $key));
                }
                // pages not past their request yet: WAITING of the connections at most (before, a few addresses' idle ones,
                // each held FIRST_TIME, could take them all); native clients not past their identifier, WAITING too (the older
                // transport's OUT channel waits PAIR_TIME for its IN: those of many addresses could take them all)
                $wait = $server !== false ? waits(['server' => $server] + $c) : null;
                $page = $wait === 'page';
                if ($server !== false && (count($from) >= PER_IP || ($c['kind'] !== 'probe' && memoryShort($now))
                    || ($wait !== null && !$page && count(array_filter($from, static fn(array $o): bool => waits($o) === $wait))
                        >= min(\MuDesk\RdGateway::PRE_PER_IP, MAX_CONNS >> 2)))) {
                    [$server, $answer] = [false, "HTTP/1.1 503 Service Unavailable\r\nConnection: close\r\nContent-Length: 0\r\n\r\n"];
                } elseif ($wait !== null && count($waiting = array_filter($conns, static fn(array $o): bool => $o['sock'] !== null && !$o['closing']
                    && ($w = waits($o)) !== null && ($w === 'page') === $page)) >= MAX_CONNS * WebSocket::WAITING) {
                    // full of them: the oldest of the address that has the most let go (a page sends its request at once; a
                    // native client may have two, its OUT and its IN channels). Before, the new one was refused: two
                    // addresses' idle connections kept everybody else out
                    leave($conns[\MuDesk\RdGateway::crowding(array_map(static fn(array $o): string => (string)($o['server']['REMOTE_ADDR'] ?? ''), $waiting), $page ? 1 : 2)]);
                }
                unset($waiting, $from);
                // (the older transport's OUT channel: one per RDG-Connection-Id, here and in the service's other processes;
                // where it waits written for them, with a secret of one use)
                if ($server !== false && $c['kind'] === 'rdg-out') {
                    $f = pairFile($g[3]['cid']);
                    clearstatcache();                 // (PHP 8.1/8.2: what this process saw of it before, not taken)
                    if (array_filter($conns, static fn(array $o): bool => $o['kind'] === 'rdg-out' && $o['cid'] === $g[3]['cid']) !== []
                        || (is_file($f) && (int)@filemtime($f) > $now - \MuDesk\RdGateway::PAIR_TIME) || ($port = pairPort()) === 0) {
                        [$server, $answer] = [false, "HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Length: 0\r\n\r\n"];
                    } else {
                        $c['psecret'] = bin2hex(random_bytes(32));
                        $tmp = "$f." . bin2hex(random_bytes(4));
                        if (!\MuDesk\Store::writeNew($tmp, (string)json_encode(['port' => $port, 'pid' => getmypid(), 'secret' => $c['psecret'], 'until' => $now + \MuDesk\RdGateway::PAIR_TIME]), false)
                            || !@rename($tmp, $f)) {
                            @unlink($tmp);
                            [$server, $answer] = [false, "HTTP/1.1 503 Service Unavailable\r\nConnection: close\r\nContent-Length: 0\r\n\r\n"];
                        } else {
                            [$c['cid'], $c['pair']] = [$g[3]['cid'], $f];
                        }
                    }
                }
                $server === false && $c['kind'] = null;   // (a refusal: an HTTP answer, whatever it was)
                $rest        = (string)substr($c['buf'], $end + 4);
                Secret::wipe($c['buf'], $end);
                $c['buf']    = $rest;
                $c['up']     = $server !== false;
                $c['server'] = $server ?: [];
                if ($server === false) {
                    Secret::wipe($cookie);
                    closeWith($c, $answer);
                } else {
                    $c['out']  .= $answer;
                    $c['since'] = time();                 // (FIRST_TIME and PRE_TIME from the answer: a turn of the loop
                                                          // that started many sessions could take seconds after the accept)
                    $c['kind'] === 'probe' && closeWith($c, WebSocket::frame(WebSocket::CLOSE, pack('n', 1000)));   // (it answered: that is all)
                }
                if ($c['up'] && $c['kind'] === 'rdg-in-auth') {
                    // (the older transport's IN sign-in, answered: its next request on this connection brings its packets)
                    [$c['up'], $c['skip']] = [false, $g[3]['length']];   // (its kind and address kept: see waits)
                    ++$c['rounds'] > 1 && closeWith($c, '');
                } elseif ($c['up'] && $c['kind'] === 'rdg-in') {
                    // (its packets: given to its OUT channel's connection, here or in another of the service's processes)
                    $oid = null;
                    foreach ($conns as $ok => $o) {
                        if ($o['kind'] === 'rdg-out' && $o['cid'] === $g[3]['cid'] && !$o['paired'] && $o['sock'] !== null && !$o['closing']) {
                            $oid = $ok;
                            break;
                        }
                    }
                    if ($oid !== null) {
                        attachIn($conns[$oid], $c['sock'], $c['buf'], $g[3]['chunked'], $g[3]['length']);
                        [$c['sock'], $c['buf'], $c['kind']] = [null, '', null];   // (its socket its OUT's now: this one goes)
                    } elseif (!relayIn($c, $g[3])) {
                        $c['kind'] = null;
                        closeWith($c, "HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
                    }
                }
                unset($head, $cookie, $server, $answer, $g, $rest);
            }
        }
        // (the older transport's IN channel: what it brought, read as its OUT's connection's)
        if ($c['in'] !== null && isset($rs[get_resource_id($c['in'])]) && ($len = mayTake($c, $room, $c['proc'] === null ? 2 * \MuDesk\RdGateway::PRE_MAX : READ_MAX)) > 0) {
            $d = readUpTo($c['in'], $len);
            if ($d === false) {
                @fclose($c['in']);
                [$c['in'], $c['iend']] = [null, true];
            } else {
                $c['ibuf'] .= $d;
                $room      -= strlen($d);
            }
        }
        if ($c['sock'] !== null && $c['up'] && !$c['closing'] && $c['kind'] === 'rdg') {
            gatewayFrames($c, $now);
        } elseif ($c['sock'] !== null && $c['up'] && !$c['closing'] && $c['kind'] === 'rdg-out') {
            legacyOut($c, $now);
        } elseif ($c['sock'] !== null && $c['up'] && $c['kind'] === 'rdg-relay') {
            relayTurn($c, $rs, $ws);
        } elseif ($c['sock'] !== null && $c['up'] && !$c['closing'] && $c['proc'] === null && $starts >= STARTS_TURN) {
            $busy = true;                             // (sessions enough started in this turn: its request read in the next)
        } elseif ($c['sock'] !== null && $c['up'] && !$c['closing'] && !waitsBack($c)) {
            try {
                // (walked by key, not by value: a copy of the list kept by foreach would keep the frame's text from being
                // overwritten in place, see forgetRequest)
                // (FRAMES_TURN of them a turn, the rest at the next ones: before, a megabyte of empty frames, sent by anyone
                // before signing in, held the loop, every session with it, for a few hundred milliseconds each time, and
                // took tens of megabytes; a page sends PRE_FRAMES at most before its session's request)
                // (before its session's request, none read past a text message: the request is then the last frame read
                // here, and the bytes after it are the session's own to read, see startSession; the rest in the next turn)
                $pre    = $c['proc'] === null;
                $had    = strlen($c['buf']);
                $raw    = $pre ? $c['buf'] : '';
                // (its request, read already, while another request of its user's has the web session: looked at again 10 ms
                // later, then twice as long each time, half a second at most, for the FIRST_TIME it has; the rest goes on)
                $first  = $c['first'] !== '';
                $c['imore'] = false;
                $frames = !$first ? WebSocket::read($c['buf'], $c['frag'], $pre ? FIRST_MAX : WebSocket::MAX_MESSAGE, FRAMES_TURN, $pre, $c['imore'])
                    : (microtime(true) >= $c['firstAt'] ? [[WebSocket::TEXT, $c['first']]] : []);
                if ($frames !== []) {
                    $c['first'] = '';                  // (no other copy of it left: see forgetRequest)
                } elseif ($first) {
                    $again = min($again, $c['firstAt']);
                }
                $c['imore'] && $busy = true;
                if ($pre && !$first && strlen($c['buf']) < $had) {
                    // (its request as it came, its mask beside it: see forgetRequest. A part of a message never ended too)
                    Secret::wipe($raw, Secret::SAID_MAX);
                }
                unset($pre, $raw);
                // (and all it sent before that request, 2 * FIRST_MAX at most, as a native client's: see gatewayFrames. Before,
                // the frames of a message never ended counted for nothing: an endless stream of them, by anyone, kept the
                // service busy for the 10 s it waits)
                if ($c['proc'] === null && ((!$first && ($c['pre'] += count($frames)) > PRE_FRAMES)
                    || ($c['preBytes'] += $had - strlen($c['buf'])) + strlen($c['buf']) > 2 * FIRST_MAX)) {
                    closeWith($c, WebSocket::frame(WebSocket::CLOSE, pack('n', 1008)));
                    $frames = [];
                }
                foreach (array_keys($frames) as $fk) {
                    [$op, $data] = $frames[$fk];
                    if ($c['closing']) {
                        break;                        // (nothing after its close)
                    }
                    if ($op === WebSocket::PING) {
                        // answered once it can be, the last one only (RFC 6455, 5.5.3): before, each ping added its pong to
                        // what waits for the browser, and one that pinged without reading took 8 MB of the service's memory
                        $c['pong'] = $data;
                    } elseif ($op === WebSocket::CLOSE) {
                        closeWith($c, WebSocket::closeAnswer($data));
                    } elseif ($op === WebSocket::TEXT) {
                        // the session's request (FIRST_MAX at most), then only its input token (TEXT_MAX), neither nested
                        // deeper than they are: a larger one closes the connection (before, one of 4 MB of [[[0]]] took
                        // 334 MB of the service's memory to decode, past its memory_limit: every session ended)
                        if (strlen($data) > ($c['proc'] === null ? FIRST_MAX : WebSocket::TEXT_MAX)) {
                            closeWith($c, WebSocket::frame(WebSocket::CLOSE, pack('n', 1009)));
                            break;
                        }
                        $m = json_decode($data, true, 8);
                        if ($c['proc'] === null && is_array($m) && is_string($m['csrf'] ?? null) && is_array($m['body'] ?? null)) {
                            $has = WebSocket::hasSession((string)($c['server']['HTTP_COOKIE'] ?? ''), ($c['server']['HTTPS'] ?? '') === 'on');
                            $body = $has ? (string)json_encode($m['body']) : '';
                            if ($has === null) {
                                // (looked at again later: its text, kept alone, is overwritten when it is let go)
                                [$c['first'], $frames[$fk][1]] = [$data, ''];
                                $again = min($again, $c['firstAt'] = microtime(true) + min(0.5, 0.01 * 2 ** min(6, $c['tries']++)));
                            } elseif (!$has) {
                                // no web session for its cookie: nothing started (its page goes over HTTP, which says why)
                                closeWith($c, WebSocket::frame(WebSocket::CLOSE, pack('n', 1008)));
                            }
                            unset($data);             // (the frame's text overwritten in place: see forgetRequest)
                            if (!$has) {
                                // (before, 1.5.0 too, left here, and so in the copy of the service another user's session is)
                                forgetRequest($frames[$fk][1], $m, $body);
                                unset($m, $body);
                                break;
                            }
                            startSession($c, $m['csrf'], $body, $frames[$fk][1], $m);
                            $starts++;
                            unset($body);
                        } elseif (is_array($m) && is_string($m['token'] ?? null) && $c['proc'] !== null && $c['proc'] !== false && !$c['verified']) {
                            // the session's input token, checked once, here (the session's file read once); a wrong one
                            // ends the connection (before, it was checked again for every message while it was wrong:
                            // the file read each time, and a flood of small messages slowed every session)
                            if (!Sessions::tokenOk($c['sid'], $m['token'])) {
                                closeWith($c, WebSocket::frame(WebSocket::CLOSE, pack('n', 1008)));
                                break;
                            }
                            [$c['token'], $c['verified']] = [$m['token'], true];
                        }
                        unset($m);
                    } elseif ($op === WebSocket::BINARY && $c['verified'] && $c['proc'] !== null && $c['proc'] !== false && Sessions::browserOk($data)) {
                        // on the session's own input, as it was sent
                        $c['toProc'] .= pack('V', strlen($data));
                        $c['toProc'] .= $data;              // (two appends: no third copy of the message)
                    }
                }
                unset($frames, $data);
            } catch (RuntimeException) {                 // (a frame a browser does not send: the connection ends)
                closeWith($c, WebSocket::frame(WebSocket::CLOSE, pack('n', 1002)));
                Secret::wipe($raw, Secret::SAID_MAX);        // (what came before that frame: see above)
            }
            if ($c['proc'] === null && !$c['closing'] && $now - $c['since'] > FIRST_TIME) {
                closeWith($c, WebSocket::frame(WebSocket::CLOSE, pack('n', 1008)));
            }
        }
        // what waits for the session or the tunnel, as it takes it (one that can take nothing: it ended)
        if ($c['toProc'] !== '' && $c['pipes'] !== null && is_resource($c['pipes'][0])
            && (isset($ws[get_resource_id($c['pipes'][0])]) || !isset($wantP[$id])) && !sendFrom($c['pipes'][0], $c['toProc'], $c['toAt'])) {
            [$c['toProc'], $c['toAt']] = ['', 0];
        }
        // the session's output: its frames as binary messages, or a refusal before them as one text message (a tunnel's: its
        // bytes as binary messages, always)
        if ($c['pipes'] !== null && is_resource($c['pipes'][1]) && isset($rs[get_resource_id($c['pipes'][1])])
            && ($len = $c['sock'] === null ? READ_MAX : mayTake($c, $room)) > 0) {
            $d = readUpTo($c['pipes'][1], $len);
            if ($d !== '' && $d !== false) {
                $room -= strlen($d) + 16;
                $c['mode'] ??= $d[0] === "\0" ? 'frames' : 'text';   // (a stream's first frame is its padding, type 0)
                if ($c['mode'] === 'frames' || $c['mode'] === 'rdg') {
                    $c['sock'] !== null && !$c['closing'] && $c['out'] .= WebSocket::frame(WebSocket::BINARY, $d);
                } elseif ($c['mode'] === 'rdg-http') {
                    $c['sock'] !== null && !$c['closing'] && $c['out'] .= \MuDesk\RdGateway::chunk($d);   // (the older transport: its packets in chunks)
                } else {
                    $c['text'] .= substr($d, 0, 65536 - strlen($c['text']));
                }
            } elseif ($d === false) {                   // the session ended
                fclose($c['pipes'][1]);
                if (is_resource($c['pipes'][0])) {
                    fclose($c['pipes'][0]);
                }
                ended($c);
                [$c['toProc'], $c['toAt']] = ['', 0];
                if ($c['held'] !== null) {              // (its browser's connection, which it held itself: let go here too)
                    $c['wsa'] !== null && @socket_wsaprotocol_info_release($c['wsa'][0]);
                    @fclose($c['held']);
                    [$c['held'], $c['wsa']] = [null, null];
                }
                if ($c['sock'] !== null) {
                    closeWith($c, ($c['mode'] === 'text' ? WebSocket::frame(WebSocket::TEXT, $c['text']) : '') . WebSocket::frame(WebSocket::CLOSE, pack('n', 1000)));
                }
            }
        }
        if ($c['sock'] !== null && (isset($ws[get_resource_id($c['sock'])]) || (!isset($wantW[$id]) && ($c['out'] !== '' || $c['pong'] !== null)))) {
            if ($c['pong'] !== null && !$c['closing'] && strlen($c['out']) - $c['outAt'] < 65536) {
                $c['out'] .= WebSocket::frame(WebSocket::PONG, $c['pong']);
                $c['pong'] = null;
            }
            $left = strlen($c['out']) - $c['outAt'];
            if ($left > 0 && !sendFrom($c['sock'], $c['out'], $c['outAt'])) {
                leave($c);
            } elseif ($left > 0 && ($took = $left - (strlen($c['out']) - $c['outAt'])) > 0) {
                WebSocket::took($took, $c['out'] === '', $now, $c['stall'], $c['took']);
            }
        }
        // a browser that takes nothing for WRITE_STALL seconds while frames wait for it: gone (a computer that went to sleep,
        // a network that dropped without a word), as a web server ends a response nobody reads. Before, it held what waited
        // for it, up to 8 MB, until the system gave up on the connection: hours
        if ($c['sock'] !== null) {
            if ($c['out'] === '') {
                [$c['stall'], $c['took']] = [null, 0];
            } elseif (($c['stall'] ??= $now) < $now - ($c['kind'] === 'rdg' || $c['kind'] === 'rdg-out' ? \MuDesk\RdGateway::WRITE_STALL : WRITE_STALL)) {
                leave($c);
            }
        }
        // a closing connection: once its last frames went, only its sending side is closed, and what the browser still sends
        // is read and dropped until it closes too (or CLOSE_TIME, or DRAIN_MAX bytes). Before, it was closed at once with
        // that unread: the system then resets the connection, and the browser could lose the close frame it had been sent.
        // Until they went, WRITE_STALL as for any other: before, CLOSE_TIME in all, and a slow network's browser, cut with
        // up to 2 MB left, was not told why its session ended
        if ($c['sock'] !== null && $c['closing'] && $c['out'] === '' && !$c['shut']) {
            @stream_socket_shutdown($c['sock'], STREAM_SHUT_WR);
            [$c['shut'], $c['shutAt']] = [true, $now];
        }
        if ($c['sock'] !== null && (($c['shut'] && $now - $c['shutAt'] > WebSocket::CLOSE_TIME) || $c['drained'] > WebSocket::DRAIN_MAX)) {
            leave($c);
        }
        // a session holding its browser itself (see startSession, backFor): whether the browser left, looked at each second
        // without taking anything of what the session reads (a peek: one call, nothing read most times): gone with nothing
        // unread, or its close still unread a second later (a session that does not read its browser; bytes from the middle
        // of a frame, which one reading takes meanwhile, are not taken for a close), or the same bytes unread for WRITE_STALL
        // seconds (a session that reads its browser takes them: one that left with input unread, a session that stopped
        // reading; before, such a browser's leaving was never seen). Then, as for the others, told to end STOP_AFTER seconds
        // later if it did not; not if the session reads on meanwhile
        if ($c['held'] !== null && $now !== $c['peekAt'] && ($c['left'] === null || $c['peeked'] !== '')) {
            $c['peekAt'] = $now;
            $p    = @stream_socket_recvfrom($c['held'], 65536, STREAM_PEEK);
            $seen = is_string($p) && $p !== '' ? strlen($p) . ':' . substr($p, 0, 256) : '';
            if ($seen === '' || $seen !== $c['peeked']) {
                $c['stillAt'] = $now;                 // (what waits unread changed, or nothing waits)
            }
            if ($c['left'] !== null) {
                $p !== '' && $seen !== $c['peeked'] && $c['left'] = null;
            } elseif ($p === '' || ($seen !== '' && $seen === $c['peeked'] && (closeIn($p) || $now - $c['stillAt'] > WRITE_STALL))) {
                $c['left'] = $now;
            }
            $c['peeked'] = $p === '' ? '' : $seen;
            unset($p, $seen);
        }
        if ($c['sock'] === null && $c['proc'] !== null && $c['proc'] !== false
            && ($c['mode'] === 'direct' ? $stopAt !== null || ($c['left'] !== null && $now - $c['left'] > STOP_AFTER) : $now - (int)$c['left'] > STOP_AFTER)) {
            stop($c);                                 // (its browser left 15 s ago and it did not end; the service stopping)
        }
        if ($c['sock'] === null && ($c['proc'] === null || $c['proc'] === false)) {
            Secret::wipe($c['server']['HTTP_COOKIE']);
            unset($conns[$id]);
        }
    }
    unset($c);
}
