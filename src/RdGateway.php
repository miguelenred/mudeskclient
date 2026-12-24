<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/**
 * MuDeskClient as a Remote Desktop Gateway for the native Remote Desktop clients (Windows' own, FreeRDP): the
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
 *    automatic reconnection, within REJOIN seconds of it closing and from the address of its first tunnel (an IPv6 one: its
 *    /64); one tunnel at a time. Signing out, a password changed, the user disabled or deleted, an administrator's end of
 *    the tunnel: it no longer opens anything.
 *  - Before the identifier is checked, only the WebSocket's opening, its frames, the handshake and the tunnel's request are
 *    read, each strictly and within PRE_MAX bytes and PRE_TIME seconds; no name is looked up and nothing is reached. A
 *    tunnel is a process of its own only after that (see serve()): a fault in one touches no other.
 *  - The tunnel counts as a session: the limits of sessions at once (each user's and everybody's) and of starts a minute, the
 *    user's sign-in hours, the allowed clients and computers, the active sessions an administrator sees and ends, the audit.
 *  - Its HTTP transports only, the WebSocket one and the older one of two HTTP connections (see twoConnections()): no UDP
 *    transport, no RPC over HTTP, no reauthentication, no statement of health: what is not spoken cannot be attacked.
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

    public const SEED = "\xAB\xCD\xAB\xCD\xAB\xCD\xAB\xCD\xAB\xCD";   // (the older transport: the OUT's first bytes, as Windows sends them)
    public const PRE_MAX  = 4096;     // bytes of the client before its identifier is checked (the handshake is 14, the tunnel's request ~100)
    public const PRE_TIME = 10;       // seconds for them
    // seconds the older transport's OUT channel waits for its IN (then PRE_TIME for the bytes above, from the IN): Windows
    // 8.1's client behind IIS sent its IN 21 to 36 seconds after its OUT, whose answer the web server held some 10 seconds.
    // Before, PRE_TIME from the OUT's answer: the OUT was closed first, and that client never connected
    public const PAIR_TIME = 60;
    public const WRITE_STALL = 40;                   // seconds a client may take nothing of what waits for it before it is taken as gone
                                                     // (less than a session's registration lives: its tunnel, held writing to
                                                     // it meanwhile, never reads as gone while it is there)
    // native clients' connections of one address (an IPv6 one: its /64) not told yet whose they are, at once: in the WebSocket
    // service (the older transport's sign-ins apart) and in the gateway's own HTTPS port (all of them). Room for an office's
    // that open at the same moment, two each with the older transport. Before, 10: twenty at once, and most were refused
    public const PRE_PER_IP = 40;
    private const REJOIN  = 300;      // seconds after a tunnel closed in which its identifier opens the client's next (automatic reconnection)
    private const LIFE    = 86400;    // seconds after its first use past which an identifier opens nothing, its reconnections either
    private const CLAIMED = 60;       // seconds a tunnel that took its identifier has to register (meanwhile it is in use)
    private const UNUSED_MAX = 5;     // files not yet opened a user may hold at once
    /** Why a tunnel ends that its identifier ends with (the client would come back with it at once). */
    private const REVOKING = ['killed', 'signed_out', 'revoked', 'gateway_off', 'user_disabled', 'connection_not_allowed', 'connection_changed', 'client_not_allowed',
                              'password_changed'];
    // (what an end sent to a tunnel says, audited as such: before, all but a sign-out read as an administrator's)
    private const TOLD = ['signed_out', 'gateway_off', 'connection_changed', 'password_changed'];
    /**
     * Why the service stops the tunnel, '' while it does not: 'client_left' (its client left and it did not see it, its input
     * not read while the computer took nothing: Linux SIGUSR1, Windows Ctrl+Break), 'service_stopped' (Linux SIGTERM). It
     * ends as one does, audited, its registration removed. Before, Windows' end was TerminateProcess: no end in the audit,
     * its registration left until stale; and Linux said 'service_stopped' for a client that had left.
     */
    private static string $stop = '';
    private const CHECK   = 5;        // seconds between the checks of a tunnel before its channel (alive, not revoked, still allowed)
    private const RECHECK = 15;       // and once it relays
    private const AUTH_TIME    = 120; // seconds for the client's authorization request (a person may be reading a dialog of the client)
    private const CHANNEL_TIME = 60;  // and for its channel request after it
    private const CHANNELS_MAX = 8;   // channels of one tunnel, one after another (Windows 8.1's client opens two)
    // seconds for the next one once the client closed one (it may be showing the computer's certificate to its user then: one
    // that leaves, or ends its IN, ends the tunnel at once)
    private const NEXT_TIME = 120;
    private const CONNECT_TIME = 15;  // seconds to reach the computer
    /**
     * Seconds with nothing sent to the client, its channel open, after which it is sent a keep-alive (MS-TSGU: each side sends
     * them at its own pace). Before, none: a session with nothing to draw (its window minimized, its screen still) was ended by
     * the web server in front, which waits for an answer's next bytes 60 s (Apache's and Nginx's own default) to a few minutes.
     */
    public static float $keep = 25.0;
    private const BUF_MAX = 1 << 20;  // bytes waiting for the computer past which the client is not read
    private const DATA_MAX = 16384;   // bytes of the computer's in one data packet
    private const FAIL_MAX = 20;      // identifiers refused from one address in FAIL_TIME seconds before its guesses are refused uncounted for FAIL_TIME
    private const FAIL_TIME = 600;
    private const FAILS_KEPT = 20000; // addresses counted at once (the oldest let go first)
    /** @var array<string, array{n: int, first: int, until: int}> (the WebSocket service) the refusals counted in its memory */
    private static array $fails = [];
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
        $rec   = ['u' => (string)$user['id'], 'n' => (string)$user['username'], 'w' => $wid, 'c' => (string)$conn['id'], 'name' => (string)$conn['name'],
                  'h' => strtolower(trim((string)$conn['host'], " []")), 'p' => (int)($conn['port'] ?? 3389) ?: 3389, 'm' => $now, 'x' => $until,
                  'f' => 0, 'a' => '', 'z' => 0, 'k' => 0, 'ip' => $ip, 'sv' => (int)($user['sv'] ?? 1)];   // (sv: see policy)
        Store::update('rdg', static function (array &$all) use ($token, $rec, $now): void {
            self::sweep($all, $now);
            // a user keeps UNUSED_MAX files not yet opened at most: a new one takes the place of the oldest (before, one
            // downloading in a loop made the store as large as they liked, read on every opening of everybody's)
            $unused = array_filter($all, static fn(array $r): bool => $r['u'] === $rec['u'] && $r['f'] === 0);
            if (count($unused) >= self::UNUSED_MAX) {
                uasort($unused, static fn(array $a, array $b): int => $a['m'] <=> $b['m']);
                foreach (array_slice(array_keys($unused), 0, count($unused) - self::UNUSED_MAX + 1) as $old) {
                    unset($all[$old]);
                }
            }
            $all[hash('sha256', $token)] = $rec;
        });
        return ['token' => $token, 'until' => $until];
    }

    /**
     * The redirections connection $conn forbids, told to the client (MS-TSGU 2.2.5.3.7): as the connection is now. A clipboard
     * or files that may go one way only (clip_dir, files_dir) are forbidden altogether: the native client can only be told
     * yes or no, and its data goes straight to the computer, not through MuDeskClient's channels that hold to the way.
     */
    public static function denyFor(array $conn): int
    {
        $deny  = self::allows($conn, 'drive') ? 0 : self::DISABLE_DRIVE | self::DISABLE_PORT | self::DISABLE_PNP;
        $deny |= ($conn['printer'] ?? false) ? 0 : self::DISABLE_PRINTER;
        return $deny | (self::allows($conn, 'clipboard') ? 0 : self::DISABLE_CLIPBOARD);
    }

    /**
     * $conn with the way its clipboard and files may go as the strictest of the user's connections to its computer says, as in
     * the browser (Connections::targetWays; before, its own only: the native client had both ways with a computer another of
     * the administrator's connections keeps one way only).
     */
    public static function strictest(string $uid, array $conn): array
    {
        $w   = Connections::targetWays($uid, $conn);
        $way = static fn(bool $in, bool $out): string => $in && $out ? 'both' : ($in ? 'to_remote' : 'from_remote');   // (one way or none: neither)
        return ['clip_dir' => $way($w[0], $w[1]), 'files_dir' => $way($w[2], $w[3])] + $conn;
    }

    /**
     * Whether the native client may have the clipboard or the drives of $conn: on, and both ways (see denyFor()); the
     * clipboard carries files too, so it needs both ways for them as well.
     */
    private static function allows(array $conn, string $what): bool
    {
        $both = static fn(string $k): bool => Connections::direction($conn[$k] ?? 'both') === 'both';
        return ($conn[$what] ?? false) && $both('files_dir') && ($what === 'drive' || $both('clip_dir'));
    }

    /**
     * The record of an identifier (null: none such, or not one this gateway makes). $here: the WebSocket service's check
     * before a tunnel starts, from the store as it last read it while its file is the same one (each write puts a new file
     * in its place) and for 2 s at most: made-up identifiers sent again and again read and decoded it whole on the service's
     * loop each time, 78 ms with 5,000 records (0.4 ms this way). The tunnel's own process checks it again, read anew.
     */
    public static function find(string $token, bool $here = false): ?array
    {
        static $seen = '', $at = 0.0, $all = [];
        if (!preg_match(self::TOKEN_RE, $token)) {
            return null;
        }
        if ($here) {
            $f = Config::dir('rdg.json');
            clearstatcache(true, $f);
            $st  = @stat($f);
            $key = $st === false ? '' : "{$st['dev']}:{$st['ino']}:{$st['size']}:{$st['mtime']}:{$st['ctime']}";
            if ($key === '' || $key !== $seen || microtime(true) - $at > 2) {
                [$all, $seen, $at] = [Store::read('rdg'), $key, microtime(true)];
            }
            $r = $all[hash('sha256', $token)] ?? null;
        } else {
            $r = Store::read('rdg')[hash('sha256', $token)] ?? null;
        }
        return is_array($r) ? $r : null;
    }

    /**
     * Why record $r opens no tunnel now (null: it does): 'expired', 'in_use', 'elsewhere' (a reconnection from another
     * address than its first tunnel's: told only with $ip, the client's).
     */
    public static function refusedBecause(array $r, int $now, ?string $ip = null): ?string
    {
        // one tunnel at a time: a copy of the file used elsewhere meanwhile, refused; also while the tunnel that took it
        // registers (before, it read as expired then, and a download by anybody swept it away)
        if ($r['a'] !== '' && (Sessions::alive($r['a']) || $now - (int)($r['k'] ?? 0) < self::CLAIMED)) {
            return 'in_use';
        }
        if ($r['f'] === 0) {
            return $now <= $r['x'] ? null : 'expired';
        }
        if ($now - $r['f'] > self::LIFE) {
            return 'expired';                          // (its reconnections cannot keep it for ever)
        }
        // used: only to come back within REJOIN of its tunnel closing (one whose process died: as closed when it was last seen)
        $closed = $r['a'] !== '' ? max($r['z'], self::lastSeen($r['a']), (int)($r['k'] ?? 0)) : $r['z'];
        if ($now - $closed > self::REJOIN) {
            return 'expired';
        }
        // and only from where its first tunnel came (before, from anywhere: a copy of the file opened tunnels after each
        // close of its owner's, for a day; a client that moved to another network downloads a new file)
        return $ip !== null && isset($r['ka']) && $r['ka'] !== self::addrKey($ip) ? 'elsewhere' : null;
    }

    /**
     * Why what identifier record $rec is for is not allowed now for a client at $ip (null: it is): the gateway, the data
     * folder, its user and the account's version, its connection and computer, the client's network, the user's hours, each
     * read anew (the administrator may change any of it meanwhile). $user and $conn: those it read; $since: when the tunnel
     * started (see serve).
     */
    public static function policy(array $rec, string $ip, ?array &$user = null, ?array &$conn = null, ?int $since = null): ?string
    {
        Settings::forget();
        $user = Users::get($rec['u']);
        $conn = $user === null ? null : Connections::get($user['id'], $rec['c'], $since);
        return match (true) {
            !Settings::get('rdg_enabled')                                     => 'gateway_off',
            // (nothing works while the data folder can be read from the web: a tunnel through the WebSocket service is no web
            // request, which Http::start stops then; before, it opened and went on)
            Exposure::state()['state'] === 'exposed'                         => 'data_exposed',
            $user === null || !$user['enabled']                              => 'user_disabled',
            // the account's version when the file was downloaded: a password changed since (by the user, an administrator, or
            // in the domain, seen at the next sign-in), its web sessions ended, opens nothing more, nor keeps a tunnel
            isset($rec['sv']) && (int)($user['sv'] ?? 1) !== (int)$rec['sv'] => 'password_changed',
            $conn === null || empty($conn['managed']) || empty($conn['rdg']) => 'connection_not_allowed',
            strtolower(trim((string)$conn['host'], " []")) !== $rec['h'] || ((int)($conn['port'] ?? 3389) ?: 3389) !== $rec['p'] => 'connection_changed',
            !Access::clientAllowed($ip)                                      => 'client_not_allowed',
            !Users::withinHours($user)                                       => 'outside_hours',
            default                                                          => null,
        };
    }

    /**
     * A tunnel refused ($why; $more: to what; $user: whose its identifier is, null when it is of nobody), in the audit, within
     * the limits of someone not signed in (Audit::refused), a user's apart: its own (serve) and the WebSocket service's before
     * it (its gatewayDenied). Before (1.5.0), the tunnel's wrote a line at each try, without limit: a client refused for its
     * network or hours, or losing the race for its identifier, 120 a minute.
     */
    public static function denied(string $why, array $more = [], ?string $user = null): void
    {
        Audit::refused('rdg_denied', ['reason' => $why] + $more, $user, (string)$user);
    }

    /**
     * Identifier $token refused for what it is for (policy): marked so ('d', when), and the WebSocket service asks policy
     * itself before it starts a process for its next try (see its gatewayOpening); its claim takes the mark away. Before
     * (1.5.0), each try of a client refused so (its network, its hours: it tries again by itself, or in a loop) started a
     * process to be refused, 120 a minute from an address.
     */
    private static function refused(string $token): void
    {
        $h = hash('sha256', $token);
        Store::update('rdg', static function (array &$all) use ($h): void {
            if (isset($all[$h]) && is_array($all[$h])) {
                $all[$h]['d'] = time();
            }
        });
    }

    /**
     * The tunnel of session $sid, of a client at address $ip, takes identifier $token, under the store's lock: its record,
     * or why not ('unknown', 'expired', 'in_use', 'elsewhere'). From then on no other tunnel opens with it until release();
     * its first tunnel's address is kept, the only one its reconnections may come from.
     */
    public static function claim(string $token, string $sid, string $ip = ''): array|string
    {
        if (!preg_match(self::TOKEN_RE, $token)) {
            return 'unknown';
        }
        $h = hash('sha256', $token);
        return Store::update('rdg', static function (array &$all) use ($h, $sid, $ip): array|string {
            $now = time();
            self::sweep($all, $now);
            $r = $all[$h] ?? null;
            if (!is_array($r)) {
                return 'unknown';
            }
            if (($why = self::refusedBecause($r, $now, $ip)) !== null) {
                return $why;
            }
            unset($r['d']);                              // (allowed now: its next try starts a process as any does, see refused)
            $all[$h] = ['a' => $sid, 'f' => $r['f'] ?: $now, 'k' => $now, 'ka' => $r['ka'] ?? self::addrKey($ip)] + $r;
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
                if ($unuse) {
                    $all[$hash]['f'] = 0;
                    unset($all[$hash]['ka']);               // (its first tunnel, and where it comes from, still to come)
                }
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

    /** Every identifier revoked and every tunnel ended (the gateway turned off). */
    public static function revokeAll(): void
    {
        clearstatcache();                              // (PHP 8.1/8.2: made since by another process, else not seen)
        is_file(Config::dir('rdg.json')) && Store::update('rdg', static function (array &$all): void {
            $all = [];
        });
        foreach (Sessions::active() as $s) {
            ($s['via'] ?? '') === 'rdg' && Sessions::kill((string)$s['sid'], 'gateway_off');
        }
    }

    /** The identifiers of connection $cid revoked and its tunnels ended (no longer for the gateway, another computer, deleted). */
    public static function revokeConn(string $cid): void
    {
        self::revokeWhere(static fn(array $r): bool => $r['c'] === $cid);
        foreach (Sessions::active() as $s) {
            ($s['via'] ?? '') === 'rdg' && ($s['cid'] ?? '') === $cid && Sessions::kill((string)$s['sid'], 'connection_changed');
        }
    }

    /**
     * A user changed their own password: every identifier of theirs revoked, this sign-in's too, and their tunnels ended (a
     * file that leaked is what makes one change it: before, those downloaded from the sign-in that changed it went on).
     */
    public static function passwordChanged(string $uid): void
    {
        self::revokeUser($uid);
        foreach (Sessions::active() as $s) {
            ($s['via'] ?? '') === 'rdg' && ($s['uid'] ?? '') === $uid && Sessions::kill((string)$s['sid'], 'password_changed');
        }
    }

    /**
     * The identifier of the tunnel of session $sid revoked: an administrator, or its user, ended it from the active sessions
     * (the API calls this with Sessions::kill). Before, only the tunnel's own end revoked it: one whose process had died, still
     * listed until stale, was ended in name only, and the client's automatic reconnection opened a new tunnel with it.
     */
    public static function revokeSession(string $sid): void
    {
        Sessions::validSid($sid) && self::revokeWhere(static fn(array $r): bool => $r['a'] === $sid);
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
        clearstatcache();                              // (as in revokeAll(): one made since by another process seen)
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
     * The gateway's address as native clients reach it, for its .rdp files, with its port when not 443:
     *  - config.php's gateway_url (the gateway behind another web server than the page's) or else public_url: that one,
     *    fixed by the administrator, so a file with it may be signed with the organisation's certificate (RdpSign);
     *  - without them, exactly the address the page was opened at: its name as the user typed it (with or without www) and
     *    its port (Http::host). Whoever asks says it, so a file with it is signed only when it is one of the organisation's
     *    own (see known()): one asked for with another Host, signed, would send whoever opened it to that one's gateway.
     *    Before 1.6.0 there was none without public_url.
     *  - with the gateway on a port of its own (see tls(): OpenLiteSpeed and LiteSpeed, which refuse these clients'
     *    requests), that name on that port, where the WebSocket service itself takes them over HTTPS (gateway_url still
     *    before it); one that opens by itself, once the service has it open.
     * [that address, '', fixed by the administrator], or [null, why, false]: 'https' when it is not HTTPS (a Remote Desktop
     * client reaches a gateway over TLS only) or the page was not opened over it (see pageHttps), 'host' when there is none
     * or it is not one. A wrong gateway_url is no address, never public_url's or the page's in its place. $page: the address
     * alone for a page asked for by that name, for its policy (Http::csp), which gives no identifier and whose request says no
     * Origin.
     *
     * @return array{0: ?string, 1: string, 2: bool}
     */
    public static function address(?string $page = null): array
    {
        $tls  = self::tls();
        $tls  = $tls !== null && $tls['cert'] === '' && (!(self::direct() || self::listenOnly()) || (self::port()['state'] ?? '') !== 'on') ? null : $tls;
        $conf = Config::get('gateway_url') !== null ? 'gateway_url' : (Config::get('public_url') !== null ? 'public_url' : null);
        if ($conf !== null) {
            $pub = Config::publicUrl($conf);
            if ($pub === null) {
                return [null, 'host', false];
            }
            [$https, $at] = [str_starts_with($pub['origin'], 'https://'), (string)substr($pub['origin'], (int)strpos($pub['origin'], '://') + 3)];
        } else {
            [$https, $at] = [Http::isHttps(), $page ?? Http::host()];
        }
        $hp = Http::hostPort($at);
        if ($hp === null) {
            return [null, 'host', false];
        }
        if ($tls !== null && $conf !== 'gateway_url') {
            [$https, $hp[1]] = [$https || $conf !== null, $tls['port']];   // (that name, on the port where TLS is the service's)
        }
        return $https && ($page !== null || self::pageHttps($conf !== null)) ? [self::at($hp), '', $conf !== null] : [null, 'https', false];
    }

    /** A name and its port (Http::hostPort) as an .rdp file gives a gateway's address: the port when it is not 443. */
    private static function at(array $hp): string
    {
        return $hp[0] . ($hp[1] !== null && $hp[1] !== 443 ? ":$hp[1]" : '');
    }

    /**
     * Whether the page was opened at one of the organisation's own addresses: a name of the signing certificate itself, or
     * an address (its name and port) an administrator opened this page at over HTTPS since that certificate is there
     * (learn()): their browser said it, and TLS that it was this site.
     */
    private static function known(): bool
    {
        [$c, $hp] = [Settings::get('rdg_sign'), Http::at()];
        return is_array($c) && $hp !== null && in_array(self::at($hp), [...(array)($c['names'] ?? []), ...Certificate::sites(Certificate::read((string)($c['cert'] ?? '')))], true);
    }

    /**
     * An administrator opened the page (the caller knows it): over HTTPS and with a signing certificate, its address is kept
     * as one of the organisation's own, for known(), when their browser says it too (its Origin): not a name that only a
     * proxy gives. One that cannot be kept (a full disk) is no failure of the page's.
     */
    public static function learn(): void
    {
        $of = Settings::get('rdg_sign') !== null && Http::isHttps() ? Http::origin((string)($_SERVER['HTTP_ORIGIN'] ?? '')) : null;
        try {
            if ($of !== null && $of === Http::origin('https://' . Http::host()) && Settings::signingAddress($at = self::at([$of[1], $of[2]]))) {
                Audit::log('rdg_sign_address', ['gateway' => $at], null, true);
            }
        } catch (\RuntimeException $e) {
            error_log('MuDeskClient: the address that .rdp files are signed with could not be kept: ' . $e->getMessage());
        }
    }

    /**
     * Whether the page was opened over HTTPS: the file's identifier goes in its answer, for anyone on the way to read. With
     * an address the administrator fixed ($fixed), also behind a proxy not in trusted_proxies, when neither it nor the browser
     * says http: one of this machine (it alone knows), or any other whose browser says https in its Origin, of this page (the
     * name and port of its Host, or of an address fixed). It decides this file only. Before, with such an address any page
     * had its file.
     */
    private static function pageHttps(bool $fixed): bool
    {
        if (Http::isHttps()) {
            return true;
        }
        $xfp    = (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '');
        $origin = strtolower((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
        if (!$fixed || str_starts_with($origin, 'http://') || ($xfp !== '' && !Http::protoHttps($xfp))) {
            return false;
        }
        if (Http::undeclaredProxy()) {
            return true;
        }
        $of = Http::origin($origin);
        return ($of[0] ?? '') === 'https' && in_array($of, [Http::origin('https://' . Http::host()),
            ...array_map(static fn(string $k): ?array => Http::origin(Config::publicUrl($k)['origin'] ?? ''), ['gateway_url', 'public_url'])], true);
    }

    /**
     * The lines of an .rdp file signed with the administrator's certificate (RdpSign), when there is one and the gateway's
     * address in them is one the administrator fixed ($fixed: see address()) or the page's at one of the organisation's own
     * (known()); else as they are. Any other is only what whoever asked said: signed, it would send whoever opened the file
     * to that one's gateway under the organisation's name. Throws as RdpSign::sign does.
     */
    public static function signedIf(array $lines, bool $fixed): array
    {
        return $fixed || self::known() ? RdpSign::withSettings($lines) : $lines;
    }

    /**
     * The gateway over HTTPS on a port of its own: the WebSocket service takes the native clients itself (tools/ws-tls.php),
     * for web servers that refuse their requests (OpenLiteSpeed and LiteSpeed answer 400 to any method not in their own list,
     * RDG_OUT_DATA among them, before any of their settings is looked at). ['cert' => the certificate's file (its chain after
     * it), 'key' => its private key's (the certificate's own file when it holds both), 'listen' => the address and port,
     * '0.0.0.0:8443' when not given, 'port' => that port]; null: none.
     *  - config.php's gateway_tls, when it is set: null when it is not whole (a key without its certificate, a listening
     *    address that is not one), or false, which turns it off. With that address only, 'cert' '': the service looks for
     *    the site's (SiteCertificate), whatever web server serves the page, once the site has a name (siteNames());
     *  - without it, by itself where LiteSpeed serves the page, 'cert' '' too. Never with public_url or gateway_url: the
     *    gateway already is at that address, behind another web server.
     * Open only while the gateway is on (tlsTurn, in tools/ws-server.php).
     *
     * @return ?array{cert: string, key: string, listen: string, port: int}
     */
    public static function tls(): ?array
    {
        $t = Config::get('gateway_tls');
        if ($t === null) {
            return Config::get('public_url') === null && Config::get('gateway_url') === null && self::siteNames() !== []
                ? ['cert' => '', 'key' => '', 'listen' => '0.0.0.0:8443', 'port' => 8443] : null;
        }
        [$cert, $key, $listen] = is_array($t) ? [$t['cert'] ?? '', $t['key'] ?? '', $t['listen'] ?? '0.0.0.0:8443'] : ['', '', ''];
        if (!is_string($cert) || !is_string($key) || !is_string($listen) || ($cert === '' && ($key !== '' || !self::listenOnly() || self::siteNames() === []))
            || !preg_match('/^(?:\d{1,3}(?:\.\d{1,3}){3}|\[[0-9A-Fa-f:.]{2,45}\]):([1-9]\d{0,4})$/D', $listen, $m) || (int)$m[1] > 65535) {
            return null;
        }
        return ['cert' => $cert, 'key' => $key !== '' ? $key : $cert, 'listen' => $listen, 'port' => (int)$m[1]];
    }

    /** Whether gateway_tls has a listening address and no certificate: the site's looked for, for that one. */
    private static function listenOnly(): bool
    {
        $t = Config::get('gateway_tls');
        return is_array($t) && isset($t['listen']) && ($t['cert'] ?? '') === '';
    }

    /** How many names of the site are kept for its certificate: the last ones an administrator opened the page by */
    private const SITE_NAMES = 5;

    /**
     * An administrator opened the page, or saved the settings (the caller knows it, signed in to the end: Auth::whole): the
     * site's name, for the gateway's own port to open by itself (tls()), noted in data/run/gateway-site when LiteSpeed serves
     * this page over HTTPS and the gateway is on, or with any web server when gateway_tls has a listening address only; else
     * the note goes, and the port with it. A visit through a proxy notes nothing by itself (the gateway goes through that
     * one), and takes nothing away: who comes straight to the server still has the port. Only an administrator's word:
     * anybody may ask for the page by any name. The names before it are kept behind: one with no certificate (the server's
     * address, say) does not close the port of the one that has it.
     */
    public static function noteSite(): void
    {
        if (!(self::liteSpeed() || self::listenOnly()) || !Settings::get('rdg_enabled')) {
            @unlink(Config::dir('run/gateway-site'));
            return;
        }
        $was = self::noted();
        $hp  = Http::isHttps() && (self::direct() || self::listenOnly()) ? Http::at() : null;
        if ($hp !== null && $hp[0] !== ($was[0] ?? null)) {
            Exposure::put(Config::dir('run/gateway-site'), implode("\n", array_slice(array_unique([$hp[0], ...$was]), 0, self::SITE_NAMES)));
        }
    }

    /** The names noteSite() noted, the last one first. */
    private static function noted(): array
    {
        return array_filter(explode("\n", (string)@file_get_contents(Config::dir('run/gateway-site'))));
    }

    /**
     * The site's names, whose certificate is looked for, the first one that has any: with gateway_tls's listening address
     * only, the one of the address fixed for the .rdp files (address()), if there is one; else those noted. None for a page
     * that is not LiteSpeed's without it.
     */
    public static function siteNames(): array
    {
        $own = self::listenOnly();
        $pub = !$own ? null : (Config::get('gateway_url') !== null ? 'gateway_url' : (Config::get('public_url') !== null ? 'public_url' : null));
        return $pub !== null ? array_filter([Config::publicUrl($pub)['host'] ?? '']) : ($own || PHP_SAPI === 'cli' || self::liteSpeed() ? self::noted() : []);
    }

    /** Whether LiteSpeed (OpenLiteSpeed says the same) serves this page. */
    private static function liteSpeed(): bool
    {
        return str_starts_with((string)($_SERVER['SERVER_SOFTWARE'] ?? ''), 'LiteSpeed');
    }

    /** Whether the page was asked for straight to its web server: no proxy before it says whose the request is. */
    private static function direct(): bool
    {
        return empty($_SERVER['HTTP_X_FORWARDED_FOR']) && empty($_SERVER['HTTP_X_FORWARDED_PROTO']);
    }

    /**
     * (tools/ws-tls.php) What it says of the gateway's own port, for port(): 'state' ('on': open; 'none': no certificate for
     * the site; 'read': it or its key cannot be read; 'key': its key is another's or has a password; 'busy': the port is not
     * free), 'port' and, open, its certificate's 'name' and 'until', and whether this server trusts it ('trusted'). Null:
     * closed.
     */
    public static function portSays(?array $said): void
    {
        static $last = null;
        $f = Config::dir('run/gateway-port.json');
        if ($said === null) {
            @unlink($f);
        } elseif ($said !== $last || !is_file($f) || !@touch($f)) {        // (the same: only when it was said, not written again)
            Exposure::put($f, (string)json_encode($said, JSON_INVALID_UTF8_SUBSTITUTE));
        }
        $last = $said;
    }

    /**
     * The gateway's own port as its process last said it (portSays()), for the administration and the .rdp files; null when it
     * has none, the gateway is off, or it said nothing for longer than it takes to say it again (PORT_SAID while open; trying
     * again, 5 minutes).
     */
    public static function port(): ?array
    {
        $f = Config::dir('run/gateway-port.json');
        $j = self::tls() !== null && Settings::get('rdg_enabled') ? json_decode((string)@file_get_contents($f), true) : null;
        clearstatcache(true, $f);
        return is_array($j) && isset($j['state'], $j['port']) && time() - (int)@filemtime($f) < ($j['state'] === 'on' ? 4 * self::PORT_SAID : 900) ? $j : null;
    }

    /** Seconds from one time that its process says that the port is open to the next */
    public const PORT_SAID = 30;

    /**
     * (tools/ws-tls.php) The head of a request for the gateway ($head: without its blank line) from $ip, as the WebSocket
     * service takes it from a web server in front: the client's own forwarding headers dropped (that port is the first
     * proxy: what they say is the client's word, however they are written), X-Forwarded-For with $ip, X-Forwarded-Proto
     * https and, once the service asks for it (ProxySecret), X-MuDesk-Proxy added. [that head, ''] or [null, the HTTP status it is refused with]:
     * 404 when it is not the gateway's path, 400 when it is no request's head (a line folded onto the one before, one that
     * is no header, a control character, more than 60 lines). The service reads the rest strictly itself (handshake()).
     *
     * @return array{0: ?string, 1: string}
     */
    public static function proxyHead(string $head, string $ip): array
    {
        $lines = explode("\r\n", $head);
        $first = (string)array_shift($lines);
        if (!preg_match('~^[A-Z_]{3,16} (/\S{0,2000}) HTTP/1\.1$~D', $first, $m)
            || strcasecmp((string)(parse_url($m[1], PHP_URL_PATH) ?: ''), self::PATH) !== 0) {
            return [null, '404 Not Found'];
        }
        if (count($lines) > 60) {
            return [null, '400 Bad Request'];
        }
        $keep = [];
        foreach ($lines as $l) {
            if ($l === '' || $l[0] === ' ' || $l[0] === "\t" || !str_contains($l, ':') || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $l)) {
                return [null, '400 Bad Request'];
            }
            $k = strtolower(trim(substr($l, 0, (int)strpos($l, ':'))));
            if (!in_array($k, ['x-forwarded-for', 'x-forwarded-proto', 'x-forwarded-host', 'forwarded', 'x-real-ip', 'x-mudesk-proxy'], true)) {
                $keep[] = $l;
            }
        }
        $secret = ProxySecret::asked('service') ? ProxySecret::text('service') : '';
        array_push($keep, "X-Forwarded-For: $ip", 'X-Forwarded-Proto: https', ...($secret !== '' ? ["X-MuDesk-Proxy: $secret"] : []));
        return [$first . "\r\n" . implode("\r\n", $keep) . "\r\n\r\n", ''];
    }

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
        if (!preg_match('/^[a-z0-9.:-]{1,253}$/D', $host) || !preg_match('/^[A-Za-z0-9.:\[\]-]{1,260}$/D', $gw) || !preg_match(self::TOKEN_RE, $token)) {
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
            'redirectclipboard:i:' . $b(self::allows($conn, 'clipboard')),   // (one way only: none, see denyFor())
            'redirectprinters:i:' . $b($conn['printer'] ?? false),
            'drivestoredirect:s:' . (self::allows($conn, 'drive') ? '*' : ''),
            'redirectcomports:i:0',
            'redirectsmartcards:i:1',
        ];
        if ($user !== '' && $one($user) && strlen($user) <= 256) {
            $lines[] = 'username:s:' . $user;
        }
        return $lines;
    }

    // ------------------------------------------------------------------ the addresses refused

    /**
     * Who an address is, for the counts of refusals: itself (IPv4), or its /64 (IPv6: a single host may have a whole /64,
     * and each address of it counted apart let it make as many entries as it liked).
     */
    public static function addrKey(string $ip): string
    {
        $b = Access::pton($ip);
        if ($b !== false && strlen($b) === 16 && substr($b, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            return (string)inet_ntop(substr($b, 12));   // (an IPv4 address written as IPv6, as a dual-stack proxy may: before,
        }                                            // every one of them was one same /64, and one client refused them all)
        return $b !== false && strlen($b) === 16 ? bin2hex(substr($b, 0, 8)) . '::/64' : $ip;
    }

    /**
     * Of connections not told whose they are yet ($of: each one's client address by its key, the oldest first), the oldest
     * of the address that has the most clients of them (an IPv6 one by its /48): the one let go for a new one when they are
     * all that may wait, so that a few addresses' idle ones never keep everybody else out. null: no address has $least.
     * $each: how many connections one client may have of these, so many counted as one, whatever they say they are (before
     * 1.6.0 was released, a client of the older transport, with its two, went before any number of addresses with one each).
     */
    public static function crowding(array $of, int $each = 1, int $least = 1): int|string|null
    {
        $by = [];
        foreach ($of as $k => $ip) {
            $a = self::addrKey($ip);
            $by[str_ends_with($a, '::/64') ? substr($a, 0, 12) : $a][] = $k;
        }
        $clients = static fn(array $keys): int => intdiv(count($keys) + $each - 1, $each);
        $most    = max([$least, ...array_map($clients, array_values($by))]);
        foreach ($by as $keys) {
            if ($clients($keys) === $most) {
                return $keys[0];
            }
        }
        return null;
    }

    /**
     * An identifier refused from $ip: counted (FAIL_MAX in FAIL_TIME, then its guesses are, for FAIL_TIME; a good one never), in this
     * process's memory ($here: the WebSocket service, whose loop never waits on a file for it: before, a file rewritten
     * for every refusal, grown by any number of addresses, stalled every session), else in a store of FAILS_KEPT entries
     * at most (a tunnel's own process).
     */
    public static function failed(string $ip, bool $here = false): void
    {
        $count = static function (array &$all) use ($ip): void {
            $now = time();
            $key = self::addrKey($ip);
            $r   = $all[$key] ?? ['n' => 0, 'first' => $now, 'until' => 0];
            if ($r['first'] <= $now - self::FAIL_TIME) {
                $r = ['n' => 0, 'first' => $now, 'until' => 0];
            }
            if (++$r['n'] >= self::FAIL_MAX) {
                $r['until'] = $now + self::FAIL_TIME;
            }
            unset($all[$key]);
            $all[$key] = $r;                           // (the newest last: the oldest go first, past FAILS_KEPT)
            // past FAILS_KEPT, a quarter more at a time (before, all of them looked through for each refusal, 5.6 ms), those
            // over first, then the oldest of those not refused now: an address refused stays refused (before, 20,000 newer
            // addresses freed it)
            if (count($all) > self::FAILS_KEPT + (self::FAILS_KEPT >> 2)) {
                $all  = array_filter($all, static fn($x): bool => is_array($x) && ($x['until'] > $now || $x['first'] > $now - self::FAIL_TIME));
                $held = array_slice(array_filter($all, static fn(array $x): bool => $x['until'] > $now), -self::FAILS_KEPT, null, true);
                $rest = self::FAILS_KEPT - count($held);
                $all  = $held + ($rest > 0 ? array_slice(array_diff_key($all, $held), -$rest, null, true) : []);
            }
        };
        if ($here) {
            $count(self::$fails);
            return;
        }
        Store::update('run/rdg-fails', $count);
    }

    /** Whether $ip's guesses are refused now (too many identifiers refused from it; a good one opens all the same): in this process's memory ($here), else in the store. */
    public static function blocked(string $ip, bool $here = false): bool
    {
        $key = self::addrKey($ip);
        return (int)(($here ? self::$fails : Store::read('run/rdg-fails'))[$key]['until'] ?? 0) > time();
    }

    // ------------------------------------------------------------------ the opening request

    /**
     * An opening request ($req: its head, without the blank line) to the gateway's path, for the WebSocket service; null when
     * it is not one (the service treats it as its own). Else [kind, the request's details (see WebSocket::server), answer]:
     *  - 'rdg': a native client's (RDG_OUT_DATA with a WebSocket upgrade and no body), when the gateway is on ($on);
     *  - 'probe': the site's page asking whether this path reaches the service (a browser's GET, with its Origin): closed at
     *    once, nothing done with it. From any Origin: the page checks the address its .rdp files give (RdGateway::address),
     *    which is another one than its own when the administrator fixed it (gateway_url, public_url) or on gateway_tls's
     *    port; what it learns, that the path answers, is what any client learns by asking;
     *  - 'rdg-out', 'rdg-in-auth', 'rdg-in': the older transport of two connections (see twoConnections), with a 4th element;
     *  - false: refused, the answer an HTTP refusal (the client is told, never left without an answer).
     */
    public static function handshake(string $req, string $peer, bool $on): ?array
    {
        $lines = explode("\r\n", $req);
        if (!preg_match('~^([A-Z_]{3,16}) (/\S{0,2000}) HTTP/1\.1$~D', (string)array_shift($lines), $m)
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
        $te     = isset($hdr['transfer-encoding']) ? strtolower((string)$hdr['transfer-encoding']) : null;
        $cl     = $hdr['content-length'] ?? null;
        if (($te !== null && ($te !== 'chunked' || $cl !== null)) || ($cl !== null && !preg_match('/^\d{1,12}$/D', $cl))) {
            return $no('400 Bad Request');                 // (a body said two ways, or not one: read differently by a proxy)
        }
        $upgrade = in_array('websocket', $tokens('upgrade'), true);
        // the older transport of two connections (Windows 7 with RDP 8, 8, 8.1, Server 2012 and 2012 R2): RDG_OUT_DATA brings
        // the gateway's packets, RDG_IN_DATA the client's, the two of one client told by its RDG-Connection-Id
        if (!$upgrade && ($m[1] === 'RDG_OUT_DATA' || $m[1] === 'RDG_IN_DATA')) {
            return self::twoConnections($m[1], $hdr, $te !== null, $cl === null ? null : (int)$cl, $peer, $on, $no);
        }
        if ($te !== null || ($cl ?? '0') !== '0') {
            return $no('400 Bad Request');
        }
        $accept = WebSocket::accept((string)($hdr['sec-websocket-key'] ?? ''));
        if ($accept === null || !$upgrade || !in_array('upgrade', $tokens('connection'), true) || ($hdr['sec-websocket-version'] ?? '') !== '13') {
            return $no('400 Bad Request');
        }
        $server = WebSocket::server($hdr, self::PATH, $peer);
        $ok     = "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: $accept\r\n";
        if ($m[1] === 'GET') {                             // the page's check of this path (and nothing else is done with it)
            return ($hdr['host'] ?? '') !== '' && preg_match('~^https?://[^/\s]+$~Di', (string)($hdr['origin'] ?? '')) ? ['probe', $server, "$ok\r\n"] : $no('403 Forbidden');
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

    /**
     * The older transport's requests (see handshake), as Windows' own gateway answers them to a client with an identifier
     * (PAA: nothing asked of it over HTTP, its identifier comes in its tunnel's request):
     *  - 'rdg-out': RDG_OUT_DATA, without a body: 200 and a few bytes ("seed", Windows' own: AB CD five times), then the
     *    gateway's packets, for as long as the tunnel lasts, in chunks: Windows' own sends them with no length (HTTP 1.0's
     *    way), which every web server in front of this service turns into chunks anyway (Apache, nginx), and which IIS's
     *    proxy (ARR) holds whole unless its bufferChunkedResponses is off (even then, its first bytes for 10 s: see
     *    docs/WEBSOCKET.md);
     *  - 'rdg-in-auth': RDG_IN_DATA without a body (or of one byte), its sign-in: 200, empty; the same connection then sends
     *    'rdg-in': RDG_IN_DATA whose body (chunked, or of a length larger than a byte) brings the client's packets, never
     *    answered.
     * Each with its RDG-Connection-Id, the client's GUID, in the 4th element as 'cid' (its 32 hex digits), with 'chunked',
     * 'length' (of the body: the IN's, or the byte to skip of a sign-in).
     */
    private static function twoConnections(string $verb, array $hdr, bool $chunked, ?int $length, string $peer, bool $on, callable $no): array
    {
        if (!$on) {
            return $no('404 Not Found');
        }
        if (!preg_match('/^\{?([0-9a-f]{8})-([0-9a-f]{4})-([0-9a-f]{4})-([0-9a-f]{4})-([0-9a-f]{12})\}?$/Di', (string)($hdr['rdg-connection-id'] ?? ''), $g)) {
            return $no('400 Bad Request');                 // (the two connections of one client could not be told)
        }
        $cid    = strtolower($g[1] . $g[2] . $g[3] . $g[4] . $g[5]);
        $server = WebSocket::server($hdr, self::PATH, $peer);
        if ($verb === 'RDG_OUT_DATA') {
            return $chunked || ($length ?? 0) !== 0 ? $no('400 Bad Request')
                : ['rdg-out', $server, "HTTP/1.1 200 OK\r\nContent-Type: application/octet-stream\r\nTransfer-Encoding: chunked\r\n\r\n" . self::chunk(self::SEED),
                   ['cid' => $cid, 'chunked' => false, 'length' => 0]];
        }
        if (!$chunked && ($length ?? 0) <= 1) {
            return ['rdg-in-auth', $server, "HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n", ['cid' => $cid, 'chunked' => false, 'length' => (int)$length]];
        }
        return ['rdg-in', $server, '', ['cid' => $cid, 'chunked' => $chunked, 'length' => (int)$length]];
    }

    // ------------------------------------------------------------------ the wire

    /** $data as a chunk of a chunked HTTP body ('' is none: the last chunk is "0\r\n\r\n"). */
    public static function chunk(string $data): string
    {
        return $data === '' ? '' : sprintf("%X\r\n", strlen($data)) . $data . "\r\n";
    }

    /** A packet: its header (type, reserved, length with the header) and its body. */
    public static function packet(int $type, string $body = ''): string
    {
        return pack('vvV', $type, 0, 8 + strlen($body)) . $body;
    }

    /**
     * The answers that refuse a client before its tunnel: the handshake's (with $hr, or accepted) and, after it, the tunnel's
     * ($shook: the handshake was answered already, only the tunnel's).
     */
    public static function refusal(int $hr, bool $atHandshake, bool $shook = false): string
    {
        return $atHandshake ? self::packet(self::HANDSHAKE_RESPONSE, pack('VCCvv', $hr, 1, 0, 0, 0x0002))
            : ($shook ? '' : self::handshakeOk()) . self::packet(self::TUNNEL_RESPONSE, pack('vVvv', 0, $hr, 0, 0));
    }

    /** The handshake's answer that accepts it: version 1.0, cookie authentication (the only one this gateway takes). */
    public static function handshakeOk(): string
    {
        return self::packet(self::HANDSHAKE_RESPONSE, pack('VCCvv', 0, 1, 0, 0, 0x0002));
    }

    /**
     * The client's first bytes (its WebSocket messages' data, in order), read strictly: ['more'] (not all there yet),
     * ['shake'] (its handshake whole and good, its tunnel's request not there yet: the handshake is answered now, as Windows'
     * own gateway does, and the client waits for that before asking for its tunnel: Remote Desktop Connection, FreeRDP),
     * ['refuse', bytes to answer, or '' to close at once] or ['ok', identifier, the client's capabilities, bytes they took].
     * Only a handshake request (version 1.0, cookie authentication offered) then a tunnel request carrying a cookie of the
     * shape this gateway makes; anything else refused. $shook: the handshake was answered (a refusal answers the tunnel only).
     */
    public static function opening(string $in, bool $shook = false): array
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
            return [$shook ? 'more' : 'shake'];
        }
        $type = unpack('v', $in, $at)[1];
        $len  = unpack('V', $in, $at + 4)[1];
        if ($type !== self::TUNNEL_CREATE || $len < 18 || $len > 2048) {
            return ['refuse', $type === self::TUNNEL_CREATE ? self::refusal(self::E_COOKIE_BADPACKET, false, $shook) : ''];
        }
        if (strlen($in) < $at + $len) {
            return [$shook ? 'more' : 'shake'];
        }
        $p      = substr($in, $at, $len);
        $caps   = unpack('V', $p, 8)[1];
        $fields = unpack('v', $p, 12)[1];
        if ($fields !== 0x0001) {                      // a cookie, and nothing else (no reauthentication)
            return ['refuse', self::refusal(self::E_COOKIE_BADPACKET, false, $shook)];
        }
        $cb = unpack('v', $p, 16)[1];
        if (18 + $cb !== $len || $cb < 4 || $cb > 1024 || $cb % 2 !== 0) {
            return ['refuse', self::refusal(self::E_COOKIE_BADPACKET, false, $shook)];
        }
        $units = array_values(unpack('v*', substr($p, 18, $cb)));
        $last  = array_pop($units);
        $text  = '';
        foreach ($units as $u) {
            if ($u < 0x21 || $u > 0x7E) {
                return ['refuse', self::refusal(self::E_COOKIE_BADPACKET, false, $shook)];
            }
            $text .= chr($u);
        }
        if ($last !== 0) {
            return ['refuse', self::refusal(self::E_COOKIE_BADPACKET, false, $shook)];
        }
        if (!preg_match(self::TOKEN_RE, $text)) {
            return ['refuse', self::refusal(self::E_COOKIE_DENIED, false, $shook)];
        }
        return ['ok', $text, $caps, $at + $len];
    }

    // ------------------------------------------------------------------ the tunnel, in a process of its own

    /**
     * A tunnel, from its client's first bytes to its end; $in brings the client's bytes as they come (non-blocking; its end:
     * the client left), its answers go to $to as it takes them (null: echo), and the WebSocket service frames them. $ctx: 'ip'
     * (the client's address, as the proxy gave it), 'agent' (its User-Agent, for the audit). Never trusts what the service
     * checked: everything is read and checked again here.
     *
     * @param resource      $in
     * @param resource|null $to
     */
    public static function serve(mixed $in, array $ctx, mixed $to = null): void
    {
        set_time_limit(0);
        // the service stopping it (see $stop): what it sends taken as an end, said in the audit
        if (function_exists('pcntl_signal') && function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, static function (): void {
                self::$stop = 'service_stopped';
            });
            pcntl_signal(SIGUSR1, static function (): void {
                self::$stop = 'client_left';
            });
        } elseif (PHP_OS_FAMILY === 'Windows' && PHP_SAPI === 'cli' && function_exists('sapi_windows_set_ctrl_handler')) {
            // (Ctrl+Break reaches a tunnel's own process group only from the service, for a tunnel whose client left; the
            // Windows service stopping ends them by closing their input, as their clients leaving)
            try {
                @sapi_windows_set_ctrl_handler(static function (int $event): void {
                    self::$stop = $event === PHP_WINDOWS_EVENT_CTRL_BREAK ? 'client_left' : 'service_stopped';
                });
            } catch (\Throwable) {
            }
        }
        $ip  = (string)($ctx['ip'] ?? '');
        // the client's address and agent, as a request's (the audit says them, as for any other request)
        $_SERVER['REMOTE_ADDR']     = Access::pton($ip) !== false ? $ip : '0.0.0.0';
        $_SERVER['HTTP_USER_AGENT'] = substr((string)($ctx['agent'] ?? ''), 0, 400);
        unset($_SERVER['HTTP_X_FORWARDED_FOR']);
        $sid = (string)($ctx['sid'] ?? bin2hex(random_bytes(16)));
        $buf = '';
        // (read as it comes: a socket stream gives 8 KB a read through its buffer, so each DATA packet carried 8 KB and every
        // message, select and write was doubled)
        stream_set_read_buffer($in, 0);
        $sent = 0.0;                                   // when something was last sent, once a channel was opened (see $keep)
        $over = null;                                  // what ends it, once it is registered (see below)
        $to !== null && stream_set_blocking($to, false);
        // (while its client does not take it, $over is looked at. Before, held in the write: with a slow client its
        // registration went stale in a minute, not counted nor listed any more, and no end nor revocation reached it)
        $waiting = static function () use (&$over): bool {
            if ($over !== null && ($why = $over()) !== null) {
                self::$stop = $why;
            }
            return self::$stop === '';
        };
        $out  = static function (string $b) use (&$to, &$sent, $waiting): void {
            if ($to === null) {
                echo $b;
                flush();
            }
            if ($to && !WebSocket::write($to, $b, $waiting)) {
                $to = false;                           // (it ends, or the service is gone: nothing after a packet cut)
            }
            $sent > 0 && $sent = microtime(true);
        };
        $keep = static function () use (&$sent, $out): void {
            $sent > 0 && microtime(true) - $sent >= self::$keep && $out(self::packet(self::KEEPALIVE, ''));
        };
        $read = static function (float $until) use ($in, &$buf, $keep): bool {   // more of the client's bytes, until $until; false: it left
            $keep();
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
        // the handshake and the tunnel's request, again, as strictly as the service read them (its handshake answered by the
        // service when it came alone: not again)
        $shook = !empty($ctx['shook']);
        $until = microtime(true) + self::PRE_TIME;
        for ($o = self::opening($buf, $shook); $o[0] === 'more' || $o[0] === 'shake'; $o = self::opening($buf, $shook)) {
            if ($o[0] === 'shake') {                     // (its handshake alone: answered here, as the service does)
                $out(self::handshakeOk());
                $shook = true;
                continue;
            }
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
        // held as a request is until its process ends (Http::guard), and none opened while a restore puts a backup in place.
        // Before, one opening right then went on, and could write into the restored audit, with the key it had replaced
        if (!Backup::enter()) {
            $out(self::refusal(self::E_INTERNAL, false, $shook));
            return;
        }
        $deny = static function (int $hr, string $why, array $more = []) use ($out, $ip, $shook): void {
            $out(self::refusal($hr, false, $shook));
            self::denied($why, $more, $more['user'] ?? null);
        };
        // the identifier, and what it is for allowed now: checked before it is taken, so that a refusal (outside the user's
        // hours, say) does not use it up. An address refused for its guesses is refused only those, never a good identifier
        // (before, 20 made-up ones from a shared address kept every user there out: see the WebSocket service)
        $rec  = self::find($token);
        $who  = $rec === null ? [] : ['user' => $rec['n'], 'conn' => $rec['name']];
        $why  = $rec === null ? (self::blocked($ip) ? 'too_many_refused' : 'identifier_unknown')
            : (($r = self::refusedBecause($rec, time(), $ip)) !== null ? "identifier_$r" : null);
        if ($why !== null) {
            // (only a guess counted: a copy used up, an old file or one from another network is no guess, and its client's
            // own tries, some twenty of them, would keep that network out for FAIL_TIME, a new file too)
            $why === 'identifier_unknown' && self::failed($ip);
            $deny(self::E_COOKIE_DENIED, $why, $who);
            return;
        }
        // what the identifier is for, allowed now (read anew each time: the administrator may change any of it meanwhile)
        $user = $conn = $since = null;                  // ($since: when the tunnel started)
        $why  = self::policy($rec, $ip, $user, $conn, $since);
        if ($why !== null) {
            self::refused($token);
            $deny(self::E_COOKIE_DENIED, $why, $who);
            return;
        }
        $rec = self::claim($token, $sid, $ip);         // (taken under the store's lock: one tunnel at a time)
        if (!is_array($rec)) {
            $deny(self::E_COOKIE_DENIED, "identifier_$rec", $who);
            return;
        }
        $hash    = $rec['hash'];
        $release = static function (bool $unuse = false) use ($hash, $sid): void {
            self::release($hash, $sid, $unuse);
        };
        $limit = $user['max_sessions'] ?: Settings::get('max_sessions_per_user');
        $tconn = Connections::get($user['id'], $rec['c']) ?? ['host' => $rec['h'], 'port' => $rec['p']];   // (its computer: counted with the browser's)
        $sess  = Sessions::register($sid, ['uid' => $user['id'], 'user' => $user['username'], 'conn' => $rec['name'], 'cid' => $rec['c'], 'host' => $rec['h'], 'ip' => $ip,
            'target' => Connections::targetKey($tconn),
            'wid' => $rec['w'], 'via' => 'rdg', 'from' => (string)($ctx['from'] ?? ''), 'token' => hash('sha256', random_bytes(16)), 'mem_limit' => (string)ini_get('memory_limit')],
            $limit, Settings::get('max_sessions_total'), null, Connections::targetLimit($tconn));
        if (!$sess instanceof Sessions) {
            $release($rec['first']);                   // (a limit reached: its first use did not happen)
            $deny(self::E_MAX_CONNECTIONS, (string)$sess, $who);
            return;
        }
        $t0    = microtime(true);
        $since = (int)$t0;
        $end   = static function (string $reason, array $more = []) use ($sess, $sid, $release, $rec, $hash, $ip, &$t0, &$bytesIn, &$bytesOut): void {
            // ended by an administrator, by its sign-in's end, by what it is for no longer being allowed: its identifier too
            // (the client would come back with it at once)
            in_array($reason, self::REVOKING, true) ? self::revokeHash($hash) : $release();
            // (its line first: the service waits for the sessions still there, then ends what is left; before, one ended
            // between the two left no line)
            try {
                Audit::log('rdg_end', ['conn' => $rec['name'], 'host' => $rec['h'], 'reason' => $reason, 'sid' => $sid,
                    'seconds' => (int)round(microtime(true) - $t0), 'in' => $bytesIn, 'out' => $bytesOut] + $more, $rec['n'], true);
            } finally {
                Sessions::cleanup($sid);
            }
        };
        $bytesIn = $bytesOut = 0;
        // alive (the active sessions: its registration touched), its identifier not revoked, what it is for still allowed,
        // and the service not stopping it; null, or why it ends. Checked while it waits for the client's requests too (before,
        // only once it relayed: one waiting there over a minute was taken for gone, left the active sessions, let a second
        // tunnel open with its identifier, and outlived its revocation, its user disabled, its sign-out)
        $alive = static function () use ($sess, $hash, $rec, $ip, &$user, &$conn, &$since): ?string {
            if (self::$stop !== '') {
                return self::$stop;
            }
            if (self::revoked($hash)) {
                return 'revoked';
            }
            // (its registration gone: taken for a dead process while it waited on its client; it ends, and its identifier
            // may open the next within REJOIN. Before, read as a revocation: the identifier deleted, and the client's own
            // reconnection with it ended)
            return $sess->heartbeat() ? self::policy($rec, $ip, $user, $conn, $since) : 'lost';
        };
        // what ends it: an end its session was told (an administrator's, a sign-out), and every $every seconds $alive: after its
        // messages, so that a sign-out (which revokes first, then says so) is said as such, not as a revocation. $ready: the
        // streams found readable (null: any may be)
        $beat = microtime(true);
        $over = static function (?array $ready = null, int $every = self::RECHECK) use ($sess, $alive, &$beat): ?string {
            foreach ($sess->read($ready) as $m) {
                if (($m[0] ?? '') === "\x09") {
                    return in_array(substr($m, 1), self::TOLD, true) ? substr($m, 1) : 'killed';
                }
            }
            if (microtime(true) - $beat <= $every && self::$stop === '') {
                return null;
            }
            $beat = microtime(true);
            return $alive();
        };
        // handshake and tunnel accepted: no capability of the client's taken (no consent, service messages, reauthentication)
        $out(($shook ? '' : self::handshakeOk()) . self::packet(self::TUNNEL_RESPONSE, pack('vVvvVV', 0, 0, 0x0003, 0, random_int(1, 0x7FFFFFFF), 0)));
        // the client's name (for the audit), then the redirections this connection forbids
        $pkt = self::next($buf, $read, microtime(true) + self::AUTH_TIME, $over);
        if (!is_array($pkt) || $pkt[0] !== self::TUNNEL_AUTH || strlen($pkt[1]) < 4) {
            $end(is_string($pkt) ? $pkt : 'protocol');
            return;
        }
        $nameLen = unpack('v', $pkt[1], 2)[1];
        $name    = $nameLen >= 2 && $nameLen <= 512 && $nameLen % 2 === 0 && 4 + $nameLen <= strlen($pkt[1])
            ? rtrim(Text::fromUtf16(substr($pkt[1], 4, $nameLen)), "\0") : '';   // (its end, a NUL of two bytes, after decoding)
        $name    = substr((string)preg_replace('/[^\x20-\x7e]/', '?', $name), 0, 64);
        $out(self::packet(self::TUNNEL_AUTH_RESPONSE, pack('VvvVV', 0, 0x0003, 0, self::denyFor(self::strictest($user['id'], (array)$conn)), 0)));
        // the channel: only to the connection's computer and port. Then, once the client closed it, its next ones in the same
        // tunnel, CHANNELS_MAX at most, each one checked as the first (Windows 8.1's client without CredSSP closes its first as
        // soon as it has the computer's certificate, and asks for the next one in the same tunnel at once: before, the tunnel
        // ended with its first channel, and that client never connected)
        $pkt = self::next($buf, $read, microtime(true) + self::CHANNEL_TIME, $over);
        for ($channel = 1;; $channel++) {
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
            if (($why = $alive()) !== null) {              // (all of it again just before the computer is reached)
                $out(self::packet(self::CHANNEL_RESPONSE, pack('Vvv', self::E_RAP_DENIED, 0, 0)));
                $end($why, ['client' => $name]);
                return;
            }
            $addr = Access::resolveTarget($rec['h']);
            // (without Nagle's delay, as the client's own connection: each packet of the tunnel goes at once)
            $sock = $addr === null ? false : @stream_socket_client('tcp://' . (str_contains($addr, ':') ? "[$addr]" : $addr) . ':' . $rec['p'], $en, $es, self::CONNECT_TIME,
                STREAM_CLIENT_CONNECT, stream_context_create(['socket' => ['tcp_nodelay' => true]]));
            if ($sock === false) {
                $out(self::packet(self::CHANNEL_RESPONSE, pack('Vvv', $addr === null ? self::E_RAP_DENIED : self::E_CONNECT_FAILED, 0, 0)));
                $end($addr === null ? 'target_not_allowed' : 'unreachable', ['client' => $name]);
                return;
            }
            stream_set_blocking($sock, false);
            stream_set_read_buffer($sock, 0);
            $sent = microtime(true);
            $out(self::packet(self::CHANNEL_RESPONSE, pack('VvvV', 0, 0x0001, 0, 1)));
            Audit::log('rdg_start', ['conn' => $rec['name'], 'host' => $rec['h'], 'sid' => $sid, 'client' => $name,
                'agent' => substr((string)($ctx['agent'] ?? ''), 0, 160), 'downloaded_from' => $rec['ip']] + ($channel > 1 ? ['channel' => $channel] : []), $rec['n'], true);

            // the relay: the client's data to the computer, the computer's to the client, until one of them ends
            $toTarget = '';
            $reason   = 'client_left';
            for (;;) {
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
                if (($why = $over($r)) !== null) {
                    $out(self::packet(self::CLOSE_CHANNEL, pack('V', self::CONNECTION_ABORTED)));
                    $reason = $why;
                    break;
                }
                if (in_array($in, $r, true)) {
                    $d = @fread($in, 65536);
                    if ($d === false || ($d === '' && feof($in))) {
                        break;                             // the client left
                    }
                    $buf .= $d;
                }
                // the client's packets: data for the computer; its keep-alives (not answered: it answers the gateway's); its close
                // (taken with an offset, the buffer cut once: before, after each one, and a megabyte of keep-alives took seconds)
                for ($at = 0; ($p = self::take($buf, $at)) !== null;) {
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
                        $buf    = (string)substr($buf, $at);   // (its next channel's request may have come with it)
                        break 2;
                    } elseif ($type !== self::KEEPALIVE && $type !== self::CLOSE_CHANNEL_RESPONSE) {
                        $reason = 'protocol';
                        break 2;
                    }
                    if (strlen($toTarget) >= self::BUF_MAX) {
                        break;                             // (the rest when the computer took this)
                    }
                }
                $at > 0 && $buf = (string)substr($buf, $at);
                // (written in the turn it came: a full socket takes nothing and is waited on in the next select)
                if ($toTarget !== '') {
                    $n = @fwrite($sock, $toTarget);
                    if ($n === false) {
                        $out(self::packet(self::CLOSE_CHANNEL, pack('V', 0)));
                        $reason = 'server_closed';
                        break;
                    }
                    $toTarget = (string)substr($toTarget, $n);
                }
                // the computer's bytes: up to 4 packets of DATA_MAX a turn (a short read: all there was), written at once; its end
                // after them, in order
                if (in_array($sock, $r, true)) {
                    [$o, $ended] = ['', false];
                    for ($i = 0; $i < 4; $i++) {
                        $d = @fread($sock, self::DATA_MAX);
                        if ($d === false || ($d === '' && feof($sock))) {
                            $ended = true;
                            break;
                        }
                        if ($d === '') {
                            break;
                        }
                        $bytesOut += strlen($d);
                        $o .= pack('vvVv', self::DATA, 0, 10 + strlen($d), strlen($d));   // (as packet(): its header and length)
                        $o .= $d;
                        if (strlen($d) < self::DATA_MAX) {
                            break;
                        }
                    }
                    if ($ended) {
                        $out($o . self::packet(self::CLOSE_CHANNEL, pack('V', 0)));
                        $reason = 'server_closed';
                        break;
                    }
                    $o !== '' && $out($o);
                }
                $keep();
            }
            if ($reason === 'client_closed' && $toTarget !== '') {
                // what the client sent before its close, still the computer's (2 s at most); before, dropped with the close
                stream_set_blocking($sock, true);
                stream_set_timeout($sock, 2);
                @fwrite($sock, $toTarget);
            }
            @fclose($sock);
            if ($reason !== 'client_closed' || $channel >= self::CHANNELS_MAX) {
                break;
            }
            $pkt = self::next($buf, $read, microtime(true) + self::NEXT_TIME, $over);
            if ($pkt === 'client_left' || $pkt === 'timeout') {
                break;                                 // (it closed its channel, then left: as it closed it)
            }
        }
        $end($reason, ['client' => $name]);
    }

    /**
     * The client's next whole packet [type, body] before $until (its keep-alives skipped), or why there is none: 'client_left',
     * 'timeout', 'protocol', or what $over (see serve) says meanwhile, looked at every CHECK seconds.
     */
    private static function next(string &$buf, callable $read, float $until, callable $over): array|string
    {
        for (;;) {
            for ($at = 0; ($p = self::take($buf, $at)) !== null;) {
                if ($p === false) {
                    return 'protocol';
                }
                if ($p[0] !== self::KEEPALIVE) {
                    $buf = (string)substr($buf, $at);
                    return $p;
                }
            }
            $at > 0 && $buf = (string)substr($buf, $at);
            if (($why = $over(null, self::CHECK)) !== null) {
                return $why;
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
     * that is no packet (a length under its header's, or past 65545: a data packet's largest). With $at: read from there, $at
     * moved past it, $buf left as it is (cut once by the caller).
     */
    public static function take(string &$buf, ?int &$at = null): array|false|null
    {
        $o = $at ?? 0;
        if (strlen($buf) - $o < 8) {
            return null;
        }
        $type = unpack('v', $buf, $o)[1];
        $len  = unpack('V', $buf, $o + 4)[1];
        if ($len < 8 || $len > 65545) {
            return false;
        }
        if (strlen($buf) - $o < $len) {
            return null;
        }
        $body = (string)substr($buf, $o + 8, $len - 8);
        if ($at === null) {
            $buf = (string)substr($buf, $len);
        } else {
            $at += $len;
        }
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
