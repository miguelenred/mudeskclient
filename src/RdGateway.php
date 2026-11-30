<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/**
 * MuDeskClient as a Remote Desktop Gateway for the native Remote Desktop clients (Windows' own, Windows App, FreeRDP): the
 * HTTP transport of MS-TSGU over a WebSocket, with a pluggable-authentication cookie (PAA). The user, signed in to the
 * page (its second factors, its passkeys), downloads an .rdp file for an administrator's connection; the file carries an
 * identifier of one use. The client opens a WebSocket to <the site>/remoteDesktopGateway/ (the web server passes it to the
 * WebSocket service, tools/ws-server.php), says the identifier, and the gateway relays its bytes to that connection's
 * computer only: they are the RDP of the client and the computer, end to end, which the gateway neither reads nor changes.
 *
 * Security, the first concern:
 *  - The identifier: 32 random bytes, kept only as their SHA-256, tied to its user, the sign-in it was asked from, the
 *    connection (its computer and port: the only place it reaches) and the redirections that connection allows. It opens a
 *    first tunnel within `rdg_hours` of being made; after that, only while that tunnel lasts and, for the client's own
 *    automatic reconnection, within REJOIN seconds of it closing; one tunnel at a time. Signing out, a password changed, the
 *    user disabled or deleted, an administrator's end of the tunnel: it no longer opens anything.
 *  - Before the identifier is checked, only the WebSocket's opening, its frames, the handshake and the tunnel's request are
 *    read, each strictly and within PRE_MAX bytes and PRE_TIME seconds; no name is looked up and nothing is reached. A
 *    tunnel is a process of its own only after that (see serve()): a fault in one touches no other.
 *  - The tunnel counts as a session: the limits of sessions at once (each user's and everybody's) and of starts a minute, the
 *    user's sign-in hours, the allowed clients and computers, the active sessions an administrator sees and ends, the audit.
 *  - No UDP transport, no reauthentication, no older transport of two HTTP connections, no statement of health: what is not
 *    spoken cannot be attacked.
 * What it cannot do: the RDP inside is the client's and the computer's (encrypted end to end), so MuDeskClient's own
 * controls of a session (recording, the audit of files and of the clipboard, its own redirection settings) do not apply; the
 * redirections the connection forbids are told to the client (MS-TSGU's redirection flags), which honours them, but a
 * client of someone else's need not: the computer's own policies are what enforce them.
 */
final class RdGateway
{
    /** Where native clients open the gateway (fixed by MS-TSGU: the root of the gateway's host). */
    public const PATH = '/remoteDesktopGateway/';

    // packet types (MS-TSGU 2.2.5.3.3)
    public const HANDSHAKE_REQUEST      = 0x01;
    public const HANDSHAKE_RESPONSE     = 0x02;
    public const TUNNEL_CREATE          = 0x04;
    public const TUNNEL_RESPONSE        = 0x05;
    public const TUNNEL_AUTH            = 0x06;
    public const TUNNEL_AUTH_RESPONSE   = 0x07;
    public const CHANNEL_CREATE         = 0x08;
    public const CHANNEL_RESPONSE       = 0x09;
    public const DATA                   = 0x0A;
    public const KEEPALIVE              = 0x0D;
    public const CLOSE_CHANNEL          = 0x10;
    public const CLOSE_CHANNEL_RESPONSE = 0x11;

    // results (MS-TSGU 2.2.6.1; the whole HRESULT, so that no client takes a refusal for a success)
    public const E_INTERNAL          = 0x800759D8;
    public const E_RAP_DENIED        = 0x800759DA;
    public const E_CONNECT_FAILED    = 0x800759DD;
    public const E_MAX_CONNECTIONS   = 0x800759E6;
    public const E_COOKIE_BADPACKET  = 0x800759F7;
    public const E_COOKIE_DENIED     = 0x800759F8;
    public const E_UNSUPPORTED_AUTH  = 0x800759F9;
    public const CONNECTION_ABORTED  = 0x000004D4;   // an administrator's end, a sign-out (MS-TSGU 2.2.6.1)

    // redirections a connection forbids, told to the client (MS-TSGU 2.2.5.3.7)
    private const DISABLE_DRIVE     = 0x01;
    private const DISABLE_PRINTER   = 0x02;
    private const DISABLE_PORT      = 0x04;
    private const DISABLE_CLIPBOARD = 0x08;
    private const DISABLE_PNP       = 0x10;

