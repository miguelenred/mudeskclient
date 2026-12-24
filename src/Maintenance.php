<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/**
 * Housekeeping without a scheduled task (a shared hosting has none): a request runs it at most once an hour. It removes what
 * the normal paths leave only when a process is killed half way (the hosting's time limit, a restart, a power cut) or when
 * a hosting turns PHP's own session cleanup off: the temporary files of unfinished writes, the part of a file an upload was
 * replacing left half way, the files of sessions no longer running (their uploads, print jobs and socket, also one in the
 * system's temporary folder), web sessions past their life,
 * the lock files of deleted users, and what the retention settings let go (traces, recordings, audit days, the marks of
 * the session ids used). Lock files an earlier version made readable by others are made this account's only.
 */
final class Maintenance
{
    public const EVERY = 3600;               // seconds between two runs
    public const OLD   = 3600;               // a temporary file this old is a leftover (a write takes milliseconds)
    private const GONE = 5;                  // seconds each run spends on the folders left half deleted

    /** Runs it if an hour went by since the last run (one request at a time; the others go on at once). */
    public static function maybe(): void
    {
        $stamp = Config::dir('run/maintenance');
        $last  = @filemtime($stamp);
        if ($last !== false && $last <= time() + 60 && time() - $last < self::EVERY) {   // (not a date ahead: the clock put right since)
            return;
        }
        @mkdir(Config::dir('run'), 0700, true);
        $l = @Store::hold(Config::dir('run/maintenance.lock'), LOCK_EX | LOCK_NB);
        if ($l === false) {
            return;
        }
        try {
            clearstatcache(true, $stamp);
            $last = @filemtime($stamp);
            if ($last === false || $last > time() + 60 || time() - $last >= self::EVERY) {
                @touch($stamp);
                self::run();
            }
        } finally {
            flock($l, LOCK_UN);
            fclose($l);
        }
    }

