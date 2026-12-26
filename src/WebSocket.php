<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/**
 * WebSocket (RFC 6455) for the optional service (tools/ws-server.php): the opening handshake's answer and the frames. A
 * client's frames come masked (refused otherwise), the server's go unmasked; a message may come in fragments (joined, at
 * most MAX_MESSAGE); control frames (close, ping, pong) are at most 125 bytes and never fragmented.
 */
final class WebSocket
{
    public const TEXT = 1, BINARY = 2, CLOSE = 8, PING = 9, PONG = 10;
    /** The largest message taken: an input message as rdp.php?a=send takes it (4 MB) with its number. */
    public const MAX_MESSAGE = 4194304 + 4;
    // the limits the service has in common with its own HTTPS port (tools/ws-tls.php) or with a session's process (WsDirect)
    public const HEAD_MAX   = 8192;          // bytes of a request's head
    public const HEAD_TIME  = 10;            // seconds for it (on the HTTPS port, its TLS handshake too)
    public const WAITING    = 0.5;           // share of a process's connections that may be open without having said whose they are
    public const TEXT_MAX   = 1024;          // bytes of a text message once the session is open (its input token)
    public const STALL_TAKE = 65536;         // bytes a client that took nothing must take for its time to start again (a trickle does not)
    public const CLOSE_TIME = 5;             // seconds a closing connection has to close its side, once its last bytes went
    public const DRAIN_MAX  = 16 << 20;      // bytes read and dropped from it meanwhile, at most
    private const WRITE_MAX = 1 << 20;       // bytes written at once
    private const OWN_MAX   = 73728;         // a connection's own part (see own()): a native client's data packet, whole
    /** In a session's process: true once the service told it to end (see endOnStop); rdp.php's end then says 'stopped'. */
    public static bool $stopped = false;
    /** In a session's process: true while its end is carried out (rdp.php): told to end then, it goes on ending (see endOnStop). */
    public static bool $ending = false;

    /** Sec-WebSocket-Accept for a client's Sec-WebSocket-Key, or null when the key is none (16 bytes in base64). */
    public static function accept(string $key): ?string
    {
        $raw = base64_decode($key, true);
        return $raw === false || strlen($raw) !== 16 ? null : base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
    }

    /**
     * The head of a request (the first $end bytes of $buf, up to its blank line) without its Cookie, and that one: [head,
     * cookie]. Read with the other headers, copies of it would stay in this process's memory, whose copies the sessions are
     * (see Secret::wipe): the one given here is the only one.
     *
     * @return array{0:string,1:string}
     */
    public static function head(string $buf, int $end): array
    {
        [$head, $cookie] = ['', ''];
        for ($at = 0; $at < $end; $at = $to + 2) {
            $to = (int)strpos($buf, "\r\n", $at);
            if (substr_compare($buf, 'cookie:', $at, 7, true) === 0) {
                $at    += 7 + strspn($buf, " \t", $at + 7);
                $cookie = rtrim(substr($buf, $at, max(0, $to - $at)));
            } else {
                $head .= ($at === 0 ? '' : "\r\n") . substr($buf, $at, $to - $at);
            }
        }
        return [$head, $cookie];
    }

