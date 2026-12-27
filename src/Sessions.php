<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/**
 * Registry of running RDP sessions (data/run/<sid>.json) and the channel used by short
 * requests (input, clipboard, resize) to reach the long-running stream request:
 * a Unix socket when available, otherwise a queue file polled by the stream loop.
 */
final class Sessions
{
    private const STALE = 60;

    /** @var resource|null */
    private $server = null;
    private float $lookedAt = 0.0;              // (the last time new input connections were looked for)
    private ?string $queue = null;
    private string $pending = '';
    /** @var array<int, array{float, string}> the page's messages that came before their turn, by number: when, and each */
    private array $held = [];
    private int $seq = 0;
    /**
     * Seconds that those wait for one before them that has not come, at most: more than the page tries a request for (1.55 s:
     * INPUT_RETRY in session.js, whose INPUT_LATE is this too).
     */
    private const GAP_WAIT = 2.0;
    /** @var resource[] */
    private array $conns = [];
    /** @var array<int, string> what each connection has sent so far (one message each) */
    private array $parts = [];
    /** TCP mode (Windows): what each connection must start with, as only this computer's processes can reach the port */
    private ?string $secret = null;
    private const MESSAGE_MAX = 4 * 1048576 + 64;   // bytes a connection may bring: a message, its length and the session's secret
    /** Shared session: the guests watching it (see watch()): [stream, share id, what waits to be written] */
    private array $viewers = [];
    /** Guests that just came: they are sent the session from the reconnection their arrival brings (admitViewers) */
    private array $joining = [];
    /** @var array<int, float> when each connection was accepted */
    private array $since = [];
    /** Messages for the stream loop that are not the browser's input: a guest joined (0x21 + share id) */
    private array $events = [];
    /** The end asked for, written in its registration too (see kill), once heartbeat() saw it: its message */
    private ?string $end = null;
    /** register() holds the registry's lock: a dead session found meanwhile is removed under it (see bury) */
    private static bool $registering = false;
    /** The session this one took the place of (see register()'s $replaces): its registration, and whether it still ran. */
    public ?array $replaced = null;
    /** What its channels count against their limits, from what the session it takes the place of counted. */
    public Rdp\Counted $counted;

    public const MAX_VIEWERS = 5;              // guests at once on one session
    public const MAX_SHARES  = 10;             // links of one session at once
    private const VIEWER_BUFFER = 8 << 20;     // what may wait for a slow guest before it is let go
    private const WATCH = "\0WATCH";          // how a guest's connection starts (then the share id, 16 hex)
    /** Messages that are not part of the browser's ordered input (their sequence number) */
    public const OUT_OF_BAND = 0xFFFFFFFF;
    public const GUEST_INPUT = 0xFFFFFFFE;     // a guest with control: in arrival order, apart from the owner's numbering
    /** What a guest with control may send: keyboard and mouse, typed text, text of an on-screen keyboard, touch */
    public const GUEST_TYPES = [1, 7, 8, 16];
    /** What a guest is sent of the session (frame types): the picture, its size, the pointer, the state; not the owner's
     *  clipboard, sound, microphone or printed documents. */
    public const GUEST_FRAMES = [0 => true, 1 => true, 2 => true, 3 => true, 5 => true, 6 => true, 9 => true, 10 => true, 11 => true, 14 => true, 15 => true];

    private function __construct(public readonly string $sid)
    {
    }

    public static function validSid(string $sid): bool
    {
        return (bool)preg_match('/^[a-f0-9]{32}$/D', $sid);
    }

    /**
     * (Windows) a listening socket on 127.0.0.1 whose port is its own, not blocking; null without PHP's sockets extension.
     * Bound with SO_EXCLUSIVEADDRUSE: PHP's own binds (stream_socket_server) set SO_REUSEADDR, which on Windows lets another
     * socket bind the same port, another account's too, and that one then got some of the connections and what they carried
     * (a session's secret, its input). Accepted connections take Nagle's delay off when $noDelay. $es: why there is none. The
     * stream lives on its own (the extension's socket only refers to it): closed when closed or no longer referred to. Before,
     * its socket kept here as well, for good: a session dropped without close() went on listening, and its port was taken for
     * a running session.
     */
    public static function listenLocal(int $backlog = 128, bool $noDelay = false, ?string &$es = null): mixed
    {
        $es = 'no socket';
        if (!function_exists('socket_export_stream') || ($s = @socket_create(AF_INET, SOCK_STREAM, SOL_TCP)) === false) {
            return null;
        }
        // (SO_EXCLUSIVEADDRUSE is ~SO_REUSEADDR: -5; the extension has no name for it)
        if (!@socket_set_option($s, SOL_SOCKET, -5, 1) || !@socket_bind($s, '127.0.0.1', 0) || !@socket_listen($s, $backlog)) {
            $es = socket_strerror(socket_last_error($s));
            socket_close($s);
            return null;
        }
        $noDelay && @socket_set_option($s, SOL_TCP, TCP_NODELAY, 1);   // (Windows: the connections it accepts take it)
        $l = socket_export_stream($s);
        stream_set_blocking($l, false);
        return $l;
    }

    private static function file(string $sid, string $ext): string
    {
        return Config::dir('run/' . $sid . '.' . $ext);
    }

    private static function sockPath(string $sid): string
    {
        $p = self::file($sid, 'sock');
        return strlen($p) < 100 ? $p : self::tmpSock($sid);
    }

    /**
     * A session's socket when the data folder's path is too long for one (about 100 bytes): in the system's temporary
     * folder, named after this installation (its data folder) and the session. Before, after the session alone: the
     * housekeeping of another installation on the same server took this one's for dead and removed them, its sessions
     * then left without keyboard or mouse.
     */
    public static function tmpSock(string $sid): string
    {
        return self::sockDir() . '/' . self::tmpPrefix() . $sid . '.sock';
    }

    /**
     * Where tmpSock() puts them: the system's temporary folder ($tmp), or /tmp when a socket's path there would be too long
     * (a Unix socket's path has 107 bytes at most on Linux, 103 on macOS, whose temporary folder takes some 50) and /tmp can
     * be written (open_basedir may leave it out: then as before). Never on Windows, whose sessions use TCP. Before (1.5.0),
     * the path was cut short: the socket worked, but its file was left behind for good, its name not the one removed nor
     * the one looked for.
     */
    public static function sockDir(?string $tmp = null): string
    {
        static $tmpOk = null;
        $tmp ??= sys_get_temp_dir();
        // (58: "/", the prefix's 20 bytes, a session's id, 32, and ".sock")
        if (PHP_OS_FAMILY === 'Windows' || strlen($tmp) + 58 < (PHP_OS_FAMILY === 'Linux' ? 108 : 104)) {
            return $tmp;
        }
        return ($tmpOk ??= @is_writable('/tmp')) ? '/tmp' : $tmp;
    }

