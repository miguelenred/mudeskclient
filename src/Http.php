<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

final class Http
{
    /** json_encode flags of every answer. */
    public const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * Browser features the pages never use, denied to them and to anything in them (the camera, microphone, clipboard,
     * full screen, the screens and passkeys, which they use, are left as the browser has them).
     */
    public const PERMISSIONS = 'accelerometer=(), bluetooth=(), browsing-topics=(), geolocation=(), gyroscope=(), hid=(), magnetometer=(), '
        . 'midi=(), payment=(), serial=(), usb=(), xr-spatial-tracking=()';

    public static function clientIp(): string
    {
        return self::clientOf((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), self::fromProxy() ? (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '') : '');
    }

    /**
     * The client of a request that came from $remote with X-Forwarded-For $xff, as clientIp() says it (the WebSocket service
     * and its gateway for native clients say it the same way: before, the gateway took the last address of the header, and
     * behind a trusted proxy in front every native client was that proxy).
     */
    public static function clientOf(string $remote, string $xff): string
    {
        $ip      = $remote !== '' ? $remote : '0.0.0.0';
        $proxies = (array)Config::get('trusted_proxies');
        if (in_array(self::canon($ip), $proxies, true) && trim($xff) !== '') {
            // each proxy appends the address it saw: the client is the right-most one that is not a trusted proxy
            // (what is further left was sent by the client itself)
            foreach (array_reverse(explode(',', $xff)) as $fwd) {
                $fwd = self::bareAddr($fwd);
                if (Access::pton($fwd) === false) {
                    break;
                }
                $ip = $fwd;
                if (!in_array(self::canon($fwd), $proxies, true)) {
                    break;
                }
            }
        }
        return $ip;
    }

    /**
     * An address as a proxy may write it in X-Forwarded-For, the address alone: "[2001:db8::1]:51000" and "192.0.2.1:51000"
     * (IIS's proxy, ARR, adds the client's port unless told not to), "[fe80::1%8]" (ARR's IPv6, in brackets even without a
     * port, with its zone), "fe80::1%8". Anything else as it came (the caller checks that it is an address). Before, those
     * were no address: the client of a connection through ARR was audited as 0.0.0.0.
     */
    public static function bareAddr(string $a): string
    {
        $a = trim($a);
        if (preg_match('/^\[([0-9A-Fa-f:.]{2,45})(?:%[0-9A-Za-z._-]{1,32})?\](?::\d{1,5})?$/D', $a, $m)
            || preg_match('/^((?:\d{1,3}\.){3}\d{1,3}):\d{1,5}$/D', $a, $m)
            || preg_match('/^([0-9A-Fa-f:.]{2,45})%[0-9A-Za-z._-]{1,32}$/D', $a, $m)) {
            return $m[1];
        }
        return $a;
    }

    /** Short description of a browser from its User-Agent, e.g. "Chrome 140 · Windows" ('' when nothing is recognised). */
    public static function browser(string $ua): string
    {
        $name = '';
        foreach (['Edge' => 'Edg(?:A|iOS)?', 'Opera' => 'OPR', 'Samsung Internet' => 'SamsungBrowser', 'Firefox' => 'Firefox|FxiOS',
                  'Chrome' => 'CriOS|Chrome', 'Safari' => 'Version(?=/[\d.]+ (?:Mobile/\S+ )?Safari)'] as $b => $re) {
            if (preg_match("~(?:$re)/(\d+)~", $ua, $m)) {
                $name = "$b $m[1]";
                break;
            }
        }
        $os = match (true) {
            str_contains($ua, 'Windows')  => 'Windows',
            str_contains($ua, 'Android')  => 'Android',
            str_contains($ua, 'iPhone')   => 'iPhone',
            str_contains($ua, 'iPad')     => 'iPad',
            str_contains($ua, 'CrOS')     => 'ChromeOS',
            str_contains($ua, 'Mac OS X') => 'macOS',
            str_contains($ua, 'Linux')    => 'Linux',
            default                       => '',
        };
        return implode(' · ', array_filter([$name, $os]));
    }

