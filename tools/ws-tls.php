<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);
/*
 * The gateway for Remote Desktop Connection over HTTPS on a port of its own, for web servers that refuse its requests:
 * OpenLiteSpeed and LiteSpeed answer 400 to any method not in their own list (RDG_OUT_DATA and RDG_IN_DATA among them)
 * before any of their settings is looked at, so the web server cannot pass them on. With config.php's gateway_tls the
 * WebSocket service (tools/ws-server.php, Linux and macOS) starts this itself, and again if it ends; without it, too, where LiteSpeed serves the
 * page and the gateway is on (RdGateway::tls), with the site's certificate it finds (SiteCertificate):
 *   php tools/ws-tls.php
 * It takes TLS on gateway_tls's address (0.0.0.0:8443 when not given) with the site's certificate, reads each request's
 * head (the gateway's path only), and passes it to the WebSocket service as the web server in front of it would: the
 * client's own forwarding headers dropped (this is the first proxy: they are its word), X-Forwarded-For with the client's
 * address, X-Forwarded-Proto https and, once the service asks for it, X-MuDesk-Proxy. Then it relays the bytes both ways,
 * and the service does everything else as for any web server in front (RdGateway: the identifier, the tunnel, the audit). A
 * connection carries one request, or two: the older transport's sign-in (answered by the service, which then reads the
 * same connection's next request), and the one after it, whose head is passed on the same way (before 1.6.0 was
 * released, it went as it came: its own X-Forwarded-For believed, any path of the service reached).
 * A process of its own that never copies itself: a TLS connection's state lives in one process only (a copy that closed
 * it would send the client its end; the service copies itself for its sessions and tunnels). The certificate's files are
 * read at each connection: a renewed certificate is used from the next one on, with nothing restarted. One found by itself
 * is looked for again, when it must be, by another process (this file with --find), never by the one that relays.
 */
use MuDesk\{Certificate, Config, Http, RdGateway, Sessions, SiteCertificate, WebSocket};

if (PHP_SAPI !== 'cli') {
    exit;
}
ini_set('display_errors', 'stderr');
require_once __DIR__ . '/../src/bootstrap.php';

// (a request's head, its time, a closing client's, and the share of these that may not be past their head yet, the rest of
// the room being for tunnels: the service's own limits, see WebSocket)
const MAX_CONNS = 240;          // connections at once (each two descriptors: select() sees 1024)
const READ_MAX = 262144;        // bytes read from one side in one turn
const HIGH = 1 << 20;           // bytes waiting for one side past which the other is not read
const DROP_MAX = 262144;        // bytes a closing client may still send, read and dropped (see 'closing')
// the bytes all connections hold at once: 64 MB, less when its memory_limit leaves less (WebSocket::buffers). Past half of
// it, a connection holding more than its share is not read until it gave some away, the others go on; at it, each one up to
// OWN only (as the service: see ws-server.php BUFFERS)
define('BUFFERS', min(64 << 20, WebSocket::buffers((string)ini_get('memory_limit'), memory_get_usage())));
define('OWN', WebSocket::own(BUFFERS, MAX_CONNS));

$tls   = RdGateway::tls();
$found = $tls !== null && $tls['cert'] === '';      // (by itself, with LiteSpeed: the site's certificate looked for)
if (in_array('--find', $argv ?? [], true)) {        // (the files of the site's certificate and of its key, if any: see $say)
    echo implode("\0", $found ? SiteCertificate::find(RdGateway::siteNames())[0] ?? [] : []);
    exit;
}
if ($tls === null) {
    fwrite(STDERR, "MuDeskClient gateway: no gateway_tls in config.php (or not whole: 'cert', and 'listen' an address and port)\n");
    exit(1);
}
/**
 * It cannot open the port: why, to the log and to the administration ($state: RdGateway::portSays), and it ends. By itself
 * (without gateway_tls), said to the log once, not each time the service starts it again
 */
