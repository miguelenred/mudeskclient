<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/**
 * A backup of the installation, encrypted with a password of its own, and its restore.
 *
 * What it carries: the users, settings, connections (the administrator's and each user's), the certificates trusted and
 * fixed, the audit and the keys of the data (secret.php: the stored secrets, recordings and tokens; audit-key.php: the
 * audit's signature); the users' folders and the recordings when asked. Never what passes (sessions running, web sessions,
 * temporary files, locks, the limits of sign-in attempts, what TLS each computer took).
 *
 * The file: MAGIC, a salt, the PBKDF2 rounds; then chunks of 1 MB [u32 length][u8 last][12-byte nonce][AES-256-GCM][tag],
 * each authenticated with its number and whether it is the last (a chunk cut, moved, or one more after the last is refused).
 * Inside: records [u16 name length][name][u64 size][bytes], the first one ".manifest" (JSON: version, when, by whom, what).
 * Written and read as it goes: never the whole of it in memory.
 */
final class Backup
{
    public const MAGIC = "MUDESKBK1\n";
    public const OPTIONAL = ['files', 'recordings'];
    private const CHUNK = 1048576, ROUNDS = 400000, ROUNDS_MAX = 5000000;
    private const DIRS = ['connections', 'hosts', 'audit', 'files', 'recordings'];
    private const KEYS = ['secret.php', 'audit-key.php'];
    /** What a key file starts with (as Crypto and Audit write them): PHP shows nothing even if the data folder were served */
    private const KEY_HEAD = "<?php exit; ?>\n";
    // (rdg.json: the gateway's identifiers; brought back, one revoked after the copy was made would open again;
    // sessionlimit.json: the new web sessions of each address this hour, as ratelimit.json)
    private const SKIP = ['ratelimit.json', 'auditlimit.json', 'sessionlimit.json', 'tls.json', 'rdg.json'];

    /** @var (\Closure(string, string): bool)|null how an item is moved (rename); the tests make one fail */
    public static ?\Closure $move = null;

    /** Seconds a restore waits for the running sessions to end: more than a dead one's registration lasts (60 s untouched,
     *  see Sessions), so that only a session still running stops it; the tests make it short */
    public static int $waitSessions = 70;

    /** Seconds a restore waits for the requests in progress (enter()) to end before it goes ahead; the tests make it short */
    public static float $waitRequests = 15.0;

    /** Seconds back() goes on trying to put back what it cannot: an antivirus lets go of a file sooner (the longest of 545
     *  folders just written, on a busy Windows 11, 1.5 s); the tests make it short */
    public static float $tryFor = 3.0;

    /** Seconds the requests are held off, at most, by users that cannot be put back (back()) and by a flag nobody can put
     *  right (repair(), and 1.5.0's: restoring()); the tests make it short */
    public static int $undoFor = 300;

    /** What a restore under way does, a store of the data folder (note()); without .json, 1.5.0's flag */
    private const PLAN = 'run/restoring';

    /** @var resource|null this request's shared hold of run/requests.lock (enter()) */
    private static $gate = null;

    /** @var resource|null the hold of run/restore.lock of the request that restores (alone()) */
    private static $mine = null;

    /**
     * What the last restore did with the audit it replaced, for its audit line (over(), backup_restore): the hash of that
     * audit's last line and the folder of the data folder it is kept in (see keepAudit()); empty when there was none.
     * @var array{old_audit_last?: string, old_audit_kept?: string}
     */
    public static array $auditKept = [];

    /**
     * Called for every request (Http::guard): false while a restore puts a backup in place (the request is answered 503);
     * else the request holds run/requests.lock shared until it ends (or leave()), and a restore waits for it before it
     * moves anything. Before, a request that had come in just before kept writing meanwhile: a store saved over the one just
     * put in place (the restore undone for it, silently), an audit line signed with the key the restore had replaced.
     * (The lock is in run/, which a restore does not move: Windows renames no folder with a file open in it.)
     * One cut off is put right by the web request refused (repair(), Http::guard), never here: who only asks moves nothing.
     * $wait false (the WebSocket service's loop, which every connection through it waits on): with a restore holding the lock,
     * false at once.
     */
    public static function enter(bool $wait = true): bool
    {
        if (self::restoring()) {
            return false;
        }
        $held = 0;
        // (waits while a restore moves things: then the flag says what to do)
        self::$gate ??= @Store::hold(Config::dir('run/requests.lock'), $wait ? LOCK_SH : LOCK_SH | LOCK_NB, $held) ?: null;
        if ($held === 1 || self::restoring(null, false)) {   // (one started meanwhile; never 1.5.0's: it moves nothing while this is held)
            self::leave();
            return false;
        }
        return true;
    }

    /**
     * This request's hold let go (restore(): its own is not waited for). Not for a download: on Windows a file still open in
     * a folder stops that folder's move, so a restore had better wait for it (up to $waitRequests).
     */
    public static function leave(): void
    {
        self::free(self::$gate);
    }

    /** @param resource|null $lock let go, if held */
    private static function free(&$lock): void
    {
        if ($lock !== null) {
            flock($lock, LOCK_UN);
            fclose($lock);
            $lock = null;
        }
    }