    /** The start of this installation's names in the system's temporary folder. */
    public static function tmpPrefix(): string
    {
        return 'mudesk-' . substr(hash('sha256', (string)(realpath(Config::dir()) ?: Config::dir())), 0, 12) . '-';
    }

    /** A running session's registration, or null (also when it ends while being read: its file may go at any moment). */
    public static function info(string $sid): ?array
    {
        $j = self::validSid($sid) ? @file_get_contents(self::file($sid, 'json')) : false;
        $i = $j === false ? null : json_decode($j, true);
        return is_array($i) ? $i : null;
    }

    /**
     * The lock under which registrations are counted and written, until the handle given is closed; false when it cannot be
     * taken (its permissions changed, too many files open). Before, that was an error 500, or a session that ended.
     *
     * @return resource|false
     */
    private static function registry()
    {
        return Store::hold(Config::dir('run/register.lock'));
    }

    /**
     * Whether session $sid is registered (touched as alive if $touch): what its end is decided by. On Windows one written anew
     * by another process (see put()) cannot be opened for an instant: looked at again under the registry's lock, which that
     * process has. Before, taken for gone, and its session ended as stale. $bytes: its size, from that same look.
     */
    public static function registered(string $sid, bool $touch = false, ?int &$bytes = null): bool
    {
        if (!self::validSid($sid)) {
            return false;
        }
        $f     = self::file($sid, 'json');
        $there = static function () use ($f, $touch, &$bytes): bool {
            clearstatcache(true, $f);
            if (!is_file($f)) {
                return false;
            }
            $bytes = (int)@filesize($f);
            return !$touch || @touch($f);
        };
        if ($there()) {
            return true;
        }
        $lock = self::registry();                    // (it cannot be taken: what is seen without it)
        $ok   = $there();
        $lock && fclose($lock);
        return $ok;
    }

    /** Whether session $sid runs: registered, and its file touched within STALE seconds (a process killed leaves it behind). */
    public static function alive(string $sid): bool
    {
        return self::touchedWithin($sid, self::STALE);
    }

    /** Whether session $sid is registered and its file was touched within $s seconds. */
    private static function touchedWithin(string $sid, int $s): bool
    {
        if (!self::validSid($sid)) {
            return false;
        }
        $f = self::file($sid, 'json');
        clearstatcache(true, $f);
        return is_file($f) && (int)@filemtime($f) >= time() - $s;
    }

    /**
     * Whether this server has room for sessions that ask more of it (the sharpest picture: more pixels sent): under the
     * administrator's sharp_limit (85 % by default) of max_sessions_total in use (when one is set) and, where PHP can tell
     * (Linux), of its processors busy (the load of the last minute against how many there are). Its bandwidth is not known
     * here. Before, three quarters, fixed.
     */
    public static function roomForMore(): bool
    {
        $load = function_exists('sys_getloadavg') ? @sys_getloadavg() : false;
        return self::roomFor(self::inUse(), Settings::get('max_sessions_total'), is_array($load) ? (float)$load[0] : null, self::cpus(),
            (int)Settings::get('sharp_limit'));
    }

    /**
     * roomForMore() of these figures: the PHP processes in use, their limit (0: none), the load and the processors (null, 0:
     * unknown), and the share of them that may be in use, in % (50 to 100).
     */
    public static function roomFor(int $inUse, int $total, ?float $load, int $cpus, int $pct = 85): bool
    {
        $k = max(50, min(100, $pct)) / 100;
        return !($total > 0 && $inUse >= $k * $total) && !($load !== null && $cpus > 0 && $load >= $k * $cpus);
    }

    /** The processors of this server (Linux's /proc/cpuinfo), 0 when PHP cannot tell (another system, or a hosting that hides it). */
    private static function cpus(): int
    {
        static $n = null;
        return $n ??= @is_readable('/proc/cpuinfo') ? (int)preg_match_all('/^processor\s*:/m', (string)@file_get_contents('/proc/cpuinfo')) : 0;
    }

    /**
     * How long the hosting lets a session's stream last, as seen on this server: the ages of the last sessions whose process
     * was gone when their browser connected again (ended by the hosting: PHP-FPM's request_terminate_timeout, LiteSpeed's
     * and IIS's limits of a request's time), noted by register(). The shortest of the last three when they are within a
     * tenth of each other (three at least, each past a minute, at different moments of the last week); null while no limit
     * is seen so (no cuts, or cuts at any time). The page connects again before it, quietly, when the administrator turns
     * rdp_renew on. Before, two were enough, of any time: a restart of PHP that ended two sessions opened together taught a
     * limit the hosting does not have, and one the hosting no longer has was kept for good.
     */
    public static function cutLimit(): ?int
    {
        $ages = array_slice(array_column(self::recentCuts(Store::read('run/cuts')), 1), -3);
        if (count($ages) < 3) {
            return null;
        }
        return max($ages) - min($ages) <= max(10, intdiv(min($ages), 10)) ? min($ages) : null;
    }

    /**
     * A cut session's age noted, in seconds (the last 8 kept; one under a minute is no hosting's limit). Those noted within
     * 10 s of one already noted are one cut: sessions that the same event ended (PHP restarted), not a limit seen again.
     */
    private static function noteCut(int $age): void
    {
        if ($age < 60) {
            return;
        }
        Store::update('run/cuts', static function (array &$c) use ($age): void {
            $now  = time();
            $cuts = self::recentCuts($c);
            if (array_filter($cuts, static fn(array $x): bool => abs($now - $x[0]) < 10) === []) {
                $cuts = array_slice([...$cuts, [$now, $age]], -8);
            }
            $c = ['cuts' => $cuts];
        });
    }

    /** The cuts noted in the last week, [when, age] each (older ones: the hosting may have changed its limit since). */
    private static function recentCuts(array $c): array
    {
        return array_values(array_filter((array)($c['cuts'] ?? []), static fn($x): bool => is_array($x) && array_keys($x) === [0, 1]
            && is_int($x[0]) && is_int($x[1]) && $x[0] > time() - 7 * 86400));
    }

    /**
     * The PHP processes the sessions hold: one each, and one for each guest watching one (before, the guests were not counted
     * in the limit of all users: three shared sessions of one user held up to 18 processes). $all: running(), when at hand.
     */
    public static function inUse(?array $all = null): int
    {
        $all ??= self::running();
        return count($all) + array_sum(array_map(static fn(array $s): int => max(0, (int)($s['viewers'] ?? 0)), $all));
    }

    /**
     * The administrator allowed less sharing ($mode: share_mode): the links it no longer allows revoked in every running
     * session (all when off; those with control when only watching), their guests let go at once. Returns how many.
     */
    public static function limitShares(string $mode): int
    {
        $n = 0;
        foreach ($mode === 'control' ? [] : self::running() as $s) {
            foreach ((array)($s['shares'] ?? []) as $id => $x) {
                if (($mode === 'off' || ($x['mode'] ?? '') === 'control') && self::unshare((string)$s['sid'], (string)$id)) {
                    $n++;
                }
            }
        }
        return $n;
    }