$cannot = static function (string $state, string $why) use ($tls, $found): never {
    $found && (RdGateway::port()['state'] ?? '') === $state || fwrite(STDERR, "MuDeskClient gateway: $why\n");
    RdGateway::portSays(['state' => $state, 'port' => $tls['port']]);
    exit(1);
};
if ($found) {
    $names = RdGateway::siteNames();
    [$pair, $shut] = SiteCertificate::find($names);
    if ($pair === null) {
        $cannot($shut !== [] ? 'read' : 'none', 'no certificate of ' . implode(' or ', $names) . " with its key found that the WebSocket service's user can read (docs/WEBSOCKET.md)"
            . ($shut !== [] ? ': cannot read ' . implode(', ', array_slice($shut, 0, 3)) . ' (or it has a password)' : ''));
    }
    [$tls['cert'], $tls['key']] = $pair;
}
foreach (array_unique([$tls['cert'], $tls['key']]) as $f) {
    if (!is_file($f) || !is_readable($f)) {
        $cannot('read', "cannot read $f (gateway_tls; the WebSocket service's user must be able to read it)");
    }
}
/**
 * What its certificate says (Certificate::read), whether its key is its own and opens without a password ('key': each
 * connection would fail) and whether this server trusts it ('trusted'), worked out again when their files change, and every
 * hour: read as text, then once each time that it is looked at (PORT_SAID)
 */
