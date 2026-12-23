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
 *     --spawner  started by the service once, before it opens any socket: first it sends back on its standard output the
 *                line the service wrote on its standard input (the proof that this socket is the service's), then it
 *                starts the sessions when told (one JSON line
 *                each on its standard input: {"start": token, "port": the service's own port, "mem": memory_limit};
 *                {"break": token}, told to end, Ctrl+Break; {"stop": token}, ended at once), so that none of them holds a
 *                socket of the service; it ends when the service does.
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
    // first, the service's proof that this connection is its own (see ws-server.php), sent back on the standard output, a
    // pipe no other process can write to (a process that took the connection and says nothing holds that PHP only until the
    // Windows service ends it for not saying where it listens, 20 s)
    fwrite(STDOUT, (string)fgets(STDIN, 64));
    fclose(STDOUT);
    // (its standard input is a socket of the service's, which writes to it without waiting: PHP for Windows cannot make
    // this side non-blocking, so each read waits for the service's next requests, and every one of them is handled before
    // the next read)
    stream_set_blocking(STDIN, false);
    $kids = [];                                       // token => the session's process
    $ini  = is_string($f = php_ini_loaded_file()) && $f !== '' ? ['-c', $f] : [];   // (the service's php.ini, which it was given)
    $buf  = '';
    for (;;) {
        $d = @fread(STDIN, 65536);
        if ($d === false || ($d === '' && feof(STDIN))) {
            break;                                    // the service ended: its sessions see their connection end, and end
        }
        $buf .= $d;
        // (a line, not yet whole, past 1 MB: not the service's. Before, 64 KB at once, which a burst of requests could
        // reach, ended the spawner: no session could start any more)
        if (strlen($buf) > 1 << 20) {
            fwrite(STDERR, "MuDeskClient WebSocket: the spawner was sent more than its requests\n");
            break;
        }
        while (($nl = strpos($buf, "\n")) !== false) {
            $m   = json_decode(substr($buf, 0, $nl), true);
            $buf = (string)substr($buf, $nl + 1);
            $tok = is_array($m) ? (string)($m['start'] ?? $m['stop'] ?? $m['break'] ?? '') : '';
            if (!preg_match('/^[0-9a-f]{32}$/', $tok)) {
                continue;
            }
            if (isset($m['break'])) {
                // told to end (its browser or client left and it did not end, or the service stops): Ctrl+Break to its
                // own process group, so that it ends through its own end (audited, its files removed: see
                // WebSocket::endOnStop); ended at once where that cannot be sent. Before, always ended at once
                $pid = isset($kids[$tok]) ? (int)(proc_get_status($kids[$tok])['pid'] ?? 0) : 0;
                $pid > 0 && !(function_exists('sapi_windows_generate_ctrl_event') && @sapi_windows_generate_ctrl_event(PHP_WINDOWS_EVENT_CTRL_BREAK, $pid))
                    && proc_terminate($kids[$tok]);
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
            $p = @proc_open([PHP_BINARY, ...$ini, '-d', "memory_limit=$mem", __FILE__, '--back'], [0 => ['pipe', 'r'], 1 => ['file', 'NUL', 'w'], 2 => STDERR],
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
        $d === '' && usleep(20000);                   // (where a read does not wait: not a busy loop)
    }
    exit(0);
}

if ($mode === '--back') {
    $first = trim((string)fgets(STDIN, 256));
    if (!preg_match('/^(\d{1,5}) ([0-9a-f]{32})$/', $first, $m)) {
        fwrite(STDERR, "MuDeskClient WebSocket: a session without its port and token\n");
        exit(1);
    }
    $sock = @stream_socket_client("tcp://127.0.0.1:{$m[1]}", $en, $es, 10, STREAM_CLIENT_CONNECT, stream_context_create(['socket' => ['tcp_nodelay' => true]]));
    if ($sock === false) {
        fwrite(STDERR, "MuDeskClient WebSocket: a session could not reach the service ($es)\n");
        exit(1);
    }
    // (its process id too where PHP's sockets extension is loaded: the service may then give it its browser's connection,
    // which Windows duplicates for one process only)
    fwrite($sock, $m[2] . (function_exists('socket_wsaprotocol_info_import') ? ' ' . getmypid() : '') . "\n");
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
// (Windows) a page's session, told on a second line whether it holds its browser's connection itself (MuDesk\WsDirect):
// {"direct": {"id": the connection given to this process (WSADuplicateSocket), "buf": the browser's bytes the service read
// after the request, "pending": those it had not sent it yet, base64}} or {"direct": null}. Then its frames go straight to
// the browser and the browser's messages straight to it, with no turn of the service between them; the connection back
// stays open, unread, for the service to see it end
$direct = null;
if ($mode === '--back' && $rdg === null) {
    $dl     = json_decode((string)fgets($sock, 1 << 23), true);
    $direct = is_array($dl) && is_array($dl['direct'] ?? null) ? $dl['direct'] : null;
    unset($dl);
}
if ($direct !== null) {
    $so      = @socket_wsaprotocol_info_import((string)($direct['id'] ?? ''));
    $browser = $so !== false ? @socket_export_stream($so) : false;
    // (the very connection the service has: its two ends as it said. The duplicate's name is the same in every shard, so
    // another process could have put another one under it first)
    if ($browser === false || !@socket_getsockname($so, $a, $ap) || !@socket_getpeername($so, $p, $pp)
        || (str_contains($a, ':') ? "[$a]:$ap" : "$a:$ap") !== ($direct['at'] ?? null) || (str_contains($p, ':') ? "[$p]:$pp" : "$p:$pp") !== ($direct['peer'] ?? null)) {
        fwrite(STDERR, "MuDeskClient WebSocket: a session could not take its browser's connection\n");
        exit(1);
    }
    MuDesk\WebSocket::endOnStop();
    MuDesk\WebSocket::asRequest($ctx['server'], $ctx['body'], $browser);
    MuDesk\WsDirect::take($browser, (string)base64_decode((string)($direct['buf'] ?? ''), true), (string)base64_decode((string)($direct['pending'] ?? ''), true),
        is_string($direct['sid'] ?? null) ? $direct['sid'] : '');
    $GLOBALS['mudeskBack'] = [$sock, $so];            // (kept for as long as the process lives: rdp.php has variables of its own)
    unset($ctx, $direct, $browser, $so, $sock, $first, $m, $line, $a, $ap, $p, $pp);
    require __DIR__ . '/../public/rdp.php';
    exit(0);
}
if ($mode === '--back' && $rdg === null) {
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
    MuDesk\RdGateway::serve($sock, $rdg, $mode === '--back' ? $sock : STDOUT);
    exit(0);
}
MuDesk\WebSocket::endOnStop();                        // (told to end by the service: through rdp.php's end, audited)
MuDesk\WebSocket::asRequest($ctx['server'], $ctx['body'], $sock);
unset($ctx);
require __DIR__ . '/../public/rdp.php';