    /** Running sessions (stale entries are cleaned up), without their input token: only the session's browser has it. */
    public static function active(?string $uid = null): array
    {
        return array_map(static function (array $s): array {
            $s['shared'] = count((array)($s['shares'] ?? []));   // how many links, never their hashes
            unset($s['token'], $s['wid'], $s['shares'], $s['end'], $s['from']);
            return $s;
        }, self::running($uid));
    }

    /**
     * The native clients' tunnels that run, each by the connection the WebSocket service was given it on (that one's address
     * and port, as the service sees them): how the gateway's own HTTPS port tells its live ones (tools/ws-tls.php). It only
     * reads: that port's tunnels all wait for it, and a stale session's removal waits for locks and may fail.
     * @return array<string, true>
     */
    public static function tunnelsFrom(): array
    {
        return array_fill_keys(array_column(self::running(bury: false), 'from'), true);
    }

    /** The running sessions as registered (their token and web session too); stale ones removed, or left out only ($bury false). */
    private static function running(?string $uid = null, bool $bury = true): array
    {
        clearstatcache();                        // (a service that lives on: the time of a file looked at before, touched since)
        $out = [];
        foreach (glob(Config::dir('run/*.json')) ?: [] as $f) {
            if (!self::validSid(basename($f, '.json'))) {
                continue;                       // not a session's (run/exposure.json: before, taken for one, counted and listed)
            }
            // a session that ends meanwhile takes its file with it (no warning); one being written is not a dead one:
            // only a file not touched for STALE seconds is cleaned up (one read empty while written was removed with
            // the session's queue, and its input got 404)
            $s     = json_decode((string)@file_get_contents($f), true);
            $mtime = @filemtime($f);
            if ($mtime !== false && $mtime < time() - self::STALE) {
                $bury && self::bury(basename($f, '.json'));
                continue;
            }
            if (!is_array($s)) {
                continue;
            }
            if ($uid === null || $s['uid'] === $uid) {
                $out[] = $s;
            }
        }
        return $out;
    }

    /**
     * Removes a dead session (its process killed by the hosting, say): what its clipboard files and print jobs took of its
     * user's quota goes back with them, as its own end would have given it back. Under the registry's lock, and only while
     * its file is still there and untouched: two requests listing the sessions at once each gave it back (twice the room).
     * That lock impossible to take, left for later: no session starts meanwhile either. Before, removed all the same.
     */
    private static function bury(string $sid): void
    {
        $lock = self::$registering ? null : self::registry();   // (register() holds it already)
        if ($lock === false) {
            return;
        }
        try {
            $f = self::file($sid, 'json');
            clearstatcache(true, $f);
            $mtime = @filemtime($f);
            if ($mtime === false || $mtime >= time() - self::STALE) {
                return;                                  // removed meanwhile by another request (or alive again)
            }
            $s = self::info($sid);
            if (is_string($s['uid'] ?? null)) {
                Files::charge($s['uid'], -self::quotaBytes($sid));
            }
            self::cleanup($sid);
        } finally {
            $lock && fclose($lock);
        }
    }

    /**
     * Ends every running session of a user (disabled, deleted or password reset by the administrator), or, with $keepWid,
     * those opened from the user's other web sessions (the user changed the password from that one).
     */
    public static function killUser(string $uid, string $keepWid = ''): void
    {
        RdGateway::revokeUser($uid, $keepWid);           // (the files for native clients of those sign-ins open nothing more)
        foreach (self::running($uid) as $s) {
            if ($keepWid === '' || ($s['wid'] ?? '') !== $keepWid) {
                self::kill($s['sid'], $keepWid === '' ? '' : 'signed_out');   // (by an administrator: said so)
            }
        }
    }

    /**
     * Ends the remote sessions opened from a web session (signed out, expired or closed): none outlives it. Those of native
     * clients through the gateway (RdGateway) and the files' identifiers too, unless $gateway is false: a web session that
     * only went idle or reached its longest (a native client works on with the page closed, which then expires by itself).
     */
    public static function killWeb(string $wid, bool $gateway = true): void
    {
        if ($wid === '') {
            return;
        }
        $gateway && RdGateway::revokeWeb($wid);
        foreach (self::running() as $s) {
            if (($s['wid'] ?? '') === $wid && ($gateway || ($s['via'] ?? '') !== 'rdg')) {
                self::kill($s['sid'], 'signed_out');
            }
        }
    }