$cert = static function () use (&$tls): array {
    static $was = ['', []];
    $text = array_map(static fn(string $f): string => (string)@file_get_contents($f, false, null, 0, 1 << 20), [$tls['cert'], $tls['key']]);
    $now  = hash('sha256', implode("\0", [$tls['cert'], intdiv(time(), 3600), ...$text]));
    if ($was[0] !== $now) {
        $was = [$now, ['key' => SiteCertificate::pair(...$text), 'trusted' => SiteCertificate::trusted($text[0], $tls['cert'])] + Certificate::read($text[0])];
    }
    return $was[1];
};
// the service on this computer: where it listens on every address, its loopback one (its X-Forwarded-For is believed only
// from this computer: see WebSocket::server)
$ws   = (string)(Config::get('websocket_listen') ?: '127.0.0.1:8091');
$back = (string)preg_replace(['/^0\.0\.0\.0:/', '/^\[::\]:/'], ['127.0.0.1:', '[::1]:'], $ws);
if (!preg_match('/^(?:127\.\d{1,3}\.\d{1,3}\.\d{1,3}|\[::1\]):\d{1,5}$/D', $back)) {
    fwrite(STDERR, "MuDeskClient gateway: websocket_listen ($ws) is not on this computer's loopback or every address: the service would not believe the clients' addresses\n");
    exit(1);
}
if (!$cert()['key']) {
    $cannot('key', "the key in {$tls['key']} is not the one of the certificate in {$tls['cert']}, or it has a password (it must have none)");
}
$ctx = stream_context_create([
    'socket' => ['tcp_nodelay' => true, 'backlog' => 128],
    'ssl'    => ['local_cert' => $tls['cert'], 'local_pk' => $tls['key'], 'verify_peer' => false, 'disable_compression' => true,
                 'passphrase' => '',            // (none asked for on a terminal, for ever, if the key comes to have one)
                 'honor_cipher_order' => true, 'ciphers' => 'HIGH:!aNULL:!MD5', 'reneg_limit' => 0],
]);
$srv = @stream_socket_server('tcp://' . $tls['listen'], $en, $es, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
if ($srv === false) {
    $cannot('busy', "cannot listen on {$tls['listen']} ($es)");
}
stream_set_blocking($srv, false);
fwrite(STDERR, "MuDeskClient gateway: HTTPS on {$tls['listen']}, to the WebSocket service at $back\n");

/**
 * Every PORT_SAID seconds: the port is open, and with which certificate, said to the administration (RdGateway::port). One
 * found by itself is looked for again when the site's last name is not one of its, or when it is no longer there or ended (one
 * renewed in its place is read at each connection): what was not found, not again within the hour. It is another process's
 * work ($seek: it, its output and the name looked for), since a server with thousands of sites takes seconds to look at:
 * before 1.6.0 was released, no tunnel's byte went meanwhile, each time an administrator came by another name.
 */
[$seek, $sought] = [null, []];
foreach ($found ? $names : [] as $n) {               // (looked for already, as it started: those before the one it has)
    if (Certificate::covers($cert(), $n)) {
        break;
    }
    $sought[$n] = time();
}
$say = static function () use ($cert, &$tls, $found, &$seek, &$sought): void {
    $x      = $cert();
    $names  = $found ? RdGateway::siteNames() : [];
    $sought = array_intersect_key($sought, array_flip([...$names, '']));
    $for    = $names === [] ? null : (($x['end'] ?? 0) < time() ? '' : (Certificate::covers($x, $names[0]) ? null : $names[0]));
    if ($for !== null && $seek === null && time() - ($sought[$for] ?? 0) > 3600) {
        $sought[$for] = time();
        $ini  = php_ini_loaded_file();
        // (what PHP says as it starts, an extension loaded twice say, to the log: never before what it answers)
        $proc = WebSocket::startBare([PHP_BINARY, ...($ini !== false ? ['-c', $ini] : []), '-d', 'display_errors=stderr', __FILE__, '--find'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
        if (is_resource($proc)) {
            $seek = [$proc, $pipes[1], $for];
        }
    }
    $of = array_filter($names, static fn(string $n): bool => Certificate::covers($x, $n)) ?: [Certificate::name($x) ?: Certificate::sites($x)[0] ?? ''];
    RdGateway::portSays(['state' => $x['key'] ? 'on' : (is_readable($tls['cert']) && is_readable($tls['key']) ? 'key' : 'read'), 'port' => $tls['port']]
        + ($x['key'] ? ['name' => reset($of), 'until' => $x['end'] ?? null, 'trusted' => $x['trusted']] : []));
};
/** (each turn) The process that looks for a certificate, once it ended: what it found, for the next connections */
$seen = static function () use ($cert, &$tls, &$seek, &$sought, $ctx, $say): void {
    if (proc_get_status($seek[0])['running']) {
        return;
    }
    [$pair, $for] = [explode("\0", (string)stream_get_contents($seek[1])), $seek[2]];   // (two paths: a pipe holds them)
    fclose($seek[1]);
    $seek = null;
    if (count($pair) === 2) {
        [$tls['cert'], $tls['key']] = $pair;
        stream_context_set_option($ctx, ['ssl' => ['local_cert' => $pair[0], 'local_pk' => $pair[1]]]);
        $x = $cert();
        if (($x['end'] ?? 0) >= time() && ($for === '' || Certificate::covers($x, $for))) {
            unset($sought[$for]);                     // (found: the name before it may be looked for again)
        }
    }
    $say();
};
$say();
$saidAt = microtime(true);
register_shutdown_function(static function () use (&$seek): void {
    $seek !== null && proc_terminate($seek[0], 9);
    RdGateway::portSays(null);
});

$stop = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$stop): void { $stop = true; });
    pcntl_signal(SIGINT, static function () use (&$stop): void { $stop = true; });
}
// started by the service (--parent): its end of this one's standard input closes when it ends, however it ends
$parent = in_array('--parent', $argv ?? [], true) ? STDIN : null;
$parent !== null && stream_set_blocking($parent, false);
/** @var array<int, array> by the client socket's id */
$conns = [];

/** The address of a peer as PHP names it ("host:port", "[v6]:port"); an IPv4 one seen through IPv6 ("[::]"), as IPv4 */
function addrOf(string $peer): string
{
    $a = Http::bareAddr($peer);
    return preg_match('/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/Di', $a, $m) ? $m[1] : $a;
}

/** Up to $max bytes of $s now ('' none yet), or false: its end */
function take(mixed $s, int $max): string|false
{
    $d = @fread($s, $max);
    if ($d === false || ($d === '' && feof($s))) {
        return false;
    }
    return $d;
}

function drop(array &$c): void
{
    is_resource($c['c']) && @fclose($c['c']);
    is_resource($c['b']) && @fclose($c['b']);
    [$c['c'], $c['b'], $c['st']] = [null, null, 'gone'];
}

