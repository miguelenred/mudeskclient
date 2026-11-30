<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);
/*
 * One session of the WebSocket service, in a PHP of its own (tools/ws-server.php starts it where PHP cannot copy the
 * service itself, see FORK there; never the web server): the request it is given ({server: the request's details, body:
 * what rdp.php?a=stream takes}) run by rdp.php as over HTTP, so a session is the same either way. Its output, the frames,
 * goes back to the service; its input closing says the browser left. PHP's messages go to the standard error (the
 * service's log), never into the frames.
 *  - no argument (Linux and other systems without pcntl): the request on the first line of its standard input, the
 *    frames on its standard output.
 *  - Windows, where the service cannot wait on a pipe (stream_select fails on proc_open's pipes there) and every process it
 *    started would hold all of its sockets (Windows gives a child each one that can be inherited, and PHP's can):
 *     --spawner  started by the service once, before it opens any socket: it starts the sessions when told (one JSON line
 *                each on its standard input: {"start": token, "port": the service's own port, "mem": memory_limit};
 *                {"stop": token}), so that none of them holds a socket of the service; it ends when the service does.
 *     --back     a session started by the spawner: it reads the port and its token (one use, never in its command line,
 *                where any process of the computer can read it) from its standard input, connects back to the service on
 *                127.0.0.1, sends the token, reads its request there, and sends its frames there; that connection ending
 *                is the browser leaving.
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
ini_set('display_errors', 'stderr');
$mode = $argv[1] ?? '';

if ($mode === '--spawner') {
    // (Ctrl+Break, the Windows service stopping the service: not for the spawner, which ends when the service does)
    function_exists('sapi_windows_set_ctrl_handler') && @sapi_windows_set_ctrl_handler(static function (int $e): void {
    });
    stream_set_blocking(STDIN, false);
    $kids = [];                                       // token => the session's process
    $buf  = '';
    for (;;) {
        $d = @fread(STDIN, 65536);
        if ($d === false || ($d === '' && feof(STDIN))) {
            break;                                    // the service ended: its sessions see their connection end, and end
        }
        $buf .= $d;
        if (strlen($buf) > 65536) {
            fwrite(STDERR, "MuDeskClient WebSocket: the spawner was sent more than a request\n");
            break;
        }
        while (($nl = strpos($buf, "\n")) !== false) {
            $m   = json_decode(substr($buf, 0, $nl), true);
            $buf = (string)substr($buf, $nl + 1);
            $tok = is_array($m) ? (string)($m['start'] ?? $m['stop'] ?? '') : '';
            if (!preg_match('/^[0-9a-f]{32}$/', $tok)) {
                continue;
            }
            if (isset($m['stop'])) {
                isset($kids[$tok]) && proc_terminate($kids[$tok]);
                continue;
            }
            $mem  = (string)($m['mem'] ?? '');
            $port = (int)($m['port'] ?? 0);
            if (isset($kids[$tok]) || $port < 1 || $port > 65535 || !preg_match('/^\d+[KMG]?$/i', $mem)) {
                continue;
            }
            $p = @proc_open([PHP_BINARY, '-d', "memory_limit=$mem", __FILE__, '--back'], [0 => ['pipe', 'r'], 1 => ['file', 'NUL', 'w'], 2 => STDERR],
                $pipes, null, null, ['bypass_shell' => true, 'create_process_group' => true]);
            if (!is_resource($p)) {
                fwrite(STDERR, "MuDeskClient WebSocket: a session's PHP could not be started\n");
                continue;
            }
            fwrite($pipes[0], "$port $tok\n");
            fclose($pipes[0]);
            $kids[$tok] = $p;
        }
        foreach ($kids as $t => $p) {                 // (ended ones let go)
            if (!(proc_get_status($p)['running'] ?? false)) {
                proc_close($p);
                unset($kids[$t]);
            }
        }
        usleep(20000);
    }
    exit(0);
}

if ($mode === '--back') {
    $first = trim((string)fgets(STDIN, 256));
    if (!preg_match('/^(\d{1,5}) ([0-9a-f]{32})$/', $first, $m)) {
        fwrite(STDERR, "MuDeskClient WebSocket: a session without its port and token\n");
        exit(1);
    }
    $sock = @stream_socket_client("tcp://127.0.0.1:{$m[1]}", $en, $es, 10);
    if ($sock === false) {
        fwrite(STDERR, "MuDeskClient WebSocket: a session could not reach the service ($es)\n");
        exit(1);
    }
    fwrite($sock, $m[2] . "\n");
    stream_set_timeout($sock, 30);
    $line = (string)fgets($sock, 1 << 20);
    if ($line === '') {
        exit(0);                                      // (its browser left before it connected: nothing to run)
    }
} else {
    $sock = STDIN;
    $line = (string)fgets(STDIN, 1 << 20);
}
$ctx = json_decode($line, true);
// a tunnel of the gateway for native clients ({"rdg": the client's address and agent}): its bytes come on the same input
$rdg = is_array($ctx) && is_array($ctx['rdg'] ?? null) ? $ctx['rdg'] : null;
if ($rdg === null && (!is_array($ctx) || !is_array($ctx['server'] ?? null) || !is_string($ctx['body'] ?? null))) {
    fwrite(STDERR, "MuDeskClient WebSocket: a session without its request\n");
    exit(1);
}
require_once __DIR__ . '/../src/bootstrap.php';
MuDesk\Secret::wipe($line);                           // (it may hold a password in the clear: see Secret)
if ($mode === '--back') {
    // the frames to the service through an output buffer of a byte (each echo goes at once), which rdp.php leaves in place;
    // the service reading slowly makes the session wait, as a pipe would
    ob_start(static function (string $out) use ($sock): string {
        while ($out !== '' && is_resource($sock)) {
            $n = @fwrite($sock, $out);
            if ($n === false || ($n === 0 && feof($sock))) {
                break;                                // (the service is gone: the session sees its input end)
            }
            if ($n === 0) {
                $r = $e = null;
                $w = [$sock];
                @stream_select($r, $w, $e, 1);
                continue;
            }
            $out = (string)substr($out, $n);
        }
        return '';
    }, 1);
    MuDesk\Http::$serviceBuffers = ob_get_level();
}
if ($rdg !== null) {
    stream_set_blocking($sock, false);
    MuDesk\RdGateway::serve($sock, $rdg);
    exit(0);
}
MuDesk\WebSocket::asRequest($ctx['server'], $ctx['body'], $sock);
unset($ctx);
require __DIR__ . '/../public/rdp.php';