    /**
     * Whether $name (relative, with "/") is one a backup carries: never another path of the server. A user's folder whole,
     * whatever its files are called (a "yarn.lock" too: before, such names were left out, and a restore then removed them),
     * of the names the file manager and the drive can make; of the gateway's own, never its unfinished writes and locks.
     */
    public static function allowed(string $name): bool
    {
        $parts = explode('/', $name);
        if ($name === '' || strlen($name) > 65535 || in_array('', $parts, true) || in_array('.', $parts, true) || in_array('..', $parts, true)
            || preg_match('~[\x00-\x1f\\\\:*?"<>|]~', $name)) {
            return false;
        }
        // each name as the file manager takes it (Files::clean): never one the web server or PHP reads as configuration
        // (.htaccess, web.config, .user.ini), nor a Windows device. Before, a backup made by hand put one in a user's folder
        // (a name as Linux has it, with a dot or a space at its end, is one too: extract() writes it as Windows can)
        if (Files::clean($name, false) !== $name) {
            return false;
        }
        if ($parts[0] === 'files') {
            return count($parts) > 2;                // (beside the folders, each user's quota counter: counted again when missing)
        }
        if (preg_match('~\.(lock|tmp)$~', $name)) {
            return false;
        }
        if (count($parts) === 1) {
            return in_array($name, self::KEYS, true) || (preg_match('~^[a-z_]+\.json$~D', $name) && !in_array($name, self::SKIP, true));
        }
        return in_array($parts[0], self::DIRS, true);
    }

    /** The files a backup of now carries ($with: of OPTIONAL, those wanted): [name in it, path]. */
    public static function entries(array $with): array
    {
        $root = Config::dir();
        $out  = [];
        foreach (scandir($root) ?: [] as $f) {
            if (is_file("$root/$f") && self::allowed($f)) {
                $out[] = [$f, "$root/$f"];
            }
        }
        foreach (self::DIRS as $d) {
            if (in_array($d, self::OPTIONAL, true) && !in_array($d, $with, true)) {
                continue;
            }
            // (a recording whose session goes on stays out: no administrator follows a live session, see rdp.php's replay)
            $live = $d === 'recordings' ? array_flip(array_column(Recording::all(Recording::live(...)), 'id')) : [];
            foreach (self::under($d) as $e) {
                if (!isset($live[pathinfo($e[1], PATHINFO_FILENAME)])) {
                    $out[] = $e;
                }
            }
        }
        return $out;
    }

    /** The files of folder $d (of DIRS) a backup of now carries, as entries(). */
    private static function under(string $d): \Generator
    {
        $root = Config::dir();
        foreach (is_dir("$root/$d") ? self::walk("$root/$d") : [] as $file) {
            $name = substr($file, strlen($root) + 1);
            if (self::allowed($name)) {
                yield [$name, $file];
            }
        }
    }

    /**
     * The files under $dir, no link followed. A folder that goes away meanwhile is left out (before, the backup failed); one
     * that cannot be read throws: no backup without it.
     */
    private static function walk(string $dir): \Generator
    {
        $names = @scandir($dir);
        if ($names === false) {
            clearstatcache();
            if (is_dir($dir)) {
                throw new \RuntimeException('Backup: the folder ' . basename($dir) . ' cannot be read');
            }
            return;
        }
        foreach ($names as $n) {
            $p = "$dir/$n";
            if ($n === '.' || $n === '..' || Files::isLink($p)) {
                continue;
            }
            if (is_dir($p)) {
                yield from self::walk($p);
            } elseif (is_file($p)) {
                yield $p;
            }
        }
    }

    /** The key of $password and $salt (its rounds: the file's). */
    public static function key(string $password, string $salt, int $rounds = self::ROUNDS): string
    {
        return hash_pbkdf2('sha256', $password, $salt, $rounds, 32, true);
    }