    /**
     * The answer to an opening request ($req: its head, without the blank line) from $peer (as stream_socket_accept gives
     * it: "address:port", "[IPv6]:port"): [the request's details as the web server would give them to rdp.php, 101] or
     * [false, an HTTP refusal]: 400 for what is not a WebSocket opening, 403 for a page of another site (its Origin is not
     * the scheme and Host the browser asked for).
     *
     * @return array{0:array<string,string>|false,1:string}
     */
    public static function handshake(string $req, string $peer): array
    {
        $lines = explode("\r\n", $req);
        if (!preg_match('~^GET (/\S*) HTTP/1\.1$~D', (string)array_shift($lines), $m)) {
            return [false, "HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Length: 0\r\n\r\n"];
        }
        $hdr = [];
        foreach ($lines as $l) {
            if (str_contains($l, ':')) {
                [$k, $v] = explode(':', $l, 2);
                $hdr[strtolower(trim($k))] = trim($v);
            }
        }
        $accept = self::accept((string)($hdr['sec-websocket-key'] ?? ''));
        if ($accept === null || !str_contains(strtolower((string)($hdr['upgrade'] ?? '')), 'websocket')
            || !str_contains(strtolower((string)($hdr['connection'] ?? '')), 'upgrade') || ($hdr['sec-websocket-version'] ?? '') !== '13') {
            return [false, "HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Length: 0\r\n\r\n"];
        }
        $server = self::server($hdr, (string)(parse_url($m[1], PHP_URL_PATH) ?: '/'), $peer);
        $own    = (($server['HTTPS'] ?? '') === 'on' ? 'https://' : 'http://') . strtolower((string)($hdr['host'] ?? ''));
        if (($hdr['host'] ?? '') === '' || strtolower((string)($hdr['origin'] ?? '')) !== $own) {
            return [false, "HTTP/1.1 403 Forbidden\r\nConnection: close\r\nContent-Length: 0\r\n\r\n"];
        }
        return [$server, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: $accept\r\n\r\n"];
    }

    /**
     * The details of an opening request (its headers by lower-case name, its path, its peer) as the web server in front of
     * the service would have given them to rdp.php. From this machine (the proxy rule): the client's address is the last
     * X-Forwarded-For hop (the one the proxy added; those before it go on as X-Forwarded-For, which rdp.php takes as
     * trusted_proxies says) and the scheme its X-Forwarded-Proto; from elsewhere (websocket_listen not on this machine),
     * neither: the peer's own address, and plain HTTP (the service has no TLS).
     *
     * @param array<string,string> $hdr
     * @return array<string,string>
     */
    public static function server(array $hdr, string $path, string $peer): array
    {
        $peer  = preg_match('~^\[(.*)\]:\d+$~', $peer, $pm) ? $pm[1] : (string)preg_replace('~:\d+$~', '', $peer);
        // (X-Forwarded-For and X-Forwarded-Proto only from a proxy that says its secret, once it is asked for: see ProxySecret;
        // without it, from this machine, the connection's own address and plain HTTP)
        $vouch = ProxySecret::vouched((string)($hdr['x-mudesk-proxy'] ?? ''), 'service');
        $fwd   = !$vouch ? [] : array_values(array_filter(array_map('trim', explode(',', (string)($hdr['x-forwarded-for'] ?? ''))), static fn(string $a): bool => $a !== ''));
        $local = in_array($peer, ['127.0.0.1', '::1'], true) && $vouch;
        $addr  = $local && $fwd !== [] ? Http::bareAddr((string)array_pop($fwd)) : $peer;   // (IIS's proxy: "[fe80::1%8]", "192.0.2.1:51000")
        $addr  = Http::clientOf($addr, implode(', ', $fwd));   // (behind another trusted proxy, the client before it)
        // (several proxies that do not agree, the last one saying HTTPS: the browser's own word, its Origin. A web server with a
        // certificate of its own serves such a page over HTTPS)
        $xfp   = (string)($hdr['x-forwarded-proto'] ?? '');
        $https = $local && (Http::protoHttps($xfp)
            || (preg_match('/,\s*https\s*$/iD', $xfp) === 1 && stripos((string)($hdr['origin'] ?? ''), 'https://') === 0));
        $host  = (string)($hdr['host'] ?? '');
        $base  = rtrim(str_replace('\\', '/', dirname($path)), '/');
        return array_filter([
            'REMOTE_ADDR' => $addr, 'HTTPS' => $https ? 'on' : '', 'HTTP_HOST' => $host, 'SERVER_NAME' => (string)preg_replace('~:\d+$~', '', $host),
            'SERVER_PORT' => preg_match('~:(\d+)$~', $host, $m) ? $m[1] : ($https ? '443' : '80'), 'SERVER_ADDR' => '127.0.0.1',
            'HTTP_USER_AGENT' => (string)($hdr['user-agent'] ?? ''), 'HTTP_ACCEPT_LANGUAGE' => (string)($hdr['accept-language'] ?? ''),
            'HTTP_COOKIE' => (string)($hdr['cookie'] ?? ''), 'HTTP_X_FORWARDED_FOR' => implode(', ', $fwd), 'HTTP_ORIGIN' => (string)($hdr['origin'] ?? ''),
            'SCRIPT_NAME' => "$base/rdp.php", 'REQUEST_URI' => "$base/rdp.php?a=stream",
        ], static fn(string $v): bool => $v !== '');
    }

    /**
     * Whether $cookie (an opening request's Cookie header) names a web session that exists (its file in data/sessions): the
     * service starts a session's PHP only for one (before, the first message of any connection started a PHP, which rdp.php
     * then refused). rdp.php still checks the session itself, its CSRF token and its browser. $https: the request came over
     * HTTPS (its "HTTPS" of server()): then the cookie is the "__Host-" one only (see Auth::cookie). Null when it cannot be
     * told now: ask again.
     */
    public static function hasSession(string $cookie, bool $https = false): ?bool
    {
        $jar = [];                                    // (the first of each name, as PHP takes them)
        foreach (explode(';', $cookie) as $part) {
            [$k, $v] = array_map('trim', explode('=', $part, 2) + [1 => '']);
            $jar[$k] ??= $v;
        }
        $sid = Auth::sessionId($jar, $https);         // (this installation's cookie; over plain HTTP, else the one of the name before)
        if ($sid === '') {
            return false;
        }
        // a signed-in one (before, any session file: the page's first request makes one for anybody, so anybody could have a
        // PHP started for nothing; on Windows each is a PHP of its own)
        $f = Config::dir('sessions') . '/sess_' . $sid;
        // (read, not asked about first: PHP 8.1/8.2 answered is_file() for this long-running process from what it had
        // seen of that file before, and one call less)
        if (($h = @fopen($f, 'rb')) === false) {
            return false;
        }
        // (what it says, its CSRF token, and its name, which is the cookie, not left in this process, whose copies the others'
        // sessions are: read without a buffer, overwritten, and out of what PHP remembers of the paths it opened. Before, the
        // cookie of everyone who had started a session was in each new one)
        stream_set_read_buffer($h, 0);
        $says = static function () use ($h): bool {
            // (its user is among the first it says. The rest, which a user can make large, only when it is not there: all of it
            // read and overwritten at each connection, 50 of them would hold the service for a second)
            foreach ([Secret::SAID_MAX, 1 << 20] as $most) {
                $data = (string)@stream_get_contents($h, $most, 0);
                $all  = strlen($data) < $most;
                $in   = self::signedIn($data);
                Secret::wipe($data, Secret::SAID_MAX);
                if ($in || $all) {
                    break;
                }
            }
            return $in;
        };
        $in = $says();
        if (!$in) {
            // (null: not to be told now, another request of its user's has it: PHP locks it meanwhile, and Windows then refuses
            // to read it, and one being written is empty for a moment. Before, that was no session, and its page went over HTTP)
            $free = flock($h, LOCK_SH | LOCK_NB, $held);
            $in   = $free || !$held ? $says() : null;
        }
        fclose($h);
        clearstatcache(true, $f);
        Secret::wipe($f);
        return $in;
    }

    /**
     * Whether a PHP session's data (PHP's own format: each name, "|" and its serialized value) has a user signed in: its
     * "uid". Read value by value (never unserialized), so that text inside another value (a name typed at the sign-in) cannot
     * pass for one; anything not of the kinds a session of this application holds (an object) ends the reading: no.
     */
    public static function signedIn(string $data): bool
    {
        for ($p = 0, $n = strlen($data); $p < $n;) {
            $bar = strpos($data, '|', $p);
            if ($bar === false) {
                return false;
            }
            if (substr($data, $p, $bar - $p) === 'uid') {
                return (bool)preg_match('/\Gs:(\d{1,2}):"[0-9a-z]{8,64}";/', $data, $m, 0, $bar + 1) && strlen($m[0]) === (int)$m[1] + strlen($m[1]) + 6;
            }
            $p = self::skipValue($data, $bar + 1, 0);
            if ($p === null) {
                return false;
            }
        }
        return false;
    }

    /** Where the serialized value at $p of $d ends (null: not one of null, bool, int, float, string or array, or cut short). */
    private static function skipValue(string $d, int $p, int $depth): ?int
    {
        $t = $d[$p] ?? '';
        if ($depth > 16) {
            return null;
        }
        if ($t === 'N') {
            return ($d[$p + 1] ?? '') === ';' ? $p + 2 : null;
        }
        if ($t === 'b' || $t === 'i' || $t === 'd') {
            return preg_match('/\G[bid]:[-+0-9.eEINFA]{1,40};/', $d, $m, 0, $p) ? $p + strlen($m[0]) : null;
        }
        if ($t === 's') {
            if (!preg_match('/\Gs:(\d{1,9}):"/', $d, $m, 0, $p)) {
                return null;
            }
            $end = $p + strlen($m[0]) + (int)$m[1];
            return substr($d, $end, 2) === '";' ? $end + 2 : null;
        }
        if ($t === 'a') {
            if (!preg_match('/\Ga:(\d{1,6}):\{/', $d, $m, 0, $p)) {
                return null;
            }
            $p += strlen($m[0]);
            for ($i = 0, $k = 2 * (int)$m[1]; $i < $k && $p !== null; $i++) {
                $p = self::skipValue($d, $p, $depth + 1);
            }
            return $p !== null && ($d[$p] ?? '') === '}' ? $p + 1 : null;
        }
        return null;
    }

    /**
     * The memory_limit of the service's sessions: the service's own (php -d memory_limit=... starts it), or, when it has
     * none (PHP's command line has none by default), the Docker image's 256M, as a session has over HTTP.
     */
    public static function sessionMemory(string $own): string
    {
        return in_array(trim($own), ['', '-1'], true) ? '256M' : trim($own);
    }

    /**
     * The bytes the connections of a process may hold at once (the service's, tools/ws-server.php, and the gateway's HTTPS
     * port's, tools/ws-tls.php) for a memory_limit $limit (as php.ini writes it) of which $used is taken: a third of what it
     * leaves (the copies made as the bytes move need the rest), 8 MB at least; no limit: 1 GB.
     */
    public static function buffers(string $limit, int $used): int
    {
        $n = Config::bytes($limit);
        return $n === 0 ? 1 << 30 : max(8 << 20, intdiv($n - $used - (16 << 20), 3));
    }

    /**
     * A program started with $spec (proc_open's) that holds none of this process's sockets and files, or false. PHP marks none
     * of them to be closed when a program starts (only its own ends of proc_open's pipes): so that it does not hold the
     * others' browsers and the listening port (a browser that left not let go, a service started again unable to listen), each
     * of them is /dev/null in it (one handle for all, put at those numbers by proc_open). Before, a shell closed them, but
     * Debian's sh cannot name a descriptor past 9: with a few connections open, none started at all. (They are listed in
     * /proc/self/fd; macOS has no /proc: in /dev/fd. Before, none was found there. Windows gives a program no socket unasked)
     */
    public static function startBare(array $cmd, array $spec, ?array &$pipes): mixed
    {
        $null = PHP_OS_FAMILY === 'Windows' ? null : fopen('/dev/null', 'r');
        $fds  = is_dir('/proc/self/fd') ? '/proc/self/fd' : '/dev/fd';
        clearstatcache();
        foreach ($null === null ? [] : (scandir($fds) ?: []) as $n) {
            // (a pipe, by its kind: left, see above; not PHP's ctype, an extension a server may lack: no session started)
            if ((int)$n > 2 && ((int)(@stat("$fds/$n")['mode'] ?? 0) & 0170000) !== 0010000) {
                $spec[(int)$n] = $null;
            }
        }
        $proc = proc_open($cmd, $spec, $pipes);
        is_resource($null) && fclose($null);
        return $proc;
    }

    /**
     * The bytes each connection of a process of $max may hold whatever the others do, past the $buffers (see buffers()) all of
     * them share: 72 KB, less where they would come to more than half as much again. Before, those whose client or browser took
     * nothing (of sessions running, ended or replaced by another) could fill what all share, and no other was read meanwhile.
     */
    public static function own(int $buffers, int $max): int
    {
        return min(self::OWN_MAX, intdiv($buffers, 2 * $max));
    }

    /**
     * $b written to $to, a connection or a pipe that does not wait, as it takes it (what a session sends its browser, a tunnel
     * its client). Each time it takes nothing it is waited for, a second at most, then $waiting is asked, given the bytes it
     * took so far: false gives up, and $b is left with those it did not take ('' once it took them all). False too once $to
     * is gone; nothing more may go to it then (a frame may be cut).
     *
     * @param resource            $to
     * @param \Closure(int): bool $waiting
     */
    public static function write(mixed $to, string &$b, \Closure $waiting): bool
    {
        for ($at = 0, $len = strlen($b); $at < $len; $at += $n) {
            $n = @fwrite($to, $at === 0 && $len <= self::WRITE_MAX ? $b : substr($b, $at, self::WRITE_MAX));
            if ($n === false || ($n === 0 && feof($to))) {
                return false;
            }
            if ($n === 0) {
                $r = $e = null;
                $w = [$to];
                @stream_select($r, $w, $e, 1) === false && usleep(50000);
                if (!$waiting($at)) {
                    $b = substr($b, $at);
                    return false;
                }
            }
        }
        $b = '';
        return true;
    }

    /**
     * A client took $n bytes more of what waits for it ($all: all of them): its time ($since, when it began; $took, what it
     * took since) begins again at STALL_TAKE bytes, or with nothing left. Any byte did before, and a client that took one now
     * and then held its connection, and the session or tunnel behind it, for ever.
     */
    public static function took(int $n, bool $all, float $now, ?float &$since, int &$took): void
    {
        $took += $n;
        if ($all || $took >= self::STALL_TAKE) {
            [$since, $took] = [$now, 0];
        }
    }

    /**
     * In a session's process of the service (a copy of it, or tools/ws-session.php), before rdp.php: told to end by the
     * service (SIGTERM: its browser left and it did not end, or the service stops; SIGINT and SIGUSR1 as well; on Windows
     * Ctrl+Break, sent by the spawner), it ends as a session that fails does, through rdp.php's own end: audited, its files
     * removed, its recording closed. Once: told again, or first, while it ends, it goes on ending (rdp.php ends the process
     * then). Before, the signal ended it at once, with none of that (its registration and its files stayed until taken for
     * stale, and its end was never audited).
     */
    public static function endOnStop(): void
    {
        $end = static function (): void {
            if (!self::$stopped) {
                self::$stopped = true;
                self::$ending || exit(0);             // (its shutdown functions run: rdp.php's end)
            }
        };
        if (function_exists('pcntl_signal') && function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT, SIGUSR1] as $sig) {
                pcntl_signal($sig, $end);
            }
        } elseif (function_exists('sapi_windows_set_ctrl_handler')) {
            @sapi_windows_set_ctrl_handler(static function (int $event) use ($end): void {
                $event === PHP_WINDOWS_EVENT_CTRL_BREAK && $end();
            });
        }
    }

    /**
     * (Linux) This computer's memory, or its group's when that has a limit (a container's or a systemd service's): [total,
     * available] in bytes, the page cache that can be given back counted as available; null where it cannot be read. The
     * group's from cgroup v2 or, on older hosts, v1 (before, v1 was not read: a container's limit there was not seen).
     * $root: where /proc and /sys are (a copy of them, for the tests).
     *
     * @return array{0: int, 1: int}|null
     */
    public static function memory(string $root = ''): ?array
    {
        static $groups = [];
        $m  = (string)@file_get_contents("$root/proc/meminfo");
        $kb = static fn(string $k): ?int => preg_match('/^' . $k . ':\s+(\d+) kB/m', $m, $x) ? (int)$x[1] * 1024 : null;
        // (a kernel before 3.14, or WSL 1, says no MemAvailable: what is free and the caches, as it was counted before it)
        [$total, $free] = [$kb('MemTotal'), $kb('MemAvailable') ?? (($f = $kb('MemFree')) !== null ? $f + (int)$kb('Buffers') + (int)$kb('Cached') : null)];
        if ($total === null || $free === null) {
            return null;
        }
        // its own group (cgroup v2: in a container, its root; for a service, its own folder; v1: the memory controller's
        // folder, its own when it can be seen, else the root, a container's own), found once
        if (!isset($groups[$root])) {
            $cg  = "$root/sys/fs/cgroup";
            $own = (string)@file_get_contents("$root/proc/self/cgroup");
            $groups[$root] = [$cg, false];
            if (preg_match('~^0::(/[^\n]*)$~m', $own, $g) && !str_contains($g[1], '..') && is_file("$cg$g[1]/memory.max")) {
                $groups[$root] = [rtrim("$cg$g[1]", '/'), false];
            } elseif (!is_file("$cg/memory.max") && is_file("$cg/memory/memory.limit_in_bytes")) {
                $groups[$root] = ["$cg/memory", true];
                if (preg_match('~^\d+:(?:[^:\n]*,)?memory(?:,[^:\n]*)?:(/[^\n]*)$~m', $own, $g) && !str_contains($g[1], '..')
                    && is_file("$cg/memory$g[1]/memory.limit_in_bytes")) {
                    $groups[$root] = [rtrim("$cg/memory$g[1]", '/'), true];
                }
            }
        }
        [$dir, $v1] = $groups[$root];
        $max = trim((string)@file_get_contents($dir . ($v1 ? '/memory.limit_in_bytes' : '/memory.max')));   // (v2 without a limit: "max")
        $cur = trim((string)@file_get_contents($dir . ($v1 ? '/memory.usage_in_bytes' : '/memory.current')));
        if (preg_match('/^\d{1,19}$/D', $max) && preg_match('/^\d+$/D', $cur)) {
            preg_match($v1 ? '/^total_inactive_file (\d+)$/m' : '/^inactive_file (\d+)$/m', (string)@file_get_contents("$dir/memory.stat"), $cache);
            [$total, $free] = [min($total, (int)$max), min($free, (int)$max - (int)$cur + (int)($cache[1] ?? 0))];
        }
        return [$total, $free];
    }

    /**
     * A session's request given to rdp.php as the web server would give it: $server (what handshake() found, with the
     * page's CSRF token) as the request's details, POST, $body as its body, its cookies; the browser leaving is said by
     * $in closing (Http::aborted). Only those details: what the command line's environment holds of the same names (a
     * variable named HTTP_X_FORWARDED_FOR, say) is not taken.
     *
     * @param array<string,mixed> $server
     * @param resource $in
     */
    public static function asRequest(array $server, string $body, mixed $in): void
    {
        $keep = ['REMOTE_ADDR', 'HTTPS', 'HTTP_HOST', 'SERVER_NAME', 'SERVER_PORT', 'SERVER_ADDR', 'HTTP_USER_AGENT', 'HTTP_ACCEPT_LANGUAGE', 'HTTP_COOKIE',
                 'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED_PROTO', 'HTTP_X_CSRF', 'HTTP_ORIGIN', 'SCRIPT_NAME', 'REQUEST_URI'];
        foreach (array_keys($_SERVER) as $k) {
            if (str_starts_with((string)$k, 'HTTP_') || in_array($k, $keep, true)) {
                unset($_SERVER[$k]);
            }
        }
        foreach ($keep as $k) {
            if (is_string($server[$k] ?? null)) {
                $_SERVER[$k] = $server[$k];
            }
        }
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['CONTENT_TYPE']   = 'application/json';
        $_SERVER['CONTENT_LENGTH'] = (string)strlen($body);
        [$_GET, $_POST, $_COOKIE] = [['a' => 'stream'], [], []];
        // (a name said twice: the first one, as PHP takes them for the web server's requests. Before, the last: a cookie a
        // sibling site planted after the page's own one was taken here, and not there)
        foreach (explode(';', (string)($_SERVER['HTTP_COOKIE'] ?? '')) as $pair) {
            [$k, $v] = array_map('trim', explode('=', $pair, 2)) + ['', ''];
            if ($k !== '') {
                $_COOKIE[$k] ??= urldecode($v);
            }
        }
        Http::$serviceBody = $body;
        stream_set_blocking($in, false);
        Http::$serviceIn = $in;
        $sid = Auth::sessionId($_COOKIE);             // (as the page's own requests take it: over HTTPS the "__Host-" one only)
        if ($sid !== '') {
            session_id($sid);                         // (the PHP session of the page that opened it: Auth::start takes it)
        }
    }

    /**
     * The answer to a client's close frame of payload $data (RFC 6455 5.5.1, 7.4): its code again, none for none; 1002 for a
     * payload of one byte or a code a client may not send (1005, 1006 and 1015 are never sent, the rest are not assigned),
     * 1007 for a reason that is no UTF-8 (never sent back). Before, its first two bytes went back as they came.
     */
    public static function closeAnswer(string $data): string
    {
        if ($data === '') {
            return self::frame(self::CLOSE, '');
        }
        $code = strlen($data) >= 2 ? unpack('n', $data)[1] : 0;
        $ok   = ($code >= 1000 && $code <= 1003) || ($code >= 1007 && $code <= 1014) || ($code >= 3000 && $code <= 4999);
        return self::frame(self::CLOSE, pack('n', !$ok ? 1002 : (preg_match('//u', (string)substr($data, 2)) !== 1 ? 1007 : $code)));
    }

    /** A server's frame: final, unmasked. */
    public static function frame(int $opcode, string $payload): string
    {
        $n = strlen($payload);
        return chr(0x80 | $opcode) . ($n < 126 ? chr($n) : ($n < 65536 ? chr(126) . pack('n', $n) : chr(127) . pack('J', $n))) . $payload;
    }

    /**
     * The whole frames at the start of $buf (taken out of it), as [[opcode, payload], ...]: messages (their fragments joined
     * in $frag meanwhile) and control frames, in their order. Throws on what a client may not send: an unmasked frame, a
     * reserved bit, an unknown opcode, a control frame fragmented or over 125 bytes, a message over MAX_MESSAGE, a
     * continuation with no message begun, or a new message before the last one ended.
     *
     * @param ?array{0:int,1:string,2:int} $frag the message whose fragments are being joined (and times it grew: see Secret::append)
     * @param int $max the largest message taken (MAX_MESSAGE; less before a session is open, whose request is small)
     * @param int $frames frames read at most (the rest left in $buf for the next call)
     * @param bool $toText none read past the first text message (a page's request: what follows it is its session's own); and
     *        no copy of what it says left behind (see Secret::wipe)
     * @param ?bool $more set: whether it stopped there with bytes left to read now (not a frame still to come whole)
     * @return list<array{0:int,1:string}>
     */
    public static function read(string &$buf, ?array &$frag, int $max = self::MAX_MESSAGE, int $frames = PHP_INT_MAX, bool $toText = false, ?bool &$more = null): array
    {
        // (walked with an offset, the buffer cut once at the end: before, what was left of it was copied after every frame,
        // and a megabyte of empty frames took seconds)
        $out  = [];
        $len  = strlen($buf);
        $more = $len >= 2;
        try {
            for ($at = 0, $n = 0; $more && $n++ < $frames;) {
                $at = self::frameAt($buf, $at, $len, $frag, $max, $out, $toText);
                if ($at < 0) {
                    [$at, $more] = [-$at - 1, false];         // (the rest of the frame still to come)
                    break;
                }
                $more = $len - $at >= 2;
                if ($toText && $out !== [] && $out[array_key_last($out)][0] === self::TEXT) {
                    break;
                }
            }
        } finally {
            $buf = isset($at) && $at > 0 ? (string)substr($buf, $at) : $buf;
        }
        return $out;
    }

    /**
     * One frame of $buf at $at (see read()): where the next one starts, or -($at + 1) when this one is not all there yet.
     *
     * @param ?array{0:int,1:string,2:int} $frag
     * @param list<array{0:int,1:string}> $out
     */
    private static function frameAt(string $buf, int $at, int $len, ?array &$frag, int $max, array &$out, bool $once): int
    {
        [$b0, $b1] = [ord($buf[$at]), ord($buf[$at + 1])];
        $fin = ($b0 & 0x80) !== 0;
        $op  = $b0 & 0x0F;
        if ($b0 & 0x70) {
            throw new \RuntimeException('WebSocket: reserved bits set');
        }
        if (!($b1 & 0x80)) {
            throw new \RuntimeException('WebSocket: unmasked client frame');
        }
        if (!in_array($op, [0, self::TEXT, self::BINARY, self::CLOSE, self::PING, self::PONG], true)) {
            throw new \RuntimeException("WebSocket: opcode $op");
        }
        $n = $b1 & 0x7F;
        $p = 2;
        if ($n === 126) {
            if ($len - $at < 4) {
                return -$at - 1;
            }
            [$n, $p] = [unpack('n', $buf, $at + 2)[1], 4];
        } elseif ($n === 127) {
            if ($len - $at < 10) {
                return -$at - 1;
            }
            [$n, $p] = [unpack('J', $buf, $at + 2)[1], 10];
        }
        if ($op >= 8 && ($n > 125 || !$fin)) {
            throw new \RuntimeException('WebSocket: control frame fragmented or too long');
        }
        if ($n < 0 || $n > $max || ($op === 0 && $frag !== null && strlen($frag[1]) + $n > $max)) {
            throw new \RuntimeException('WebSocket: message too large');
        }
        if ($len - $at < $p + 4 + $n) {
            return -$at - 1;                              // (the rest of the frame still to come)
        }
        $mask = substr($buf, $at + $p, 4);
        $said = (string)substr($buf, $at + $p + 4, $n);
        $data = $said ^ substr(str_repeat($mask, intdiv($n + 3, 4)), 0, $n);
        $once && Secret::wipe($said, Secret::SAID_MAX);
        $next = $at + $p + 4 + $n;
        if ($op >= 8) {
            $out[] = [$op, $data];
        } elseif ($op === 0) {
            if ($frag === null) {
                throw new \RuntimeException('WebSocket: continuation with no message begun');
            }
            if ($once) {
                Secret::append($frag[1], $data, Secret::SAID_MAX, $frag[2]);
            } else {
                $frag[1] .= $data;
            }
            if ($fin) {
                $out[] = [$frag[0], $frag[1]];
                $frag  = null;
            }
        } elseif ($frag !== null) {
            throw new \RuntimeException('WebSocket: a new message before the last one ended');
        } elseif ($fin) {
            $out[] = [$op, $data];
        } else {
            $frag = [$op, $data, 0];
        }
        return $next;
    }
}