    public const PRE_MAX  = 4096;     // bytes of the client before its identifier is checked (the handshake is 14, the tunnel's request ~100)
    public const PRE_TIME = 10;       // seconds for them
    private const REJOIN  = 300;      // seconds after a tunnel closed in which its identifier opens the client's next (automatic reconnection)
    private const AUTH_TIME    = 120; // seconds for the client's authorization request (a person may be reading a dialog of the client)
    private const CHANNEL_TIME = 60;  // and for its channel request after it
    private const CONNECT_TIME = 15;  // seconds to reach the computer
    private const BUF_MAX = 1 << 20;  // bytes waiting each way past which the other side is not read
    private const DATA_MAX = 16384;   // bytes of the computer's in one data packet
    private const FAIL_MAX = 20;      // identifiers refused from one address in FAIL_TIME seconds before it is refused for FAIL_TIME
    private const FAIL_TIME = 600;
    private const TOKEN_RE = '/^[A-Za-z0-9_-]{43}$/';   // 32 bytes in base64url, as issue() makes them

    // ------------------------------------------------------------------ the identifiers

    /**
     * A new identifier for $user to reach connection $conn through the gateway, asked from sign-in $wid at address $ip:
     * ['token' => its text (said once, never kept), 'until' => the time by which it must be used]. The connection's
     * computer is checked against the allowed computers when the tunnel opens, not here (its name is looked up then).
     */
    public static function issue(array $user, array $conn, string $wid, string $ip): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now   = time();
        $until = $now + 3600 * max(1, min(24, (int)Settings::get('rdg_hours')));
        $deny  = ($conn['drive'] ?? false) ? 0 : self::DISABLE_DRIVE | self::DISABLE_PORT | self::DISABLE_PNP;
        $deny |= ($conn['printer'] ?? false) ? 0 : self::DISABLE_PRINTER;
        $deny |= ($conn['clipboard'] ?? false) ? 0 : self::DISABLE_CLIPBOARD;
        $rec   = ['u' => (string)$user['id'], 'n' => (string)$user['username'], 'w' => $wid, 'c' => (string)$conn['id'], 'name' => (string)$conn['name'],
                  'h' => strtolower(trim((string)$conn['host'], " []")), 'p' => (int)($conn['port'] ?? 3389) ?: 3389, 'deny' => $deny, 'm' => $now, 'x' => $until,
                  'f' => 0, 'a' => '', 'z' => 0, 'ip' => $ip];
        Store::update('rdg', static function (array &$all) use ($token, $rec, $now): void {
            self::sweep($all, $now);
            $all[hash('sha256', $token)] = $rec;
        });
        return ['token' => $token, 'until' => $until];
    }

    /** The record of an identifier (null: none such, or not one this gateway makes). */
    public static function find(string $token): ?array
    {
        if (!preg_match(self::TOKEN_RE, $token)) {
            return null;
        }
        $r = Store::read('rdg')[hash('sha256', $token)] ?? null;
        return is_array($r) ? $r : null;
    }

    /** Why record $r opens no tunnel now (null: it does): 'expired', 'in_use'. */
    public static function refusedBecause(array $r, int $now): ?string
    {
        if ($r['a'] !== '' && Sessions::alive($r['a'])) {
            return 'in_use';                           // (one tunnel at a time: a copy of the file used elsewhere meanwhile, refused)
        }
        if ($r['f'] === 0) {
            return $now <= $r['x'] ? null : 'expired';
        }
        // used: only to come back within REJOIN of its tunnel closing (one whose process died: as closed when it was last seen)
        $closed = $r['a'] !== '' ? max($r['z'], self::lastSeen($r['a'])) : $r['z'];
        return $now - $closed <= self::REJOIN ? null : 'expired';
    }

    /**
     * The tunnel of session $sid takes identifier $token, under the store's lock: its record, or why not ('unknown',
     * 'expired', 'in_use'). From then on no other tunnel opens with it until release().
     */
    public static function claim(string $token, string $sid): array|string
    {
        if (!preg_match(self::TOKEN_RE, $token)) {
            return 'unknown';
        }
        $h = hash('sha256', $token);
        return Store::update('rdg', static function (array &$all) use ($h, $sid): array|string {
            $now = time();
            self::sweep($all, $now);
            $r = $all[$h] ?? null;
            if (!is_array($r)) {
                return 'unknown';
            }
            if (($why = self::refusedBecause($r, $now)) !== null) {
                return $why;
            }
            $all[$h] = ['a' => $sid, 'f' => $r['f'] ?: $now] + $r;
            return $all[$h] + ['hash' => $h, 'first' => $r['f'] === 0];
        });
    }

    /**
     * The tunnel of session $sid ended: its identifier may open the next within REJOIN seconds. $unuse: it never opened (a
     * limit of sessions refused it), so its first use did not happen: it stays as it was, unused until its time.
     */
    public static function release(string $hash, string $sid, bool $unuse = false): void
    {
        Store::update('rdg', static function (array &$all) use ($hash, $sid, $unuse): void {
            if (isset($all[$hash]) && $all[$hash]['a'] === $sid) {
                $all[$hash]['a'] = '';
                $all[$hash]['z'] = $unuse ? 0 : time();
                $unuse && $all[$hash]['f'] = 0;
            }
        });
    }

    /** Whether the identifier of hash $hash was revoked meanwhile (gone from the store). */
    public static function revoked(string $hash): bool
    {
        return !isset(Store::read('rdg')[$hash]);
    }

    /** The identifiers asked from sign-in $wid revoked (signed out); their tunnels are ended by Sessions::killWeb. */
    public static function revokeWeb(string $wid): void
    {
        $wid !== '' && self::revokeWhere(static fn(array $r): bool => $r['w'] === $wid);
    }

    /** Every identifier of user $uid revoked (disabled, deleted, a password changed); their tunnels end with Sessions::killUser. */
    public static function revokeUser(string $uid, string $keepWid = ''): void
    {
        self::revokeWhere(static fn(array $r): bool => $r['u'] === $uid && ($keepWid === '' || $r['w'] !== $keepWid));
    }

    /** One identifier revoked (its tunnel ended by an administrator: the client's automatic reconnection must not undo that). */
    public static function revokeHash(string $hash): void
    {
        Store::update('rdg', static function (array &$all) use ($hash): void {
            unset($all[$hash]);
        });
    }

    private static function revokeWhere(callable $match): void
    {
        if (!is_file(Config::dir('rdg.json'))) {
            return;                                    // (none ever made: no store written for nothing)
        }
        Store::update('rdg', static function (array &$all) use ($match): void {
            $all = array_filter($all, static fn($r): bool => is_array($r) && !$match($r));
        });
    }

    /** Records that can never open anything again removed (unused past their time, used and closed past REJOIN). */
    private static function sweep(array &$all, int $now): void
    {
        $all = array_filter($all, static fn($r): bool => is_array($r) && self::refusedBecause($r, $now) !== 'expired');
    }

    /** When session $sid's process last said it was alive (0: never registered). */
    private static function lastSeen(string $sid): int
    {
        if (!Sessions::validSid($sid)) {
            return 0;
        }
        $f = Config::dir("run/$sid.json");
        clearstatcache(true, $f);
        return (int)@filemtime($f);
    }

    // ------------------------------------------------------------------ the .rdp file

    /**
     * The lines of the .rdp file of a connection through this gateway ($gw: the gateway's host, with its port when not 443):
     * the connection's computer, its user (never a password), the redirections it allows, and the identifier. Every value is
     * of a known shape (no line can be added through one).
     */
    public static function rdpLines(array $conn, string $gw, string $token): array
    {
        $host = strtolower(trim((string)$conn['host'], " []"));
        $port = (int)($conn['port'] ?? 3389) ?: 3389;
        $one  = static fn(string $v): bool => !preg_match('/[\x00-\x1f\x7f]/', $v);
        if (!preg_match('/^[a-z0-9.:-]{1,253}$/', $host) || !preg_match('/^[A-Za-z0-9.:\[\]-]{1,260}$/', $gw) || !preg_match(self::TOKEN_RE, $token)) {
            throw new \RuntimeException('rdg: not a host, a gateway or an identifier this file can carry');
        }
        $user = (string)($conn['user'] ?? '');
        $dom  = (string)($conn['domain'] ?? '');
        $user = $user !== '' && $dom !== '' && !preg_match('/[\\\\@]/', $user) ? "$dom\\$user" : $user;
        $b    = static fn($x): int => $x ? 1 : 0;
        $lines = [
            'full address:s:' . (str_contains($host, ':') ? "[$host]" : $host) . ($port !== 3389 ? ":$port" : ''),
            'gatewayhostname:s:' . $gw,
            'gatewayusagemethod:i:1',
            'gatewayprofileusagemethod:i:1',
            'gatewaycredentialssource:i:5',
            'gatewayaccesstoken:s:' . $token,
            'promptcredentialonce:i:0',
            'authentication level:i:2',
            'screen mode id:i:2',
            'audiomode:i:' . (($conn['audio'] ?? true) ? 0 : 2),
            'audiocapturemode:i:' . $b($conn['mic'] ?? false),
            'camerastoredirect:s:' . (($conn['mic'] ?? false) ? '*' : ''),
            'redirectclipboard:i:' . $b($conn['clipboard'] ?? false),
            'redirectprinters:i:' . $b($conn['printer'] ?? false),
            'drivestoredirect:s:' . (($conn['drive'] ?? false) ? '*' : ''),
            'redirectcomports:i:0',
            'redirectsmartcards:i:1',
        ];
        if ($user !== '' && $one($user) && strlen($user) <= 256) {
            $lines[] = 'username:s:' . $user;
        }
        return $lines;
    }

    // ------------------------------------------------------------------ the addresses refused

    /** An identifier refused from $ip: counted (FAIL_MAX in FAIL_TIME, then that address is refused for FAIL_TIME). */
    public static function failed(string $ip): void
    {
        Store::update('run/rdg-fails', static function (array &$all) use ($ip): void {
            $now = time();
            $all = array_filter($all, static fn($r): bool => is_array($r) && ($r['until'] > $now || $r['first'] > $now - self::FAIL_TIME));
            $r   = $all[$ip] ?? ['n' => 0, 'first' => $now, 'until' => 0];
            if ($r['first'] <= $now - self::FAIL_TIME) {
                $r = ['n' => 0, 'first' => $now, 'until' => 0];
            }
            if (++$r['n'] >= self::FAIL_MAX) {
                $r['until'] = $now + self::FAIL_TIME;
            }
            $all[$ip] = $r;
        });
    }

    /** Whether $ip is refused now (too many identifiers refused from it). */
    public static function blocked(string $ip): bool
    {
        return (int)(Store::read('run/rdg-fails')[$ip]['until'] ?? 0) > time();
    }

    // ------------------------------------------------------------------ the opening request

    /**
     * An opening request ($req: its head, without the blank line) to the gateway's path, for the WebSocket service; null when
     * it is not one (the service treats it as its own). Else [kind, the request's details (see WebSocket::server), answer]:
     *  - 'rdg': a native client's (RDG_OUT_DATA with a WebSocket upgrade and no body), when the gateway is on ($on);
     *  - 'probe': the site's own page asking whether this path reaches the service (GET from its own Origin); closed at once;
     *  - false: refused, the answer an HTTP refusal (the older transport of two connections, which this gateway does not
     *    speak, a 501: the client is told, never left without an answer).
     */
    public static function handshake(string $req, string $peer, bool $on): ?array
    {
        $lines = explode("\r\n", $req);
        if (!preg_match('~^([A-Z_]{3,16}) (/\S{0,2000}) HTTP/1\.1$~', (string)array_shift($lines), $m)
            || strcasecmp((string)(parse_url($m[2], PHP_URL_PATH) ?: ''), self::PATH) !== 0) {
            return null;
        }
        $no = static fn(string $status): array => [false, [], "HTTP/1.1 $status\r\nConnection: close\r\nContent-Length: 0\r\n\r\n"];
        if (count($lines) > 60) {
            return $no('400 Bad Request');
        }
        $hdr = [];
        foreach ($lines as $l) {
            if (!str_contains($l, ':')) {
                return $no('400 Bad Request');
            }
            [$k, $v] = explode(':', $l, 2);
            $k = strtolower(trim($k));
            if (isset($hdr[$k]) && in_array($k, ['host', 'content-length', 'transfer-encoding', 'sec-websocket-key', 'upgrade', 'origin'], true)) {
                return $no('400 Bad Request');             // (one of each: two of them read differently by the proxy and here)
            }
            $hdr[$k] = trim($v);
        }
        $tokens = static fn(string $k): array => array_map(static fn(string $t): string => strtolower(trim($t)), explode(',', (string)($hdr[$k] ?? '')));
        if (isset($hdr['transfer-encoding']) || ($hdr['content-length'] ?? '0') !== '0') {
            return $no('400 Bad Request');
        }
        $accept = WebSocket::accept((string)($hdr['sec-websocket-key'] ?? ''));
        if ($accept === null || !in_array('websocket', $tokens('upgrade'), true) || !in_array('upgrade', $tokens('connection'), true)
            || ($hdr['sec-websocket-version'] ?? '') !== '13') {
            return $no($m[1] === 'RDG_OUT_DATA' || $m[1] === 'RDG_IN_DATA' ? '501 Not Implemented' : '400 Bad Request');
        }
        $server = WebSocket::server($hdr, self::PATH, $peer);
        $ok     = "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: $accept\r\n";
        if ($m[1] === 'GET') {                             // the page's check of this path (and nothing else is done with it)
            $own = (($server['HTTPS'] ?? '') === 'on' ? 'https://' : 'http://') . strtolower((string)($hdr['host'] ?? ''));
            return ($hdr['host'] ?? '') !== '' && strtolower((string)($hdr['origin'] ?? '')) === $own ? ['probe', $server, "$ok\r\n"] : $no('403 Forbidden');
        }
        if ($m[1] !== 'RDG_OUT_DATA') {
            return $no('405 Method Not Allowed');
        }
        if (!$on) {
            return $no('404 Not Found');
        }
        // (the iOS client asks for the "binary" subprotocol: given only when asked for)
        return ['rdg', $server, $ok . (in_array('binary', $tokens('sec-websocket-protocol'), true) ? "Sec-WebSocket-Protocol: binary\r\n" : '') . "\r\n"];
    }

    // ------------------------------------------------------------------ the wire

    /** A packet: its header (type, reserved, length with the header) and its body. */
    public static function packet(int $type, string $body = ''): string
    {
        return pack('vvV', $type, 0, 8 + strlen($body)) . $body;
    }

    /** The answers that refuse a client before its tunnel: the handshake's (with $hr, or accepted) and, after it, the tunnel's. */
    public static function refusal(int $hr, bool $atHandshake): string
    {
        return $atHandshake ? self::packet(self::HANDSHAKE_RESPONSE, pack('VCCvv', $hr, 1, 0, 0, 0x0002))
            : self::packet(self::HANDSHAKE_RESPONSE, pack('VCCvv', 0, 1, 0, 0, 0x0002)) . self::packet(self::TUNNEL_RESPONSE, pack('vVvv', 0, $hr, 0, 0));
    }

    /**
     * The client's first bytes (its WebSocket messages' data, in order), read strictly: ['more'] (not all there yet),
     * ['refuse', bytes to answer, or '' to close at once] or ['ok', identifier, the client's capabilities, bytes they took].
     * Only a handshake request (version 1.0, cookie authentication offered) then a tunnel request carrying a cookie of the
     * shape this gateway makes; anything else refused.
     */
    public static function opening(string $in): array
    {
        if (strlen($in) > self::PRE_MAX) {
            return ['refuse', ''];
        }
        if (strlen($in) < 8) {
            return ['more'];
        }
        $type = unpack('v', $in)[1];
        $len  = unpack('V', $in, 4)[1];
        if ($type !== self::HANDSHAKE_REQUEST || $len < 14 || $len > 64) {
            return ['refuse', ''];
        }
        if (strlen($in) < $len) {
            return ['more'];
        }
        $major = ord($in[8]);
        $ext   = unpack('v', $in, 12)[1];
        if ($major !== 1) {
            return ['refuse', self::refusal(self::E_INTERNAL, true)];
        }
        if (!($ext & 0x0002)) {                        // (a client that offers no cookie: this gateway takes nothing else)
            return ['refuse', self::refusal(self::E_UNSUPPORTED_AUTH, true)];
        }
        $at = $len;
        if (strlen($in) < $at + 8) {
            return ['more'];
        }
        $type = unpack('v', $in, $at)[1];
        $len  = unpack('V', $in, $at + 4)[1];
        if ($type !== self::TUNNEL_CREATE || $len < 18 || $len > 2048) {
            return ['refuse', $type === self::TUNNEL_CREATE ? self::refusal(self::E_COOKIE_BADPACKET, false) : ''];
        }
        if (strlen($in) < $at + $len) {
            return ['more'];
        }
        $p      = substr($in, $at, $len);
        $caps   = unpack('V', $p, 8)[1];
        $fields = unpack('v', $p, 12)[1];
        if ($fields !== 0x0001) {                      // a cookie, and nothing else (no reauthentication)
            return ['refuse', self::refusal(self::E_COOKIE_BADPACKET, false)];
        }
        $cb = unpack('v', $p, 16)[1];
        if (18 + $cb !== $len || $cb < 4 || $cb > 1024 || $cb % 2 !== 0) {
            return ['refuse', self::refusal(self::E_COOKIE_BADPACKET, false)];
        }
        $units = array_values(unpack('v*', substr($p, 18, $cb)));
        $last  = array_pop($units);
        $text  = '';
        foreach ($units as $u) {
            if ($u < 0x21 || $u > 0x7E) {
                return ['refuse', self::refusal(self::E_COOKIE_BADPACKET, false)];
            }
            $text .= chr($u);
        }
        if ($last !== 0) {
            return ['refuse', self::refusal(self::E_COOKIE_BADPACKET, false)];
        }
        if (!preg_match(self::TOKEN_RE, $text)) {
            return ['refuse', self::refusal(self::E_COOKIE_DENIED, false)];
        }
        return ['ok', $text, $caps, $at + $len];
    }

    // ------------------------------------------------------------------ the tunnel, in a process of its own

    /**
     * A tunnel, from its client's first bytes to its end; $in brings the client's bytes as they come (non-blocking; its end:
     * the client left), its answers go to the standard output (echo: the WebSocket service frames them). $ctx: 'ip' (the
     * client's address, as the proxy gave it), 'agent' (its User-Agent, for the audit). Never trusts what the service checked:
     * everything is read and checked again here.
     *
     * @param resource $in
     */
    public static function serve(mixed $in, array $ctx): void
    {
        set_time_limit(0);
        $ip  = (string)($ctx['ip'] ?? '');
        // the client's address and agent, as a request's (the audit says them, as for any other request)
        $_SERVER['REMOTE_ADDR']     = @inet_pton($ip) !== false ? $ip : '0.0.0.0';
        $_SERVER['HTTP_USER_AGENT'] = substr((string)($ctx['agent'] ?? ''), 0, 400);
        unset($_SERVER['HTTP_X_FORWARDED_FOR']);
        $sid = bin2hex(random_bytes(16));
        $buf = '';
        $out = static function (string $b): void {
            echo $b;
            flush();
        };
        $read = static function (float $until) use ($in, &$buf): bool {   // more of the client's bytes, until $until; false: it left
            $r = [$in];
            $w = $e = null;
            if (@stream_select($r, $w, $e, 0, (int)(max(0.0, min(1.0, $until - microtime(true))) * 1e6)) > 0) {
                $d = @fread($in, 65536);
                if ($d === false || ($d === '' && feof($in))) {
                    return false;
                }
                $buf .= $d;
            }
            return true;
        };
        // the handshake and the tunnel's request, again, as strictly as the service read them
        $until = microtime(true) + self::PRE_TIME;
        for ($o = self::opening($buf); $o[0] === 'more'; $o = self::opening($buf)) {
            if (microtime(true) > $until || !$read($until)) {
                return;
            }
        }
        if ($o[0] !== 'ok') {
            $o[1] !== '' && $out($o[1]);
            return;
        }
        [, $token, $caps, $used] = $o;
        $buf = (string)substr($buf, $used);
        $deny = static function (int $hr, string $why, array $more = []) use ($out, $ip): void {
            $out(self::refusal($hr, false));
            Audit::log('rdg_denied', ['reason' => $why] + $more, $more['user'] ?? null, false);
        };
        if (self::blocked($ip)) {
            $deny(self::E_COOKIE_DENIED, 'too_many_refused');
            return;
        }
        // the identifier, and what it is for allowed now: checked before it is taken, so that a refusal (outside the user's
        // hours, say) does not use it up
        $rec  = self::find($token);
        $why  = $rec === null ? 'identifier_unknown' : (($r = self::refusedBecause($rec, time())) !== null ? "identifier_$r" : null);
        if ($why !== null) {
            self::failed($ip);
            $deny(self::E_COOKIE_DENIED, $why);
            return;
        }
        $user = Users::get($rec['u']);
        $conn = $user === null ? null : Connections::get($user['id'], $rec['c']);
        $who  = ['user' => $rec['n'], 'conn' => $rec['name']];
        $why  = match (true) {
            !Settings::get('rdg_enabled')                                              => 'gateway_off',
            $user === null || !$user['enabled']                                       => 'user_disabled',
            $conn === null || empty($conn['managed']) || empty($conn['rdg'])          => 'connection_not_allowed',
            strtolower(trim((string)$conn['host'], " []")) !== $rec['h'] || ((int)($conn['port'] ?? 3389) ?: 3389) !== $rec['p'] => 'connection_changed',
            !Access::clientAllowed($ip)                                               => 'client_not_allowed',
            !Users::withinHours($user)                                                => 'outside_hours',
            default                                                                   => null,
        };
        if ($why !== null) {
            $deny(self::E_COOKIE_DENIED, $why, $who);
            return;
        }
        $rec = self::claim($token, $sid);              // (taken under the store's lock: one tunnel at a time)
        if (!is_array($rec)) {
            $deny(self::E_COOKIE_DENIED, "identifier_$rec", $who);
            return;
        }
        $hash    = $rec['hash'];
        $release = static function (bool $unuse = false) use ($hash, $sid): void {
            self::release($hash, $sid, $unuse);
        };
        $limit = $user['max_sessions'] ?: Settings::get('max_sessions_per_user');
        $sess  = Sessions::register($sid, ['uid' => $user['id'], 'user' => $user['username'], 'conn' => $rec['name'], 'host' => $rec['h'], 'ip' => $ip,
            'wid' => $rec['w'], 'via' => 'rdg', 'token' => hash('sha256', random_bytes(16)), 'mem_limit' => (string)ini_get('memory_limit')],
            $limit, Settings::get('max_sessions_total'));
        if (!$sess instanceof Sessions) {
            $release($rec['first']);                   // (a limit reached: its first use did not happen)
            $deny(self::E_MAX_CONNECTIONS, (string)$sess, $who);
            return;
        }
        $t0  = microtime(true);
        $end = static function (string $reason, array $more = []) use ($sess, $sid, $release, $rec, $hash, $ip, &$t0, &$bytesIn, &$bytesOut): void {
            // ended by an administrator or by its sign-in's end: its identifier too (the client would come back with it at once)
            in_array($reason, ['killed', 'signed_out', 'revoked'], true) ? self::revokeHash($hash) : $release();
            Sessions::cleanup($sid);
            Audit::log('rdg_end', ['conn' => $rec['name'], 'host' => $rec['h'], 'reason' => $reason, 'sid' => $sid,
                'seconds' => (int)round(microtime(true) - $t0), 'in' => $bytesIn, 'out' => $bytesOut] + $more, $rec['n'], true);
        };
        $bytesIn = $bytesOut = 0;
        // handshake and tunnel accepted: no capability of the client's taken (no consent, service messages, reauthentication)
        $out(self::packet(self::HANDSHAKE_RESPONSE, pack('VCCvv', 0, 1, 0, 0, 0x0002))
            . self::packet(self::TUNNEL_RESPONSE, pack('vVvvVV', 0, 0, 0x0003, 0, random_int(1, 0x7FFFFFFF), 0)));
        // the client's name (for the audit), then the redirections this connection forbids
        $pkt = self::next($buf, $read, microtime(true) + self::AUTH_TIME, $sess);
        if (!is_array($pkt) || $pkt[0] !== self::TUNNEL_AUTH || strlen($pkt[1]) < 4) {
            $end(is_string($pkt) ? $pkt : 'protocol');
            return;
        }
        $nameLen = unpack('v', $pkt[1], 2)[1];
        $name    = $nameLen >= 2 && $nameLen <= 512 && $nameLen % 2 === 0 && 4 + $nameLen <= strlen($pkt[1])
            ? rtrim(Text::fromUtf16(substr($pkt[1], 4, $nameLen)), "\0") : '';   // (its end, a NUL of two bytes, after decoding)
        $name    = substr((string)preg_replace('/[^\x20-\x7e]/', '?', $name), 0, 64);
        $out(self::packet(self::TUNNEL_AUTH_RESPONSE, pack('VvvVV', 0, 0x0003, 0, $rec['deny'], 0)));
        // the channel: only to the connection's computer and port
        $pkt = self::next($buf, $read, microtime(true) + self::CHANNEL_TIME, $sess);
        if (!is_array($pkt) || $pkt[0] !== self::CHANNEL_CREATE) {
            $end(is_string($pkt) ? $pkt : 'protocol');
            return;
        }
        $names = self::resources($pkt[1]);
        if ($names === null || !in_array($rec['h'], $names['names'], true) || $names['port'] !== $rec['p']) {
            $out(self::packet(self::CHANNEL_RESPONSE, pack('Vvv', self::E_RAP_DENIED, 0, 0)));
            $end('resource_not_allowed', ['asked' => substr(implode(',', $names['names'] ?? []), 0, 200), 'client' => $name]);
            return;
        }
        $addr = Access::resolveTarget($rec['h']);
        $sock = $addr === null ? false : @stream_socket_client('tcp://' . (str_contains($addr, ':') ? "[$addr]" : $addr) . ':' . $rec['p'], $en, $es, self::CONNECT_TIME);
        if ($sock === false) {
            $out(self::packet(self::CHANNEL_RESPONSE, pack('Vvv', $addr === null ? self::E_RAP_DENIED : self::E_CONNECT_FAILED, 0, 0)));
            $end($addr === null ? 'target_not_allowed' : 'unreachable', ['client' => $name]);
            return;
        }
        stream_set_blocking($sock, false);
        $out(self::packet(self::CHANNEL_RESPONSE, pack('VvvV', 0, 0x0001, 0, 1)));
        Audit::log('rdg_start', ['conn' => $rec['name'], 'host' => $rec['h'], 'sid' => $sid, 'client' => $name,
            'agent' => substr((string)($ctx['agent'] ?? ''), 0, 160), 'downloaded_from' => $rec['ip']], $rec['n'], true);

        // the relay: the client's data to the computer, the computer's to the client, until one of them ends
        $toTarget = '';
        $reason   = 'client_left';
        $beat     = 0.0;
        for (;;) {
            $now = microtime(true);
            if ($now - $beat > 15) {                   // alive (the active sessions), and its identifier not revoked meanwhile
                $beat = $now;
                if (!$sess->heartbeat() || self::revoked($hash)) {
                    $out(self::packet(self::CLOSE_CHANNEL, pack('V', self::CONNECTION_ABORTED)));
                    $reason = 'revoked';
                    break;
                }
            }
            $r = [...$sess->streams()];
            strlen($toTarget) < self::BUF_MAX && strlen($buf) < self::BUF_MAX && $r[] = $in;
            $r[] = $sock;
            $w   = $toTarget !== '' ? [$sock] : null;
            $e   = null;
            if (@stream_select($r, $w, $e, 1) === false) {
                usleep(50000);
                $r = [];
                $w = null;
            }
            foreach ($sess->read($r) as $m) {          // an administrator's end, a sign-out
                if (($m[0] ?? '') === "\x09") {
                    $out(self::packet(self::CLOSE_CHANNEL, pack('V', self::CONNECTION_ABORTED)));
                    $reason = in_array(substr($m, 1), ['signed_out'], true) ? 'signed_out' : 'killed';
                    break 2;
                }
            }
            if (in_array($in, $r, true)) {
                $d = @fread($in, 65536);
                if ($d === false || ($d === '' && feof($in))) {
                    break;                             // the client left
                }
                $buf .= $d;
            }
            // the client's packets: data for the computer; its keep-alives (not answered: it answers the gateway's); its close
            while (($p = self::take($buf)) !== null) {
                if ($p === false) {
                    $reason = 'protocol';
                    break 2;
                }
                [$type, $body] = $p;
                if ($type === self::DATA) {
                    $n = strlen($body) >= 2 ? unpack('v', $body)[1] : -1;
                    if ($n < 0 || 2 + $n > strlen($body)) {
                        $reason = 'protocol';
                        break 2;
                    }
                    $toTarget .= substr($body, 2, $n);
                    $bytesIn  += $n;
                } elseif ($type === self::CLOSE_CHANNEL) {
                    $out(self::packet(self::CLOSE_CHANNEL_RESPONSE, pack('V', 0)));
                    $reason = 'client_closed';
                    break 2;
                } elseif ($type !== self::KEEPALIVE && $type !== self::CLOSE_CHANNEL_RESPONSE) {
                    $reason = 'protocol';
                    break 2;
                }
                if (strlen($toTarget) >= self::BUF_MAX) {
                    break;                             // (the rest when the computer took this)
                }
            }
            if ($toTarget !== '' && $w !== null && in_array($sock, $w, true)) {
                $n = @fwrite($sock, $toTarget);
                if ($n === false) {
                    $out(self::packet(self::CLOSE_CHANNEL, pack('V', 0)));
                    $reason = 'server_closed';
                    break;
                }
                $toTarget = (string)substr($toTarget, $n);
            }
            if (in_array($sock, $r, true)) {
                $d = @fread($sock, self::DATA_MAX);
                if ($d === false || ($d === '' && feof($sock))) {
                    $out(self::packet(self::CLOSE_CHANNEL, pack('V', 0)));
                    $reason = 'server_closed';
                    break;
                }
                if ($d !== '') {
                    $bytesOut += strlen($d);
                    $out(self::packet(self::DATA, pack('v', strlen($d)) . $d));
                }
            }
        }
        @fclose($sock);
        $end($reason, ['client' => $name]);
    }

    /**
     * The client's next whole packet [type, body] before $until (its keep-alives skipped), or why there is none: 'client_left',
     * 'timeout', 'protocol', 'killed'.
     */
    private static function next(string &$buf, callable $read, float $until, Sessions $sess): array|string
    {
        for (;;) {
            while (($p = self::take($buf)) !== null) {
                if ($p === false) {
                    return 'protocol';
                }
                if ($p[0] !== self::KEEPALIVE) {
                    return $p;
                }
            }
            foreach ($sess->read() as $m) {
                if (($m[0] ?? '') === "\x09") {
                    return 'killed';
                }
            }
            if (microtime(true) > $until) {
                return 'timeout';
            }
            if (!$read($until)) {
                return 'client_left';
            }
        }
    }

    /**
     * The next whole packet of the client's bytes, taken out of $buf: [type, body]; null when not all there yet; false for one
     * that is no packet (a length under its header's, or past 65545: a data packet's largest).
     */
    public static function take(string &$buf): array|false|null
    {
        if (strlen($buf) < 8) {
            return null;
        }
        $type = unpack('v', $buf)[1];
        $len  = unpack('V', $buf, 4)[1];
        if ($len < 8 || $len > 65545) {
            return false;
        }
        if (strlen($buf) < $len) {
            return null;
        }
        $body = (string)substr($buf, 8, $len - 8);
        $buf  = (string)substr($buf, $len);
        return [$type, $body];
    }

    /**
     * A channel request's resources: ['names' => its resource names, lower case (not the alternate ones), 'port' => ...]; null
     * when it is not one as MS-TSGU 2.2.10.2 lays it out (1 to 50 names, at most 3 others, protocol 3, each name of UTF-16
     * with its end, at most 512 bytes) or it does not end where it says.
     */
    public static function resources(string $body): ?array
    {
        if (strlen($body) < 6 || strlen($body) > 8192) {
            return null;
        }
        $num   = ord($body[0]);
        $alt   = ord($body[1]);
        $port  = unpack('v', $body, 2)[1];
        $proto = unpack('v', $body, 4)[1];
        if ($num < 1 || $num > 50 || $alt > 3 || $proto !== 3 || $port < 1) {
            return null;
        }
        $at    = 6;
        $names = [];
        for ($i = 0; $i < $num + $alt; $i++) {
            if ($at + 2 > strlen($body)) {
                return null;
            }
            $cb = unpack('v', $body, $at)[1];
            if ($cb < 2 || $cb > 512 || $cb % 2 !== 0 || $at + 2 + $cb > strlen($body)) {
                return null;
            }
            $s  = substr($body, $at + 2, $cb);
            $at += 2 + $cb;
            if (substr($s, -2) !== "\0\0") {
                return null;
            }
            if ($i < $num) {
                $names[] = strtolower(trim(Text::fromUtf16(substr($s, 0, -2)), " []"));
            }
        }
        return $at === strlen($body) ? ['names' => $names, 'port' => $port] : null;
    }
}