    /**
     * Writes a backup of $entries to $out with $key (and its $salt), $manifest first. Returns the bytes written. A file that
     * goes away meanwhile is left out (as in a backup made a moment later); one that cannot be read, or grows shorter while it
     * is read, throws: the backup ends there without its last chunk, refused whole when restored. Before, such a file was
     * written as zeros, and the backup taken for good (a secret.php so restored stopped the whole installation). Except a
     * user's file or a recording (OPTIONAL) that grows shorter: what is missing of it is written as zeros (its user deleted or
     * emptied it meanwhile). Before, that made the whole backup fail: a user could keep every backup from being taken.
     * It throws too when a restore puts other data in place meanwhile (one waits for the requests in progress, not for ever):
     * before, the backup went on with some files of each, the keys of one and what the other had encrypted. $mark: mark() from
     * before $entries were listed, so that a restore that came while they were stops it too.
     */
    public static function write($out, string $key, string $salt, array $manifest, array $entries, ?string $mark = null): int
    {
        $total = (int)fwrite($out, self::MAGIC . $salt . pack('N', self::ROUNDS));
        [$buf, $index] = ['', 0];
        $before = $mark ?? self::restored();
        // (what ends the backup: a restore, when there was one, whatever it did to the file being read)
        $why    = static fn(string $else): \RuntimeException => new \RuntimeException(self::restored() !== $before ? 'a backup was restored meanwhile' : $else);
        $emit   = static function (string $plain, bool $last) use ($out, $key, $before, $why, &$index, &$total): void {
            if (self::restored() !== $before) {
                throw $why('');
            }
            $nonce = random_bytes(12);
            $ct    = (string)openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, self::MAGIC . pack('NC', $index, $last ? 1 : 0), 16);
            $total += (int)fwrite($out, pack('NC', strlen($ct), $last ? 1 : 0) . $nonce . $ct . $tag);
            $index++;
        };
        $push = static function (string $data) use (&$buf, $emit): void {
            $buf .= $data;
            while (strlen($buf) >= self::CHUNK) {
                $emit(substr($buf, 0, self::CHUNK), false);
                $buf = (string)substr($buf, self::CHUNK);
            }
        };
        // the audit as it was at one moment, under its lock: each day as long as it was then, its other files (.last) as they
        // were then. Before, a day and .last were read at different moments (a chunk sent to a slow browser between them): a
        // line written meanwhile was named by .last and missing from its day, and the restored log failed its verification.
        // Its days are held until this returns (Audit::holdDays), and one begun since $entries were listed is taken too
        $snap  = [];
        $audit = array_filter($entries, static fn(array $e): bool => str_starts_with((string)$e[0], 'audit/'));
        $all   = $audit !== [] ? Audit::holdDays() : false;
        if ($audit !== [] && ($l = @Store::hold(Config::dir('audit/.lock'), LOCK_SH)) !== false) {
            try {
                $listed = array_column($audit, 1, 0);
                foreach (self::under('audit') as $e) {
                    if (!isset($listed[$e[0]])) {
                        $audit[] = $entries[] = $e;
                    }
                }
                foreach ($audit as [$name, $path]) {
                    clearstatcache(true, $path);
                    $v = str_ends_with($name, '.jsonl') ? @filesize($path) : @file_get_contents($path);
                    if ($v !== false) {
                        $snap[$name] = $v;
                    }
                }
            } finally {
                self::free($l);
            }
        }
        $json = (string)json_encode($manifest + ['files' => count($entries)], Http::JSON);
        $push(pack('n', 9) . '.manifest' . pack('J', strlen($json)) . $json);
        foreach ($entries as [$name, $path]) {
            if (is_string($snap[$name] ?? null)) {
                $push(pack('n', strlen($name)) . $name . pack('J', strlen($snap[$name])) . $snap[$name]);
                continue;
            }
            $cap = $snap[$name] ?? null;                   // (an audit day: as long as it was with its .last)
            // a data store (its .lock beside it): read whole under its shared lock, as Store::read does, so it is never taken
            // between an update's steps, and a request saving it meanwhile waits for the read instead of failing (on Windows
            // a file open here cannot be replaced: "Cannot write store" after half a second)
            if (str_ends_with($path, '.json') && is_file("$path.lock") && ($l = @Store::hold("$path.lock", LOCK_SH)) !== false) {
                $data = @file_get_contents($path);
                self::free($l);
                if ($data === false) {
                    if (!file_exists($path)) {
                        continue;
                    }
                    throw $why("$name cannot be read");
                }
                $push(pack('n', strlen($name)) . $name . pack('J', strlen($data)) . $data);
                continue;
            }
            $h = is_file($path) ? @fopen($path, 'rb') : false;
            if ($h === false) {
                if (!file_exists($path)) {
                    continue;
                }
                throw $why("$name cannot be read");
            }
            // its size from what is read: a file of up to a chunk whole first (one being written meanwhile, as it is then)
            if (is_int($cap)) {
                $first = $cap > 0 ? (string)fread($h, min($cap, self::CHUNK)) : '';
                [$whole, $size] = [strlen($first) >= $cap, $cap];
            } else {
                $first = (string)fread($h, self::CHUNK);
                $whole = feof($h);
                $size  = $whole ? strlen($first) : max(strlen($first), (int)(fstat($h)['size'] ?? 0));
            }
            if ($whole) {
                // let go before it is sent: kept open while a slow browser took a chunk, on Windows no request could replace
                // it meanwhile (a store: "Cannot write store")
                fclose($h);
            }
            $push(pack('n', strlen($name)) . $name . pack('J', $size) . $first);
            for ($left = $size - strlen($first); $left > 0;) {
                $d = (string)fread($h, min(self::CHUNK, $left));
                if ($d === '' && in_array(explode('/', $name)[0], self::OPTIONAL, true)) {
                    $d = str_repeat("\0", min(self::CHUNK, $left));   // (a user's file or a recording: see above)
                } elseif ($d === '') {
                    fclose($h);
                    throw $why("$name grew shorter while it was read");
                }
                $push($d);
                $left -= strlen($d);
            }
            $whole || fclose($h);
        }
        $emit($buf, true);
        return $total;
    }

    /**
     * Reads backup $file with $password into folder $dir, every chunk checked: its manifest, or why not ('backup_password': the
     * first chunk does not open, a wrong password; 'backup_damaged': cut, changed or more after its end, a name it may not
     * carry (allowed()), a key file not behind its exit (KEY_HEAD); 'backup_format': not a
     * backup; 'backup_version': of a newer version; 'backup_restore': a file it could not write, the disk full, say). Its files
     * only for the server's account, as the gateway writes its own (before, the process's mask: a restored secret.php readable
     * by other accounts of a shared server). While it reads, $file and $dir say they are in use (housekeeping removes them
     * after an hour unused: a big backup can take longer).
     */
    public static function extract(string $file, string $password, string $dir): array|string
    {
        $h = @fopen($file, 'rb');
        if ($h === false || fread($h, strlen(self::MAGIC)) !== self::MAGIC) {
            $h && fclose($h);
            return 'backup_format';
        }
        $salt   = (string)fread($h, 16);
        $rounds = strlen($r = (string)fread($h, 4)) === 4 ? unpack('N', $r)[1] : 0;
        if (strlen($salt) !== 16 || $rounds < 1000 || $rounds > self::ROUNDS_MAX) {
            fclose($h);
            return 'backup_format';
        }
        $key = self::key($password, $salt, $rounds);
        [$index, $done, $pending, $rec, $out, $manifest] = [0, false, '', null, null, null];
        $fail = static function (string $why) use (&$out, $h): string {
            $out && fclose($out);
            fclose($h);
            return $why;
        };
        $seen = time();
        while (!$done) {
            if (time() - $seen >= 60) {
                @touch($file);
                @touch($dir);
                $seen = time();
            }
            $head = (string)fread($h, 5);
            if (strlen($head) < 5) {
                return $fail('backup_damaged');      // (cut before its last chunk, the first too)
            }
            ['n' => $n, 'l' => $last] = unpack('Nn/Cl', $head);
            $body = $n <= self::CHUNK + 16 ? self::readFull($h, 12 + $n + 16) : '';
            if (strlen($body) !== 12 + $n + 16 || $last > 1) {
                return $fail('backup_damaged');
            }
            $plain = openssl_decrypt(substr($body, 12, $n), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($body, 0, 12), substr($body, 12 + $n),
                self::MAGIC . pack('NC', $index, $last));
            if ($plain === false) {
                return $fail($index === 0 ? 'backup_password' : 'backup_damaged');
            }
            $index++;
            $done     = $last === 1;
            $pending .= $plain;
            // the records in it, as they come (one may go on in the next chunk)
            while (true) {
                if ($rec === null) {
                    if (strlen($pending) < 2 || strlen($pending) < 2 + unpack('n', $pending)[1] + 8) {
                        break;
                    }
                    $nl   = unpack('n', $pending)[1];
                    $name = substr($pending, 2, $nl);
                    $size = unpack('J', $pending, 2 + $nl)[1];
                    $pending = (string)substr($pending, 2 + $nl + 8);
                    if ($size < 0 || ($manifest === null) !== ($name === '.manifest') || ($name === '.manifest' && $size > 65536)
                        || ($name !== '.manifest' && !self::allowed($name))) {
                        return $fail('backup_damaged');
                    }
                    if ($name !== '.manifest') {
                        // (on Windows without the dots and spaces at the end of a name: one such file of a backup made on
                        // Linux, and nothing of it could be restored there)
                        $name = Files::clean($name);
                        if ($name === null) {
                            return $fail('backup_damaged');
                        }
                        @mkdir(dirname("$dir/$name"), 0700, true);
                        $out = @fopen("$dir/$name", 'xb');
                        if ($out === false) {
                            return $fail('backup_restore');   // (not to be written here: twice the same name, or two that differ
                        }                                     // only in case where the file system does not tell them apart)
                        @chmod("$dir/$name", 0600);
                    }
                    $rec = [$name, $size, ''];
                }
                $take = (int)min(strlen($pending), $rec[1]);
                if ($rec[0] === '.manifest') {
                    $rec[2] .= substr($pending, 0, $take);
                } elseif ($take > 0 && @fwrite($out, substr($pending, 0, $take)) !== $take) {
                    return $fail('backup_restore');      // (the disk full: before, taken as read, and put in place cut short)
                }
                if (in_array($rec[0], self::KEYS, true) && strlen($rec[2]) < strlen(self::KEY_HEAD)) {   // (its start: see below)
                    $rec[2] .= substr($pending, 0, min($take, strlen(self::KEY_HEAD) - strlen($rec[2])));
                }
                $pending = (string)substr($pending, $take);
                $rec[1] -= $take;
                if ($rec[1] > 0) {
                    break;
                }
                if ($rec[0] === '.manifest') {
                    $manifest = json_decode($rec[2], true);
                    if (!is_array($manifest)) {
                        return $fail('backup_damaged');
                    }
                    $v = (string)($manifest['version'] ?? '');
                    if (preg_match('~^\d+\.\d+~', VERSION, $mine) && preg_match('~^\d+\.\d+~', $v, $theirs) && version_compare($theirs[0], $mine[0], '>')) {
                        return $fail('backup_version');
                    }
                } else {
                    // (the keys and stores on the disk before they take the place of the ones there: not the users' files)
                    $closed = fflush($out) && (str_starts_with($rec[0], 'files/') || str_starts_with($rec[0], 'recordings/') || fsync($out));
                    $closed = fclose($out) && $closed;
                    $out    = null;
                    if (!$closed) {
                        return $fail('backup_restore');
                    }
                    // a key file only behind the exit that keeps PHP from running or showing it (KEY_HEAD). Before, a backup
                    // made by hand could put any PHP in its place
                    if (in_array($rec[0], self::KEYS, true) && $rec[2] !== self::KEY_HEAD) {
                        return $fail('backup_damaged');
                    }
                }
                $rec = null;
            }
        }
        $extra = fread($h, 1);
        fclose($h);
        if ($rec !== null || $pending !== '' || $extra !== '' || $manifest === null) {
            return 'backup_damaged';              // (a record cut short, or bytes after the last chunk)
        }
        return $manifest;
    }

    /**
     * This request is the one that restores, until restore() ends or it does itself: no other restores meanwhile, nor takes
     * this restore for one cut off (repair()). False while another is at it, or one cut off waits to be put right. Called
     * before the backup sent is read into its folder (api.php): of two requests for the same one, or two administrators, the
     * second emptied the folder the first was putting in place, and everything there was replaced by nothing.
     */
    public static function begin(): bool
    {
        if (self::alone() === false) {
            return false;
        }
        if (self::restoring()) {
            self::free(self::$mine);
            return false;
        }
        return true;
    }

    /**
     * run/restore.lock taken, without waiting, by who restores or puts right a restore cut off; the system frees it if it
     * dies. False while another has it; null when it cannot be taken here at all (not to be made, a disk without locks): a
     * restore goes ahead without it then, as before, and nobody takes it for one cut off.
     */
    private static function alone(): ?bool
    {
        $busy = 0;
        self::$mine ??= @Store::hold(Config::dir('run/restore.lock'), LOCK_EX | LOCK_NB, $busy) ?: null;
        return self::$mine !== null ? true : ($busy === 1 ? false : null);
    }

    /**
     * Puts what folder $dir holds (an extract()) in place of the data folder's, each item whole (renamed). The data that lasts
     * is the backup's: also a store it did not have then goes (certificates fixed since, say); the users' folders and the
     * recordings only when it carries them ($with: its manifest's), else as they are; the audit it replaces is kept, with the
     * key of its chain, in audit-replaced-<when> (keepAudit()). On any failure what was moved goes back (back()). Cut off at
     * any point (the process killed, the computer off), the next request puts it right: as it was, or the backup's whole once
     * all of it is in place (repair()). Every session ends first (the remote ones, and the web ones after: their users are
     * the backup's now; a remote one that does not end in time: nothing moves). $about: what its audit line says of this
     * backup, also when another request puts it right (over()). True, 'restoring' (another is at it), 'backup_restore' (all as it was), or
     * 'backup_kept' (not all of it could go back: set aside), or 'backup_users' (nor the users: the next requests go on trying, while
     * restoring()).
     */
    public static function restore(string $dir, array $with = [], array $about = []): bool|string
    {
        self::$auditKept = [];
        if (!self::begin()) {
            return 'restoring';
        }
        $tmp  = Config::dir('tmp/');
        $plan = ['old' => 'tmp/restore-old-' . bin2hex(random_bytes(6)), 'new' => str_starts_with($dir, $tmp) ? 'tmp/' . substr($dir, strlen($tmp)) : $dir,
            'items' => [], 'about' => $about, 'at' => time()];
        try {
            if (!self::note($plan)) {                           // (meanwhile Config::load makes no folder of these again)
                return self::over($plan, 'backup_restore');
            }
            $running = static fn(): array => array_filter(Sessions::active(), static fn(array $s): bool => Sessions::validSid((string)($s['sid'] ?? '')));
            foreach ($running() as $s) {                        // (their processes stop writing before their files move)
                Sessions::kill((string)$s['sid'], 'killed');
            }
            // until every session let go of its registration (its end in the audit written before: rdp.php), or one is still
            // registered after longer than a dead one's registration lasts (then nothing moves). Before, it went ahead after 5 s:
            // a session still ending wrote its audit and recording into the data that had just been put in place
            for ($end = microtime(true) + self::$waitSessions; ($left = $running()) !== [] && microtime(true) < $end;) {
                usleep(100000);
            }
            if ($left !== []) {
                error_log('MuDeskClient: a restore did not go ahead: ' . count($left) . ' session(s) did not end');
                return self::over($plan, 'backup_restore');
            }
            // the files for native clients downloaded before: none opens anything after it (a backup never carries their
            // identifiers, so they stayed, and the backup's users, with what they were allowed then, could open tunnels with them)
            RdGateway::revokeAll();
            $done = self::quiet(static fn(): bool|string => self::put($dir, $with, $plan));
            foreach ($done === true ? glob(Config::dir('tmp/restore-done-*')) ?: [] : [] as $f) {
                Files::remove($f);                              // (what was replaced; the other requests do not wait for it)
            }
            return $done;
        } finally {
            self::free(self::$mine);
        }
    }

    /**
     * $fn once the requests that came in before the flag have ended (enter()), theirs held off while things move. One still
     * running after $waitRequests (a long download) does not stop it: it goes ahead, as before. $since: when the flag went up,
     * for one cut off put right: none came in after that, so those the restore waited for already are not waited for again.
     */
    private static function quiet(callable $fn, int|float $since = INF): mixed
    {
        self::leave();                                          // (this request's own)
        $end = min($since, microtime(true)) + self::$waitRequests;
        while (!($gate = @Store::hold(Config::dir('run/requests.lock'), LOCK_EX | LOCK_NB, $busy) ?: null) && $busy === 1 && microtime(true) < $end) {
            usleep(50000);
        }
        if ($gate === null && $busy === 1) {
            error_log('MuDeskClient: a restore went ahead with requests still running');
        }
        try {
            @file_put_contents(Config::dir('run/restored'), bin2hex(random_bytes(8)));   // (a backup being taken ends there: write())
            return $fn();
        } finally {
            self::free($gate);                 // (after the flag is gone: the requests waiting go on, with the data there is now)
        }
    }

    /**
     * The restore's $plan on the disk before it goes on (Store: whole or not at all, also if the power fails): its being there
     * is the flag that a restore is under way. Where it sets things aside ('old') and has the backup's ('new'); each item it
     * moves, whether it was there and whether the backup has it ('items'); 'kept', where the audit replaced goes; 'at', when it
     * began; 'done', all in place; 'undo', since when it tries to put things back. False when it cannot be written (a full disk).
     */
    private static function note(array $plan): bool
    {
        try {
            Store::update(self::PLAN, static function (array &$a) use ($plan): void {
                $a = $plan;
            });
            return true;
        } catch (\RuntimeException $e) {
            error_log('MuDeskClient: a restore cannot write what it does: ' . $e->getMessage());
            return false;
        }
    }

    /** restore(), once nothing else runs: the items moved (see there). */
    private static function put(string $dir, array $with, array $plan): bool|string
    {
        $live = Config::dir();
        // (this request's own quota counter, open since restore() gave back the room of a session that died: before, on
        // Windows, the users' folders could not be moved with it open, and nothing was restored)
        Files::closeCounters(Config::dir('files'));
        foreach ([...(scandir($dir) ?: []), ...(scandir($live) ?: [])] as $item) {
            if (self::whole($item) && (!in_array($item, self::OPTIONAL, true) || in_array($item, $with, true))) {
                $plan['items'][$item] = [file_exists("$live/$item"), file_exists("$dir/$item")];
            }
        }
        $plan['kept'] = $name = 'audit-replaced-' . date('Ymd-His');
        for ($n = 2; file_exists(Config::dir($plan['kept'])); $n++) {   // (two restores in the same second)
            $plan['kept'] = "$name-$n";
        }
        @mkdir(Config::dir($plan['old']), 0700, true);
        if (self::note($plan) && self::place($plan) && self::note(['done' => true] + $plan)) {
            return self::finish($plan);
        }
        return self::back($plan);
    }

    /** Whether $item of the data folder itself is one a restore moves. */
    private static function whole(string $item): bool
    {
        return self::allowed($item) || in_array($item, self::DIRS, true);
    }

    /**
     * The plan of a restore cut off, read back to put it right; null when it is not one note() wrote (damaged, changed by
     * hand): only names a backup may carry and a restore's own folders, never another path.
     */
    private static function plan(): ?array
    {
        try {
            $plan = Store::read(self::PLAN);
        } catch (\RuntimeException) {
            return null;
        }
        $is = static fn(string $k, string $like): bool => is_string($plan[$k] ?? null) && preg_match("~^$like$~D", $plan[$k]) === 1;
        if (!$is('old', 'tmp/restore-old-[0-9a-f]{12}') || !$is('new', 'tmp/restore-[0-9a-z]+') || !is_int($plan['undo'] ?? 0) || !is_int($plan['at'] ?? 0)
            || !is_array($plan['about'] ?? null) || !is_array($plan['items'] ?? null)
            || (($plan['items'] !== [] || !empty($plan['done'])) && !$is('kept', 'audit-replaced-[0-9-]+'))) {
            return null;
        }
        foreach ($plan['items'] as $item => $was) {
            if (!self::whole((string)$item) || !is_array($was) || array_map('is_bool', $was) !== [true, true]) {
                return null;
            }
        }
        return ['cut' => true] + $plan;
    }

    /** Every item of $plan aside and the backup's in its place; false at the first that cannot be moved. */
    private static function place(array $plan): bool
    {
        [$live, $old, $new] = self::folders($plan);
        foreach ($plan['items'] as $item => [$had, $has]) {
            if (($had && !self::moved("$live/$item", "$old/$item")) || ($has && !self::moved("$new/$item", "$live/$item"))) {
                return false;
            }
        }
        return true;
    }

    /**
     * What place() did undone, however far it got: what to do with each item is read from the disk, so an undoing cut off is
     * only begun again. What is in the place of one set aside is the backup's when the backup's folder has it no more; else
     * a request still running made it meanwhile: set aside itself (an empty folder removed). The items that could not go back.
     */
    private static function undo(array $plan): array
    {
        [$live, $old, $new] = self::folders($plan);
        clearstatcache();
        $lost = [];
        foreach (array_reverse($plan['items'], true) as $item => [$had, $has]) {
            if ($had && !file_exists("$old/$item")) {
                continue;                                        // (never moved, or back already)
            }
            $ok = true;
            if (file_exists("$live/$item")) {
                if ($has && !file_exists("$new/$item")) {
                    is_dir($new) || @mkdir($new, 0700, true);
                    $ok = self::moved("$live/$item", "$new/$item");
                } elseif ($had) {
                    $ok = @rmdir("$live/$item") || self::moved("$live/$item", "$old/$item.meanwhile");
                }
            }
            if (!$ok || ($had && !self::moved("$old/$item", "$live/$item"))) {
                $lost[] = $item;
            }
        }
        return $lost;
    }

    /**
     * A restore that did not get to its end put back as it was, and the flag down: 'backup_restore'. What cannot go back (on
     * Windows, a file an antivirus has open, say) is tried again for $tryFor; what cannot even so is never removed: kept in
     * the data folder, said in the server's log ('backup_kept'), and the gateway goes on at once. Except without the users:
     * nobody could sign in, and the page would offer to begin anew. The next requests then try again, for $undoFor
     * ('backup_users', said in the log the first time).
     */
    private static function back(array $plan): string
    {
        for ($end = microtime(true) + self::$tryFor; ($lost = self::undo($plan)) !== [] && microtime(true) < $end;) {
            usleep(50000);
        }
        $first = !isset($plan['undo']);
        $plan += ['undo' => time()];
        if (in_array('users.json', $lost, true) && !file_exists(Config::dir('users.json')) && time() - $plan['undo'] < self::$undoFor && self::note($plan)) {
            $first && error_log('MuDeskClient: a restore that failed could not put back ' . implode(', ', $lost) . ' yet: nobody can sign in meanwhile; each request tries again, for '
                . self::$undoFor . ' s at most, and what was there is in ' . Config::dir($plan['old']));
            return 'backup_users';
        }
        $old = Config::dir($plan['old']);
        if (!@rmdir($old) && is_dir($old)) {                     // (where the rename fails, as restore-old-*: kept too)
            $kept = Config::dir('restore-kept-' . date('Ymd-His'));
            $kept = self::moved($old, $kept) ? $kept : $old;
            error_log('MuDeskClient: a restore was undone; ' . ($lost === [] ? 'what a request wrote meanwhile is kept in ' : 'what was there is kept in ') . $kept);
        }
        $lost === [] || error_log('MuDeskClient: a restore that failed could not put back ' . implode(', ', $lost));
        return self::over($plan, $lost === [] ? 'backup_restore' : 'backup_kept');
    }

    /** What is left once every item is in its place, and the flag down; cut off, only begun again. */
    private static function finish(array $plan): bool
    {
        [, $old] = self::folders($plan);
        self::keepAudit($old, $plan['kept']) && self::discard($old);   // (when it cannot be kept: $old stays, said)
        foreach (glob(Config::dir('sessions/sess_*')) ?: [] as $f) {   // signed out: their users are the backup's
            @unlink($f);
        }
        return self::over($plan, true);
    }

    /**
     * Folder $old (tmp/restore-old-*), what a restore replaced, not needed any more: renamed first, and the housekeeping removes
     * it if nobody does. A file still open in it, on Windows: all but that one removed, and $old noted (<folder>.spent) for the
     * housekeeping to come back to it: it removes no other restore-old-*. Before, that file stayed for good: the users of before
     * the restore, with the hashes of their passwords, say.
     */
    public static function discard(string $old): void
    {
        $done = Config::dir('tmp/restore-done-' . bin2hex(random_bytes(6)));
        if (!self::moved($old, $done)) {
            @touch("$old.spent");
            Files::remove($old);
            is_dir($old) && self::moved($old, $done);
            clearstatcache();
        }
        is_dir($old) || @unlink("$old.spent");
    }

    /** The end of a restore, $done: said in the audit, and the flag down (last: cut off before, it is only said twice). */
    private static function over(array $plan, bool|string $done): bool|string
    {
        Crypto::forgetAppKey();                                  // (the key there is from now on, the backup's perhaps: the audit's
        Settings::forget();                                      // next line too; what puts a cut right read them half in place)
        is_dir(Config::dir('audit')) || @mkdir(Config::dir('audit'), 0700);   // (a backup without one: the line was lost)
        Audit::log('backup_restore', $plan['about'] + self::$auditKept + (empty($plan['cut']) ? [] : ['cut' => $done === true ? 'finished' : 'undone'])
            + ($done === true ? [] : ['error' => $done]), null, $done === true);
        Store::delete(self::PLAN);
        return $done;
    }

    /**
     * A restore cut off (its plan there and its lock free: the system frees it with the process) put right by the first
     * request that comes, the others refused meanwhile: undone, or finished when all of it was in its place. Before, after 5
     * minutes every request went on with the data as it had been left: some stores of the backup, some of before, some none.
     * So it still goes on, after $undoFor, with one nobody can put right: its lock not to be taken here (it may be going on:
     * alone()), or a plan that is not one (plan()).
     */
    public static function repair(): void
    {
        $flag = Config::dir(self::PLAN . '.json');
        if (($alone = self::alone()) === false) {
            return;                                              // (one going on)
        }
        try {
            clearstatcache(true, $flag);
            if (($since = @filemtime($flag)) === false) {
                return;                                          // (put right by another request meanwhile; or 1.5.0's)
            }
            if ($alone && ($plan = self::plan()) !== null) {
                self::$auditKept = [];
                self::quiet(static fn(): bool|string => empty($plan['done']) ? self::back($plan) : self::finish($plan), $plan['at'] ?? INF);
            } elseif (time() - $since >= self::$undoFor) {
                Store::delete(self::PLAN);
                error_log('MuDeskClient: a restore cut off could not be put right (' . ($alone ? 'run/restoring.json is damaged' : 'run/restore.lock cannot be locked')
                    . '): the data stays as it was left; what had been set aside is kept in ' . Config::dir('tmp') . '/restore-old-*');
            }
        } finally {
            self::free(self::$mine);
        }
    }

    /** The data folder, the one where $plan sets things aside and the backup's. */
    private static function folders(array $plan): array
    {
        return [Config::dir(), Config::dir($plan['old']), str_starts_with($plan['new'], 'tmp/') ? Config::dir($plan['new']) : $plan['new']];
    }

    /** $from renamed to $to (by $move in the tests). */
    private static function moved(string $from, string $to): bool
    {
        return self::$move === null ? @rename($from, $to) : (self::$move)($from, $to);
    }

    /**
     * The audit a restore replaced and the key its chain is signed with (secret.php), set aside in $old: moved to folder $name
     * (audit-replaced-<when>) of the data folder, never removed and never in a backup (allowed()), the hash of its last line
     * said in the server's log and kept for the restore's audit line ($auditKept), which so names where the replaced chain
     * ended. Before, they were removed with the rest: a restore erased for good the lines written since the backup was made,
     * and a backup edited and chained again with its own key left no trace of what it had replaced. False when they could
     * not be moved: $old is kept then (tmp/restore-old-*, never removed by the housekeeping), said in the server's log.
     */
    private static function keepAudit(string $old, string $name): bool
    {
        $there = static fn(string $in): array => array_values(array_filter(['audit', 'secret.php'], static fn(string $i): bool => file_exists("$in/$i")));
        $kept  = Config::dir($name);
        if ($there($old) === [] && $there($kept) === []) {
            return true;
        }
        $made = is_dir($kept) || @mkdir($kept, 0700);
        foreach ($made ? $there($old) : [] as $i) {
            self::moved("$old/$i", "$kept/$i");
        }
        $left = $there($old);
        $none = $there($kept) === [];
        $last = substr((string)@file_get_contents((is_dir("$kept/audit") ? $kept : $old) . '/audit/.last'), 0, 32);
        self::$auditKept = ['old_audit_last' => $last, 'old_audit_kept' => $none ? 'tmp/' . basename($old) : $name];
        error_log('MuDeskClient: a backup was restored; the audit it replaced (its last line ' . ($last === '' ? 'none' : $last)
            . ') and its key are kept in ' . ($left === [] ? $kept : ($none ? $old : "$kept (" . implode(', ', $left) . " in $old)")));
        return $left === [];
    }

    /**
     * Whether a restore is putting the backup in place now in data folder $dir (this one), or was cut off and is not put right
     * yet (other requests wait: 503). One 1.5.0 began ($old), updated meanwhile, has only its date: for $undoFor, as there.
     */
    public static function restoring(?string $dir = null, bool $old = true): bool
    {
        $f = ($dir ?? Config::dir()) . '/' . self::PLAN;
        clearstatcache(true, "$f.json");
        return is_file("$f.json") || ($old && is_file($f) && time() - (int)@file_get_contents($f) < self::$undoFor);
    }

    /**
     * For write(), taken before entries(): what says that no restore has moved the data since; null while one does. Before,
     * write() took it itself, with the files listed already: a list made as a restore moved them, some of its folders empty
     * then, gave a backup without them that was taken for whole.
     */
    public static function mark(): ?string
    {
        $mark = self::restored();                    // (first: one that has just ended is not taken for none)
        return self::restoring() ? null : $mark;
    }

    /** What says that a restore has begun to move the data: another each time ('' when none has). */
    private static function restored(): string
    {
        return (string)@file_get_contents(Config::dir('run/restored'));
    }

    private static function readFull($h, int $n): string
    {
        $s = '';
        while (strlen($s) < $n && !feof($h)) {
            $d = fread($h, $n - strlen($s));
            if ($d === false || $d === '') {
                break;
            }
            $s .= $d;
        }
        return $s;
    }
}
