<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
// One case of MuDesk\WsDirect (a session that speaks to its browser itself), in a PHP of its own (its state is static): a
// connection of this machine its "browser", the session's side given to WsDirect. Says its result as JSON on its standard
// error. php wsdirect.php <case>
declare(strict_types=1);

require __DIR__ . '/../../src/bootstrap.php';

use MuDesk\{Http, WsDirect};

$srv  = stream_socket_server('tcp://127.0.0.1:0');
$cli  = stream_socket_client('tcp://' . stream_socket_get_name($srv, false));
$sock = stream_socket_accept($srv);
stream_set_timeout($cli, 5);
// a browser's frame (masked, or not: what a browser never sends)
$frame = static function (int $op, string $p, bool $masked = true): string {
    $m   = random_bytes(4);
    $n   = strlen($p);
    $len = $n < 126 ? chr(($masked ? 0x80 : 0) | $n) : chr(($masked ? 0x80 : 0) | 126) . pack('n', $n);
    return chr(0x80 | $op) . $len . ($masked ? $m . ($p ^ substr(str_repeat($m, intdiv($n + 3, 4)), 0, $n)) : $p);
};
// the next frame the browser gets: [opcode, payload], null when none comes
$next = static function () use ($cli): ?array {
    $h = fread($cli, 2);
    if ($h === false || strlen($h) < 2) {
        return null;
    }
    $n = ord($h[1]) & 0x7F;
    $n = $n === 126 ? unpack('n', (string)fread($cli, 2))[1] : ($n === 127 ? unpack('J', (string)fread($cli, 8))[1] : $n);
    $d = '';
    while (strlen($d) < $n && ($c = fread($cli, $n - strlen($d))) !== false && $c !== '') {
        $d .= $c;
    }
    return [ord($h[0]) & 0x0F, $d];
};
$code = static fn(?array $f): ?array => $f === null ? null : [$f[0], $f[0] === 8 ? unpack('n', $f[1])[1] : $f[1]];
$res  = [];
switch ($argv[1] ?? '') {
    case 'frames':                                   // what the session writes: one binary message each; at its end, the close
        WsDirect::take($sock, '', '', 'sid');
        echo "\0abc";
        echo str_repeat('x', 70000);
        ob_end_flush();
        $a   = $next();
        $b   = $next();
        $res = [$a[0], $a[1] === "\0abc", $b[0], strlen($b[1]), $code($next()), Http::$serviceBuffers];
        break;
    case 'refusal':                                  // a refusal before its first frame: one text message, then the close
        WsDirect::take($sock, '', '', 'sid');
        echo '{"error":"csrf"}';
        ob_end_flush();
        $res = [$next(), $code($next())];
        break;
    case 'input':                                    // the browser's binary messages before its input token: not taken
        WsDirect::take($sock, '', '', 'sid');
        fwrite($cli, $frame(2, pack('V', 0) . "\x01\x02\x00\x30\x01\x30"));
        usleep(100000);
        $res = [Http::serviceRead(), strlen(Http::$serviceInput)];
        break;
    case 'token':                                    // a wrong input token: closed with 1008, the session told it ended
        WsDirect::take($sock, '', '', 'sid');
        fwrite($cli, $frame(1, '{"token":"not-the-token"}'));
        usleep(100000);
        $res = [Http::serviceRead(), Http::$serviceEnded, $code($next())];
        break;
    case 'ping':
        WsDirect::take($sock, '', '', 'sid');
        fwrite($cli, $frame(9, 'hi'));
        usleep(100000);
        $res = [Http::serviceRead(), $next()];
        break;
    case 'close':                                    // the browser's close answered; nothing written after it
        WsDirect::take($sock, '', '', 'sid');
        fwrite($cli, $frame(8, pack('n', 1001)));
        usleep(100000);
        $ok = Http::serviceRead();
        $c  = $code($next());
        echo "\0late";
        ob_end_flush();
        $res = [$ok, Http::$serviceEnded, $c, $next()];
        break;
    case 'bigtext':                                  // a text message past its input token's size: closed with 1009
        WsDirect::take($sock, '', '', 'sid');
        fwrite($cli, $frame(1, str_repeat('y', 2000)));
        usleep(100000);
        $res = [Http::serviceRead(), $code($next())];
        break;
    case 'unmasked':                                 // what a browser never sends: closed with 1002
        WsDirect::take($sock, '', '', 'sid');
        fwrite($cli, $frame(2, 'abcde', false));
        usleep(100000);
        $res = [Http::serviceRead(), $code($next())];
        break;
    case 'pending':                                  // what the service had not sent yet goes first; frames it had read, read here
        WsDirect::take($sock, $frame(9, 'p1'), 'HTTP-tail', 'sid');
        $res = [fread($cli, 9), Http::serviceRead(), $next()];
        break;
    case 'empties':                                  // 8 MB of empty frames, then a ping: its memory not taken by them
        ini_set('memory_limit', '2G');
        WsDirect::take($sock, str_repeat("\x82\x80abcd", intdiv(8 << 20, 6)) . $frame(9, 'p2'), '', 'sid');
        $res = [Http::serviceRead(), $next(), strlen(Http::$serviceInput), memory_get_peak_usage() >> 20];
        $res[3] = $res[3] < 64 ? true : $res[3];
        break;
    case 'stall':                                    // a browser that takes nothing for $writeStall seconds: gone, and said so
        ini_set('memory_limit', '1G');               // (its 64 MB made, then written at once: past PHP's default 128 MB)
        WsDirect::$writeStall = 3;                   // ($over told so meanwhile: something taken at first, then nothing)
        $took        = [];
        Http::$over  = static function (bool $some) use (&$took): ?string {
            $took[] = $some;
            return null;
        };
        WsDirect::take($sock, '', '', 'sid');
        $t = microtime(true);
        echo "\0" . str_repeat('z', 64 << 20);       // (more than the connection's buffers take)
        $res = [microtime(true) - $t >= 2.9 && microtime(true) - $t < 30, Http::serviceRead(), Http::$serviceEnded, [$took[0] ?? null, end($took)]];   // (Windows takes in several megabytes first)
        ob_end_flush();
        break;
    case 'ended':                                    // the session ended while the browser (another process) takes nothing: the write
        ini_set('memory_limit', '1G');               // left at once; its end carried out, what it had not taken goes to it, then why
        $kid = proc_open([PHP_BINARY, '-r', '$s = stream_socket_client($argv[1]); fgets(STDIN); $h = hash_init("sha256");
            while (($d = (string)fread($s, 65536)) !== "") { hash_update($h, $d); } echo hash_final($h);', stream_socket_get_name($srv, false)],
            [['pipe', 'r'], ['pipe', 'w'], ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes);
        WsDirect::take(stream_socket_accept($srv), '', '', 'sid');
        Http::$over = static fn(): ?string => 'killed';
        $big = "\0" . random_bytes(24 << 20);        // (more than the connection's buffers take)
        $t   = microtime(true);
        echo $big;
        $res = [microtime(true) - $t < 30, Http::$ended, Http::aborted(), Http::serviceRead()];
        Http::$over = null;
        fwrite($pipes[0], "\n");
        echo 'why';
        ob_end_flush();
        $res[] = stream_get_contents($pipes[1]) === hash('sha256', "\x82\x7F" . pack('J', strlen($big)) . $big . "\x82\x03why\x88\x02\x03\xE8");
        break;
    case 'gone':                                     // the browser left: said so; what is written then neither waits nor warns
        WsDirect::take($sock, '', '', 'sid');
        fclose($cli);
        usleep(100000);
        $ok = Http::serviceRead();
        echo "\0after";
        ob_end_flush();
        $res = [$ok, Http::$serviceEnded];
        break;
}
fwrite(STDERR, (string)json_encode($res));