    /** One run; returns how many files of each kind it removed. */
    public static function run(?int $now = null): array
    {
        $now ??= time();
        $old  = $now - self::OLD;
        $out  = ['tmp' => 0, 'sessions' => 0, 'web_sessions' => 0, 'locks' => 0];
        // temporary files of a write cut off (Store, Sessions, Recording and the setup code write "<file>.<8 hex>.tmp", then
        // rename it; the audit key's OpenSSL settings: "cnf..." in tmp/). Never the users' own files (files/ is not looked at)
        foreach (['', 'connections', 'hosts', 'recordings', 'run', 'audit', 'trace'] as $dir) {
            foreach (glob(Config::dir($dir === '' ? '*.tmp' : "$dir/*.tmp")) ?: [] as $f) {
                if (preg_match('/\.[0-9a-f]{8}\.tmp$/', $f) && self::older($f, $old) && @unlink($f)) {
                    $out['tmp']++;
                }
            }
        }
        foreach (glob(Config::dir('tmp/cnf*')) ?: [] as $f) {
            if (is_file($f) && self::older($f, $old) && @unlink($f)) {
                $out['tmp']++;
            }
        }
        // a backup uploaded to restore and never restored, its reading cut off, or what a restore that worked could not
        // remove: after an hour. Never restore-old-*: the data a restore set aside, cut off or not put back (Backup::restore),
        // unless it says it is not needed (Backup::discard); nor any of them while one is under way
        foreach (Backup::restoring() ? [] : (glob(Config::dir('tmp/restore-*')) ?: []) as $f) {
            if (preg_match('~/restore-old-[0-9a-f]{12}\.spent$~D', $f)) {
                Backup::discard(substr($f, 0, -6));
                $out['tmp'] += (int)!is_file($f);
            } elseif (!str_starts_with(basename($f), 'restore-old-') && self::older($f, $old)) {
                is_dir($f) ? Files::remove($f) : @unlink($f);
                $out['tmp']++;
            }
        }
        // sessions: the stale ones (Sessions::active cleans them up); then the remains of one whose registration file is
        // already gone (its mode, queue and socket files, its folder of uploads and print jobs, a socket in the system's
        // temporary folder when the data folder's path was too long for one, what it counted left for a session its page
        // did not open: Sessions::close)
        Sessions::active();
        $sids = [];
        foreach (glob(Config::dir('run/*.*')) ?: [] as $f) {
            if (preg_match('/^([a-f0-9]{32})\.(mode|q|sock|carry)$/', basename($f), $m)) {
                $sids[$m[1]] = true;
            }
        }
        foreach (glob(Config::dir('tmp/*'), GLOB_ONLYDIR) ?: [] as $d) {
            if (Sessions::validSid(basename($d))) {
                $sids[basename($d)] = true;
            }
        }
        // (only this installation's: another one's on the same server are its own business)
        $own = '/^' . preg_quote(Sessions::tmpPrefix(), '/') . '([a-f0-9]{32})\.sock$/';
        foreach (glob(Sessions::sockDir() . '/' . Sessions::tmpPrefix() . '*.sock') ?: [] as $f) {
            if (preg_match($own, basename($f), $m)) {
                $sids[$m[1]] = true;
            }
        }
        // named as before this installation's name was in them (left by a process killed before an upgrade): whose they
        // are cannot be told, so only one nobody listens on any longer goes
        foreach (glob(sys_get_temp_dir() . '/mudesk-*.sock') ?: [] as $f) {
            if (preg_match('/^mudesk-[a-f0-9]{32}\.sock$/', basename($f)) && self::older($f, $old)) {
                $c = @stream_socket_client('unix://' . $f, $en, $es, 1);
                if ($c !== false) {
                    fclose($c);                  // (someone's session still running: kept)
                } elseif (@unlink($f)) {
                    $out['sessions']++;
                }
            }
        }
        foreach (array_keys($sids) as $sid) {
            if (is_file(Config::dir("run/$sid.json"))) {
                continue;                        // running
            }
            $files = [Config::dir("run/$sid.mode"), Config::dir("run/$sid.q"), Config::dir("run/$sid.sock"), Config::dir("run/$sid.carry"),
                Config::dir("tmp/$sid"), Sessions::tmpSock($sid)];
            $young = array_filter($files, static fn($f) => file_exists($f) && !self::older($f, $old));
            if ($young === []) {                 // (one just starting writes its mode file before its registration)
                Sessions::cleanup($sid);
                @unlink(Sessions::tmpSock($sid));
                @unlink(Config::dir("run/$sid.carry"));
                $out['sessions']++;
            }
        }
        // web sessions past their life, also where the hosting turned PHP's session cleanup off
        $life = max((int)ini_get('session.gc_maxlifetime'), (int)Settings::get('session_idle_minutes') * 60, 1440);
        foreach (glob(Config::dir('sessions/sess_*')) ?: [] as $f) {
            if (self::older($f, $now - $life) && @unlink($f)) {
                $out['web_sessions']++;
            }
        }
        // the lock files of deleted users (their stores, their uploads and their sessions' level), only when nobody holds them
        $users = Users::all();
        $gone  = [];
        foreach (glob(Config::dir('tmp/*-*.lock')) ?: [] as $f) {
            if (preg_match('/^(?:upload|level)-(.+)\.lock$/', basename($f), $m) && !isset($users[$m[1]])) {
                $gone[] = $f;
            }
        }
        foreach (['connections', 'hosts'] as $dir) {
            foreach (glob(Config::dir("$dir/*.json.lock")) ?: [] as $f) {
                $uid = basename($f, '.json.lock');
                if (!isset($users[$uid]) && !is_file(substr($f, 0, -5))) {
                    $gone[] = $f;
                }
            }
        }
        // the part of a file being replaced by an upload, left half way a day ago (the browser closed, the network gone): removed,
        // its room given back (the file it was to replace kept its own all along, see files.php). Found through the notes
        // files.php keeps (Files::notePart): the users' folders are not walked. Not while that user uploads (its lock)
        foreach (glob(Config::dir('tmp/upload-*.parts')) ?: [] as $f) {
            $uid = substr(basename($f), 7, -6);
            if (!isset($users[$uid])) {
                @unlink($f);
                continue;
            }
            $l = @Files::uploads($uid, false);
            if ($l === false) {
                continue;
            }
            $keep = [];
            foreach (Files::notedParts($uid) as $rel) {
                $path = Files::path($uid, $rel);
                $part = $path === null ? null : Files::partOf($path);
                if ($part === null || !is_file($part)) {
                    continue;                    // put in its place, or dropped: nothing left
                }
                if (self::older($part, $now - 86400)) {
                    Files::delete($uid, $part);
                    clearstatcache();
                    $out['tmp']++;
                }
                if (is_file($part)) {
                    $keep[] = $rel;              // being written, or not removed: looked at again
                }
            }
            $keep === [] ? @unlink($f) : file_put_contents($f, implode("\n", $keep) . "\n");
            flock($l, LOCK_UN);
            fclose($l);
        }
        foreach ($gone as $f) {
            $h = @fopen($f, 'r');
            $free = $h !== false && flock($h, LOCK_EX | LOCK_NB);
            if ($h !== false) {
                $free && flock($h, LOCK_UN);
                fclose($h);                      // (Windows removes no file still open)
            }
            if ($free && @unlink($f)) {
                $out['locks']++;
            }
        }
        // the lock files made readable by others (the server's umask, 0644) before they were made this account's only
        // (Store::lockFile): another account of a shared server could open one and hold its lock, and every request that
        // needed it waited. Not on Windows, where a file's mode is only whether it can be written
        if (DIRECTORY_SEPARATOR === '/') {
            foreach (['', 'connections', 'hosts', 'run', 'tmp'] as $dir) {
                foreach (glob(Config::dir($dir === '' ? '*.lock' : "$dir/*.lock")) ?: [] as $f) {
                    self::own($f);
                }
            }
            foreach (glob(Config::dir('files/*.quota')) ?: [] as $f) {   // (each user's quota counter: locked by every write)
                self::own($f);
            }
            self::own(Config::dir('audit/.lock'));
        }
        // what the retention settings let go, also on a site nobody signs in to for a while
        Rdp\Trace::cleanup();
        Recording::cleanup();
        Audit::omitted();
        Audit::purge();
        Sessions::forgetUsed($now);                   // (the marks of the session ids used, as long as the audit's lines)
        // a folder of a user's being deleted when its request was cut off (Files::delete), or a deleted user's: the last, and
        // GONE seconds of it each time (this is somebody's request: before, a big one kept it waiting until all of it went)
        $until = microtime(true) + self::GONE;
        foreach (glob(Config::dir('tmp/gone-*')) ?: [] as $f) {
            if (microtime(true) < $until && self::older($f, $old)) {
                $was = (int)@filemtime($f);
                Files::remove($f, true, $until);
                clearstatcache();
                is_dir($f) ? @touch($f, $was) : $out['tmp']++;        // (as old as it was: the rest at the next run)
            }
        }
        return $out;
    }

    /** File $f made this account's only (0600) when others may read it. */
    private static function own(string $f): void
    {
        $mode = @fileperms($f);
        if ($mode !== false && ($mode & 0077) !== 0 && is_file($f)) {
            @chmod($f, 0600);
        }
    }

    private static function older(string $f, int $than): bool
    {
        $t = @filemtime($f);
        return $t !== false && $t < $than;
    }
}
