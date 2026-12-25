<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
/**
 * A hostile RDP server (TLS) for the tests: php hostile_server.php <mode> <a TLS certificate and key, PEM> <seconds>. Prints
 * its port, then what it sees.
 *   hold: once the session is open, asks for a megabyte of a file of the shared folder 20,000 times over and takes the
 *         answers slowly (2 MB every 10 s), for <seconds>.
 *   pre:  its first connection writes a file of the shared folder before the activation and leaves it open, then sends the
 *         client to itself; the second is activated and closed.
 *   clip: at each connection (until none comes for a minute), once the session is open, copies a text <seconds> times over
 *         (here a number of copies, not seconds), the client asking for each, then ends the session.
 *   draw: once the session is open, draws without end, as fast as the client takes it, for <seconds>; says 'full' once it
 *         has taken nothing for two.
 *   quiet: once the session is open, sends nothing for <seconds>, then ends it.
 */
declare(strict_types=1);

require __DIR__ . '/../../src/bootstrap.php';

[, $mode, $pem, $secs] = $argv + [3 => '60'];
$srv = stream_socket_server('tcp://127.0.0.1:0', $en, $es, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    stream_context_create(['ssl' => ['local_cert' => $pem, 'verify_peer' => false]]));
$say = static function (string $s): void {
    echo "$s\n";
    flush();
};
$say(substr((string)strrchr((string)stream_socket_get_name($srv, false), ':'), 1));

$tpkt = static fn(string $d): string => pack('CCn', 3, 0, 4 + strlen($d)) . $d;
$per  = static fn(int $n): string => $n < 128 ? chr($n) : pack('n', 0x8000 | $n);
$sd   = static fn(int $ch, string $d): string => $tpkt("\x02\xf0\x80\x68" . pack('nn', 1002, $ch) . "\x70" . $per(strlen($d)) . $d);
$read = static function ($c): string {                       // one TPKT packet, '' at the end
    $take = static function (int $n) use ($c): ?string {
        for ($b = ''; strlen($b) < $n; $b .= $d) {
            $d = fread($c, $n - strlen($b));
            if ($d === false || $d === '') {
                return null;
            }
        }
        return $b;
    };
    $h = $take(4);
    return $h === null ? '' : $h . $take(unpack('n', $h, 2)[1] - 4);
};
$put  = static function ($c, string $d): void {
    while ($d !== '' && ($n = @fwrite($c, $d)) !== false && $n > 0) {
        $d = substr($d, $n);
    }
};
// a request of the shared folder (MS-RDPEFS), as Windows sends it: device 1
$io   = static function (int $fid, int $major, string $body): string {
    static $id = 0;
    return pack('vv', 0x4472, 0x4952) . pack('VVVVV', 1, $fid, ++$id, $major, 0) . $body;
};
$make  = static function (string $path, int $disposition) use ($io): string {
    $p = MuDesk\Text::toUtf16($path) . "\0\0";
    return $io(0, 0, pack('VPVVVVV', 0x40000000, 0, 0x80, 7, $disposition, 0, strlen($p)) . $p);
};
$write = static fn(int $fid, string $d): string => $io($fid, 4, pack('VP', strlen($d), 0) . str_repeat("\0", 20) . $d);
$ask   = static fn(int $fid, int $n): string => $io($fid, 3, pack('VP', $n, 0) . str_repeat("\0", 20));
$size  = static fn(int $fid, int $n): string => $io($fid, 6, pack('VV', 20, 8) . str_repeat("\0", 24) . pack('P', $n));

