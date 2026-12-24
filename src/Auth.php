<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/** Web session, login with optional TOTP, brute-force protection and the user's data key. */
final class Auth
{
    // the cookies' names before this installation's mark (see cookie()): MUDESKSID the PHP session, MUDESKK the data key's
    // half, MUDESKD a known browser of a user (exempt from the per-user and global locks until locked itself)
    public const SESSION_COOKIE = 'MUDESKSID';
    private const KEY_COOKIE    = 'MUDESKK';
    private const DEVICE_COOKIE = 'MUDESKD';
    private const LOGIN_TIME    = 1.0;         // seconds every login answer takes, whatever happened
    private const WINDOWS_FAIL  = 3.0;         // ... a failed password step with Windows accounts on (see timed)
    private const DUMMY_HASH    = '$2y$12$xneHAF2M2DBmmlSeEKfUjOVlmFcTNgE1HU9xSaDCGQ9wOGw/ZRCG6';   // same cost: unknown users take as long
    private static ?array $user = null;
    private static int $deadline = PHP_INT_MAX;    // hrtime: within the fixed time of a sign-in answer (timed())
    /** Why this request found its session closed (idle, max_duration, other_browser, password_changed...): told to the page. */
    private static ?string $closed = null;
    /** Longest a session lasts, in seconds, whatever its activity. */
    private const MAX_SESSION = 43200;
    /** New web sessions an hour from one address (see newSessionAllowed), and addresses counted apart in one hour. */
    private const NEW_SESSIONS           = 1000;
    private const NEW_SESSIONS_ADDRESSES = 20000;
    private const NEW_SESSIONS_DEVICE    = 100;

    /**
     * A cookie's name in this installation: $base and a mark of the installation (from its key). Every cookie's path is '/'
     * (the page's address is the browser's to say, and a proxy may serve it under another path), so two MuDeskClient on the
     * same site got each other's: signing in to one signed out of the other, and forgot its known browsers. Over HTTPS
     * ($https; this request's when null) with the prefix "__Host-": the browser takes such a cookie only from this host
     * itself (Secure, path '/', no Domain). Before, a page of another name under the same domain (a sibling subdomain) could
     * set this installation's cookies, its own session in the user's browser say: the user then worked in that account, and
     * the RDP passwords they saved there were its owner's to use.
     */
    public static function cookie(string $base, ?bool $https = null): string
    {
        static $mark = null, $of = null;
        if ($of !== ($key = Crypto::appKey())) {      // (the WebSocket service takes a restored key: see its freshFiles)
            [$of, $mark] = [$key, substr(hash_hmac('sha256', 'cookie names', $key), 0, 8)];
        }
        return (($https ?? Http::isHttps()) ? '__Host-' : '') . $base . '_' . $mark;
    }

    /** The names a cookie of $base had before: over HTTPS, its name without the prefix; and the name before the mark. */
    private static function before(string $base): array
    {
        return Http::isHttps() ? [self::cookie($base, false), $base] : [$base];
    }

    /**
     * A cookie of this application set ($expires: 0 for the browser's session, 1 to take it away): path '/', no Domain,
     * HttpOnly, Secure over HTTPS. Nothing when the headers have gone (a command-line run): before, a warning.
     */
    public static function setCookie(string $name, string $value, int $expires, string $sameSite = 'Strict'): void
    {
        if (!headers_sent()) {
            setcookie($name, $value, ['expires' => $expires, 'path' => '/', 'secure' => Http::isHttps(), 'httponly' => true, 'samesite' => $sameSite]);
        }
    }

    /**
     * A cookie's value: by its name in this installation, else (once, after the update that gave it its name) by its name
     * before (before()), then given the new name ($expires; 0: for the browser's session) and the old ones taken away:
     * nobody loses a known browser for it. '' when there is none. (Not the session's: see sessionId.)
     */
    private static function cookieValue(string $base, int $expires = 0): string
    {
        $name = self::cookie($base);
        if (isset($_COOKIE[$name])) {
            return (string)$_COOKIE[$name];
        }
        $v = null;
        foreach (self::before($base) as $old) {
            if (isset($_COOKIE[$old])) {
                $v ??= (string)$_COOKIE[$old];
                self::setCookie($old, '', 1);
                unset($_COOKIE[$old]);
            }
        }
        if ($v === null) {
            return '';
        }
        self::setCookie($name, $v, $expires);
        $_COOKIE[$name] = $v;
        return $v;
    }

    /**
     * The id of the PHP session that cookies $cookies (name => value) name: this installation's session cookie, and over
     * plain HTTP ($https; this request's when null) also its name before the mark; '' for none or one that is no session id.
     * Over HTTPS no other name is taken: a sibling subdomain can set those (see cookie()), so a session of before the prefix
     * is signed in again once.
     */
    public static function sessionId(array $cookies, ?bool $https = null): string
    {
        $https ??= Http::isHttps();
        $v = $cookies[self::cookie(self::SESSION_COOKIE, $https)] ?? ($https ? null : ($cookies[self::SESSION_COOKIE] ?? null));
        return is_string($v) && preg_match('/^[A-Za-z0-9,-]{22,256}$/D', $v) ? $v : '';
    }

    /** Whether the request brings a PHP session's cookie (one sessionId() takes, valid or not): signed out, none. */
    public static function hasCookie(): bool
    {
        return isset($_COOKIE[self::cookie(self::SESSION_COOKIE)]) || (!Http::isHttps() && isset($_COOKIE[self::SESSION_COOKIE]));
    }