/**
 * The bytes of the request whose head (as passed on) is $head that come before another request on the same connection:
 * the older transport's sign-in (RDG_IN_DATA with a body of a byte at most), read as the service reads it
 * (RdGateway::handshake, 'rdg-in-auth'); null: the rest of the connection is the tunnel's
 */
function signIn(string $head): ?int
{
    $g = RdGateway::handshake(substr($head, 0, -4), '127.0.0.1:0', true);
    return $g !== null && $g[0] === 'rdg-in-auth' ? $g[3]['length'] : null;
}

/**
 * The head of the request that begins in $c['buf'], taken out of it: as the service is given it (its path the gateway's
 * only, the client's forwarding headers dropped: see RdGateway::proxyHead); null: not whole yet, or refused
 */
function head(array &$c): ?string
{
    $end = strpos($c['buf'], "\r\n\r\n");
    if ($end === false || $end > WebSocket::HEAD_MAX) {
        strlen($c['buf']) > WebSocket::HEAD_MAX && refuse($c, '431 Request Header Fields Too Large');
        return null;
    }
    [$head, $status] = RdGateway::proxyHead(substr($c['buf'], 0, $end), $c['ip']);
    $c['buf']        = (string)substr($c['buf'], $end + 4);
    $head === null && refuse($c, $status);
    return $head;
}

/**
 * The client's bytes held in $c['buf'] to the service: a tunnel's as they are ($c['again'] null); after a sign-in, its
 * body's ($c['again'] bytes), then the next request's head passed on as the first was (see head). One sign-in a connection:
 * a second one refused (the service closes it)
 */
function pass(array &$c): void
{
    if ($c['again'] === null) {
        $c['toB'] .= $c['buf'];
        $c['buf']  = '';
        return;
    }
    $n           = min($c['again'], strlen($c['buf']));
    $c['toB']   .= substr($c['buf'], 0, $n);
    $c['buf']    = (string)substr($c['buf'], $n);
    $c['again'] -= $n;
    if ($c['again'] > 0) {
        return;
    }
    $head = head($c);
    if ($head !== null && signIn($head) !== null) {
        refuse($c, '400 Bad Request');
    } elseif ($head !== null) {
        $c['toB'] .= $head . $c['buf'];
        [$c['buf'], $c['again']] = ['', null];
    }
}

/** A refusal answered as an HTTP status (after what the service answered before it), then closed */
function refuse(array &$c, string $status): void
{
    $c['toC'] .= "HTTP/1.1 $status\r\nConnection: close\r\nContent-Length: 0\r\n\r\n";
    closing($c);
}

/**
 * Nothing more goes to the service: what waits for the client is sent, then it is closed. What waited for the service let go
 * (before 1.6.0 was released, held for CLOSE_TIME: enough refused at once filled BUFFERS, and nobody was read)
 */
function closing(array &$c): void
{
    [$c['st'], $c['toB'], $c['buf']] = ['closing', '', ''];
    $c['endAt'] = $c['tookAt'] = microtime(true);
    is_resource($c['b']) && @fclose($c['b']);
    $c['b'] = null;
}

/** The connections whose tunnels run, by their address on this side (Sessions::tunnelsFrom), looked up once a second at most */
function tunnels(): array
{
    static $at = 0.0, $run = [];
    if (abs(microtime(true) - $at) >= 1) {
        [$at, $run] = [microtime(true), Sessions::tunnelsFrom()];
    }
    return $run;
}

/**
 * The connection whose place a new one takes when full; null: none. The oldest whose tunnel ended: it only waits for its
 * client to close it (what it was sent last went), its client still takes the rest CLOSE_TIME later, or that end is not seen
 * here, the client not having had all taken for WRITE_STALL ('behind'), and no tunnel runs from it (one that runs never
 * leaves, however slowly its client takes what it is sent); else, of those that may be no tunnel ('doubt'), the oldest of the
 * address that has the most clients, two or more (three connections: one client of the older transport has two). Past their
 * head they are the service's to count, each of its processes on its own: before 1.6.0 was released, one address's, held
 * there without an identifier, or with its tunnels ended and what they were sent taken little by little, could take every
 * place here, and nobody else came in
 */