    /**
     * Moves running session $sid to another computer of its balancing group (rdp.php, once admitted: the first one did not
     * answer): its 'host' and 'target' (Connections::targetKey) rewritten under register()'s lock, unless that computer has
     * $perTarget sessions of all users already (Connections::targetLimit, 0 = none). 'ok', 'conn_in_use' (its registration
     * unchanged), or 'register_failed' (it cannot be written, or the session ended meanwhile).
     */
    public static function retarget(string $sid, string $host, string $target, int $perTarget = 0): string
    {
        $lock = self::registry();
        if ($lock === false) {
            return 'register_failed';
        }
        self::$registering = true;            // (running() takes no lock of its own meanwhile: this one is held)
        try {
            if ($perTarget > 0 && count(array_filter(self::running(), static fn(array $s): bool => ($s['sid'] ?? '') !== $sid
                && ($s['target'] ?? null) === $target)) >= $perTarget) {
                return 'conn_in_use';
            }
            $info = self::info($sid);
            if ($info === null || !is_file(self::file($sid, 'mode'))) {
                return 'register_failed';
            }
            [$info['host'], $info['target']] = [$host, $target];
            return self::putRunning($sid, $info) ? 'ok' : 'register_failed';
        } finally {
            self::$registering = false;
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Registers a running session unless a limit is reached (0 = none): its user's ('too_many_sessions'), its computer's
     * ($perTarget sessions of all users with its target, 'conn_in_use': see Connections::targetLimit), the sessions its user
     * may start in a minute ('too_many_starts', config.php's session_starts_per_minute) or that of all the users together
     * ('busy': each session holds a PHP worker, and so does each guest watching one, counted too: see inUse());
     * 'register_failed' when its registration cannot be written (the
     * data folder not writable, a full disk: before, said as the limit). Counting and registering share one lock, so that
     * requests at the same time can not both take the last place.
     *
     * $replaces ['sid', 'token']: the same browser connecting again after that session was cut off (its process ended without
     * saying so: the hosting killed it, a proxy cut its stream). Its place is given back at once, as its end would have done:
     * before, its registration counted until it went stale (60 s), and a user at their limit was refused meanwhile. Only with
     * its input token, for the same user and web session; one still running is told to end (before the lock, and 30 ms at
     * most: a process gone took 2 s to find so on Windows, where a closed local port is tried again, and the lock held every
     * other session's start meanwhile; a running one answers within a millisecond, and one not told ends anyway once the
     * remote computer gives its session to the new connection).
     */
    public static function register(string $sid, array $info, int $perUser = 0, int $total = 0, ?array $replaces = null, int $perTarget = 0): self|string
    {
        $old  = (string)($replaces['sid'] ?? '');
        $old  = $replaces !== null && $old !== $sid && self::validSid($old) ? $old : '';
        // (the same user, web session and input token: in its registration, or in what it left when it ended, see close())
        $same = static fn(mixed $o): bool => is_array($o) && ($o['uid'] ?? null) === ($info['uid'] ?? '') && ($info['wid'] ?? '') !== ''
            && ($o['wid'] ?? null) === $info['wid'] && hash_equals((string)($o['token'] ?? ''), hash('sha256', (string)($replaces['token'] ?? '')));
        $o    = $old !== '' ? self::info($old) : null;
        $o    = $same($o) ? $o : null;
        // (a process still there ends, saying so). Its queue file (ipc 'file') takes the message whether a process reads it or
        // not: there, running while its registration was touched by the loop's heartbeat (every 15 s) lately
        $running = $o !== null && self::send($old, pack('V', 0xFFFFFFFF) . "\x09replaced", 0.03)
            && (@file_get_contents(self::file($old, 'mode')) !== 'file' || self::touchedWithin($old, 20));
        $lock = self::registry();
        if ($lock === false) {
            return 'register_failed';
        }
        self::$registering = true;
        $replaced = $counted = null;
        try {
            // the session replaced gives its place to this one: not counted in the limits, and touched only once this one is
            // registered (before, removed first: a refusal after it, too many starts, left it neither running nor audited)
            $there = $o !== null && self::info($old) !== null;   // (one still there may have ended meanwhile: its own end did this)
            $all   = array_filter(self::active(), static fn(array $s): bool => !$there || $s['sid'] !== $old);
            if ($perUser > 0 && count(array_filter($all, static fn($s) => $s['uid'] === $info['uid'])) >= $perUser) {
                return 'too_many_sessions';
            }
            if ($total > 0 && self::inUse($all) >= $total) {
                return 'busy';
            }
            // the sessions with its computer at once ($perTarget, the administrator's: Connections::targetLimit), by its
            // target (Connections::targetKey)
            if ($perTarget > 0 && count(array_filter($all, static fn(array $s): bool => ($s['target'] ?? null) === ($info['target'] ?? ''))) >= $perTarget) {
                return 'conn_in_use';
            }
            // (before, how many at once only: an account taken over could open and close its sessions in a loop)
            $perMin = max(0, (int)Config::get('session_starts_per_minute'));
            $uid    = (string)($info['uid'] ?? '');
            $starts = $perMin > 0 ? Store::read('run/starts') : [];
            $recent = array_values(array_filter((array)($starts[$uid] ?? []), static fn($t): bool => is_int($t) && $t > time() - 60));
            if ($perMin > 0 && count($recent) >= $perMin) {
                return 'too_many_starts';
            }
            // a sid used before is never taken again (the page makes it: its audit lines, recordings and trace are that
            // session's). Before, one that had ended could be started again by another user who had learnt it (a guest's
            // link, the administrators' list), its lines and usage mixed with the first one's
            if (!self::claim($sid) || !self::put($sid, $info + ['sid' => $sid, 'started' => date('c')])) {
                return 'register_failed';
            }
            // what the one replaced counted, once: also one that ended (its server ended it, say: the page connects again by
            // itself all the same) and took its registration with it
            $left = $old !== '' ? Rdp\Counted::left(self::file($old, 'carry')) : null;
            if ($same($left)) {
                $counted = $left;
                @unlink(self::file($old, 'carry'));
            }
            if ($there) {
                $replaced = $o + ['running' => $running, 'missed' => Rdp\Counted::missed($counted ?? [])];
                if ($running) {
                    // its process ends (told above) and gives back its own files and their quota: only unregistered here.
                    // Before, given back here as well, without a lock it respects: twice when both counted them first
                    @unlink(self::file($old, 'json'));
                } else {
                    Files::charge($o['uid'], -self::quotaBytes($old));
                    self::cleanup($old);
                    self::noteCut(time() - (int)strtotime((string)($o['started'] ?? 'now')));   // how long it lasted (see cutLimit)
                }
            }
            if ($perMin > 0) {
                Store::update('run/starts', static function (array &$s) use ($uid): void {
                    foreach ($s as $u => $ts) {                  // (those of a minute ago go)
                        $s[$u] = array_values(array_filter((array)$ts, static fn($t): bool => is_int($t) && $t > time() - 60));
                        if ($s[$u] === []) {
                            unset($s[$u]);
                        }
                    }
                    $s[$uid][] = time();
                });
            }
        } finally {
            self::$registering = false;
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $s    = new self($sid);
        $s->replaced = $replaced;
        $s->counted  = new Rdp\Counted(self::file($sid, 'carry'), array_intersect_key($info, ['uid' => 0, 'wid' => 0, 'token' => 0]), $counted);
        $path = self::sockPath($sid);
        @unlink($path);
        // its socket, mode file (on Windows the secret of its TCP port) and queue: this account's only
        $old = umask(0077);
        $ok  = Config::get('ipc') !== 'file' && function_exists('stream_socket_server');
        // Windows has no Unix sockets for PHP: a TCP port of this computer only (127.0.0.1), whose messages must start with
        // a secret of the session kept in its mode file. The queue file it used instead was read every 20 ms: each key,
        // mouse move and frame acknowledgement waited up to 20 ms for it. That port its own (listenLocal, PHP's sockets
        // extension): bound as PHP binds, another account of the computer could bind it too and take the session's secret
        // from the connections it got. Without the extension, the queue file
        $tcp = $ok && PHP_OS_FAMILY === 'Windows';
        $srv = !$ok ? false : ($tcp ? self::listenLocal() ?? false : @stream_socket_server('unix://' . $path, $en, $es));
        if ($srv !== false) {
            stream_set_blocking($srv, false);
            $s->server = $srv;
            if ($tcp) {
                $s->secret = bin2hex(random_bytes(16));
                $port      = (int)substr((string)strrchr((string)stream_socket_get_name($srv, false), ':'), 1);
                file_put_contents(self::file($sid, 'mode'), "tcp:$port:" . $s->secret);
            } else {
                file_put_contents(self::file($sid, 'mode'), 'sock');
            }
        } else {
            $s->queue = self::file($sid, 'q');
            file_put_contents($s->queue, '');
            file_put_contents(self::file($sid, 'mode'), 'file');
        }
        umask($old);
        foreach (['mode', 'q'] as $ext) {
            is_file(self::file($sid, $ext)) && @chmod(self::file($sid, $ext), 0600);   // (also where umask is not honoured)
        }
        return $s;
    }

    /**
     * The session is still registered (touched as alive, unless $touch says no); false once its file is gone (removed as
     * stale: not made again). An end written in it (see kill) is read by the next read(), as its message: its file is read
     * only when its size says there is one (see put).
     */
    public function heartbeat(bool $touch = true): bool
    {
        if (!self::registered($this->sid, $touch, $bytes)) {
            return false;
        }
        if ($this->end === null && $bytes % 2 === 1) {
            $why       = self::info($this->sid)['end'] ?? null;
            $this->end = is_string($why) ? "\x09" . $why : null;
        }
        return true;
    }

    /** The end asked for in its registration, as its message (see heartbeat): for who does not read() now; null: none. */
    public function ending(): ?string
    {
        return $this->end;
    }

    /** Streams to watch with stream_select (in queue-file mode only the WebSocket service's input, if any). */
    public function streams(): array
    {
        $in = Http::$serviceIn !== null && !Http::$serviceEnded && is_resource(Http::$serviceIn) ? [Http::$serviceIn] : [];
        return $this->server === null ? $in : [$this->server, ...$this->conns, ...$in];
    }

    public function polling(): bool
    {
        return $this->queue !== null;
    }

    /**
     * Returns complete messages received since the last call. $ready: the streams stream_select() found readable (null: any
     * may be); new connections are looked for when the listening socket is one of them (trying in every turn cost the stream
     * loop 8-11 µs on Windows), or 20 ms after the last look: with TLS data already decrypted, stream_select gives that
     * stream alone without asking the system, and the listening socket was left out (input waited while the server drew).
     */
    public function read(?array $ready = null): array
    {
        if ($this->server !== null) {
            $look = $ready === null || in_array($this->server, $ready, true) || microtime(true) - $this->lookedAt > 0.02;
            if ($look) {
                $this->lookedAt = microtime(true);
            }
            while ($look && ($c = @stream_socket_accept($this->server, 0)) !== false) {
                if (count($this->conns) >= 128 && !$this->makeRoom()) {   // (a local process opening connections it never ends)
                    fclose($c);
                    continue;
                }
                stream_set_blocking($c, false);
                $this->conns[]                     = $c;
                $this->since[array_key_last($this->conns)] = microtime(true);
            }
            // each connection brings one whole message (send()): kept apart until it has all arrived. Added to one buffer
            // as it came, a large one (a paste) arriving in pieces had the browser's other requests in between, and the
            // session's input stopped for good
            foreach ($this->conns as $i => $c) {
                $b = $this->part($i, $c);
                // dropped: more than a message can be, never finished, or (TCP: any process of this computer can connect) not
                // started with the session's secret, as soon as its 32 bytes are there. Before, such a connection was kept until
                // its 10 s, 128 at once with up to 4 MB each, and one that said it was a guest never: a local process held the
                // session's input and memory (a guest's whole is taken out of these at once, below)
                // (the 10 s only for one not yet at its end: one whole by now, its last part come while the loop was held, a
                // reconnection, a redirect, was dropped with it)
                // (TCP: one that has not shown the secret within 2 s, as a sender does at once, no longer kept for 10 s)
                if (strlen($b) > self::MESSAGE_MAX || isset($this->since[$i]) && !feof($c)
                        && microtime(true) - $this->since[$i] > ($this->secret !== null && strlen($b) < 32 ? 2 : 10)
                    || $this->stranger($b)) {
                    fclose($c);
                    unset($this->conns[$i], $this->parts[$i], $this->since[$i]);
                    continue;
                }
                $p = $this->secret === null ? 0 : 32;
                if (strlen($b) >= $p + 22 && substr($b, $p, 6) === self::WATCH) {   // a guest (its secret checked above): kept open, shown the session
                    $id = substr($b, $p + 6, 16);
                    unset($this->conns[$i], $this->parts[$i], $this->since[$i]);
                    if (count($this->viewers) + count($this->joining) >= self::MAX_VIEWERS || !preg_match('/^[0-9a-f]{16}$/D', $id)) {
                        fclose($c);
                        continue;
                    }
                    $this->joining[] = [$c, $id, ''];
                    $this->events[]  = "\x21" . $id;
                    continue;
                }
                if (feof($c)) {
                    fclose($c);
                    if ($this->secret !== null) {     // TCP: what comes after the session's secret (checked above)
                        $b = strlen($b) > 32 ? substr($b, 32) : '';
                    }
                    if (strlen($b) >= 4 && strlen($b) === 4 + unpack('V', $b)[1]) {   // a sender that died halfway: nothing
                        $this->pending .= $b;
                    }
                    unset($this->conns[$i], $this->parts[$i], $this->since[$i]);
                }
            }
            foreach ($this->viewers as $i => [$c]) {   // a guest that left (they send nothing): let go
                if (@fread($c, 1) === '' && feof($c)) {
                    @fclose($c);
                    unset($this->viewers[$i]);
                }
            }
        } else {
            clearstatcache(true, $this->queue);
            $size = (int)@filesize($this->queue);
            if ($size > 0) {
                $h = fopen($this->queue, 'r+');
                flock($h, LOCK_EX);
                $this->pending .= (string)stream_get_contents($h);
                ftruncate($h, 0);
                flock($h, LOCK_UN);
                fclose($h);
            }
        }
        if (Http::$serviceIn !== null) {
            // the browser's messages through the WebSocket service, on the session's own input (Http::serviceRead): each as
            // a connection brings one, checked there (browserOk) and again here. Read when the select says it has some (or
            // without a select): what Http::aborted() read meanwhile is taken below anyway
            if ($ready === null || in_array(Http::$serviceIn, $ready, true)) {
                Http::serviceRead();
            }
            $b = Http::$serviceInput;
            for ($at = 0; strlen($b) - $at >= 4 && strlen($b) - $at - 4 >= ($n = unpack('V', $b, $at)[1]); $at += 4 + $n) {
                if (self::browserOk($m = substr($b, $at + 4, $n))) {
                    $this->pending .= pack('V', $n);
                    $this->pending .= $m;                   // (two appends: no third copy of the message)
                }
            }
            // (one longer than a message can be: what follows cannot be told apart, so it is all left out)
            Http::$serviceInput = strlen($b) - $at >= 4 && unpack('V', $b, $at)[1] > self::MESSAGE_MAX ? '' : (string)substr($b, $at);
        }
        // (walked with an offset, what is left cut once: before, the rest was copied after every message, and a burst of
        // small ones took the square of their number)
        $p   = $this->pending;
        $len = strlen($p);
        for ($at = 0; $len - $at >= 4 && $len - $at - 4 >= ($n = unpack('V', $p, $at)[1]); $at += 4 + $n) {
            $seq = $n >= 4 ? unpack('V', $p, $at + 4)[1] : -1;
            if ($seq === self::OUT_OF_BAND || $seq === self::GUEST_INPUT) {   // an administrator's kill, a share revoked; a guest's input
                $this->events[] = ($seq === self::GUEST_INPUT ? "\x22" : '') . substr($p, $at + 8, $n - 4);
                continue;
            }
            if ($seq >= $this->seq && !isset($this->held[$seq])) {
                $this->held[$seq] = [microtime(true), (string)substr($p, $at + 8, $n - 4)];
            }
        }
        $this->pending = $at > 0 ? (string)substr($p, $at) : $p;
        unset($p);
        $out          = $this->end !== null ? [$this->end, ...$this->events] : $this->events;   // first, in the order they came
        $this->events = [];
        // the browser sends several requests in parallel: deliver them in sequence order
        while (isset($this->held[$this->seq])) {
            $out[] = $this->held[$this->seq][1];
            unset($this->held[$this->seq++]);
        }
        if ($this->held) {
            // one missing: gone on without it once any of those after it has waited its time, and without the next ones missing
            // before each that has too (one lost after another: no wait of its own each). More of them than a message can be
            // (each with what keeping it takes), which no page sends: a quarter of it, as before
            $since = microtime(true) - (array_sum(array_map(static fn(array $h): int => strlen($h[1]) + 256, $this->held)) > self::MESSAGE_MAX ? self::GAP_WAIT / 4 : self::GAP_WAIT);
            if (min(array_column($this->held, 0)) < $since) {
                ksort($this->held);
                $last = max(array_keys(array_filter($this->held, static fn(array $h): bool => $h[0] < $since)));
                foreach ($this->held as $seq => [, $m]) {
                    if ($seq > $last && $seq !== $this->seq) {
                        break;
                    }
                    $out[] = $m;
                    unset($this->held[$seq]);
                    $this->seq = $seq + 1;
                }
            }
        }
        return $out;
    }

    /**
     * Whether $token is the input token of running session $sid: its file keeps the token's SHA-256, never the token (a copy
     * of the data folder gives no keyboard); a session started before that change kept the token itself (32 characters).
     * rdp.php?a=send reads a message only then, and the WebSocket service takes one only then.
     */
    public static function tokenOk(string $sid, string $token): bool
    {
        $want = (string)(self::info($sid)['token'] ?? '');
        return $want !== '' && $token !== '' && hash_equals($want, strlen($want) === 64 ? hash('sha256', $token) : $token);
    }

    /**
     * A message of the session's own browser, its input token checked before: 204 delivered, 410 the session is gone, 404
     * not one it may send (type 9 and those from 32 up are not the browser's; out of order, Sessions::OUT_OF_BAND, only what it
     * says of the picture, drawn or wanted whole, which waits behind no key, its camera's
     * pictures, its folder's answers, its recording's video, which no key waits behind, and whether it is seen, which its
     * worker says too). rdp.php?a=send.
     */
    public static function fromBrowser(string $sid, string $body): int
    {
        if (!self::browserOk($body)) {
            return 404;
        }
        return self::send($sid, $body) ? 204 : 410;
    }

    /** Whether $body is a message the browser may send (see fromBrowser). */
    public static function browserOk(string $body): bool
    {
        return strlen($body) >= 5 && ord($body[4]) !== 9 && ord($body[4]) < 0x20
            && (unpack('V', $body)[1] < self::GUEST_INPUT || (unpack('V', $body)[1] === self::OUT_OF_BAND && in_array(ord($body[4]), [3, 6, 10, 18, 20, 21, 22], true)));
    }

    /**
     * Delivers a message to a running session; $wait: seconds to reach its process at most (on Windows a process gone took
     * them all: a connection to a closed local port is tried again there for 2 s, see register()).
     */
    public static function send(string $sid, string $msg, float $wait = 2.0): bool
    {
        if (!self::validSid($sid)) {            // its callers check it, but a path from elsewhere must never be written
            return false;
        }
        $frame = pack('V', strlen($msg)) . $msg;
        $mode  = (string)@file_get_contents(self::file($sid, 'mode'));
        if (preg_match('/^tcp:(\d{1,5}):([0-9a-f]{32})$/D', $mode, $t)) {
            $c = @stream_socket_client('tcp://127.0.0.1:' . $t[1], $en, $es, $wait);
            if ($c === false) {
                return false;
            }
            $ok = fwrite($c, $t[2] . $frame) === 32 + strlen($frame);
            fclose($c);
            return $ok;
        }
        if ($mode === 'sock') {
            $c = @stream_socket_client('unix://' . self::sockPath($sid), $en, $es, $wait);
            if ($c === false) {
                return false;
            }
            $ok = fwrite($c, $frame) === strlen($frame);
            fclose($c);
            return $ok;
        }
        if ($mode === 'file') {                 // at most 16 MB waiting (while connecting nothing is read)
            clearstatcache(true, self::file($sid, 'q'));
            return (int)@filesize(self::file($sid, 'q')) + strlen($frame) <= 16777216
                && file_put_contents(self::file($sid, 'q'), $frame, FILE_APPEND | LOCK_EX) !== false;
        }
        return false;
    }

    /**
     * Asks a session to end; $why ('signed_out') tells the page why, else an administrator ended it. Written in its
     * registration, where its next heartbeat sees it (within 15 s), and sent to it, which ends it at once. Before, only
     * sent: with its queue file or its port's waiting line full (its own user can fill them) the message was lost, said as
     * done, and the session went on for hours. False: neither could be done (it ended by itself, or the disk is full).
     */
    public static function kill(string $sid, string $why = ''): bool
    {
        $noted = self::rewrite($sid, static function (array &$i) use ($why): void {
            $i['end'] ??= $why;
        });
        return self::send($sid, pack('V', self::OUT_OF_BAND) . "\x09" . $why) || $noted;
    }

    /** Bytes of a session's clipboard files and print jobs: counted in its user's quota until the session ends. */
    public static function quotaBytes(string $sid): int
    {
        if (!self::validSid($sid)) {
            return 0;
        }
        clearstatcache();          // (PHP 8.1/8.2: the size this process saw of a file copied again since, by an upload)
        return (int)array_sum(array_map(static fn($f) => (int)@filesize($f),
            preg_grep('~/(\d{1,4}|image\.dib|print-\d+)$~', glob(Config::dir('tmp/' . $sid) . '/*') ?: [])));
    }

    /** Removes the files of a session, its uploads and print jobs too (a process killed by the hosting leaves them). */
    public static function cleanup(string $sid): void
    {
        if (!self::validSid($sid)) {            // nothing removed out of the folder of the sessions
            return;
        }
        foreach (['mode', 'json', 'q'] as $ext) {        // (the mode file first: see putRunning)
            @unlink(self::file($sid, $ext));
        }
        @unlink(self::sockPath($sid));
        Files::remove(Config::dir('tmp/' . $sid));
    }

    /** What the owner's browser was sent, to every guest too: a guest that cannot keep up (8 MB waiting) is let go. */
    public function toViewers(string $data): void
    {
        foreach ($this->viewers as $i => [$c, $id, $wait]) {
            $wait .= $data;
            $n     = @fwrite($c, $wait);
            if ($n === false || feof($c) || strlen($wait) - (int)$n > self::VIEWER_BUFFER) {
                @fclose($c);
                unset($this->viewers[$i]);
                continue;
            }
            $this->viewers[$i][2] = (string)substr($wait, (int)$n);
        }
    }

    /**
     * The shares with control whose guests have not used it for $limit seconds ($at: share id => when they last used it or
     * came; 0: never ends): their control ended (they watch on), their guests sent $frame($id) (that it ended). Returns their
     * ids, out of $at.
     */
    public function endIdleControls(string $sid, array &$at, int $now, int $limit, callable $frame): array
    {
        $ended = [];
        foreach ($limit > 0 ? $at : [] as $id => $t) {
            if ($now - $t < $limit) {
                continue;
            }
            unset($at[$id]);
            if (self::controlEnd($sid, (string)$id)) {
                $this->toViewersOf((string)$id, $frame((string)$id));
                $ended[] = (string)$id;
            }
        }
        return $ended;
    }

    /** What only the guests of share $id are sent (whole frames, between the session's own). */
    public function toViewersOf(string $id, string $data): void
    {
        foreach ($this->viewers as $i => [, $vid]) {
            if ($vid === $id) {
                $this->viewers[$i][2] .= $data;
            }
        }
        $this->toViewers('');
    }

    /** Lets go of the guests of share $id (revoked), or of all of them; returns how many remain. */
    public function dropViewers(?string $id = null): int
    {
        foreach (['viewers', 'joining'] as $list) {
            foreach ($this->{$list} as $i => [$c, $vid]) {
                if ($id === null || $vid === $id) {
                    @fclose($c);
                    unset($this->{$list}[$i]);
                }
            }
        }
        return count($this->viewers);
    }

    /** The guests that came are sent the session from now on (the stream starts anew here); returns how many watch. */
    public function admitViewers(): int
    {
        array_push($this->viewers, ...$this->joining);
        $this->joining = [];
        return count($this->viewers);
    }

    /** Guests that came and wait for the reconnection that shows them the session. */
    public function joiningCount(): int
    {
        return count($this->joining);
    }

    public function viewerCount(): int
    {
        return count($this->viewers);
    }

    // ---- sharing: a link for a guest, view only or with control, while the session runs

    /**
     * A new share of session $sid ('view' or 'control'), for $minutes or (0) as long as the session: [id, secret]. Its file keeps the secret's SHA-256, never the
     * secret, which goes only in the link the owner gives (sid.secret). [] when it has MAX_SHARES (counted as it is written:
     * before, api.php counted them first, and several asked for at once were all given). Null when the session uses the queue
     * file (no sockets: a guest cannot be sent the session).
     */
    public static function share(string $sid, string $mode, int $minutes = 0): ?array
    {
        $info = self::info($sid);
        if ($info === null || (string)@file_get_contents(self::file($sid, 'mode')) === 'file') {
            return null;
        }
        $id     = bin2hex(random_bytes(8));
        $secret = Crypto::b64url(random_bytes(24));
        $full   = false;
        $saved  = self::rewrite($sid, static function (array &$i) use ($id, $secret, $mode, $minutes, &$full): void {
            if ($full = count((array)($i['shares'] ?? [])) >= self::MAX_SHARES) {
                return;
            }
            $i['shares'][$id] = ['hash' => hash('sha256', $secret), 'mode' => $mode === 'control' ? 'control' : 'view', 'created' => date('c')]
                + ($minutes > 0 ? ['expires' => time() + $minutes * 60] : []);   // (else, with the session)
        });
        return $full ? [] : ($saved ? ['id' => $id, 'secret' => $secret] : null);   // (a link never saved is never given)
    }

    /**
     * What session $sid's process says of itself for the administration's status: the memory it takes now and at most ('mem',
     * 'mem_peak', once a minute) and how many guests watch it ('viewers', when it changes). Other keys are left out.
     */
    public static function report(string $sid, array $what): bool
    {
        $what = array_map('intval', array_intersect_key($what, ['mem' => 0, 'mem_peak' => 0, 'viewers' => 0]));
        return $what !== [] && self::rewrite($sid, static function (array &$i) use ($what): void {
            $i = array_replace($i, $what);
        });
    }

    /**
     * Whether session $sid is recorded, and who started it ($by: 'policy', 'admin' or 'owner'; null: not recorded), as the
     * session says once it did (its page, its guests and the active sessions read it here).
     */
    public static function recording(string $sid, ?string $by): bool
    {
        return self::rewrite($sid, static function (array &$i) use ($by): void {
            $i['record']    = $by !== null;
            $i['record_by'] = $by;
        });
    }

    /**
     * Asks session $sid to start or stop its recording ($on), on behalf of $by (a user name) as an administrator or as the
     * session's user (rdp.php decides what each may do); false when the session is not running.
     */
    public static function record(string $sid, bool $on, string $by, bool $asAdmin): bool
    {
        return self::validSid($sid) && self::info($sid) !== null
            && self::send($sid, pack('V', self::OUT_OF_BAND) . "\x23" . json_encode(['on' => $on, 'by' => $by, 'as' => $asAdmin ? 'admin' : 'owner']));
    }

    /** Share $id's guests no longer have control (they watch on): false when it had none, or the session ended. */
    public static function controlEnd(string $sid, string $id): bool
    {
        $had = false;
        return self::rewrite($sid, static function (array &$i) use ($id, &$had): void {
            if (($i['shares'][$id]['mode'] ?? '') === 'control') {
                [$i['shares'][$id]['mode'], $had] = ['view', true];
            }
        }) && $had;
    }

    /** The shares of session $sid past their time (their ids). */
    public static function expiredShares(string $sid): array
    {
        $out = [];
        foreach ((array)(self::info($sid)['shares'] ?? []) as $id => $s) {
            if (!empty($s['expires']) && (int)$s['expires'] <= time()) {
                $out[] = (string)$id;
            }
        }
        return $out;
    }

    /** Share $id revoked: its guests are let go at once. */
    public static function unshare(string $sid, string $id): bool
    {
        $had   = false;
        $saved = self::rewrite($sid, static function (array &$i) use ($id, &$had): void {
            $had = isset($i['shares'][$id]);
            unset($i['shares'][$id]);
        });
        $had = $had && $saved;                          // (not saved: the link would still open the session: said as not done)
        if ($had) {
            self::send($sid, pack('V', self::OUT_OF_BAND) . "\x20" . $id);
        }
        return $had;
    }

    /**
     * The share of a guest's link (sid.secret): [sid, share id, mode, the session's info], or null. Within what the
     * administrator allows (share_mode): none when sharing is off; a link with control taken as one to watch when only
     * watching is allowed (its guests' keys and mouse refused from then on).
     */
    public static function findShare(string $link): ?array
    {
        $limit = Settings::get('share_mode');
        if ($limit === 'off') {
            return null;
        }
        [$sid, $secret] = explode('.', $link, 2) + [1 => ''];
        $info = self::validSid($sid) && $secret !== '' ? self::info($sid) : null;
        foreach ((array)($info['shares'] ?? []) as $id => $s) {
            if (!empty($s['expires']) && (int)$s['expires'] <= time()) {
                continue;                                // (past its time: the session lets its guests go)
            }
            if (hash_equals((string)$s['hash'], hash('sha256', $secret))) {
                return [$sid, (string)$id, $limit === 'view' ? 'view' : $s['mode'], $info];
            }
        }
        return null;
    }

    /** A guest's connection to the running session (its share id said first): the session's stream comes on it. */
    public static function watch(string $sid, string $id)
    {
        $mode = (string)@file_get_contents(self::file($sid, 'mode'));
        $c    = false;
        if (preg_match('/^tcp:(\d{1,5}):([0-9a-f]{32})$/D', $mode, $t)) {
            $c = @stream_socket_client('tcp://127.0.0.1:' . $t[1], $en, $es, 2);
            $c !== false && fwrite($c, $t[2] . self::WATCH . $id);
        } elseif ($mode === 'sock') {
            $c = @stream_socket_client('unix://' . self::sockPath($sid), $en, $es, 2);
            $c !== false && fwrite($c, self::WATCH . $id);
        }
        return $c === false ? null : $c;
    }

    /**
     * A running session's file, written under the registry's lock: false when it could not be, or when the session ended
     * while it was written (its end, without this lock, removes the mode file first: see cleanup), its file not left behind.
     * Before, made again after its end: counted in the limits and listed as running for up to a minute.
     */
    private static function putRunning(string $sid, array $info): bool
    {
        if (!self::put($sid, $info)) {
            return false;
        }
        clearstatcache(true, self::file($sid, 'mode'));
        if (!is_file(self::file($sid, 'mode'))) {
            @unlink(self::file($sid, 'json'));
            return false;
        }
        return true;
    }

    /** Changes the file of a running session under the registry's lock: false when it has ended or could not be written. */
    private static function rewrite(string $sid, callable $fn): bool
    {
        $lock = self::registry();
        if ($lock === false) {
            return false;
        }
        try {
            $info = self::info($sid);
            if ($info === null || !is_file(self::file($sid, 'mode'))) {   // (ended meanwhile: its file is not made again)
                return false;
            }
            $fn($info);
            return self::putRunning($sid, $info);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Marks $sid used (an empty file run/used/<its first 2 characters>/<sid>, kept as long as the audit keeps its lines:
     * forgetUsed()); false if it already was. Under register.lock.
     */
    private static function claim(string $sid): bool
    {
        $dir = Config::dir('run/used/' . substr($sid, 0, 2));
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $h = @fopen("$dir/$sid", 'x');
        if ($h === false) {
            return !file_exists("$dir/$sid");        // (one that cannot be made: the registration says if the folder can be written)
        }
        fclose($h);
        return true;
    }

    /**
     * The marks of sessions older than the audit's retention days go (none when it keeps everything): one of the 256
     * folders a call, the housekeeping's (each looked at every 256 hours), so that no call walks them all.
     */
    public static function forgetUsed(int $now): void
    {
        $days = (int)Settings::get('audit_retention_days');
        if ($days <= 0) {
            return;
        }
        clearstatcache();                        // (a time PHP kept of a mark looked at before, changed since: not taken)
        foreach (glob(Config::dir('run/used/' . sprintf('%02x', intdiv($now, 3600) % 256)) . '/*') ?: [] as $f) {
            if ((int)@filemtime($f) < $now - $days * 86400 - 86400) {
                @unlink($f);
            }
        }
    }

    /**
     * Writes a session's file whole (a reader never sees half of it). On Windows a file another request is reading cannot be
     * replaced ("Access denied"): tried again for up to half a second; false if it never could (the temporary file removed).
     * With an end asked for in it (see kill) its size is odd, and without one even: a session looks at its file's time and size
     * each 15 s, and need not read it to know.
     */
    private static function put(string $sid, array $info, string $ext = 'json'): bool
    {
        $file = self::file($sid, $ext);
        $tmp  = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $old  = umask(0077);                     // (this account's only, as the stores: never readable by other sites' users)
        $body = (string)json_encode($info);
        $ok   = file_put_contents($tmp, strlen($body) % 2 === (int)isset($info['end']) ? $body : $body . ' ');
        umask($old);
        if ($ok === false) {
            @unlink($tmp);
            return false;
        }
        @chmod($tmp, 0600);
        for ($i = 0; !@rename($tmp, $file); $i++) {
            if ($i >= 50) {
                @unlink($tmp);
                return false;
            }
            usleep(10000);
        }
        return true;
    }

    /**
     * What connection $c, the one numbered $i, has brought so far, with what has just come. Nothing more read once it is more
     * than a message can be, or it does not start with the session's secret (read() drops it then): before, a process of this
     * computer that sent without pause, with no secret, held the session for as long as it did.
     */
    private function part(int $i, $c): string
    {
        $this->parts[$i] ??= '';
        while (strlen($this->parts[$i]) <= self::MESSAGE_MAX && !$this->stranger($this->parts[$i]) && ($d = fread($c, 65536)) !== false && $d !== '') {
            $this->parts[$i] .= $d;                          // (added to it where it is: 8 KB come at a time, and a copy of all
        }                                                    // so far for each held the session 0.4 to 1.5 s with 4 MB)
        return $this->parts[$i];
    }

    /** (TCP) Whether what a connection has brought starts with something else than the session's secret. */
    private function stranger(string $b): bool
    {
        return $this->secret !== null && strlen($b) >= 32 && !hash_equals($this->secret, substr($b, 0, 32));
    }

    /**
     * (TCP) With 128 connections being read, the oldest that has not shown the session's secret (what it brought read first)
     * makes room for a new one; false when all have. Before, the new one was refused: a local process (any account can
     * connect to 127.0.0.1) that kept 128 open, opening them again as they were dropped, held the session's input and its end.
     */
    private function makeRoom(): bool
    {
        foreach ($this->conns as $i => $c) {
            $b = $this->part($i, $c);
            if ($this->secret !== null && strlen($b) < 32 || $this->stranger($b)) {
                fclose($c);
                unset($this->conns[$i], $this->parts[$i], $this->since[$i]);
                return true;
            }
        }
        return false;
    }

    /** The session's end: what its channels counted is left for the session its page opens in its place (see Rdp\Counted). */
    public function close(): void
    {
        $this->dropViewers();
        foreach ($this->conns as $c) {
            @fclose($c);
        }
        if ($this->server !== null) {
            @fclose($this->server);
        }
        $this->counted->close();
        self::cleanup($this->sid);
    }
}