    public static function isHttps(): bool
    {
        return ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off'
            || (self::fromProxy() && self::protoHttps((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
    }

    /**
     * Whether an X-Forwarded-Proto says HTTPS: every proxy that added to it ("https, https"), as clientOf() reads theirs.
     * Before, the page took a list as plain HTTP and the WebSocket service its last value: "http, https" was HTTPS to it only
     * (and refused: the page's address, its Origin, was not. One that is, see WebSocket::server).
     */
    public static function protoHttps(string $xfp): bool
    {
        return preg_match('/^\s*https\s*(,\s*https\s*)*$/iD', $xfp) === 1;
    }

    /**
     * A reverse proxy on this same machine not listed in trusted_proxies: the request comes from this machine with an
     * X-Forwarded-For. Then every client counts as this machine (its locks and allowed addresses shared, HTTPS not required):
     * said to administrators in the panel, always (before, only by the first run's checks).
     */
    public static function undeclaredProxy(): bool
    {
        $from = self::canon($_SERVER['REMOTE_ADDR'] ?? '');
        return in_array($from, ['127.0.0.1', '::1'], true) && !empty($_SERVER['HTTP_X_FORWARDED_FOR']) && !self::fromProxy();
    }

    /**
     * Whether the request came from a trusted proxy: its address (compared as an address, however it is written) and, when it
     * is asked for, its text (ProxySecret): looked at once a request, which asks this often and must not be HTTPS at its
     * start and plain HTTP at its end.
     */
    private static function fromProxy(): bool
    {
        static $of = null, $vouched = false;
        $ip = self::canon($_SERVER['REMOTE_ADDR'] ?? '');
        if (!in_array($ip, (array)Config::get('trusted_proxies'), true)) {
            return false;
        }
        // (who sent it that request: the last address of its X-Forwarded-For, the one it saw itself; those before are what
        // it was told, anybody's word)
        $from = self::canon(self::bareAddr((string)substr((string)strrchr(',' . ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''), ','), 1)));
        $now  = [$_SERVER['REQUEST_TIME_FLOAT'] ?? null, $ip, (string)($_SERVER['HTTP_X_MUDESK_PROXY'] ?? ''), Config::get('proxy_secret'), $from];
        if ($now[0] === null || $now !== $of) {
            [$of, $vouched] = [$now, ProxySecret::vouched($now[2], $ip, !in_array($from, (array)Config::get('trusted_proxies'), true))];
        }
        return $vouched;
    }

    /**
     * Whether it came from a proxy of trusted_proxies that does not say its text, once it is asked for (ProxySecret): all its
     * clients count as that proxy, and what it says of HTTPS is not believed. Said to administrators in the panel, or by the
     * page that asks for HTTPS.
     */
    public static function unvouchedProxy(): bool
    {
        return in_array(self::canon($_SERVER['REMOTE_ADDR'] ?? ''), (array)Config::get('trusted_proxies'), true) && !self::fromProxy()
            && (!empty($_SERVER['HTTP_X_FORWARDED_FOR']) || !empty($_SERVER['HTTP_X_FORWARDED_PROTO']));
    }

    /**
     * The names (with their port) this page may have been asked for by: the request's Host, as it came, and, behind one of
     * trusted_proxies that says one, its X-Forwarded-Host (the first of a list: what the first proxy was asked for).
     *
     * @return list<string>
     */
    private static function hosts(): array
    {
        $fwd = self::fromProxy() ? self::hostPort(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? ''), 2)[0])) : null;
        return [(string)($_SERVER['HTTP_HOST'] ?? ''), ...($fwd === null ? [] : [$fwd[0] . ($fwd[1] !== null && $fwd[1] !== (self::isHttps() ? 443 : 80) ? ":$fwd[1]" : '')])];
    }

    /**
     * The one of hosts() in the browser's address: the Host, unless the browser says that it is at the other ($from, else its
     * Origin, which comes with every request the page makes, not with a page it opens): a proxy may ask for the page by a name
     * of its own, or say another name of the site's there. As with any Host, whoever asks may have said all of them: it
     * proves nothing. (Before 1.6.0 was released, X-Forwarded-Host always: behind a proxy that passes the Host on and says
     * another name there, passkeys and OpenID Connect no longer worked.)
     */
    public static function host(?string $from = null): string
    {
        $hosts = self::hosts();
        $of    = self::origin($from ?? (string)($_SERVER['HTTP_ORIGIN'] ?? ''));
        foreach ($of === null ? [] : $hosts as $h) {
            if (self::origin("$of[0]://$h") === $of) {
                return $h;
            }
        }
        return $hosts[0];
    }

    /** host() as its name and its port (hostPort): null when it is none. */
    public static function at(): ?array
    {
        return self::hostPort(self::host());
    }

    /**
     * An origin as a browser says it ("https://name", "https://name:port"), as [its scheme, its name, its port, the scheme's
     * when it says none]; null when it is none.
     *
     * @return ?array{0: string, 1: string, 2: int}
     */
    public static function origin(string $url): ?array
    {
        $hp = preg_match('~^(https?)://(.+)$~iD', $url, $m) ? self::hostPort($m[2]) : null;
        return $hp === null ? null : [$s = strtolower($m[1]), $hp[0], $hp[1] ?? ($s === 'https' ? 443 : 80)];
    }

    /**
     * $at, a host as an address gives it ("name", "name:port", "[v6]", "[v6]:port"), as [its name or its bracketed address,
     * in lower case, its port or null]; null when it is none: a name's labels of 1 to 63 letters, digits and hyphens (not at
     * their ends), a dot after the last as typed, 253 characters at most; an IPv6 address PHP takes as one; one port, 1 to
     * 65535. (Before 1.6.0 was released, "host:443:443" gave "host:443", and "a..b" or "[::::]" were taken.)
     *
     * @return ?array{0: string, 1: ?int}
     */
    public static function hostPort(string $at): ?array
    {
        $at = strtolower($at);
        if (strlen($at) > 261 || !preg_match('/^((?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.?|\[[0-9a-f:.]{2,45}\])(?::([1-9]\d{0,4}))?$/D', $at, $m)
            || ($m[1][0] === '[' ? filter_var(substr($m[1], 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false : strlen(rtrim($m[1], '.')) > 253)
            || (int)($m[2] ?? 1) > 65535) {
            return null;
        }
        return [$m[1], isset($m[2]) ? (int)$m[2] : null];
    }

    /** An IP address as PHP writes it (IPv6 in lower case and shortened); anything else as it is. */
    public static function canon(string $ip): string
    {
        $b = Access::pton($ip);
        return $b === false ? $ip : (string)inet_ntop($b);
    }

    /**
     * The pages' policy: their own scripts, styles and requests only; images, frames and media from blob: too. With the
     * gateway for native clients on, also the address its .rdp files give (RdGateway::address: gateway_url's or public_url's,
     * else this page's own, any of hosts(), its request says no Origin; with gateway_tls's port; checked there to be a name or
     * an address, with its port), where the page checks that its path reaches the WebSocket service (app.js probeRdg). 'self' is this page's own host and port
     * only: before, the page opened by another name (on the local network, say) was refused that check by its own policy,
     * and said the path did not reach the service. (An IPv6 address cannot be written in a policy: left out, and the page
     * does not check it, probeRdg.)
     */
    public static function csp(): string
    {
        try {
            $rdg = Settings::get('rdg_enabled') && Config::get('websocket') !== false
                ? array_unique(array_map(static fn(string $h): string => (string)RdGateway::address($h)[0], self::hosts())) : [];
        } catch (\Throwable) {
            $rdg = [];                           // (the settings could not be read: this page's own requests only, as before)
        }
        $connect = "'self'" . implode('', array_map(static fn(string $h): string => " wss://$h", preg_grep('/^[a-z0-9.-]+(?::[0-9]{1,5})?$/D', $rdg)));
        return "default-src 'self'; img-src 'self' data: blob:; media-src 'self' blob:; style-src 'self'; script-src 'self'; connect-src $connect; "
            . "frame-src 'self' blob:; frame-ancestors 'none'; base-uri 'none'; form-action 'self'";
    }

    /** Common headers, HTTPS enforcement and client allow-list. Call first in every entry point. */
    public static function guard(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('X-Frame-Options: DENY');
        header('Permissions-Policy: ' . self::PERMISSIONS);
        header('Cross-Origin-Resource-Policy: same-origin');   // (its answers, files and downloads not taken in by another site)
        // (a window of another site that opened this page, or that it opened, cannot reach it: before, one opened from another
        // site's page could be sent elsewhere by it, as a sign-in look-alike. The page's own windows are of this site)
        header('Cross-Origin-Opener-Policy: same-origin');
        header_remove('X-Powered-By');                         // (which PHP runs: not told, as expose_php off does)
        if (self::isHttps()) {
            header('Strict-Transport-Security: max-age=31536000');
        }
        // a backup being put in place (a few seconds): refused; else a restore that starts now waits for this request to end
        // (Backup::enter: run/requests.lock held shared). Before, a request that came in just before it wrote on into the
        // data put in place (a store saved over the backup's, an audit line signed with the replaced key). Before anything of
        // the data is read: one that had read the settings while they were moved (none: every address allowed) went on with those
        if (!Backup::enter()) {
            self::$serviceIn === null && Backup::repair();   // (one cut off, and this request goes on; never by the WebSocket service)
            Backup::enter() || ErrorPage::send(503, 'restoring');
            Config::folders(Config::dir()) || ErrorPage::send(500, 'data_dir');   // (those Config::load left to the restore)
        }
        header('Content-Security-Policy: ' . self::csp());
        // this computer itself (development) needs no HTTPS, but not a proxy on it: every client would count as local
        $local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) && !self::fromProxy();
        if (Config::get('force_https') && !self::isHttps() && !$local) {
            Audit::refused('access_denied', ['reason' => 'http_not_https', 'uri' => self::uri()]);
            ErrorPage::send(403, self::unvouchedProxy() ? 'proxy_secret' : 'https');
        }
        if (!Access::clientAllowed(self::clientIp())) {
            Audit::refused('access_denied', ['reason' => 'client_ip_not_allowed', 'uri' => self::uri()]);
            ErrorPage::send(403, 'client_ip');
        }
        Exposure::guard();                       // nothing works while the data folder can be read from the web
    }

    /**
     * Fingerprint of the page's scripts and styles in $dir (their names, sizes and dates): it changes with any of them. It goes
     * in their addresses and in the state the page asks for, so that after an update the browser loads the new files and a
     * page still open says that it is old (the version number alone stays the same between builds).
     */
    public static function build(string $dir): string
    {
        static $memo = [];
        if (!isset($memo[$dir])) {
            $parts = [];
            foreach (@scandir($dir) ?: [] as $f) {
                if (preg_match('~\.(js|css)$~', $f)) {
                    $parts[] = $f . ':' . (int)@filesize("$dir/$f") . ':' . (int)@filemtime("$dir/$f");
                }
            }
            $memo[$dir] = substr(md5(implode('|', $parts)), 0, 10);
        }
        return $memo[$dir];
    }

    /** Requested path and action, for the audit log. */
    public static function uri(): string
    {
        return substr((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), 0, 120)
            . (is_string($_GET['a'] ?? null) ? '?a=' . substr($_GET['a'], 0, 20) : '');
    }

    public static function json(array $data, int $code = 200): never
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, self::JSON);
        exit;
    }

    /** Action of the current request (for the audit) and whether failed requests are audited here. */
    public static string $action = '';
    public static bool $auditFailures = true;

    /**
     * A session's request handed over by the WebSocket service (tools/ws-session.php): its body, given instead of php://input,
     * and the service's end of its standard input, which brings the browser's messages (see serviceRead) and whose closing
     * says the browser left (connection_aborted() knows nothing there). Both null: an ordinary web request.
     */
    public static ?string $serviceBody = null;
    /** @var resource|null */
    public static mixed $serviceIn = null;
    /** What came on $serviceIn and was not taken yet: the browser's messages, each [its length, 4 bytes LE][it] (Sessions::read). */
    public static string $serviceInput = '';
    /**
     * The session holds its browser's connection itself (WsDirect): what reads its messages into $serviceInput (the
     * WebSocket frames read there), instead of the service's pipe. Null: the service's pipe.
     */
    public static ?\Closure $serviceReader = null;
    /** $serviceIn ended (the browser left): not read again, nor waited on. */
    public static bool $serviceEnded = false;
    /** When $serviceIn was last read (hrtime): aborted() looks again only 50 ms after (see there). */
    private static int $serviceAt = 0;
    /**
     * Output buffers a session of the WebSocket service keeps under its own (on Windows its frames go to the service through
     * one of them, see tools/ws-session.php): rdp.php empties those above it only. 0: none, as over HTTP.
     */
    public static int $serviceBuffers = 0;

    /**
     * (A session, set by rdp.php) Why it ends without its page asking, or null: asked while its browser does not take what is
     * written to it (see held()), told whether it took any of it since the last time: its registration touched then. Null
     * again once its end was carried out.
     */
    public static ?\Closure $over = null;
    /** Why the session ended while it waited for its browser. */
    public static ?string $ended = null;
    private static int $heldAt = 0;                  // when $over was last asked
    private static array $heldSaw = [];              // ... in which write, and the bytes of it taken then
    private static string $rest = '';                // what was not written when it ended: first with the next

    /**
     * While the browser does not take what is written to it, in a write that began at $since (hrtime), $at bytes of it taken:
     * $over asked once it waited a second, and each second then. False once the session ended: the write is left, what it has
     * not taken kept, the session's end is carried out at once (its computer let go, audited, its registration removed) and
     * then what was kept goes to the browser, before why it ended, for as long as it takes it. Before, a session held in the
     * write looked at nothing: a minute later it was taken for dead, counted in no limit and its files removed, a slow
     * network's too, and no end (an administrator's, a sign-out's) was carried out for as long as its browser took a little
     * now and then.
     */
    public static function held(int $since, int $at): bool
    {
        $now = hrtime(true);
        if (self::$over !== null && self::$ended === null && $now - max($since, self::$heldAt) >= 1000000000) {
            $took          = self::$heldSaw !== [$since, $at];
            self::$heldAt  = $now;
            self::$heldSaw = [$since, $at];
            try {
                self::$ended = (self::$over)($took);
            } catch (\Throwable $e) {                // (called from an output buffer, which nothing may be thrown out of)
                error_log('MuDeskClient: ' . $e);
                self::$ended = 'internal';
            }
        }
        return !self::ending();
    }

    /** Whether the session ended while it waited for its browser and its end is still to be carried out: nothing is written now. */
    public static function ending(): bool
    {
        return self::$over !== null && self::$ended !== null;
    }

    /**
     * $b of a session to its browser, through $to (its connection, or the WebSocket service's) as it takes it, after what was
     * kept. Its end come meanwhile, what is left is kept: no failure. False, and nothing kept: $to is gone, or $still, asked
     * too while it waits, given the bytes taken so far, gives up.
     *
     * @param resource                 $to
     * @param \Closure(int): bool|null $still
     */
    public static function write(mixed $to, string $b, ?\Closure $still = null): bool
    {
        self::$rest .= $b;
        $since       = hrtime(true);
        if (self::ending() || WebSocket::write($to, self::$rest, static fn(int $at): bool => ($still === null || $still($at)) && self::held($since, $at)) || self::ending()) {
            return true;
        }
        self::$rest = '';
        return false;
    }

    /**
     * A session's frames to its browser. Through the WebSocket service at once, as one message (write() there); over HTTP,
     * where PHP itself waits, in pieces of 64 KB, held() looked at between them: those of $first, then $b. A turn's frames come
     * as such pieces already: put together first, to be cut here, each byte was copied twice.
     *
     * @param list<string> $first over HTTP only
     */
    public static function send(string $b, array $first = []): void
    {
        // (one piece and nothing kept, as nearly all of them: there is nothing to look at before it)
        if (self::$serviceIn !== null || ($first === [] && self::$rest === '' && self::$ended === null && strlen($b) <= 65536)) {
            echo $b;
            return;
        }
        $all        = [self::$rest, ...$first, $b];
        self::$rest = '';
        $since      = hrtime(true);
        $taken      = 0;
        foreach ($all as $i => $s) {
            for ($at = 0, $len = strlen($s); $at < $len; $at += 65536, $taken += 65536) {
                if (!self::held($since, $taken)) {
                    self::$rest = substr($s, $at) . implode('', array_slice($all, $i + 1));
                    return;
                }
                echo $len <= 65536 ? $s : substr($s, $at, 65536);
            }
        }
    }

    /**
     * Whether the browser left: the web server says so, or, for the WebSocket service, its standard input closed; or the
     * session ended while it waited for it (ending()).
     */
    public static function aborted(): bool
    {
        if (self::ending()) {
            return true;
        }
        if (self::$serviceIn === null) {
            return connection_aborted() !== 0;
        }
        // (read again only 50 ms after the last read: the session's loop called this after each frame it sent, and each read
        // with nothing there was two system calls. Its input is read as soon as it comes anyway: Sessions::read, on the
        // select's word; the browser leaving makes that input readable, so it is seen in the same turn)
        if (!self::$serviceEnded && hrtime(true) - self::$serviceAt < 50000000) {
            return false;
        }
        return !self::serviceRead();
    }

    /**
     * (The WebSocket service) What came on the session's input so far, added to $serviceInput without waiting; false once it
     * ended. The browser's messages come there, on the connection the session already has. Before, each came on a connection
     * of its own to the session (as an HTTP request brings it), and on Windows every one of those left a port of this
     * computer taken for minutes after it (TIME_WAIT): a few sessions moving the mouse took all of them.
     */
    public static function serviceRead(): bool
    {
        if (self::$serviceEnded || !is_resource(self::$serviceIn)) {
            return !(self::$serviceEnded = true);
        }
        self::$serviceAt = hrtime(true);
        if (self::$serviceReader !== null) {
            return (self::$serviceReader)() || !(self::$serviceEnded = true);
        }
        do {
            $d = @fread(self::$serviceIn, 65536);
            if ($d === false || ($d === '' && feof(self::$serviceIn))) {
                return !(self::$serviceEnded = true);
            }
            self::$serviceInput .= $d;
        } while ($d !== '' && strlen(self::$serviceInput) < 8 << 20);   // (the rest once these were taken: Sessions::read)
        return true;
    }

    /** Answers {"error": key} (plus $more, e.g. why the session closed) and ends the request. */
    public static function fail(string $error, int $code = 400, array $more = []): never
    {
        if (self::$auditFailures) {
            $said = ['action' => self::$action ?: self::uri(), 'error' => $error, 'status' => $code];
            Auth::username() !== null ? Audit::log('request_failed', $said, null, false) : Audit::refused('request_failed', $said);
        }
        self::json(['error' => $error] + $more, $code);
    }

    /** Largest body of a JSON request: the longest is a ZIP's list of 10,000 names (about 2.6 MB at 255 bytes each). */
    public const BODY_MAX = 4 << 20;
    /**
     * Lists and objects ([ and {) a JSON request may have, at most: the page's have a few hundred. Before, any number: 4 MB
     * of "[0]," decoded took some 234 MB, before signing in, on any request that reads its body.
     */
    public const NODES_MAX = 50000;

    /**
     * The body of a JSON request, up to BODY_MAX (413 past it). PHP's post_max_size does not limit php://input: an 8 MB
     * list of zeros, decoded twice by api.php before signing in, took 150 MB and ended the request with a fatal error. Read as
     * long as the request says: PHP 8.1 and 8.2 take the memory of the most asked for at once (4 MB for each request).
     */
    public static function body(): string
    {
        $raw = &self::$raw;
        if ($raw === null && self::$serviceBody !== null) {   // (a session's request handed over by the WebSocket service)
            $raw = strlen(self::$serviceBody) > self::BODY_MAX ? self::fail('too_large', 413) : self::$serviceBody;
        }
        if ($raw === null) {
            $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
            $raw = $len > self::BODY_MAX ? '' : (string)@file_get_contents('php://input', false, null, 0, $len > 0 ? $len : self::BODY_MAX + 1);
            if ($len > self::BODY_MAX || strlen($raw) > self::BODY_MAX) {
                self::fail('too_large', 413);
            }
        }
        return $raw;
    }

    /**
     * The raw body of an upload once it has come, whole or to $most bytes and some more: its stream, at its start, and how many
     * came (less than its Content-Length: cut). For what must not be left half written while the network brings it. PHP keeps
     * the body anyway as it is read (16 KB in memory, the rest in a temporary file), and most of the times all of it before
     * the script begins.
     * @return array{resource, int}
     */
    public static function upload(int $most = PHP_INT_MAX): array
    {
        $in  = fopen('php://input', 'rb');
        $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);         // (0: sent in chunks, unknown)
        fseek($in, 0, SEEK_END);
        for ($n = (int)ftell($in); $n <= $most && ($len === 0 || $n < $len) && ($d = (string)fread($in, 65536)) !== ''; $n += strlen($d));
        rewind($in);
        return [$in, $n];
    }

    /**
     * A number of the request as an int, whatever it came as ($default when it is no number): a float past the int range
     * (1e20 in the JSON) gave a warning on PHP 8.5 when cast.
     */
    public static function int(mixed $v, int $default = 0): int
    {
        return is_int($v) ? $v : (is_float($v) || (is_string($v) && is_numeric($v)) ? (int)max(-1e15, min(1e15, (float)$v)) : (is_bool($v) ? (int)$v : $default));
    }

    /**
     * A yes/no field of a request: true or false (1 or 0 too); null for anything else, which the caller refuses. Before,
     * cast: "false", "no", "0.0" or a list were taken as yes.
     */
    public static function yes(mixed $v): ?bool
    {
        return is_bool($v) ? $v : ($v === 1 || $v === 0 ? $v === 1 : null);
    }

    /** The request's JSON object or list ([] when it is not one), decoded once. */
    public static function input(): array
    {
        if (self::$in === null) {
            $body = self::body();
            if (substr_count($body, '[') + substr_count($body, '{') > self::NODES_MAX) {   // (inside strings too: none of the page's has so many)
                self::fail('too_large', 413);
            }
            $in       = json_decode($body, true);
            self::$in = is_array($in) ? $in : [];
        }
        return self::$in;
    }

    /** The request's body and its JSON, kept once read (see takePassword). */
    private static ?string $raw = null;
    private static ?array $in = null;

    /**
     * The request's RDP password, sealed (see Secret), and taken out of what is kept of the request: its JSON decoded and its
     * body (overwritten). The page sends it sealed with a key of its web session's CSRF token, $csrf
     * (password_sealed: AES-256-GCM, see session.js sealPassword), so that what the server keeps of the request for as long
     * as the session lasts (PHP's own copy of its body too) holds no password in the clear either; one sent in the clear
     * (password) is taken as well. The caller removes it from its own copy of input() first (else that copy is not wiped).
     */
    public static function takePassword(string $csrf, string $field = 'password'): Secret
    {
        self::input();
        $sealed = self::$in[$field . '_sealed'] ?? null;   // ($field: also the gateway's own account's, gw_password)
        $pw     = self::$in[$field] ?? '';
        unset(self::$in[$field], self::$in[$field . '_sealed']);
        Secret::wipe(self::$raw);
        self::$raw = '';
        if (self::$serviceBody !== null) {
            Secret::wipe(self::$serviceBody);
            self::$serviceBody = null;
        }
        if (is_string($sealed) && ($b = base64_decode($sealed, true)) !== false && strlen($b) >= 28) {
            Secret::wipe($pw);                        // (one in the clear sent with it: not left in memory)
            $pw = openssl_decrypt(substr($b, 12, -16), 'aes-256-gcm', hash('sha256', 'MuDeskClient RDP password|' . $csrf, true),
                OPENSSL_RAW_DATA, substr($b, 0, 12), substr($b, -16));
        }
        $pw = is_string($pw) ? $pw : '';              // (one that does not open: none, the user is asked for it)
        return Secret::of($pw);
    }
}