function leaving(array $conns): ?int
{
    $now = microtime(true);
    foreach ($conns as $k => $c) {
        if ($c['st'] === 'closing' ? $c['toC'] === '' || $now - $c['endAt'] > WebSocket::CLOSE_TIME
            : $now - $c['behind'] > RdGateway::WRITE_STALL && !isset(tunnels()[$c['from']])) {
            return $k;
        }
    }
    return RdGateway::crowding(array_map(static fn(array $o): string => $o['ip'], array_filter($conns, static fn(array $o): bool => $o['doubt'] > $now)), 2, 2);
}

while (!$stop || $conns !== []) {
    $now  = microtime(true);
    if ($now - $saidAt > RdGateway::PORT_SAID && !$stop) {
        $say();
        $saidAt = $now;
    }
    $seek !== null && $seen();
    // (full: its port not looked at, the next ones left waiting there; looked at and not taken, each turn would be one
    // without pause, the CPU at 100 % for as long as they waited)
    $r    = $stop || (count($conns) >= MAX_CONNS && leaving($conns) === null) ? [] : [$srv];
    $w    = [];
    $parent !== null && !$stop && $r[] = $parent;
    [$total, $holds] = [0, []];
    foreach ($conns as $k => $c) {
        $total += $holds[$k] = strlen($c['toB']) + strlen($c['toC']) + strlen($c['buf']);
    }
    $share = $total < intdiv(BUFFERS, 2) ? PHP_INT_MAX : intdiv(BUFFERS, 2 * max(1, count($conns)));
    $may   = [];                                      // (the connections that may be read this turn)
    foreach ($conns as $k => $c) {
        $may[$k] = ($total < BUFFERS && $holds[$k] < $share) || $holds[$k] < OWN;
        $room    = $may[$k];
        switch ($c['st']) {
            case 'shake':
            case 'head':
                $r[] = $c['c'];
                break;
            case 'connect':
                $w[] = $c['b'];
                break;
            case 'relay':
                $room && strlen($c['toB']) < HIGH && $r[] = $c['c'];
                $room && strlen($c['toC']) < HIGH && $r[] = $c['b'];
                $c['toB'] !== '' && $w[] = $c['b'];
                $c['toC'] !== '' && $w[] = $c['c'];
                break;
            case 'flushB':
                $c['toB'] !== '' && $w[] = $c['b'];
                break;
            case 'closing':
                $c['toC'] !== '' && $w[] = $c['c'];
                $r[] = $c['c'];
                break;
        }
    }
    $e = null;
    ($r !== [] || $w !== []) ? @stream_select($r, $w, $e, 0, 200000) : usleep(200000);
    $rs = array_flip(array_map('get_resource_id', $r));
    $ws = array_flip(array_map('get_resource_id', $w));
    if ($parent !== null && isset($rs[get_resource_id($parent)]) && take($parent, 512) === false) {
        $stop = true;                                 // (the service that started it ended)
    }
    if (!$stop && isset($rs[get_resource_id($srv)])) {
        // (whatever its state: a sign-in answered, its next request awaited, and a refused one still closing too)
        $pre = array_map(static fn(array $o): string => $o['ip'], array_filter($conns, static fn(array $o): bool => !$o['past']));
        while ((count($conns) < MAX_CONNS || ($old = leaving($conns)) !== null) && ($s = @stream_socket_accept($srv, 0, $peer)) !== false) {
            $ip  = addrOf((string)$peer);
            $key = RdGateway::addrKey($ip);
            if (count(array_filter($pre, static fn(string $a): bool => RdGateway::addrKey($a) === $key)) >= RdGateway::PRE_PER_IP) {
                fclose($s);                           // (too many of its own still opening)
                continue;
            }
            // (too many of everybody's: not the new one refused. Before 1.6.0 was released, a dozen addresses' silent
            // connections kept everybody else out. Two of an address are one client's: see RdGateway::crowding)
            $old = count($pre) >= MAX_CONNS * WebSocket::WAITING ? RdGateway::crowding($pre, 2) : (count($conns) >= MAX_CONNS ? $old : null);
            if ($old !== null) {
                drop($conns[$old]);
                unset($conns[$old], $pre[$old]);
            }
            $pre[get_resource_id($s)] = $ip;
            stream_set_blocking($s, false);
            stream_set_read_buffer($s, 0);
            $conns[get_resource_id($s)] = ['c' => $s, 'b' => null, 'from' => '', 'st' => 'shake', 'ip' => $ip, 'since' => $now, 'past' => false, 'buf' => '',
                'toB' => '', 'toC' => '', 'endAt' => 0.0, 'tookAt' => 0.0, 'took' => 0, 'behind' => INF, 'drained' => 0, 'again' => null, 'in' => false, 'doubt' => INF, 'told' => 0];
        }
    }
    foreach ($conns as $id => &$c) {
        // (what it may take now: what all of them leave, and no less than what is left of its own part)
        $room = ($may[$id] ?? false) ? max(BUFFERS - $total, OWN - strlen($c['toB']) - strlen($c['toC']) - strlen($c['buf'])) : 0;
        if ($c['st'] === 'shake' && isset($rs[get_resource_id($c['c'])])) {
            $ok = @stream_socket_enable_crypto($c['c'], true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER);
            if ($ok === false || ($ok === 0 && feof($c['c']))) {
                // (its client left meanwhile: PHP says that it waits for more, and select() that there is something to
                // read; before 1.6.0 was released, so for HEAD_TIME, its place taken and this loop turning without pause)
                drop($c);
            } elseif ($ok === true) {
                $c['st'] = 'head';
            }
        }
        if ($c['st'] === 'head') {
            // (no more than HEAD_MAX + 1 bytes: past that, fread() would be given 0 bytes to read, an error that ends the
            // process)
            $d = '';
            for ($i = 0; $i < 4 && strlen($c['buf']) <= WebSocket::HEAD_MAX && ($d = take($c['c'], WebSocket::HEAD_MAX + 1 - strlen($c['buf']))) !== false && $d !== ''; $i++) {
                $c['buf'] .= $d;
            }
            if ($d === false) {
                drop($c);
            } elseif (($head = head($c)) !== null) {
                [$c['toB'], $c['again']] = [$head, signIn($head)];
                $c['in'] = $c['again'] !== null;
                pass($c);                             // (what came with it: the tunnel's, or a sign-in's next request)
                if ($c['st'] === 'head') {
                    $b = @stream_socket_client("tcp://$back", $en, $es, 0, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
                        stream_context_create(['socket' => ['tcp_nodelay' => true]]));
                    if ($b === false) {
                        refuse($c, '503 Service Unavailable');
                    } else {
                        stream_set_blocking($b, false);
                        stream_set_read_buffer($b, 0);
                        [$c['b'], $c['st']] = [$b, 'connect'];
                    }
                }
            }
        }
        if (!$c['past'] && $c['st'] !== 'closing' && $now - $c['since'] > WebSocket::HEAD_TIME) {
            drop($c);
        }
        if ($c['st'] === 'connect' && isset($ws[get_resource_id($c['b'])])) {
            if (@stream_socket_get_name($c['b'], true) === false) {
                refuse($c, '503 Service Unavailable');
            } else {
                [$c['st'], $c['since']] = ['relay', $now];   // (a sign-in: HEAD_TIME more for its next request's head)
                $c['from'] = (string)stream_socket_get_name($c['b'], false);
            }
        }
        if ($c['st'] === 'relay') {
            // the client's bytes (TLS: each read one record at most. What OpenSSL still holds of it, and of the head's,
            // select() sees: PHP moves it to the stream's buffer and counts it as ready, from PHP 8.1 to 8.6)
            if ($room > 0 && strlen($c['toB']) < HIGH && isset($rs[get_resource_id($c['c'])])) {
                $got = 0;
                while ($got < READ_MAX && strlen($c['toB']) < HIGH && $room > 0 && ($d = take($c['c'], min(65536, $room))) !== false && $d !== '') {
                    if ($c['again'] === null) {
                        $c['toB'] .= $d;
                    } else {
                        $c['buf'] .= $d;              // (a sign-in's: its next request's head, read whole first)
                    }
                    $got   += strlen($d);
                    $total += strlen($d);
                    $room  -= strlen($d);
                }
                $c['again'] !== null && pass($c);
                if ($d === false && $c['st'] === 'relay') {   // (nobody to send the rest to)
                    [$c['st'], $c['endAt'], $c['toC'], $c['buf']] = ['flushB', $now, '', ''];
                }
            }
            // past its head (the one after its sign-in, if it signed in): the rest is its tunnel's
            // (it may be none for as long as the service waits for its identifier (an OUT channel, for its IN too), or until
            // the service sent more than it says before one)
            if (!$c['past'] && $c['again'] === null) {
                [$c['past'], $c['doubt']] = [true, $now + RdGateway::PRE_TIME + ($c['in'] ? 0 : RdGateway::PAIR_TIME)];
            }
            if ($c['st'] === 'relay' && $room > 0 && strlen($c['toC']) < HIGH && isset($rs[get_resource_id($c['b'])])) {
                $d = take($c['b'], min(READ_MAX, $room));
                if ($d === false) {
                    closing($c);
                } else {
                    $c['toC']  .= $d;
                    $total     += strlen($d);
                    $c['told'] += strlen($d);
                    $c['doubt'] = $c['told'] > RdGateway::PRE_MAX ? 0.0 : $c['doubt'];
                }
            }
        }
        if (($c['st'] === 'relay' || $c['st'] === 'flushB') && $c['toB'] !== '' && is_resource($c['b'])) {
            $n = @fwrite($c['b'], $c['toB']);
            $n === false ? drop($c) : $c['toB'] = (string)substr($c['toB'], $n);
        }
        if ($c['st'] === 'flushB' && ($c['toB'] === '' || $c['b'] === null || $now - $c['endAt'] > WebSocket::CLOSE_TIME)) {
            drop($c);                                 // (the client ended: the service is told by the close)
        }
        if (($c['st'] === 'relay' || $c['st'] === 'closing') && $c['toC'] !== '' && is_resource($c['c'])) {
            $n = @fwrite($c['c'], $c['toC']);
            if ($n === false) {
                drop($c);
            } else {
                $c['toC'] = (string)substr($c['toC'], $n);
                WebSocket::took($n, $c['toC'] === '', $now, $c['tookAt'], $c['took']);
            }
        }
        // a client that takes nothing for WRITE_STALL while its service is not read for what waits for it: gone, as in the
        // service, whose end is not seen before. Before 1.6.0 was released, held for as long as the client was there, its
        // tunnel ended and counted no more
        if ($c['st'] === 'relay') {
            $c['behind'] = $c['toC'] === '' ? INF : min($c['behind'], $now);
            if ($c['toC'] === '' || (strlen($c['toC']) < HIGH && ($may[$id] ?? true))) {
                [$c['tookAt'], $c['took']] = [$now, 0];
            } elseif ($now - $c['tookAt'] > RdGateway::WRITE_STALL) {
                drop($c);
            }
        }
        // a closing connection: its last bytes sent, what the client still sends is read and dropped until it closes too
        // (or CLOSE_TIME, or DROP_MAX bytes), as the service does. Closed with bytes unread, the system would reset the
        // connection, and the client could lose what it was sent last: a refusal's answer, the tunnel's end. Until they
        // went, WRITE_STALL, as the service's own: before 1.6.0 was released, CLOSE_TIME in all, and a slow client was cut
        if ($c['st'] === 'closing' && isset($rs[get_resource_id($c['c'])])) {
            $d = take($c['c'], 65536);
            ($d === false || ($c['drained'] += strlen($d)) > DROP_MAX) && drop($c);
        }
        if ($c['st'] === 'closing' && $now - $c['tookAt'] > ($c['toC'] === '' ? WebSocket::CLOSE_TIME : RdGateway::WRITE_STALL)) {
            drop($c);
        }
        if ($c['st'] === 'gone') {
            unset($conns[$id]);
        }
    }
    unset($c);
    if ($stop) {
        foreach ($conns as &$c) {
            drop($c);
        }
        unset($c);
        $conns = [];
    }
}