for ($k = 0; $k < ($mode === 'pre' ? 2 : ($mode === 'clip' ? 100 : 1)); $k++) {
    $c = @stream_socket_accept($srv, 60);
    if ($c === false) {
        break;
    }
    stream_set_timeout($c, 10);
    $read($c);
    $put($c, $tpkt("\x0e\xd0\x00\x00\x12\x34\x00" . pack('CCvV', 2, 0, 8, 1)));          // TLS
    if (!@stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER) || ($ci = $read($c)) === '') {
        $say('left');
        continue;
    }
    $at = (int)strrpos($ci, pack('v', 0xC003));                                          // the channels it asks for
    $n  = unpack('V', $ci, $at + 4)[1];
    $ch = [];
    for ($i = 0; $i < $n; $i++) {
        $ch[rtrim(substr($ci, $at + 8 + 12 * $i, 8), "\0")] = 1004 + $i;
    }
    $blocks = pack('vvV', 0x0C01, 8, 0x00080004) . pack('vvVV', 0x0C02, 12, 0, 0) . pack('vvvv', 0x0C03, 8 + 2 * $n + ($n % 2) * 2, 1003, $n)
        . pack('v*', ...array_values($ch)) . ($n % 2 ? "\0\0" : '');
    $put($c, $tpkt("\x02\xf0\x80\x7f\x66\x00McDn" . $per(strlen($blocks)) . $blocks));
    $read($c);
    $read($c);
    $put($c, $tpkt("\x02\xf0\x80\x2e\x00\x00\x06"));
    for ($j = 0; $j < 2 + $n; $j++) {
        $x = unpack('n', $read($c), 10)[1];
        $put($c, $tpkt("\x02\xf0\x80\x3e\x00\x00\x06" . pack('nn', $x, $x)));
    }
    $read($c);                                                                          // the client's information
    $caps   = pack('vv', 2, 28) . pack('vvvvvvvvvCCvv', 16, 1, 1, 1, 800, 600, 0, 1, 1, 0, 0, 1, 0);
    $da     = pack('VvvA4', 0x103EA, 4, strlen($caps) + 4, 'RDP') . pack('vv', 1, 0) . $caps . pack('V', 0);
    $demand = pack('vvv', strlen($da) + 6, 0x11, 1002) . $da;
    $lic    = $sd(1003, pack('vv', 0x0080, 0) . pack('CCv', 0xFF, 0x83, 16) . pack('VVvv', 7, 2, 4, 0));
    $dr     = static fn(string $m): string => $sd($ch['rdpdr'], pack('VV', strlen($m), 3) . $m);
    $hello  = isset($ch['rdpdr']) ? $dr(pack('vvvvV', 0x4472, 0x496E, 1, 12, 1)) : '';   // (no shared folder asked for: none)
    if ($mode === 'pre' && $k === 0) {
        $put($c, $lic . $hello . $dr($make('/hostile.txt', 2)) . $dr($write(1, 'taken')));
        $body = "\0\0" . pack('vvVV', 0x0400, 12 + 4 + 8, 1, 0x2) . pack('V', 8) . "tok=1\r\n ";
        $put($c, $sd(1003, pack('vvv', 6 + strlen($body), 0x1A, 1002) . $body));
        while (($d = fread($c, 8192)) !== false && $d !== '') {
        }
        fclose($c);
        $say('sent to itself');
        continue;
    }
    $put($c, $lic . $sd(1003, $demand));
    for ($j = 0; $j < 5; $j++) {
        $read($c);
    }
    $say('activated');
    sleep(1);
    if ($mode === 'hold') {
        $put($c, $hello . $dr($make('/hostile.bin', 2)) . $dr($size(1, 1 << 20)));
        $batch = str_repeat($dr($ask(1, 1 << 20)), 20000);
        stream_set_blocking($c, false);
        for ([$sent, $next, $end] = [0, 0.0, microtime(true) + (int)$secs]; microtime(true) < $end && !feof($c);) {
            if ($sent < strlen($batch)) {
                $sent += (int)@fwrite($c, substr($batch, $sent, 65536));
            }
            if (microtime(true) >= $next) {
                for ($g = 0; $g < 2097152 && ($d = @fread($c, 8192)) !== false && $d !== ''; $g += strlen($d)) {
                }
                $next = microtime(true) + 10;
            }
            usleep($sent < strlen($batch) ? 200 : 20000);
        }
        $say(feof($c) ? 'the client left' : 'the client still there');
    }
    if ($mode === 'quiet') {
        for ($end = microtime(true) + (int)$secs; microtime(true) < $end && !feof($c); fread($c, 8192)) {
            stream_set_timeout($c, 1);
        }
    }
    if ($mode === 'draw') {
        // (64 x 64 pixels of 16 bits, not compressed: each a TS_UPDATE_BITMAP of 8 KB)
        $rect  = pack('vv', 1, 1) . pack('v9', 0, 0, 63, 63, 64, 64, 16, 0, 8192);
        $batch = '';
        for ($i = 0; $i < 32; $i++) {
            $draw   = $rect . random_bytes(8192);
            $batch .= $sd(1003, pack('vvv', 18 + strlen($draw), 0x17, 1002) . pack('VCCvCCv', 0x103EA, 0, 1, 4 + strlen($draw), 2, 0, 0) . $draw);
        }
        stream_set_blocking($c, false);
        for ([$sent, $moved, $full, $end] = [0, microtime(true), false, microtime(true) + (int)$secs]; microtime(true) < $end && !feof($c);) {
            @fread($c, 65536);
            if (($n = (int)@fwrite($c, substr($batch, $sent, 65536))) > 0) {
                [$sent, $moved] = [($sent + $n) % strlen($batch), microtime(true)];
                continue;
            }
            if (!$full && microtime(true) - $moved > 2) {
                $say('full');
                $full = true;
            }
            usleep(20000);
        }
        $say(feof($c) ? 'the client left' : 'the client still there');
    }
    if ($mode === 'clip') {
        // the clipboard's capabilities (long format names) and monitor ready, then a text copied over and over: its list, and
        // its contents once the client asks for them (an answer it has not asked for yet it drops, as Windows' client does);
        // what else the client sends read and passed over
        $cb  = static fn(int $type, int $flags, string $d): string => $sd($ch['cliprdr'], pack('VV', 8 + strlen($d), 3) . pack('vvV', $type, $flags, strlen($d)) . $d);
        $ask = static function () use ($c, $read, $ch): bool {     // (until its Format Data Request; false: none came)
            while (($p = $read($c)) !== '') {
                if (strlen($p) > 14 && unpack('n', $p, 10)[1] === $ch['cliprdr']) {
                    $at = 13 + (ord($p[13]) & 0x80 ? 2 : 1) + 8;
                    if (strlen($p) >= $at + 2 && unpack('v', $p, $at)[1] === 4) {
                        return true;
                    }
                }
            }
            return false;
        };
        $put($c, $cb(7, 0, pack('vvvvVV', 1, 0, 1, 12, 2, 0x2)) . $cb(1, 0, ''));
        for ($i = 0; $i < (int)$secs; $i++) {
            $put($c, $cb(2, 0, pack('V', 13) . "\0\0"));
            if (!$ask()) {
                break;
            }
            $put($c, $cb(5, 1, MuDesk\Text::toUtf16("copia $i") . "\0\0"));
        }
        sleep(1);
        $say($i === (int)$secs ? 'copied' : "copied $i");
    }
    fclose($c);
}