    /**
     * Starts the PHP session and closes it when it has expired. $touch false: the request is not activity (the page asking
     * how long is left must not keep an idle session open).
     */
    public static function start(bool $touch = true): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $idle = Settings::get('session_idle_minutes') * 60;
        // PHP's own files, in data/sessions, as the rest of this class expects them, whatever php.ini has (Redis, Memcached,
        // another serializer: before, no sign-in lasted)
        ini_set('session.save_handler', 'files');
        ini_set('session.serialize_handler', 'php');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.gc_maxlifetime', (string)max($idle, 1440));
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        session_save_path(Config::dir('sessions'));
        $name = self::cookie(self::SESSION_COOKIE);
        session_name($name);
        // (no Domain, whatever php.ini says: a "__Host-" cookie with one is refused by the browser)
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'domain' => '', 'secure' => Http::isHttps(), 'httponly' => true, 'samesite' => 'Strict']);
        // (the session's cookie of a name before: over plain HTTP its session taken (sessionId), its cookie sent with the new
        // name; over HTTPS not taken. The old one taken away either way. A session that is not this installation's is not
        // taken, as any unknown one: strict mode)
        $sid = session_id() !== '' ? session_id() : self::sessionId($_COOKIE);
        if (session_id() === '' && $sid !== '' && !isset($_COOKIE[$name])) {
            session_id($sid);
        }
        foreach (self::before(self::SESSION_COOKIE) as $old) {
            if (isset($_COOKIE[$old])) {
                self::setCookie($old, '', 1);
            }
        }
        // a new session (none, or one that is not there): at most NEW_SESSIONS an hour from one address. Before, each
        // request without a session made a file, without limit: enough of them filled the disk or the hosting's file quota
        if (!self::sessionExists($sid) && !self::newSessionAllowed()) {
            Http::fail('too_many_new_sessions', 429);   // (not "too_many_sessions": that is a user's running sessions)
        }
        session_start();
        $now = time();
        if (isset($_SESSION['uid'])) {
            $why = match (true) {
                !hash_equals($_SESSION['bind'] ?? '', self::binding()) => 'other_browser',   // stolen session cookie?
                $now - ($_SESSION['seen'] ?? 0) > $idle                => 'idle',
                $now - ($_SESSION['since'] ?? 0) > self::MAX_SESSION   => 'max_duration',
                default                                                => null,
            };
            if ($why !== null) {
                Audit::log('session_closed', ['reason' => $why], $_SESSION['username'] ?? null, $why !== 'other_browser');
                // its remote sessions end too; a native client's through the gateway only when the cookie was not this browser's
                // (the sign-in gone first: one starting meanwhile sees it, see stillSignedIn)
                $wid = (string)($_SESSION['wid'] ?? '');
                self::clear();
                Sessions::killWeb($wid, $why === 'other_browser');
                self::$closed = $why;
            }
        }
        if ($touch || !isset($_SESSION['seen'])) {
            $_SESSION['seen'] = $now;
        }
        $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
    }

    /**
     * Whether this request's sign-in ($wid, read before release()) is still there and the same, its user still allowed:
     * asked once a remote session is registered, before it starts. A sign-out, a password changed or reset, an account
     * disabled or deleted while the request was between release() and its registration listed the running sessions before
     * this one was among them, and it went on, input and all (8 of 25 started 0-40 ms before a sign-out, in a test). Each of
     * those changes the store, or removes the sign-in's file, before it lists them: what it missed, this sees.
     */
    public static function stillSignedIn(string $wid): bool
    {
        if ($wid === '' || !self::sessionExists(session_id())) {   // signed out: its file removed (session_regenerate_id(true))
            return false;
        }
        self::$user = null;
        self::start(false);
        $ok = self::user() !== null && self::wid() === $wid;   // (user(): disabled, deleted, password changed: closed)
        self::release();
        return $ok;
    }

    /** Whether $sid names a session that is there (its file in the sessions folder). */
    private static function sessionExists(string $sid): bool
    {
        clearstatcache();      // (PHP 8.1/8.2: a sign-in's file removed by its sign-out was still there to a process that had asked)
        return $sid !== '' && preg_match('/^[A-Za-z0-9,-]{22,256}$/D', $sid) && is_file(Config::dir('sessions') . '/sess_' . $sid);
    }

    /**
     * Whether a new session may be made for this request's address (addressKey()), counted when it may: NEW_SESSIONS an hour
     * from one address, those of more than NEW_SESSIONS_ADDRESSES addresses in one hour counted together; an IPv6 one's
     * network too (addressKeys()). Not this machine's (a proxy on it not in trusted_proxies gives every client
     * its address: all of them would share one count). A browser that signed in here before (its cookie) has a count of its
     * own, NEW_SESSIONS_DEVICE: before, someone who used up an address's count, or that of all of them together, kept
     * everybody there out. Refused, the store is not written again; a store that cannot be read or written does not stop
     * the page (said in the log).
     */
    private static function newSessionAllowed(): bool
    {
        $keys = self::addressKeys(self::NEW_SESSIONS);
        if (Http::clientIp() === '::1' || str_starts_with((string)array_key_first($keys), '127.')) {
            return true;
        }
        // the counts this one goes in (each address's, or all of them together past NEW_SESSIONS_ADDRESSES), or null if one is full
        $counts = static function (array $ips) use ($keys): ?array {
            $at = [];
            foreach ($keys as $k => $max) {
                $c = isset($ips[$k]) || count($ips) + count($at) < self::NEW_SESSIONS_ADDRESSES ? $k : '*';
                if (($ips[$c] ?? 0) >= ($c === '*' ? self::NEW_SESSIONS : $max)) {
                    return null;
                }
                $at[$c] = true;
            }
            return array_keys($at);
        };
        $hour = intdiv(time(), 3600);
        try {
            // (a browser its user still knows, and may sign in with; the user's others, forgotten or of a user disabled or
            // deleted, one count together. Before, each had its own for a year; each sign-in without a cookie makes one,
            // without limit)
            $c   = self::deviceCookie();
            $u   = $c !== null ? Users::get($c[0]) : null;
            $dev = $c === null ? null : (($u !== null && $u['enabled'] ? self::device($u) : null) ?? "u:$c[0]");
            if ($dev !== null && Store::update('sessionlimit', static function (array &$s) use ($dev, $hour): bool {
                if (($s['hour'] ?? 0) !== $hour) {
                    $s = ['hour' => $hour, 'ip' => []];
                }
                if (!isset($s['dev'][$dev]) && count($s['dev'] ?? []) >= self::NEW_SESSIONS_ADDRESSES) {
                    return false;                    // (as many as addresses: the rest by theirs)
                }
                return ($s['dev'][$dev] = ($s['dev'][$dev] ?? 0) + 1) <= self::NEW_SESSIONS_DEVICE;
            })) {
                return true;
            }
            $seen = Store::read('sessionlimit');
            if ($counts(($seen['hour'] ?? 0) === $hour && is_array($seen['ip'] ?? null) ? $seen['ip'] : []) === null) {
                return false;
            }
            return Store::update('sessionlimit', static function (array &$s) use ($counts, $hour): bool {
                if (($s['hour'] ?? 0) !== $hour || !is_array($s['ip'] ?? null)) {
                    $s = ['hour' => $hour, 'ip' => []];
                }
                $at = $counts($s['ip']);
                if ($at === null) {
                    return false;
                }
                foreach ($at as $c) {
                    $s['ip'][$c] = ($s['ip'][$c] ?? 0) + 1;
                }
                return true;
            });
        } catch (\RuntimeException $e) {
            error_log('MuDeskClient: new web sessions not counted: ' . $e->getMessage());
            return true;
        }
    }

    /**
     * The address an attempt or a new session is counted by: the client's (Http::clientIp), an IPv6 one by its /64 (the
     * block of one line or machine) and an IPv4 written as IPv6 (::ffff:a.b.c.d) as that IPv4. Before, each IPv6 address was
     * counted apart: one computer had as many tries as addresses in its /64, and reached the lock of everybody alone.
     */
    public static function addressKey(?string $ip = null): string
    {
        $ip ??= Http::clientIp();
        $b  = Access::pton($ip);
        if ($b === false || strlen($b) !== 16) {
            return $ip;
        }
        if (str_starts_with($b, str_repeat("\0", 10) . "\xFF\xFF")) {
            return (string)inet_ntop(substr($b, 12));
        }
        return inet_ntop(substr($b, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    /**
     * The counts this request's address goes in, each with its most: its addressKey(), $each, and an IPv6 one's /48 too, four
     * times that. Before, a /48, as one home or office is given, had 65536 /64s of $each: some 20 million new sessions an
     * hour, as many files.
     */
    public static function addressKeys(int $each): array
    {
        $key  = self::addressKey();
        $keys = [$key => $each];
        if (str_ends_with($key, '/64') && ($b = Access::pton(substr($key, 0, -3))) !== false) {
            $keys[inet_ntop(substr($b, 0, 6) . str_repeat("\0", 10)) . '/48'] = 4 * $each;
        }
        return $keys;
    }

    /** Releases the session lock (long requests must call this early). */
    public static function release(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    public static function user(): ?array
    {
        if (self::$user === null && isset($_SESSION['uid'])) {
            $u = Users::get($_SESSION['uid']);
            // (an administrator signs in with his own password and second step: a session the provider opened for a user made
            // an administrator meanwhile is closed, as the provider's sign-in refuses him; before, it went on as an
            // administrator's. Not one the provider made, which has no other sign-in: see oidc.php)
            $promoted = $u !== null && ($_SESSION['via'] ?? '') === 'oidc' && $u['role'] === 'admin' && ($u['source'] ?? '') !== 'oidc';
            if ($u === null || !$u['enabled'] || ($u['sv'] ?? 1) !== ($_SESSION['sv'] ?? 1) || $promoted) {   // password changed elsewhere
                self::$closed = $u === null ? 'user_deleted' : (!$u['enabled'] ? 'user_disabled' : ($promoted ? 'role_changed' : 'password_changed'));
                Audit::log('session_closed', ['reason' => self::$closed], $_SESSION['username'] ?? null);
                $wid = (string)($_SESSION['wid'] ?? '');
                self::clear();                       // (first: see stillSignedIn)
                Sessions::killWeb($wid);
                return null;
            }
            self::$user = $u;
        }
        return self::$user;
    }

    /** Forgets the cached user so the next user() call reads the stored record. */
    public static function reload(): void
    {
        self::$user = null;
    }

    public static function username(): ?string
    {
        return self::$user['username'] ?? $_SESSION['username'] ?? null;
    }

    /**
     * Whether this session of $u may do what its role allows: no password change pending, nor a second factor asked for and
     * not added yet (the provider's own second step counts for a session opened with OpenID Connect).
     */
    public static function whole(array $u): bool
    {
        return !$u['must_change'] && (!Settings::get('totp_required') || Users::hasSecondFactor($u) || ($_SESSION['via'] ?? '') === 'oidc');
    }

    /** Requires a logged user; blocks everything but password change while a change is pending. */
    public static function require(bool $admin = false, bool $allowPending = false): array
    {
        $u = self::user() ?? Http::fail('auth', 401, self::$closed === null ? [] : ['reason' => self::$closed]);
        if (!$allowPending && !self::whole($u)) {
            Http::fail('pending', 403);
        }
        if ($admin && $u['role'] !== 'admin') {
            Http::fail('forbidden', 403);
        }
        return $u;
    }

    /** Whether the user makes connections of their own (and imports .rdp files): administrators, and others when allowed. */
    public static function createsConns(array $u): bool
    {
        return $u['role'] === 'admin' || Settings::get('users_create_conns');
    }

    /** Whether the user starts and stops recordings of their own sessions: administrators, and others when allowed. */
    public static function recordsOwn(array $u): bool
    {
        return $u['role'] === 'admin' || Settings::get('record_users');
    }

    /**
     * Like require(), for what an auditor may read too: the audit log and the active sessions (an administrator or an
     * auditor; an auditor changes nothing).
     */
    public static function requireAuditor(): array
    {
        $u = self::require();
        if (!in_array($u['role'], ['admin', 'auditor'], true)) {
            Http::fail('forbidden', 403);
        }
        return $u;
    }

    /** Why this request found its session closed (idle, max_duration...), or null. */
    public static function closedReason(): ?string
    {
        return self::$closed;
    }

    /** Seconds until this session closes on its own: its idle time-out or its 12 hours, whichever comes first. */
    public static function left(): int
    {
        $now = time();
        return max(0, min(Settings::get('session_idle_minutes') * 60 - ($now - ($_SESSION['seen'] ?? $now)),
            self::MAX_SESSION - ($now - ($_SESSION['since'] ?? $now))));
    }

    /** Seconds the session can still last whatever its activity (its 12 hours). */
    public static function maxLeft(): int
    {
        return max(0, self::MAX_SESSION - (time() - ($_SESSION['since'] ?? time())));
    }

    public static function csrf(): string
    {
        return $_SESSION['csrf'];
    }

    public static function checkCsrf(): void
    {
        if (self::$closed !== null) {                 // closed by this request (its token went with it): the page is told why
            Http::fail('auth', 401, ['reason' => self::$closed]);
        }
        if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_SERVER['HTTP_X_CSRF'] ?? ''))) {
            $said = ['reason' => 'csrf', 'uri' => Http::uri()];
            isset($_SESSION['uid']) ? Audit::log('access_denied', $said, null, false) : Audit::refused('access_denied', $said);
            Http::$auditFailures = false;
            Http::fail('csrf', 403);
        }
    }

    // ---- brute-force protection ----
    // Failures are counted per IP, per user name, per known browser and globally. A locked IP is refused. A locked user
    // name, or too many failures overall (an attack from many IPs), only lets in browsers where that user has already
    // logged in (device cookies): each of them has its own count and lock, and once locked it gets the usual locks, so
    // a stolen device cookie gives no more attempts than the per-user lock.

    /** Browser fingerprint the session is bound to: the user agent (Accept-Language is not used: Web Workers may send another one). */
    private static function binding(): string
    {
        return hash('sha256', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
    }

    /** Lock keys of an attempt: the address (an IPv6 one by its /64: addressKey), the user name and, from a known browser of $u, that browser. */
    private static function keys(string $name, ?array $u): array
    {
        $dev = self::device($u);
        // (a Windows account, or nobody's: one lock for all the ways of writing a name that Windows takes as one)
        $n   = $u === null || ($u['source'] ?? '') === 'ad' ? WindowsNames::alike($name) : null;
        return ['ip:' . self::addressKey(), 'u:' . ($n ?? strtolower($name))] + ($dev === null ? [] : [2 => 'd:' . $dev]);
    }

    /** Which lock refuses this attempt: 'ip', 'user', 'global' or null. */
    private static function lockedFor(array $keys): ?string
    {
        return self::lockIn(Store::read('ratelimit'), $keys);
    }

    /**
     * Whether a password or code may be tried, said and counted at once under the lock of the store: refused, its lock
     * ('ip', 'user', 'global'); else null, the attempt counted as a failure from now on (given back by giveBack() when it
     * is not one: the right password, a code of a step already used, a domain that could not check it). Before, looked at
     * first and counted after the check: requests at the same time all passed the look, and the five attempts of a lock
     * were as many as an attacker sent at once.
     */
    private static function reserve(array $keys): ?string
    {
        $max  = Settings::get('login_max_attempts');
        $lock = Settings::get('login_lock_minutes') * 60;
        return Store::update('ratelimit', static function (array &$rl) use ($keys, $max, $lock): ?string {
            if (($why = self::lockIn($rl, $keys)) !== null) {
                return $why;
            }
            self::tally($rl, $keys, $max, $lock);
            return null;
        });
    }

    /** An attempt reserve() counted given back (it was no failure): a count left at none goes, as if never counted. */
    private static function giveBack(array $keys): void
    {
        $max = Settings::get('login_max_attempts');
        Store::update('ratelimit', static function (array &$rl) use ($keys, $max): void {
            foreach ($keys as $k) {
                if (isset($rl[$k])) {
                    $rl[$k]['n'] = max(0, $rl[$k]['n'] - 1);
                    if ($rl[$k]['n'] === 0) {
                        unset($rl[$k]);
                    } elseif ($rl[$k]['n'] < $max) {
                        $rl[$k]['until'] = 0;
                    }
                }
            }
        });
    }

    /** lockedFor() of the store's data $rl. */
    private static function lockIn(array $rl, array $keys): ?string
    {
        $now = time();
        // (what was counted while the clock was ahead, then put right, counts no more: before, its locks stayed until then)
        $rl  = array_filter($rl, static fn($r): bool => $r['first'] <= $now + 60);
        if (($rl[$keys[0]]['until'] ?? 0) > $now) {
            return 'ip';
        }
        if (isset($keys[2]) && ($rl[$keys[2]]['until'] ?? 0) <= $now) {   // a known browser of the user, not locked itself
            return null;
        }
        if (($rl[$keys[1]]['until'] ?? 0) > $now) {
            return 'user';
        }
        $global = array_sum(array_map(static fn($r) => $r['first'] > $now - Settings::get('login_lock_minutes') * 60 ? $r['n'] : 0,
                                      array_filter($rl, static fn($k) => str_starts_with((string)$k, 'ip:'), ARRAY_FILTER_USE_KEY)));
        return $global >= Settings::get('login_global_max') ? 'global' : null;
    }

    private static function failure(array $keys): void
    {
        $max  = Settings::get('login_max_attempts');
        $lock = Settings::get('login_lock_minutes') * 60;
        Store::update('ratelimit', static function (array &$rl) use ($keys, $max, $lock): void {
            self::tally($rl, $keys, $max, $lock);
        });
    }

    /** A failure counted in $rl for each of $keys (locked at $max within $lock seconds); old entries dropped. */
    private static function tally(array &$rl, array $keys, int $max, int $lock): void
    {
        $now = time();
        $rl  = array_filter($rl, static fn($r) => ($r['until'] > $now || $r['first'] > $now - $lock) && $r['first'] <= $now + 60);
        foreach ($keys as $k) {
            $r = $rl[$k] ?? ['n' => 0, 'first' => $now, 'until' => 0];
            if ($r['first'] < $now - $lock) {
                $r = ['n' => 0, 'first' => $now, 'until' => 0];
            }
            if (++$r['n'] >= $max) {
                $r['until'] = $now + $lock;
            }
            $rl[$k] = $r;
        }
    }

    private static function success(array $keys): void
    {
        Store::update('ratelimit', static function (array &$rl) use ($keys): void {
            foreach ($keys as $k) {
                if (!str_starts_with($k, 'ip:')) {   // the address keeps its count: a sign-in of one's own must not clear
                    unset($rl[$k]);                   // the failures tried against other names (nor the global count)
                }
            }
        });
    }

    /**
     * The password asked again in a signed-in session (a passkey or an authenticator app added, the password changed or
     * the second factor removed): after 5 wrong ones this session closes. Before, whoever had the session open could guess
     * it without limit. (Not the sign-in locks: an attack on the user name would keep the owner from changing it.)
     */
    public static function confirmPassword(array $u, string $password): bool
    {
        // a Windows account: its password is the Windows one, checked against the domain again
        $win = ($u['source'] ?? '') === 'ad' ? (WindowsLogin::enabled() ? WindowsLogin::check(WindowsLogin::userName($u['username']), $password) : 'off') : null;
        if ($win === 'ok' || ($win === null && password_verify($password, $u['pass']))) {
            return true;
        }
        if ($win !== null && !in_array($win, ['auth_failed', 'account_locked', 'account_disabled', 'account_expired', 'password_expired'], true)) {
            return false;                          // the domain did not answer: not counted against the user
        }
        Audit::log('reauth_fail', ['tries' => ($_SESSION['reauth_fails'] ?? 0) + 1], null, false);
        if (($_SESSION['reauth_fails'] = ($_SESSION['reauth_fails'] ?? 0) + 1) >= 5) {
            $wid = self::wid();
            self::clear();                           // (first: see stillSignedIn)
            Sessions::killWeb($wid);
            self::$closed = 'reauth';
            Http::fail('auth', 401, ['reason' => 'reauth']);
        }
        return false;
    }

    /** The device cookie (user id, random id, MAC with the server key), when it is one given here: [user id, random id]. */
    private static function deviceCookie(): ?array
    {
        $p = explode('.', self::cookieValue(self::DEVICE_COOKIE, time() + 31536000));
        return count($p) === 3 && hash_equals(hash_hmac('sha256', $p[0] . '.' . $p[1], Crypto::appKey()), $p[2]) ? [$p[0], $p[1]] : null;
    }

    /** Id of this browser among the known browsers of $u (see deviceCookie) or null. */
    private static function device(?array $u): ?string
    {
        $c = $u !== null ? self::deviceCookie() : null;
        return $c !== null && $c[0] === $u['id'] && isset(self::devices($u)[$c[1]]) ? $c[1] : null;
    }

    /**
     * Known browsers of $u as id => [used, added, ua, ip]: times of the last sign-in and of the first, browser and address
     * of the first (earlier versions kept a list of ids, oldest first, then id => last sign-in).
     */
    private static function devices(array $u): array
    {
        $d = $u['devices'] ?? [];
        return array_map(static fn($v) => is_array($v) ? $v : ['used' => (int)$v], array_is_list($d) ? array_flip($d) : $d);
    }

    /**
     * Known browsers of $u for their owner, the one used last first (this browser first among those used in the same second:
     * two sign-ins in one second came in any order); this browser is marked.
     */
    public static function browsers(array $u): array
    {
        $cur = self::device($u);
        $d   = self::devices($u);
        uksort($d, static fn($a, $b) => [$d[$b]['used'], (string)$b === $cur] <=> [$d[$a]['used'], (string)$a === $cur]);
        $out = [];
        foreach ($d as $id => $x) {
            $out[] = ['id' => (string)$id, 'name' => $x['ua'] ?? '', 'ip' => $x['ip'] ?? '', 'added' => isset($x['added']) ? date('c', $x['added']) : null,
                      'used' => $x['used'] > 0 ? date('c', $x['used']) : null, 'current' => (string)$id === $cur];
        }
        return $out;
    }

    /** Forgets the known browser $id of $u, or every one but this browser ($id null): their cookies stop working. */
    public static function forget(array $u, ?string $id): array
    {
        $keep = $id === null ? self::device($u) : null;
        $gone = [];
        Users::update($u['id'], static function (array &$x) use ($id, $keep, &$gone): void {
            $d    = self::devices($x);
            $gone = array_filter($d, static fn($k) => $id === null ? (string)$k !== $keep : (string)$k === $id, ARRAY_FILTER_USE_KEY);
            $x['devices'] = array_diff_key($d, $gone);
        });
        return $gone;
    }

    // ---- first run: the administrator needs the one-time code of data/setup-code.php ----

    private const SETUP_FILE = 'setup-code.php';
    /**
     * Seconds a setup code works: then another one takes its place in the same file (a copy of data/ that went astray
     * before the installation was finished, a backup say, gave whoever had it the administrator for good).
     */
    private const SETUP_TTL = 86400;

    /** Creates the code file if needed (only while there are no users), or a new code once the old one has expired. */
    public static function setupCode(): void
    {
        $file = Config::dir(self::SETUP_FILE);
        clearstatcache(true, $file);
        if (!is_file($file) || time() - (int)filemtime($file) >= self::SETUP_TTL) {
            $code = implode('-', str_split(strtoupper(bin2hex(random_bytes(10))), 5));
            $tmp  = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            $old  = umask(0077);
            try {
                $ok = file_put_contents($tmp, Crypto::KEY_HEAD . $code . "\n") !== false;
            } finally {
                umask($old);
            }
            @chmod($tmp, 0600);
            if (!$ok || !@rename($tmp, $file)) {        // (whole, never a part of it: two requests made it at once)
                @unlink($tmp);
            }
        }
    }

    /**
     * Checks the code; a wrong one counts as a login failure of the IP. An address already locked is refused without
     * writing anything (each refused request wrote the store of failures again).
     */
    public static function setupAllowed(string $code): bool
    {
        // locked by the address that tries it only (an IPv6 one by its /64, as a sign-in: addressKey): the code cannot be
        // guessed (80 bits), and the locks of the name and of everybody (failures from anywhere) kept the administrator out of
        // the first run for as long as anyone liked
        $keys = ['ip:' . self::addressKey()];
        if ((Store::read('ratelimit')[$keys[0]]['until'] ?? 0) > time()) {
            Audit::refused('setup_fail', ['reason' => 'locked']);
            return false;
        }
        self::setupCode();                             // (an expired code: a new one, and this one refused)
        $file = Config::dir(self::SETUP_FILE);
        clearstatcache(true, $file);
        // (still the expired one: a new one could not be written, a read-only folder say; refused all the same)
        $want = is_file($file) && time() - (int)filemtime($file) < self::SETUP_TTL ? trim(substr((string)file_get_contents($file), 15)) : '';
        if ($want === '' || !hash_equals($want, strtoupper(trim($code)))) {
            self::failure($keys);
            Audit::log('setup_fail', ['reason' => $want === '' ? 'no_code_file' : 'bad_code'], null, false);
            return false;
        }
        return true;
    }

    /** The code works once: deleted when the administrator exists. */
    public static function setupDone(): void
    {
        @unlink(Config::dir(self::SETUP_FILE));
    }

    // ---- login ----

    /**
     * Returns 'ok', 'second' (TOTP code or passkey needed) or 'invalid'. Every answer takes LOGIN_TIME and wrong
     * user, wrong password, disabled account and lock look the same, so nothing can be learnt from them. With Windows accounts
     * on, 'ad_chars' in place of 'invalid' for a name with characters not known here (see windows()), whoever's it is.
     */
    public static function login(string $name, string $password, string $code = ''): string
    {
        $r = self::timed(static fn() => self::attempt($name, $password, $code), $windows = WindowsLogin::enabled());
        return $r === 'invalid' && $windows && $code === '' && ($n = WindowsLogin::userName($name)) !== '' && WindowsNames::alike($n) === null ? 'ad_chars' : $r;
    }

    /**
     * Passkey sign-in: second step after the password, or alone (passwordless) when the passkey holds the data key
     * (PRF). $in: id, clientData, authData, signature, userHandle, prf (base64url). Returns 'ok', 'invalid' or
     * 'passkey_password' (this passkey can only be a second step).
     */
    public static function passkeyLogin(array $in): string
    {
        return self::timed(static fn() => self::passkeyAttempt($in));
    }

    /**
     * The session of the first administrator $u, just made by the setup. Before, the setup signed in as anybody does, and did
     * not look at the answer: with the sign-in locked (wrong setup codes count), it ended at the sign-in page.
     */
    public static function firstSession(array $u, #[\SensitiveParameter] string $password): void
    {
        $dek = Crypto::unwrapKey($password, $u['dek'], $u['id']);
        session_regenerate_id(true);
        $dek !== null && self::storeKey($dek);
        self::finish($u, self::keys($u['username'], $u), 'password');
    }

    private static function timed(callable $fn, bool $windows = false): string
    {
        $start          = hrtime(true);
        self::$deadline = $start + (int)(self::LOGIN_TIME * 0.8e9);   // reading the audit after a sign-in stops here
        $r              = $fn();
        self::$deadline = PHP_INT_MAX;
        if ($r === 'locked_ip') {      // answered at once: the lock of the caller's own IP says nothing about users
            return 'invalid';          // and waiting would only keep a PHP process busy
        }
        // with Windows accounts on, every name but a local user's is checked against the domain: a failure takes WINDOWS_FAIL,
        // the domain's answer within it, and the domain out of reach is a wrong password to the page (said in the audit).
        // Before, the longer wait and "cannot be checked now" told local users' names from the others
        $fail = $windows && in_array($r, ['invalid', 'ad_unavailable'], true);
        $r    = $r === 'ad_unavailable' ? 'invalid' : $r;
        // until the fixed time is over: usleep() may wake early (in PHP's web server on Windows, 0.72 s asked for gave 0.70 s
        // and answers came after 0.78 s), and an answer sooner than the others says something
        $end = $start + (int)(($fail ? self::WINDOWS_FAIL : self::LOGIN_TIME) * 1e9);
        while (($left = $end - hrtime(true)) > 0) {
            usleep((int)ceil($left / 1e3));
        }
        return $r;
    }

    /**
     * The password step waiting for its second one (code or passkey): for 5 minutes, while the user's password is the one it
     * was given with (before, a password changed or reset meanwhile, as when an account taken over is given back, left the
     * step of the old one valid). Otherwise forgotten.
     */
    public static function pending(): ?array
    {
        $p = $_SESSION['pending'] ?? null;
        if (!is_array($p)) {
            return null;
        }
        $u = ($p['exp'] ?? 0) > time() ? Users::get((string)($p['uid'] ?? '')) : null;
        if ($u === null || (int)($u['sv'] ?? 1) !== (int)($p['sv'] ?? 1)) {
            unset($_SESSION['pending']);
            return null;
        }
        return $p;
    }

    private static function passkeyAttempt(array $in): string
    {
        $pending = self::pending();
        $uid     = $pending['uid'] ?? WebAuthn::unb64u((string)($in['userHandle'] ?? ''));
        $u       = $uid === '' ? null : Users::get($uid);
        $keys    = self::keys($u['username'] ?? '#passkey', $u);
        $pk      = null;
        foreach ($u['passkeys'] ?? [] as $i => $p) {
            if (is_string($p['id'] ?? null) && ($in['id'] ?? '') !== '' && hash_equals($p['id'], (string)$in['id'])) {
                $pk = $i;
            }
        }
        // only this address's own lock: a passkey cannot be guessed, so the locks of the user and of everybody (made by failed
        // passwords, anyone's) never keep its owner out. Before, five failed passwords for the name, from anywhere, kept the
        // administrator's passkey out of a new computer while the lock lasted
        if (($lock = self::lockedFor($keys)) === 'ip') {
            Audit::refused('login_fail', ['method' => 'passkey', 'reason' => 'locked_ip'], $u['username'] ?? null);
            return 'locked_ip';
        }
        $count = $pk === null || !$u['enabled'] ? null : WebAuthn::verify($u['passkeys'][$pk], $pending ? 'login2:' . $u['id'] : 'login',
            WebAuthn::unb64u((string)($in['clientData'] ?? '')), WebAuthn::unb64u((string)($in['authData'] ?? '')),
            WebAuthn::unb64u((string)($in['signature'] ?? '')));
        if ($count === null) {
            self::failure($keys);
            Audit::log('login_fail', ['method' => 'passkey', 'reason' => $u === null ? 'unknown_user' : ($pk === null ? 'unknown_passkey'
                : (!$u['enabled'] ? 'disabled' : 'bad_signature'))], $u['username'] ?? null, false);
            return 'invalid';
        }
        if (!$pending && ($u['source'] ?? '') === 'ad') {
            Audit::log('login_fail', ['method' => 'passkey', 'reason' => 'windows_password_first'], $u['username'], false);
            return 'passkey_password';                    // the domain must say the account is still valid
        }
        if (!$pending) {                                   // passwordless: the data key comes from the passkey
            $prf = WebAuthn::unb64u((string)($in['prf'] ?? ''));
            // (one that wraps no data key, also one without the field: written by hand or restored from an older copy)
            $wrapped = $u['passkeys'][$pk]['dek'] ?? null;
            $dek     = !is_string($wrapped) || strlen($prf) !== 32 ? null
                     : Crypto::decrypt(WebAuthn::prfKey($prf, $u['passkeys'][$pk]['id']), $wrapped, 'passkey:' . $u['id']);
            if ($dek === null) {
                Audit::log('login_fail', ['method' => 'passkey', 'reason' => 'passkey_second_step_only'], $u['username'], false);
                return 'passkey_password';
            }
            session_regenerate_id(true);
            self::storeKey($dek);
        }
        // found again by its id under the lock: by its place, a passkey deleted meanwhile left a broken entry (no id) that
        // made every later passkey sign-in of the user fail
        $pkId = $u['passkeys'][$pk]['id'];
        Users::update($u['id'], static function (array &$x) use ($pkId, $count): void {
            foreach ($x['passkeys'] ?? [] as $j => $p) {
                if (($p['id'] ?? null) === $pkId) {
                    $x['passkeys'][$j]['count'] = $count;
                    $x['passkeys'][$j]['used']  = date('c');
                }
            }
        });
        return self::finish(Users::get($u['id']), $keys, 'passkey');
    }

    private static function attempt(string $name, string $password, string $code): string
    {
        $name    = strlen($name) > 256 ? '' : $name;   // longer than any user name: never kept as a lock key or in the audit
        // second step (TOTP code) only while the password step is valid; the lock keys follow the same user as the check
        $pending = $code !== '' ? self::pending() : null;
        $u       = $pending !== null ? Users::get($pending['uid']) : Users::byName($name);
        $windows = $pending === null && WindowsLogin::enabled() && ($u === null || ($u['source'] ?? '') === 'ad');
        if ($windows) {                   // a Windows account: one name (and one lock) however its domain is typed
            $name = WindowsLogin::userName($name);
            $u    = Users::byName($name) ?? WindowsNames::exact(Users::all(), $name);   // (its case, also of a letter such as Ñ)
        }
        $keys    = self::keys($pending['name'] ?? $name, $u);
        if (($lock = self::reserve($keys)) !== null) {   // (counted as a failure from here: given back when it is not one)
            Audit::refused('login_fail', ['method' => $pending !== null ? 'totp' : 'password', 'reason' => 'locked_' . $lock], $pending['name'] ?? $name);
            return $lock === 'ip' ? 'locked_ip' : 'invalid';
        }
        if ($pending === null) {
            if ($windows) {
                $w = self::windows($name, $password, $u, $keys);   // a Windows account: checked against the domain
                if (is_string($w)) {
                    return $w;
                }
                $u = $w;
            } elseif (!password_verify($password, $u['pass'] ?? self::DUMMY_HASH) || $u === null || !$u['enabled']) {
                Audit::log('login_fail', ['method' => 'password', 'reason' => $u === null ? 'unknown_user'
                    : ($u['enabled'] ? 'bad_password' : 'disabled')], $name, false);
                return 'invalid';
            }
            $dek = Crypto::unwrapKey($password, $u['dek'], $u['id']);
            if ($dek === null && (strlen($password) > 72 || str_contains($password, "\0"))) {
                // bcrypt only checks 72 bytes (up to a NUL): another password that starts the same, not the user's
                Audit::log('login_fail', ['method' => 'password', 'reason' => 'bad_password'], $name, false);
                return 'invalid';
            }
            if (!$windows) {
                // (the user's password: no failure; a Windows one was given back by windows(). Before, given back twice: each
                // sign-in of one's own Windows account took a failure more off the address, and the address and global locks
                // never stopped someone who tried other names' passwords between them)
                self::giveBack($keys);
            }
            if (!Users::withinHours($u)) {   // said before the second step, which could not open a session either
                Audit::log('login_fail', ['method' => 'password', 'reason' => 'outside_hours'], $u['username'], false);
                return 'outside_hours';
            }
            if ($dek === null) {
                // should never happen (the key is wrapped with this same password: only a damaged users file); the account
                // stays usable with a new key, but what the old one opened is lost, so it is said, never done in silence
                Audit::log('saved_passwords_lost', ['reason' => 'key_unreadable'], $u['username'], false);
                error_log('MuDeskClient: the data key of user ' . $u['username'] . ' could not be opened with the right password; a new one was made and the saved RDP passwords were removed');
                Users::setPassword($u['id'], $password, null, $u['must_change'], false, $u);   // (the same password: its link kept)
                $u   = Users::get($u['id']);
                $dek = $u === null ? null : Crypto::unwrapKey($password, $u['dek'], $u['id']);
                if ($dek === null) {                       // (changed or deleted meanwhile)
                    return 'invalid';
                }
            }
            if (Crypto::needsRewrap($u['dek'])) {
                // wrapped with fewer rounds than new keys get (200,000 up to 1.0.0, 400,000 up to 1.4.0): wrapped again now that the password is
                // known, once (written only if no password change replaced it meanwhile; worked out before the users' lock)
                $key = Crypto::wrapKey($password, $dek, $u['id']);
                Users::update($u['id'], static function (array &$x) use ($u, $key): void {
                    if (($x['dek'] ?? null) === $u['dek']) {
                        $x['dek'] = $key;
                    }
                });
            }
            if (!isset($u['source']) && password_needs_rehash($u['pass'], PASSWORD_BCRYPT, Users::HASH)) {   // (never the Windows password)
                $hash = Users::hash($password);              // (as above: before, it undid an administrator's reset made meanwhile)
                Users::update($u['id'], static function (array &$x) use ($u, $hash): void {
                    if (($x['pass'] ?? null) === $u['pass']) {
                        $x['pass'] = $hash;
                    }
                });
            }
            session_regenerate_id(true);
            self::storeKey($dek);
            if (!empty($u['totp']['enabled']) || !empty($u['passkeys'])) {
                $_SESSION['pending'] = ['uid' => $u['id'], 'name' => $u['username'], 'exp' => time() + 300, 'sv' => (int)($u['sv'] ?? 1)];
                Audit::log('login_step', ['method' => 'password', 'next' => 'second_factor'], $u['username'], true);
                return 'second';
            }
            return self::finish($u, $keys, 'password');
        }
        if ($u === null || empty($u['totp']['enabled'])) {
            self::giveBack($keys);                         // (no code to try: not counted)
            return 'invalid';
        }
        if (!$u['enabled']) {
            // disabled after the password step: refused and counted, as the password step does (before, the code signed in:
            // its sign-in audited, its browser made a known one and its user lock cleared, until the next request closed it)
            unset($_SESSION['pending']);
            Audit::log('login_fail', ['method' => 'totp', 'reason' => 'disabled'], $u['username'], false);
            return 'invalid';
        }
        $secret = Crypto::decrypt(Crypto::appKey(), $u['totp']['secret'], 'totp:' . $u['id']);
        $step   = $secret === null ? null : Totp::verify($secret, $code, (int)($u['totp']['last'] ?? 0));
        // the step taken under the lock of the users: two sign-ins with the same code at once both passed the check above
        $taken = false;
        if ($step !== null) {
            Users::update($u['id'], static function (array &$x) use ($step, &$taken): void {
                if ($taken = $step > (int)($x['totp']['last'] ?? 0)) {
                    $x['totp']['last'] = $step;
                }
            });
        }
        if (!$taken) {
            // the right code of a step already used (e.g. the one that has just turned TOTP on, or one used a moment ago
            // with the phone's clock ahead): refused and said apart, so the user waits for the next code; not counted as
            // a failure (it is the right code: counted, a few of them locked the user's own address for 15 minutes)
            $used = $step !== null || ($secret !== null && Totp::verify($secret, $code) !== null);
            if ($used) {
                self::giveBack($keys);
            }
            Audit::log('login_fail', ['method' => 'totp', 'reason' => $used ? 'code_used' : 'bad_code'], $u['username'], false);
            return $used ? 'code_used' : 'invalid';
        }
        self::giveBack($keys);
        return self::finish($u, $keys, 'totp');
    }

    /**
     * The Windows account $name signs in (WindowsLogin): its user (made now if the settings allow it), or 'invalid'. Its data
     * key is wrapped with the Windows password: changed in Windows, the old one cannot open it, so a new one is made and
     * the saved RDP passwords go (said in the audit log).
     */
    private static function windows(string $name, #[\SensitiveParameter] string $password, ?array $u, array $keys): array|string
    {
        $login = WindowsLogin::userName($name);
        $u   ??= Users::byName($login) ?? WindowsNames::exact(Users::all(), $login);
        if ($u !== null && ($u['source'] ?? '') !== 'ad') {
            // a local user typed as DOMAIN\name: never checked against Windows; counted and audited as any other failure (before,
            // neither: that told local users' names from the others)
            Audit::log('login_fail', ['method' => 'windows', 'reason' => 'local_user'], $name, false);
            return 'invalid';
        }
        if ($u === null && $login !== '' && WindowsNames::alike($login) === null) {
            // a name with characters whose equals are not known here: never made a user, so the domain is not asked. Before,
            // it was, and each way of hiding one in somebody's name (a soft hyphen, which Windows leaves out) had five tries more.
            // Counted as any other failure
            Audit::log('login_fail', ['method' => 'windows', 'reason' => 'name_unknown'], $name, false);
            return 'invalid';
        }
        $down = $login === '' || $password === '' ? null : WindowsLogin::down();
        $r    = $login === '' || $password === '' ? 'auth_failed' : ($down ?? WindowsLogin::check($login, $password));
        if ($down === null && ($r === 'unreachable' || $r === 'timeout')) {
            WindowsLogin::noteDown($r);
        } elseif ($down === null && $login !== '' && $password !== '') {
            WindowsLogin::noteUp();
        }
        if (in_array($r, ['unreachable', 'timeout', 'nla_unavailable', 'ad_cert', 'mitm', 'protocol', 'kerberos', 'kerberos_integrity', 'credssp_unpatched'], true)) {
            // the computer that checks them did not (down, not the one pinned, or its CredSSP without the 2018 update): not
            // the user's failure, so not counted, and its line within the limits of someone not signed in: a wide one, a whole
            // office may be behind one address (before, none: one at each try, while the domain's computer was down)
            self::giveBack($keys);
            Audit::refused('login_fail', ['method' => 'windows', 'reason' => $r], $name, '', 1000);
            return 'ad_unavailable';
        }
        if ($r !== 'ok' || ($u !== null && !$u['enabled'])) {   // (counted: see reserve)
            Audit::log('login_fail', ['method' => 'windows', 'reason' => $r === 'ok' ? 'disabled' : ($u === null && $r === 'auth_failed' ? 'unknown_user' : $r)], $name, false);
            return 'invalid';
        }
        if ($u === null && ($twin = WindowsNames::taken(Users::all(), $login)) !== null) {
            // the domain took the password of a user already here whose name is written another way (an accent more or less, a
            // letter of another width): never a second user for the same account (before, one disabled here came back in that
            // way: see WindowsNames)
            self::giveBack($keys);                // (the domain's password: no failure)
            Audit::log('login_fail', ['method' => 'windows', 'reason' => 'name_alike', 'target' => $twin['username']], $name, false);
            return 'ad_name';
        }
        if ($u === null) {
            if (!Settings::get('ad_create')) {   // (counted: see reserve)
                Audit::log('login_fail', ['method' => 'windows', 'reason' => 'no_user'], $name, false);
                return 'invalid';
            }
            self::giveBack($keys);                // (the domain's password: no failure)
            $made = Users::createExternal($login, 'ad', $password);
            $u    = $made ?? Users::byName($login);              // (made meanwhile by another request: it must be a Windows one too)
            if ($u === null || ($u['source'] ?? '') !== 'ad') {
                return 'invalid';
            }
            $made && Audit::log('user_create', ['target' => $login, 'role' => 'user', 'source' => 'ad'], $login, true);
        } else {
            self::giveBack($keys);                // (the domain's password: no failure)
        }
        if (Crypto::unwrapKey($password, $u['dek'], $u['id']) === null) {   // the Windows password changed since the last time
            // a new data key, under the users' lock and only if no other sign-in replaced it meanwhile; the copies the passkeys
            // kept go with the old one, and the user's other sessions end (as with a password change)
            $old     = $u['dek'];
            $renewed = false;
            $key     = Crypto::wrapKey($password, random_bytes(32), $u['id']);   // (before the lock)
            Users::update($u['id'], static function (array &$x) use ($key, $old, &$renewed): void {
                if (($x['dek'] ?? null) === $old) {
                    $x['dek'] = $key;
                    foreach ($x['passkeys'] ?? [] as $i => $p) {
                        $x['passkeys'][$i]['dek'] = null;
                    }
                    $x['sv'] = ($x['sv'] ?? 1) + 1;
                    $renewed = true;
                }
            });
            if ($renewed) {
                Connections::forgetPasswords($u['id']);
                Audit::log('saved_passwords_lost', ['reason' => 'windows_password_changed'], $u['username'], false);
                // and the files for native clients and their tunnels, as with a password changed here (before, they went on
                // working for up to a day: see RdGateway::passwordChanged)
                RdGateway::passwordChanged($u['id']);
                // and the remote sessions opened with the password before (as when one is reset here; before, they went on)
                Sessions::killUser($u['id']);
            }
            $u = Users::get($u['id']);
            if (Crypto::unwrapKey($password, $u['dek'], $u['id']) === null) {
                return 'invalid';                  // replaced meanwhile with another password
            }
        }
        return $u;
    }

    /**
     * Signs in $u after the OpenID Connect provider vouched for it: no password, so no data key (the saved RDP passwords
     * are not opened in this session), and the provider's own second step counts. 'ok', 'outside_hours' or 'invalid'.
     */
    public static function loginExternal(array $u, string $how): string
    {
        $keys = self::keys($u['username'], $u);
        if (!$u['enabled']) {
            Audit::log('login_fail', ['method' => $how, 'reason' => 'disabled'], $u['username'], false);
            return 'invalid';
        }
        session_regenerate_id(true);
        unset($_SESSION['dek']);
        $r = self::finish($u, $keys, $how);
        if ($r === 'ok') {
            $_SESSION['via'] = $how;
        }
        return $r;
    }

    /** Opens the session of $u after a complete sign-in and remembers the browser (the 20 used most recently). */
    private static function finish(array $u, array $keys, string $how): string
    {
        unset($_SESSION['pending']);
        if (!Users::withinHours($u)) {   // the right credentials outside the user's sign-in hours: no session (not a failure)
            unset($_SESSION['dek']);
            Audit::log('login_fail', ['method' => $how, 'reason' => 'outside_hours'], $u['username'], false);
            return 'outside_hours';
        }
        $previous = self::previous($u);
        $known    = self::device($u);
        $dev      = $known ?? bin2hex(random_bytes(12));
        $ip       = Http::clientIp();
        // the user's record first: when it cannot be written (its file damaged, or locked on Windows), no session opens. Before,
        // the session was filled first and stayed signed in after the error, with no login_ok in the audit
        try {
            $saved = Users::update($u['id'], static function (array &$x) use ($dev, $ip): void {
                $x['last_login'] = date('c');
                $d       = self::devices($x);
                $d[$dev] = ['used' => time()] + ($d[$dev] ?? ['added' => time(), 'ua' => Http::browser((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 'ip' => $ip]);
                uasort($d, static fn($a, $b) => $a['used'] <=> $b['used']);
                $x['devices'] = array_slice($d, -20, null, true);
            });
        } catch (\Throwable $e) {
            unset($_SESSION['dek']);
            throw $e;
        }
        session_regenerate_id(true);
        $_SESSION             = array_intersect_key($_SESSION, ['dek' => 1]);   // (the data key of this sign-in)
        $_SESSION['seen']     = time();
        $_SESSION['uid']      = $u['id'];
        $_SESSION['username'] = $u['username'];
        $_SESSION['since']    = time();
        $_SESSION['csrf']     = bin2hex(random_bytes(16));
        $_SESSION['bind']     = self::binding();
        $_SESSION['sv']       = $u['sv'] ?? 1;
        $_SESSION['wid']      = bin2hex(random_bytes(16));   // this sign-in: its remote sessions end with it
        $_SESSION['previous'] = $previous;
        self::$user = $saved;
        self::success($keys);
        Audit::log('login_ok', ['method' => $how], null, true);
        if ($known === null) {
            self::setCookie(self::cookie(self::DEVICE_COOKIE), $u['id'] . '.' . $dev . '.' . hash_hmac('sha256', $u['id'] . '.' . $dev, Crypto::appKey()),
                time() + 31536000);
            Audit::log('device_add', ['known_browsers' => count(self::$user['devices'] ?? [])], null, true);
        }
        return 'ok';
    }

    /**
     * Shown once after signing in: the previous sign-in (time, address) and the failed attempts with this user name since
     * then, read from the audit log back to the day of the previous sign-in (at most 90 days), within the fixed time of
     * the answer, or 50 ms if the password checks took it all: a failure writes nothing but its log line.
     */
    private static function previous(array $u): array
    {
        $p = Audit::sinceLogin($u['username'], max((int)strtotime((string)($u['last_login'] ?? $u['created'] ?? '')), time() - 90 * 86400),
            max(self::$deadline, hrtime(true) + 50000000));
        $p['login'] ??= $u['last_login'];
        return $p;
    }

    /** The notice of the sign-in that opened this session, once. */
    public static function takePrevious(): ?array
    {
        $p = $_SESSION['previous'] ?? null;
        unset($_SESSION['previous']);
        return $p;
    }

    /** Signs out: the remote sessions opened from this sign-in end too (before, they went on, input and all). */
    public static function logout(): void
    {
        $wid = isset($_SESSION['uid']) ? (string)($_SESSION['wid'] ?? '') : '';
        isset($_SESSION['uid']) && Audit::log('logout');
        self::clear();                               // first: a session registering now finds the sign-in gone (stillSignedIn)
        $wid !== '' && Sessions::killWeb($wid);
        header('Clear-Site-Data: "cache"');      // images of the shared folder kept by the browser go too
    }

    /** This sign-in's id (its remote sessions are registered with it). */
    public static function wid(): string
    {
        return (string)($_SESSION['wid'] ?? '');
    }

    private static function clear(): void
    {
        $_SESSION    = ['csrf' => bin2hex(random_bytes(16))];
        self::$user  = null;
        session_regenerate_id(true);
        foreach ([self::cookie(self::KEY_COOKIE), ...self::before(self::KEY_COOKIE)] as $name) {   // (the names before too: none left behind)
            self::setCookie($name, '', 1);
        }
    }

    // ---- data key: half in the session file, half in a cookie ----

    /** After the user's own password change ($sv: what it made the user's "sv"): this session stays open, the others close. */
    public static function keepSession(int $sv): void
    {
        $_SESSION['sv'] = $sv;                  // (not as read now: an administrator's reset since closes this one too)
        self::$user     = null;
        session_regenerate_id(true);            // a copied cookie of this session no longer works either
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
        Sessions::killUser($_SESSION['uid'], self::wid());   // remote sessions of the other sign-ins end with them
        RdGateway::passwordChanged($_SESSION['uid']);        // and every file for native clients, this sign-in's too
    }

    public static function storeKey(string $dek): void
    {
        $k = random_bytes(32);
        self::keyCookie($k);
        $_SESSION['dek'] = Crypto::encrypt($k, $dek, 'session');
    }

    public static function dek(): ?string
    {
        $k = self::cookieKey();
        return $k === null || !isset($_SESSION['dek']) ? null : Crypto::decrypt($k, $_SESSION['dek'], 'session');
    }

    /**
     * $secret sealed with this browser's session key (its cookie, made now when it has none, as storeKey() makes it): kept in
     * the web session without being there in the clear (a backup's key: before, in the session file as it was, for whoever
     * could read that folder). unseal() gives it back; null without that cookie.
     */
    public static function seal(string $secret, string $purpose): string
    {
        $k = self::cookieKey();
        if ($k === null) {
            self::keyCookie($k = random_bytes(32));       // (nothing of this session was sealed with another: dek() had none)
        }
        return Crypto::encrypt($k, $secret, $purpose);
    }

    public static function unseal(string $sealed, string $purpose): ?string
    {
        $k = self::cookieKey();
        return $k === null ? null : Crypto::decrypt($k, $sealed, $purpose);
    }

    private static function cookieKey(): ?string
    {
        $k = base64_decode(strtr(self::cookieValue(self::KEY_COOKIE), '-_', '+/'), true);
        return $k === false || strlen($k) !== 32 ? null : $k;
    }

    private static function keyCookie(string $k): void
    {
        self::setCookie(self::cookie(self::KEY_COOKIE), rtrim(strtr(base64_encode($k), '+/', '-_'), '='), 0);
        $_COOKIE[self::cookie(self::KEY_COOKIE)] = rtrim(strtr(base64_encode($k), '+/', '-_'), '=');
    }
}
