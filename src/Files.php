<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/** Per-user shared folder (data/files/<uid>), visible in the remote session as a redirected drive. */
final class Files
{
    /**
     * What a folder counts in the quota besides the files in it, and a file of less (see cost()): about what one takes on the
     * disk. Before, folders counted nothing: a user made thousands of them a request (mkdirs), past any quota, until the disk
     * had no room for more; and empty files nothing either.
     */
    public const ENTRY = 4096;

    /**
     * Windows' device names, as part of an expression (case aside): CON, PRN, AUX, NUL, COM and LPT with a digit (its three
     * superscripts too), CONIN$, CONOUT$, CLOCK$. What may come after one is each use's.
     */
    private const DEVICES = 'con|prn|aux|nul|com[0-9\x{B9}\x{B2}\x{B3}]|lpt[0-9\x{B9}\x{B2}\x{B3}]|conin\$|conout\$|clock\$';

    /**
     * The quota counter last used, kept open until the request ends (a session's drive updates it all along): opening the
     * file right after it was written is slow where an antivirus scans it (10 ms against 0.2 ms).
     * @var array<string, resource>
     */
    private static array $counters = [];
    private static ?string $inside = null;          // the one whose lock this process has now (see alone())

    public static function root(string $uid): string
    {
        $dir = Config::dir('files/' . $uid);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {   // made by another request at once: no warning
            throw new \RuntimeException('Cannot create the shared folder');
        }
        return $dir;
    }

    /**
     * Normalises a relative path ("a/b", "\\a\\b"); returns null if it tries to escape, has a name longer than file systems
     * take (255 bytes) or names a file the web server or PHP would read as configuration (.htaccess, .htpasswd, web.config,
     * .user.ini; Windows drops trailing dots and spaces, so "web.config." is the same file), or a Windows device (NUL, CON,
     * AUX, PRN, COM1-9, LPT1-9, CONIN$, CONOUT$, CLOCK$, also with an extension: older Windows map "nul.txt" to it too).
     * On a Windows server ($windows) each name without the dots and spaces at its end, as Windows itself makes it. Before,
     * PHP 8.1 looked for "in /a.txt", found nothing, and wrote at the end of in/a.txt; since 8.4 such a name, sent from a
     * Mac or Linux, could not be written.
     */
    public static function clean(string $rel, bool $windows = PHP_OS_FAMILY === 'Windows'): ?string
    {
        if (!preg_match('//u', $rel)) {
            return null;                       // not UTF-8: the checks below (which need it) would be skipped
        }
        $parts = [];
        foreach (preg_split('~[/\\\\]+~', $rel) as $p) {
            if ($p === '' || $p === '.') {
                continue;
            }
            if ($p === '..' || strlen($p) > 255 || preg_match('~[\x00-\x1f:*?"<>|]~', $p)
                || preg_match('~^(?:\.ht|(?:\.user\.ini|web\.config)$)~i', rtrim($p, '. '))
                || preg_match('~^(?:' . self::DEVICES . ') *(?:\.|$)~iu', rtrim($p, '. '))) {   // ("nul .txt" is the device too)
                return null;
            }
            if ($windows && ($p = rtrim($p, '. ')) === '') {
                return null;                   // dots and spaces only
            }
            $parts[] = $p;
        }
        return implode('/', $parts);
    }

    /**
     * Where an upload writes a file that replaces another (files.php): beside it, under a name of its own, put in its place
     * by a rename at the last chunk.
     */
    public static function partOf(string $path): string
    {
        return dirname($path) . '/.mudesk-upload-' . substr(hash('sha256', basename($path)), 0, 16);
    }

    /** Whether $path is the part of an upload (by its name on the disk: a short name of Windows, or another case, too). */
    public static function isPart(string $path): bool
    {
        return preg_match('~^\.mudesk-upload-[0-9a-f]{16}$~Di', basename((string)(self::real($path) ?: $path))) === 1;
    }

    /**
     * Renames $src to $dst, both in the user's folder (the file manager, and the remote computer through the shared folder).
     * The parts of uploads are not moved: one by itself is refused, those inside a folder moved go with the move, in one go
     * (their upload would not find them, nor halfSent()). The quota is let be passed by a part only until it takes its file's
     * place (files.php): before, one moved away was never found again, and twice the quota stayed for good. $tick: called while
     * a folder is walked (a session's keep-alive: walking 20,000 files takes longer than the page waits before it connects again).
     */
    public static function rename(string $uid, string $src, string $dst, ?callable $tick = null): bool
    {
        if (self::isPart($src)) {
            return false;
        }
        // (nothing inside a folder past the longest path PHP opens: moved into a deep one, its files were there no more, for
        // the quota or to be deleted)
        if (is_dir($src) && strlen($dst) > strlen($src) && strlen($dst) + self::deepest($src, PHP_MAXPATHLEN, $tick) >= PHP_MAXPATHLEN - 64) {
            return false;
        }
        $in = self::partsIn($uid, $src);
        return self::alone($uid, static function () use ($uid, $src, $dst, $in): bool {
            $in += self::partsIn($uid, $src, $in);             // (and one begun meanwhile)
            if (self::replace($uid, $src, $dst) !== null) {    // (a file there, replaced by a folder too: its room goes back)
                return false;
            }
            foreach ($in as $p) {
                $p !== null && is_file("$dst/$p") && self::drop($uid, "$dst/$p");
            }
            return true;
        });
    }

    /**
     * Where the parts of the uploads noted (notedParts()) are, or would be, inside folder $dir of the user's: noted file => its
     * part's path from $dir on, null when not in it. By the real path of its folder (on Windows noted in another case, or by a
     * short name). Not for those of $but, known already.
     * @return array<string, ?string>
     */
    private static function partsIn(string $uid, string $dir, array $but = []): array
    {
        $in   = [];
        $real = is_dir($dir) ? (string)self::real($dir) . DIRECTORY_SEPARATOR : null;
        foreach ($real === null ? [] : self::notedParts($uid) as $rel) {
            if (!array_key_exists($rel, $but)) {
                $part     = self::partOf(self::root($uid) . "/$rel");
                $at       = (string)self::real(dirname($part)) . DIRECTORY_SEPARATOR;
                $in[$rel] = str_starts_with($at, $real) ? substr($at, strlen($real)) . basename($part) : null;
            }
        }
        return $in;
    }

    /**
     * The lock of the user's uploads (one at a time; no file moved, deleted or put in its place meanwhile), until the handle
     * given is closed. With $wait false, false when another has it, or it cannot be taken; else that is an error: nothing of
     * theirs goes on without it.
     *
     * @return resource|false
     */
    public static function uploads(string $uid, bool $wait = true)
    {
        return Store::hold(Config::dir("tmp/upload-$uid.lock"), $wait ? LOCK_EX : LOCK_EX | LOCK_NB)
            ?: ($wait ? throw new \RuntimeException("Cannot lock the user's uploads") : false);
    }

    /**
     * The part of an upload started for the user's file $rel, noted (tmp/upload-<uid>.parts, a path of the folder a line) so
     * that one left half way (the browser closed, the network gone) is found by the housekeeping without walking the user's
     * folder (Maintenance::run). Under the user's upload lock. False: it was noted already.
     */
    public static function notePart(string $uid, string $rel): bool
    {
        return !in_array($rel, self::notedParts($uid), true)
            && ($h = Store::open(Config::dir("tmp/upload-$uid.parts"), 'ab')) && fwrite($h, "$rel\n") === strlen("$rel\n");
    }

    /** The last one notePart() noted, $rel, no longer: in its place already. Cut off the end, so that nobody reads the others half written. */
    public static function unnotePart(string $uid, string $rel): void
    {
        $h = @fopen(Config::dir("tmp/upload-$uid.parts"), 'r+');
        if ($h !== false) {                                  // (gone with its user, deleted meanwhile)
            ftruncate($h, fstat($h)['size'] - strlen("$rel\n"));
            fclose($h);
        }
    }

    /** The files of the user's whose part notePart() noted (relative to their folder), there still or not. @return list<string> */
    public static function notedParts(string $uid): array
    {
        $f = Config::dir("tmp/upload-$uid.parts");
        return is_file($f) ? array_values(array_filter(explode("\n", (string)@file_get_contents($f)), 'strlen')) : [];
    }

    /**
     * What the parts of the user's uploads count, those there now, half sent: the file each is to replace (relative to their
     * folder) => bytes. Under the counter's lock (alone()), just what it counts of them: made, longer or gone only under it.
     * @return array<string, int>
     */
    public static function halfSent(string $uid): array
    {
        $out = [];
        foreach (self::notedParts($uid) as $rel) {
            $part = self::partOf(self::root($uid) . "/$rel");
            if (is_file($part)) {
                $out[$rel] = self::counts($part);
            }
        }
        return $out;
    }

    public static function path(string $uid, string $rel): ?string
    {
        $rel  = self::clean($rel);
        $root = self::root($uid);
        $path = $rel === null ? null : $root . ($rel === '' ? '' : '/' . $rel);
        return $path !== null && self::confined($root, $path) ? $path : null;
    }

    /**
     * The real path of $p, its links followed to their end; false when nothing is there. Windows' realpath() follows one link
     * and gives what that one leads to as it was written when it was made: through another link, in another case or by a short
     * 8.3 name. Before, a link to another that led out of the user's folder passed for one inside it, and one to a file
     * inside it, written so, for one that led out. Asked again until it says what it was asked (links in a circle: false, or
     * one of them). A junction that it does not follow stays in it: see confined().
     */
    public static function real(string $p): string|false
    {
        $real = realpath($p);
        for ($n = 0; DIRECTORY_SEPARATOR === '\\' && $real !== false && $real !== strtr($p, '/', '\\'); $n++) {
            [$p, $real] = [$real, $n < 40 ? realpath($real) : false];
        }
        return $real;
    }

    /**
     * Whether $path, inside $root by its name, stays inside it once links are followed (symbolic links, Windows junctions).
     * Nothing of MuDeskClient makes one, but one put into a user's folder by something else (a restored backup, a program
     * on the server) must not lead out of it. The deepest part of $path that exists is resolved; a link that leads nowhere
     * is refused too (writing through it would create its target). At most 64 folders that are not there are walked up
     * (more is refused): each step goes over the whole path, and a server's path of thousands of them took seconds.
     */
    public static function confined(string $root, string $path): bool
    {
        $base = self::real($root);
        if ($base === false) {
            return false;
        }
        // ($root's own real path from here on: Windows' realpath() gives a path through a junction it does not follow, or a
        // mounted disk, as it was asked for. With data_dir in another case or by a short name (RUNNER~1), a link to a folder of
        // the user's own, or their disk, passed for one that led out)
        $path = $base . substr($path, strlen($root));
        // (something there that does not resolve is a link that leads nowhere: lstat() sees a Windows junction to a target
        // that is gone, which is_link() does not; before, such a junction was walked past, and a write created its target)
        for ($p = $path, $up = 0; ($real = self::real($p)) === false; $p = dirname($p)) {
            if (is_link($p) || @lstat($p) !== false || $p === dirname($p) || strlen($p) < strlen($base) || ++$up > 64) {
                return false;
            }
        }
        $in = static fn(string|false $real, string|false $base): bool => $real !== false && $base !== false
            && ($real === $base || str_starts_with($real, rtrim($base, '/\\') . DIRECTORY_SEPARATOR));
        if (DIRECTORY_SEPARATOR !== '\\' || $real === $base || !$in($real, $base)) {
            return $in($real, $base);
        }
        // (Windows: realpath() follows no junction written with its disk's volume name, nor any on a network share: one left in
        // it, asked of Windows. Before, what such a junction led to was read, written and deleted as the user's. The folders
        // seen to be none are not looked at again in that second: a session opens many files of one)
        static $at = 0, $plain = [];
        [$at, $plain] = $at === time() ? [$at, $plain] : [time(), []];
        clearstatcache();
        if (self::isLink($real)) {
            return $in(@readlink($real), @readlink($base));
        }
        $seen = [];
        for ($p = dirname($real); strlen($p) > strlen($base) && !isset($plain[$base][$p]); $p = dirname($p)) {
            if (self::isLink($p)) {
                return $in(@readlink($real), @readlink($base));
            }
            $seen[$p] = true;
        }
        $plain[$base] = ($plain[$base] ?? []) + $seen;
        return true;
    }

    /**
     * Whether $p is a link: a symbolic link, or a Windows junction, which is_link() does not tell (and is_dir() neither,
     * depending on the PHP version): lstat() sees no kind of file in it, and Windows says it is another entry than itself (a
     * disk mounted on that folder alone, or a file that the disk keeps in a way of its own, is itself). Walks of a folder never
     * go into one: deleting a folder must not delete what a link inside it leads to, nor a ZIP or the quota take it. Before,
     * one written with its disk's volume name, or on a network share, was walked into; and a file by its short 8.3 name was
     * taken for a link (deleted or replaced, it did not give its room back). Nothing there: true, for its caller to remove it.
     * A disk's folder that has been moved (or one above it) is still itself, though Windows goes on telling the path it had.
     */
    public static function isLink(string $p): bool
    {
        if (is_link($p)) {
            return true;
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            return false;
        }
        $s = @lstat($p);
        if ($s === false || ($s['mode'] & 0170000) !== 0) {
            return $s === false;
        }
        $to   = @readlink($p);
        $link = $to === false || (self::oneEntry($p, $to) === null && !(strlen($to) > 3 && str_ends_with($to, '\\') && self::gone($to)));
        clearstatcache();                      // (else PHP answers is_dir() with what lstat() said: no folder)
        return $link;
    }

    /**
     * Whether nothing is at the Windows path $p, as the deepest folder over it that can be read says (a name told apart by what
     * does not depend on its case, a short 8.3 one never): what is only not to be looked at is there.
     */
    private static function gone(string $p): bool
    {
        $key = static fn(string $n): string => strtolower((string)preg_replace('/[^\x21-\x7e]+/', '', $n));
        for ($p = rtrim($p, '\\'); @lstat($p) === false && ($up = dirname($p)) !== $p; $p = $up) {
            if (($in = @scandir($up)) !== false) {
                return !str_contains($p, '~') && !in_array($key(basename($p)), array_map($key, $in), true);
            }
        }
        return false;
    }

    public static function list(string $uid, string $rel): ?array
    {
        $dir = self::path($uid, $rel);
        if ($dir === null || !is_dir($dir)) {
            return null;
        }
        $out = [];
        foreach (scandir($dir) ?: [] as $n) {
            if ($n === '.' || $n === '..') {
                continue;
            }
            $p     = $dir . '/' . $n;
            if (($mtime = @filemtime($p)) === false) {      // gone meanwhile (a program's temporary file): no warning
                continue;
            }
            $out[] = ['name' => $n, 'dir' => is_dir($p), 'size' => is_file($p) ? (int)@filesize($p) : 0, 'mtime' => $mtime];
        }
        usort($out, static fn($a, $b) => ($b['dir'] <=> $a['dir']) ?: strnatcasecmp($a['name'], $b['name']));
        return $out;
    }

    /**
     * The folders in each of the folders $rels (paths relative to the user's folder) for the tree of the file manager, which
     * reads only the open ones (walking every folder took seconds with many files): [[folder, names in natural order, more
     * than $max], ...]; folders that are not there are left out. Links are not followed.
     * @return list<array{string, list<string>, bool}>
     */
    public static function subdirs(string $uid, array $rels, int $max): array
    {
        $out = [];
        foreach ($rels as $rel) {
            $rel  = is_string($rel) ? self::clean($rel) : null;
            $path = $rel === null ? null : self::path($uid, $rel);
            if ($path === null || !is_dir($path)) {
                continue;
            }
            $names = array_values(array_filter(@scandir($path) ?: [], static fn(string $n): bool =>
                $n !== '.' && $n !== '..' && is_dir("$path/$n") && !self::isLink("$path/$n")));
            usort($names, 'strnatcasecmp');
            $out[] = [$rel, array_slice($names, 0, $max), count($names) > $max];
        }
        return $out;
    }

    /**
     * Moves or renames $from to $to (paths relative to the user's folder; the quota does not change): null when done, else
     * the error key. The destination must not exist (a change of case only is a rename where the file system does not tell
     * case: Windows, macOS) and its folder must; a folder never goes into itself.
     */
    public static function move(string $uid, string $from, string $to): ?string
    {
        [$from, $to] = [self::clean($from), self::clean($to)];
        if ($from === null || $to === null || $from === '' || $to === '') {
            return 'invalid_path';
        }
        $root = self::root($uid);
        [$src, $dst] = ["$root/$from", "$root/$to"];
        if (!self::confined($root, $src) || !self::confined($root, $dst)) {   // through a link out of the folder
            return 'invalid_path';
        }
        if (!file_exists($src)) {
            return 'not_found';
        }
        if ($from === $to) {
            return null;
        }
        $parent = self::real(dirname($dst));
        $real   = self::real($src);
        if ($parent === false || !is_dir($parent)) {
            return 'not_found';
        }
        if (is_dir($src) && ($parent === $real || str_starts_with($parent . DIRECTORY_SEPARATOR, $real . DIRECTORY_SEPARATOR))) {
            return 'into_itself';
        }
        if (file_exists($dst) && !self::sameEntry($src, $dst)) {   // the same file: only the case changes
            return 'exists';
        }
        return self::rename($uid, $src, $dst) ? null : 'move_failed';   // e.g. open in a remote session (Windows)
    }

    /**
     * Whether $a and $b are one entry of a folder written two ways: another case where the file system does not tell case,
     * or a short 8.3 name (Windows). Windows' realpath() gives the real name, macOS's does not: there, by the file's identity,
     * and only for one with no other name (a hard link is another entry). Before (1.5.0), on a Mac a change of case was
     * refused by the file manager, and from a remote session it was taken as a file replaced: its size given back to the
     * quota, again and again.
     */
    public static function sameEntry(string $a, string $b): bool
    {
        if (($r = self::real($a)) !== false && $r === self::real($b)) {
            return true;
        }
        $s = self::oneEntry($a, $b);
        return $s !== null && (($s['mode'] & 0170000) === 0040000 || $s['nlink'] === 1);
    }

    /** lstat() of $a when $b is the same file or folder by its number on the disk, no link followed (hard links are the same); else null. */
    private static function oneEntry(string $a, string $b): ?array
    {
        [$x, $y] = [@lstat($a), @lstat($b)];
        return $x !== false && $y !== false && !in_array($x['ino'], [0, -1], true) && $x['ino'] === $y['ino'] && $x['dev'] === $y['dev'] ? $x : null;
    }

    /**
     * Creates the folders $dirs (relative to $base, with their parents); those that exist are left as they are. Null or the
     * error key ('quota': each folder made counts ENTRY).
     */
    public static function mkdirs(string $uid, string $base, array $dirs): ?string
    {
        $root = self::path($uid, $base);
        if ($root === null) {
            return 'invalid_path';
        }
        if (!is_dir($root)) {
            return 'not_found';
        }
        foreach ($dirs as $d) {
            $rel = is_string($d) ? self::clean($d) : null;
            if ($rel === null || $rel === '') {
                return 'invalid_name';
            }
            $p = "$root/$rel";
            if (!self::confined(self::root($uid), $p)) {
                return 'invalid_name';
            }
            if (!is_dir($p) && ($err = self::mkdir($uid, $p, $root)) !== null) {
                return $err;
            }
        }
        return null;
    }

    /**
     * Makes folder $path with the parents it lacks below $under, each counted in the user's quota (ENTRY) before it is made;
     * what could not be made is given back. Null or the error key ('quota', 'exists', 'invalid_name').
     */
    public static function mkdir(string $uid, string $path, string $under): ?string
    {
        $missing = static function () use ($path, $under): int {
            clearstatcache();
            for ($n = 0, $q = $path; strlen($q) > strlen($under) && !is_dir($q); $q = dirname($q)) {
                $n++;
            }
            return $n;
        };
        $make = static function () use ($uid, $path, $missing): ?string {
            $need = $missing();
            if ($need > 0 && !self::charge($uid, $need * self::ENTRY)) {
                return 'quota';
            }
            $made = @mkdir($path, 0777, true) || is_dir($path);
            $left = $missing();
            $left > 0 && self::charge($uid, -min($need, $left) * self::ENTRY);
            return $made ? null : (file_exists($path) ? 'exists' : 'invalid_name');
        };
        return self::alone($uid, $make);               // (one made by two requests at once: counted once)
    }

    /**
     * What a ZIP of the items $names of the folder $base holds: [name in the ZIP ("a/", "a/b.txt"), path of the file or
     * null for a folder, size], folders with all they hold. Null when a name is not there or not valid; false past $max
     * entries or 64 folders deep (no ZIP of that: see ZipStream::length), or $room bytes of names and paths, which are held
     * until it is sent (before, no limit: 65,535 empty files with long paths took 258 MB, more than PHP is given).
     * @return list<array{string, ?string, int}>|null|false
     */
    public static function zipEntries(string $uid, string $base, array $names, int $max = 65535, int $room = 64 << 20): array|null|false
    {
        $root = self::path($uid, $base);
        if ($root === null || !is_dir($root) || !$names) {
            return null;
        }
        $out  = [];
        $seen = [];
        $over = false;
        $walk = static function (string $path, string $name, int $depth = 0) use (&$walk, &$out, &$over, $max, &$room): void {
            if ($over || self::isLink($path)) {
                return;
            }
            if (count($out) >= $max || $depth > 64 || ($room -= strlen($path) + strlen($name)) < 0) {
                $over = true;
                return;
            }
            if (!is_dir($path)) {
                $out[] = [$name, $path, (int)@filesize($path)];   // (gone meanwhile: 0, not a warning)
                return;
            }
            $out[] = ["$name/", null, 0];
            $names = array_values(array_diff(@scandir($path) ?: [], ['.', '..']));
            usort($names, 'strnatcasecmp');
            $safe = self::zipNames($names);
            for ($i = 0, $n = count($names); $i < $n; $i++) {
                [$from, $to]           = ["$path/$names[$i]", "$name/$safe[$i]"];
                $names[$i] = $safe[$i] = null;                // (not held twice: a folder may have 65,535)
                $walk($from, $to, $depth + 1);
            }
        };
        foreach ($names as $n) {
            $n = is_string($n) ? self::clean($n) : null;
            if ($n === null || $n === '' || str_contains($n, '/') || !file_exists("$root/$n")) {
                return null;
            }
            $seen["/$n"] = $n;                                // (asked for twice, once: 300 times the same folder was walked 300 times)
        }
        $seen = array_values($seen);
        foreach (self::zipNames($seen) as $i => $safe) {
            $walk("$root/$seen[$i]", $safe);
        }
        return $over ? false : $out;
    }

    /**
     * A path made safe as a name inside a ZIP, whatever unzips it and on whatever system: each name without control
     * characters, without what Windows refuses (< > : " | ? *, a trailing dot or space, a device such as CON or COM1) and
     * without the look-alikes of / \ : . that unzippers using Windows' older text functions turn into the real ones, so that
     * an extraction went outside its folder (reported against other RDP clients' clipboards); each of them made "_", "." and
     * ".." left out, "/" between names. The look-alikes people write (ALIKE: "Informe final….pdf") only where the name would
     * go astray with them. The marks that change the text's direction are taken out (a name ending in "fdp.exe" read as ending
     * in "exe.pdf"). Used, through zipNames, for the names a remote computer gives (clipboard files) and the shared folder's
     * (which that computer writes too).
     */
    public static function zipName(string $path): string
    {
        $parts = [];
        foreach (explode('/', strtr($path, '\\', '/')) as $p) {
            $odd = preg_match(self::ODD, $p) !== 0;            // (most names have none; false: not UTF-8)
            $p   = rtrim($odd ? preg_replace(self::NEVER, ['', '_'], $p) ?? '_' : $p, '. ');
            if ($p !== '') {
                $p = $odd && self::astray($p) ? str_replace(array_keys(self::ALIKE), '_', $p) : $p;
                $parts[] = preg_match(self::DEVICE, $p) ? "_$p" : $p;
            }
        }
        return implode('/', $parts);
    }

    /** The marks that change the text's direction, and what else a name in a ZIP never has (made "_"), as an expression's class. */
    private const MARKS = '\x{202A}-\x{202E}\x{2066}-\x{2069}';
    private const UNFIT = '\x00-\x1F\x7F<>:"|?*\x{A5}\x{2044}\x{20A9}\x{2215}\x{FE68}\x{FF0E}\x{FF0F}\x{FF1A}\x{FF3C}';
    private const NEVER = ['~[' . self::MARKS . ']~u', '~[' . self::UNFIT . ']~u'];
    /** All of them and ALIKE's, looked for at once. */
    private const ODD = '~[' . self::MARKS . self::UNFIT . '\x{B4}\x{589}\x{2024}\x{2026}\x{2216}\x{2236}]~u';

    /** A device's name for Windows (spaces before its dot too, as clean() takes them: "nul .txt" is the device; those its code pages make one too). */
    private const DEVICE = '~^(' . self::DEVICES . ')[ \x{2000}-\x{200A}\x{3000}]*(\..*)?$~iu';

    /** What the code pages Windows gives to any language turn these into, where they have not got them (measured with its own function). */
    private const ALIKE = ["\u{B4}" => '/', "\u{2216}" => '/', "\u{589}" => ':', "\u{2236}" => ':', "\u{2024}" => '.', "\u{2026}" => '.'];

    /**
     * Whether the name $p of a file or folder, its look-alikes turned into the real ones, leaves its folder ("..", a "/" at its
     * start, a drive), writes in another stream of a file or is a device. "…" is ":" in the older Russian and Serbian pages:
     * looked at for a drive and for the stream that says a file came from another computer (Zone.Identifier: one so written
     * took that warning away) alone, as the one it makes there of "Informe final….pdf" stays with that file. A ":" next to
     * Armenian letters (whose full stop is one of them) writes nothing: no page has those, and "?", which they turn into, is
     * in no file's name.
     */
    private static function astray(string $p): bool
    {
        $real = strtr($p, self::ALIKE);
        if ($real === $p) {
            return false;
        }
        // (a drive: one letter, or what a page turns into one)
        if ($real[0] === '/' || preg_match('~\x{2026}Zone[.\x{2024}]Identifier~iu', $p) || preg_match('~^[A-Za-z\x{A9}\x{AE}\x{B0}\x{B5}\x{C0}-\x{24F}\x{2122}\x{221A}\x{266A}\x{266B}\x{FF21}-\x{FF5A}][\x{589}\x{2026}\x{2236}]~u', $p)) {
            return true;
        }
        foreach (explode('/', $real) as $n) {
            if (preg_match('~^[. ]*\.[. ]*$~', $n) || preg_match(self::DEVICE, $n) || str_contains($n, ':') && !preg_match('~[\x{531}-\x{588}]~u', $n)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The names $paths as zipName makes them ("_" when nothing is left), no two files with the same one, nor a file with a
     * folder's: a name it had to change may be another's ("a：b" and "a_b"), and once unzipped one of them was lost. Those left
     * alone keep theirs; a changed one that is taken, whatever its case (as Windows compares names: "É：" and "é_"), one given
     * twice and a file with a folder's name take " (2)", " (3)"… before their extension. Folders with the same name are one.
     * @param iterable<int, string> $paths
     * @param array<int, bool> $dirs true for those that are folders; those of the files' paths are too
     * @return list<string> in the same order
     */
    public static function zipNames(iterable $paths, array $dirs = []): array
    {
        $out     = $used = $again = [];
        $changed = false;
        foreach ($paths as $i => $p) {
            $n       = self::zipName($p);
            $out[$i] = $n = $n === '' ? '_' : $n;
            $other   = $n !== strtr($p, '\\', '/');
            $changed = $changed || $other;
            if (empty($dirs[$i]) && ($other || isset($used[$n]))) {
                $again[$i] = true;
            } else {
                $used[$n] = true;
            }
        }
        if (!$changed && !$again) {
            return $out;
        }
        // each name in capitals (by lots: Text::upper goes through its whole table every time), and the folders of them in order,
        // to find whether a name is one's or leads to one (every folder of each path kept as a key took too much with paths
        // made long on purpose)
        $used = $folders = $caps = [];
        foreach (array_chunk($out, 1024) as $lot) {
            array_push($caps, ...explode("\n", Text::upper(implode("\n", $lot))));
        }
        foreach ($caps as $i => $key) {
            $folders[(empty($dirs[$i]) ? substr($key, 0, (int)strrpos($key, '/')) : $key) . '/'] = true;
        }
        unset($folders['/']);
        $folders = array_keys($folders);
        sort($folders, SORT_STRING);
        $isFolder = static function (string $key) use ($folders): bool {
            for ($lo = 0, $hi = count($folders); $lo < $hi;) {
                $mid = ($lo + $hi) >> 1;
                strcmp($folders[$mid], "$key/") < 0 ? $lo = $mid + 1 : $hi = $mid;
            }
            return str_starts_with($folders[$lo] ?? '', "$key/");
        };
        foreach ($caps as $i => $key) {
            if (!isset($again[$i])) {
                $used[$key] = 2;
                if (empty($dirs[$i]) && $isFolder($key)) {
                    $again[$i] = true;
                }
            }
        }
        foreach (array_keys($again) as $i) {
            [$name, $key] = [$out[$i], $k = $caps[$i]];
            if (isset($used[$key]) || $isFolder($key)) {
                $used[$key] ??= 2;
                $at = preg_match('~(?<=[^/.])\.[a-z0-9]+$~iD', $name, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : strlen($name);
                // (the number to go on with kept: thousands of the same name do not try them all again each time)
                do {
                    $n = substr_replace($name, ' (' . $used[$key]++ . ')', $at, 0);
                    $k = Text::upper($n);
                } while (isset($used[$k]) || $isFolder($k));
                $out[$i] = $n;
            }
            $used[$k] = 2;
        }
        return $out;
    }

    /** Bytes of an upload written at a time (append()), as many as the page sends: a session's write waits for no more. */
    private const PIECE = 2 << 20;

    /**
     * Puts $bytes of $in, a body that has come whole (Http::upload()), at the end of the user's file $path, which has $at bytes
     * (0: made if it is not there). A PIECE at a time, measured, charged ($old, $top: charge()) and written in one go (alone()),
     * so that a file never holds what is not counted. Null when done, else the error key, and what this wrote goes; not when a
     * session emptied or wrote the file meanwhile ('offset'): what it has then is its own, and counted. Before, a piece was
     * written as it came and charged once whole: emptied by a session meanwhile, its room given back, and the connection cut, the
     * file was made as long as before the piece, and nothing of it counted: past the quota, a file each time, without end.
     * $past: called before it takes room that only $old or $top gives it, under the same lock.
     */
    public static function append(string $uid, string $path, $in, int $at, int $bytes, int $old = 0, int $top = 0, ?callable $past = null): ?string
    {
        [$n, $end, $out, $made] = [$at, $at + $bytes, null, false];
        $piece = static function () use ($uid, $path, $in, $at, $end, $old, $top, $past, &$n, &$out, &$made): ?string {
            clearstatcache(true, $path);
            $there = is_file($path);
            if (($there ? filesize($path) : 0) !== $n || ($out !== null && fstat($out)['size'] !== $n)) {
                return 'offset';
            }
            $more = min($end - $n, self::PIECE);
            $cost = self::cost($n + $more) - ($there ? self::cost($n) : 0);
            $paid = $past !== null && self::charge($uid, $cost);
            if (!$paid) {
                $past !== null && $past();
                $paid = self::charge($uid, $cost, $old, $top);
            }
            if ($paid && $out === null) {
                $out = @fopen($path, 'cb') ?: null;
                if ($out === null) {                               // a name the file system refuses
                    self::charge($uid, -$cost);
                    return 'invalid_path';
                }
                $made = !$there;
                fseek($out, $n);
            }
            if ($paid && stream_copy_to_stream($in, $out, $more) === $more) {
                $n += $more;
                return null;
            }
            // the room taken by a session since its first piece, or the host's disk full
            if ($out !== null && ftruncate($out, $at)) {
                self::charge($uid, self::cost($at) - self::cost($paid ? $n + $more : $n));
                if ($made) {
                    fclose($out);
                    $out = null;
                    self::drop($uid, $path);
                }
            }
            return $paid ? 'offset' : 'quota';
        };
        do {
            $err = self::alone($uid, $piece);
        } while ($err === null && $n < $end);
        $out !== null && fclose($out);
        return $err;
    }

    /** What a file of $size bytes counts in the quota. */
    public static function cost(int $size): int
    {
        return max(self::ENTRY, $size);
    }

    /** What a file counts in the quota, or all the files in a folder and ENTRY for each folder in it (not for itself). */
    public static function size(string $path): int
    {
        if (self::isLink($path)) {             // what a link leads to is not the user's
            return 0;
        }
        if (!is_dir($path)) {
            return is_file($path) ? self::cost((int)@filesize($path)) : 0;
        }
        $total = 0;
        $dirs  = new \RecursiveCallbackFilterIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            static function (\SplFileInfo $f, string $k, \RecursiveDirectoryIterator $i) use (&$total): bool {
                if (!$i->hasChildren()) {
                    return true;
                }
                if (self::isLink($f->getPathname())) {
                    return false;
                }
                $total += self::ENTRY;           // a folder in it (counted here: a walk of the leaves never sees one)
                return true;
            });
        // (a folder removed during the walk is skipped: it threw, and the request ended in an error 500)
        foreach (new \RecursiveIteratorIterator($dirs, \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD) as $f) {
            $total += $f->isFile() && !$f->isLink() ? self::cost((int)$f->getSize()) : 0;
        }
        return $total;
    }

    /**
     * Bytes the user's folder counts (see size()). $recount (the file manager lists it) also sets the quota counter to them when
     * no session of the user is running (sessions hold quota the folder does not show): files changed by other means count again.
     */
    public static function usage(string $uid, bool $recount = false): int
    {
        // the folder is walked outside the counter's lock: walked under it (seconds with many files), a session's writes
        // waited for it
        $limit  = self::limit($uid);
        $gone   = static fn(): bool => (glob(Config::dir("tmp/gone-$uid-*")) ?: []) !== [];
        $doubt  = $recount && $limit !== 0 && $gone();
        $before = $recount && $limit !== 0 ? self::counter($uid, static fn(int &$used): int => $used) : 0;
        $size   = self::size(self::root($uid));
        if ($recount && $limit !== 0 && !$doubt && !$gone() && !Sessions::active($uid)) {
            // what was charged while the folder was walked (an upload of another request) is kept: set to the walk alone, it was
            // lost. Something deleted meanwhile, or being deleted (set aside: see delete()), in the walk or not: counted again
            // the next time (before, its room was given back twice)
            self::counter($uid, static function (int &$used) use ($size, $before): void {
                $used >= $before && $used = $size + $used - $before;
            });
        }
        return $size;
    }

    /**
     * Bytes used, for the file manager's list: walked and counted again only when it asks ($recount: opened or refreshed);
     * otherwise the quota counter (no walk: every list walked the whole folder, 7 to 17 s with 20,000 files), or null with
     * no quota (no counter: the page keeps what it had).
     */
    public static function listedUsage(string $uid, bool $recount): ?int
    {
        if ($recount) {
            return self::usage($uid, true);
        }
        return self::limit($uid) === 0 ? null : self::counter($uid, static fn(int &$used): int => $used);
    }

    /**
     * Bytes left of the user's quota (PHP_INT_MAX without a quota); $beyond: bytes it may be passed by (see charge()).
     */
    public static function quotaLeft(string $uid, int $beyond = 0): int
    {
        $limit = self::limit($uid);
        return $limit === 0 ? PHP_INT_MAX : self::counter($uid, static fn(int &$used): int => max(0, $limit + $beyond - $used));
    }

    /**
     * Charges $bytes to the user's quota if that many are left (false: nothing charged); negative bytes give them back.
     * $old: what a file being replaced counts (files.php), whose room comes back only once its replacement takes its place: the
     * quota may be passed by it. $top: what may be counted all the same, for what counts no more than what it takes the place
     * of (that replacement; what a program writes again in a file it emptied, Rdpdr::shrink), also from someone above the quota
     * (it was made smaller, or their files count more since an update). Before, nobody above it could save a file again, not
     * even a shorter one.
     */
    public static function charge(string $uid, int $bytes, int $old = 0, int $top = 0): bool
    {
        $limit = self::limit($uid);
        return $limit === 0 || $bytes === 0 || self::counter($uid, static function (int &$used) use ($bytes, $limit, $old, $top): bool {
            if ($bytes > 0 && $used + $bytes > max($limit + $old, $top)) {
                return false;
            }
            $used = max(0, $used + $bytes);
            return true;
        });
    }

    /**
     * Puts $src, a file or a folder, at $dst, in the place of the user's file there, if any, whose room goes back to the quota
     * as it goes, in one go (see freed(); the same file under another name is no other); its bytes too, those a stream still
     * open on it held (emptied()). $new: $src is an upload's part, which counts that and could pass the quota by what $dst
     * counted when it came (charge()): refused when $dst counts less now (moved away or emptied meanwhile) and the quota would
     * be left passed. Null when done, else the error key; then $dst is as it was.
     */
    public static function replace(string $uid, string $src, string $dst, ?int $new = null): ?string
    {
        $err = 'move_failed';
        self::freed($uid, static function (int $used) use ($src, $dst, $new, &$err): int {
            clearstatcache(true, $dst);
            $was = self::sameEntry($dst, $src) ? 0 : self::counts($dst);
            if ($new !== null && $new > $was && ($limit = self::quota()) !== 0 && $used - $was > $limit) {
                $err = 'quota';
                return 0;
            }
            // (not on Windows: there a file another stream holds open is not replaced, so no bytes are left behind)
            $keep = $was > 0 && PHP_OS_FAMILY !== 'Windows' ? self::keep($dst) : null;
            $ok   = @rename($src, $dst);
            self::emptied($keep, $ok);
            $err  = $ok ? null : $err;
            // (two names of one file, a hard link: Linux renames nothing, both stay, and nothing is given back)
            return $ok && ($was === 0 || @lstat($src) === false) ? $was : 0;
        });
        return $err;
    }

    /** What the entry $path itself counts in the quota: a file its cost(), a folder ENTRY, a link nothing (what it leads to is another entry). */
    private static function counts(string $path): int
    {
        clearstatcache(true, $path);
        return match (true) {
            self::isLink($path) => 0,
            is_dir($path)       => self::ENTRY,
            is_file($path)      => self::cost((int)@filesize($path)),
            default             => 0,
        };
    }

    /**
     * A handle on a file about to be deleted or replaced, for emptied(); none when the file stays under another name (a hard
     * link: a copy the server's administrator made with them, say). Never asked for a symbolic link. Before, one of either
     * kind deleted or replaced emptied the file that stayed.
     *
     * @return resource|null
     */
    private static function keep(string $path)
    {
        $h = is_file($path) && @filesize($path) ? (@fopen($path, 'r+b') ?: null) : null;
        if ($h && (fstat($h)['nlink'] ?? 1) > 1) {
            fclose($h);
            return null;
        }
        return $h;
    }

    /**
     * A file deleted or replaced ($gone), emptied through a handle opened on it before (keep()): its bytes freed for every stream
     * still open on it (a session's drive, another request), as its quota is given back. Before, a file deleted while another
     * handle kept it open held its bytes on the disk with its quota given back: open, write to the quota, delete through a
     * second handle, again with another name: 64 times the quota a session, until the disk was full. On Windows too: there a
     * file deleted while open is only marked, its bytes stayed.
     *
     * @param resource|null $keep
     */
    private static function emptied($keep, bool $gone): void
    {
        if ($keep) {
            $gone && ftruncate($keep, 0);
            fclose($keep);
        }
    }

    /** Bytes of the longest path under $dir, from it on (looked for up to $most), no link followed. $tick: called meanwhile. */
    private static function deepest(string $dir, int $most, ?callable $tick = null): int
    {
        $max = 0;
        foreach (@scandir($dir) ?: [] as $n) {
            if ($n !== '.' && $n !== '..' && $max < $most) {
                $tick !== null && $tick();
                $p   = "$dir/$n";
                $max = max($max, 1 + strlen($n) + (is_dir($p) && !self::isLink($p) ? self::deepest($p, $most, $tick) : 0));
            }
        }
        return $max;
    }

    /**
     * Runs $fn, which makes something of the user's smaller or takes it away and returns the bytes that gave back, under the
     * quota counter's lock: measured, done and given back in one go. Before, two sessions emptying one file at the same moment
     * both gave its size back, and so round after round past the quota. $fn (told the bytes counted now, and what level() asks
     * for) never comes back to the counter.
     */
    public static function freed(string $uid, callable $fn): int
    {
        $none = '';
        return self::limit($uid) === 0 ? $fn(0, $none) : self::counter($uid, static function (int &$used, string &$kept) use ($fn): int {
            $n    = $fn($used, $kept);
            $used = max(0, $used - $n);
            return $n;
        });
    }

    /** Removes a file or folder of the user's and gives its quota back (cost() of each file, ENTRY for each folder, itself too). */
    public static function delete(string $uid, string $path): void
    {
        if (self::limit($uid) === 0) {
            self::remove($path, true);
            return;
        }
        // a folder set aside first (it goes at once for the user); one that cannot be (a file open in it, on Windows), where it
        // is. Then each file deleted and its room given back under the counter's lock, one by one: a big folder in one go held
        // it, and with it every session and upload of the user, and the registry of everybody's sessions waiting for it; its
        // size taken ahead counted twice a file a session emptied meanwhile. The parts of uploads in it before that: set aside,
        // halfSent() does not see them. The counter read first: one to be counted again is counted with the folder still there
        self::counter($uid, static fn(int &$used): int => $used);
        foreach (self::partsIn($uid, $path) as $p) {
            $p !== null && is_file("$path/$p") && self::drop($uid, "$path/$p");
        }
        // (set aside under that lock too, as every other move: without it, Windows told two requests that moved one folder at the
        // same moment that both had; the one that had not made a file in its place (touch) and gave the room of that file back)
        self::deleteIn($uid, is_dir($path) && !self::isLink($path)
            ? self::alone($uid, static fn(): ?string => self::aside($uid, $path)) ?? $path : $path);
    }

    /** A folder of the user's moved to tmp/gone-<uid>-..., to be deleted there (Maintenance does if this is cut off); null: it could not be. */
    private static function aside(string $uid, string $path): ?string
    {
        $gone = Config::dir("tmp/gone-$uid-" . bin2hex(random_bytes(8)));
        is_dir(dirname($gone)) || @mkdir(dirname($gone), 0700, true);
        if (!@rename($path, $gone)) {
            return null;
        }
        @touch($gone);                                       // (Maintenance takes it once old: from now on)
        clearstatcache();
        return $gone;
    }

    private static function deleteIn(string $uid, string $path): void
    {
        foreach (is_dir($path) && !self::isLink($path) ? (@scandir($path) ?: []) : [] as $n) {
            if ($n !== '.' && $n !== '..') {
                self::deleteIn($uid, "$path/$n");
            }
        }
        self::drop($uid, $path);
    }

    /**
     * Deletes the entry $path of the user's, a file, an empty folder or a link (never what it leads to), its room given back as
     * it goes (freed()); whether it went. (Later writes through a stream still open on it count again from nothing.)
     */
    public static function drop(string $uid, string $path): bool
    {
        $ok = false;
        self::freed($uid, static function () use ($path, &$ok): int {
            $n    = self::counts($path);
            $keep = $n > 0 ? self::keep($path) : null;
            // (a link: on Linux one to a folder is a file; on Windows a junction is a folder, also one that leads nowhere)
            $ok   = $n === 0 ? @unlink($path) || @rmdir($path) : (is_dir($path) ? @rmdir($path) : @unlink($path));
            self::emptied($keep, $ok);
            return $ok ? $n : 0;
        });
        return $ok;
    }

    /** Bytes of the quota of each user's folder, 0 without one. */
    public static function quota(): int
    {
        return Settings::get('files_quota_mb') * 1048576;
    }

    /** Bytes of the quota, 0 without one (then nothing is counted: the counter is counted again once there is a quota). */
    private static function limit(string $uid): int
    {
        $limit = self::quota();
        if ($limit === 0 && is_file(self::counterFile($uid))) {
            // emptied, not deleted: a session holding it open kept writing to a deleted file (Linux), or every new open of it
            // failed while it was "delete pending" (Windows); an empty one is counted again from the folder when needed
            @file_put_contents(self::counterFile($uid), '');
        }
        return $limit;
    }

    private static function counterFile(string $uid): string
    {
        return Config::dir('files/' . $uid . '.quota');
    }

    /**
     * Runs $fn(int &$used, string &$kept) under the lock of the user's quota counter: one for every way of writing to the folder (the drive
     * of each session, the file manager, clipboard files), so that together they stay within the quota. It holds the bytes
     * used, and those sessions took in advance (see Rdpdr), after an "f" (each file at its cost()), and then what keepLevel()
     * keeps, if anything. Counted from the folder when missing, or without the "f": 1.5.0's, where files under 4 KB counted
     * their bytes only (each one deleted would give back more).
     */
    private static function counter(string $uid, callable $fn): mixed
    {
        return self::alone($uid, static function ($h) use ($uid, $fn): mixed {
            rewind($h);
            $old  = (string)stream_get_contents($h);
            $used = preg_match('/^f(\d+)( \d+ \d+)?$/D', $old, $m) ? (int)$m[1] : self::size(self::root($uid));
            $kept = $m[2] ?? '';
            $out  = $fn($used, $kept);
            if ("f$used$kept" !== $old) {
                rewind($h);
                ftruncate($h, 0);
                fwrite($h, "f$used$kept");
            }
            return $out;
        });
    }

    /**
     * What is counted, $used, before a file is made smaller, for backTo(), above the quota: without the parts of uploads, and
     * those; or what another session of the user's keeps (keepLevel()), when that is more. Before, of two sessions saving over
     * two files at the same moment the second one's file was lost: emptied once the first one's was too, it might only bring
     * back what was counted in between. $kept: as freed() gives it. ([0, 0]: none. Under the counter's lock.)
     * @return array{int, int}
     */
    public static function level(string $uid, int $used, string &$kept): array
    {
        $parts = $used > self::quota() ? array_sum(self::halfSent($uid)) : null;
        $level = $parts === null ? [0, 0] : [$used - $parts, $parts];
        if ($kept !== '') {
            $free = Store::hold(Config::dir("tmp/level-$uid.lock"), LOCK_EX | LOCK_NB, $busy);
            if ($free === false && $busy) {
                return max($level, array_map('intval', explode(' ', substr($kept, 1))));
            }
            $free && fclose($free);
            $kept = '';                                  // (nobody's: those that kept it are gone)
        }
        return $level;
    }

    /**
     * Keeps $level for the user's other sessions (level()) while the handle given back is open: written beside the bytes counted
     * ($kept, as freed() gives it: nobody else's save looks at one more file), its lock is shared by those that keep one, and
     * one cut off keeps none, as the system lets its lock go (so nothing is ever left reserved). $held: the handle this session
     * has already. (Under the counter's lock; null: it could not be kept.)
     *
     * @param array{int, int} $level
     * @param resource|null $held
     * @return resource|null
     */
    public static function keepLevel(string $uid, array $level, string &$kept, $held)
    {
        $held ??= Store::hold(Config::dir("tmp/level-$uid.lock"), LOCK_SH | LOCK_NB) ?: null;
        $kept   = $held ? " $level[0] $level[1]" : $kept;
        return $held;
    }

    /**
     * What may be counted all the same (charge()'s $top) so that the user's files are again what they were at $level (level()):
     * that, and of the parts then those still there; or the one there now, when it counts no more than the file it is to replace
     * (files.php takes that one from somebody above the quota). One dropped since leaves no room: else each file emptied while
     * one was there made room for one more, past the quota, round after round. (Under the counter's lock.)
     */
    public static function backTo(string $uid, array $level): int
    {
        $parts = self::halfSent($uid);
        $sum   = array_sum($parts);
        $alone = count($parts) === 1 && $sum <= self::counts(self::root($uid) . '/' . array_key_first($parts));
        return $level[0] + ($alone ? $sum : min($level[1], $sum));
    }

    /**
     * Runs $fn (given its handle) under the lock of the user's quota counter; this process may have it already. For the counter
     * itself, and for who measures a file of the user's, charges what it is to take (charge()) and writes it, with nobody else
     * writing it or making it smaller meanwhile (without a quota nothing is counted: as it is). Before, a session that had
     * measured a file and not yet written it while another one emptied it wrote it again uncounted: past the quota, round after
     * round.
     */
    public static function alone(string $uid, callable $fn): mixed
    {
        $file = self::counterFile($uid);
        if (self::$inside === $file) {
            return $fn(self::$counters[$file]);
        }
        if (!isset(self::$counters[$file])) {
            if (self::quota() === 0) {
                return $fn(null);
            }
            self::closeCounters('');                 // one kept: a request works for one user (tests go through many)
            self::$counters[$file] = Store::open($file, 'c+');   // (this account's only: its lock held by another, every write waited)
        }
        $h = self::$counters[$file];
        if ($h === false || !flock($h, LOCK_EX)) {
            unset(self::$counters[$file]);
            throw new \RuntimeException('Cannot lock the quota counter');
        }
        self::$inside = $file;
        try {
            return $fn($h);
        } finally {
            self::$inside = null;
            flock($h, LOCK_UN);
        }
    }

    /** Closes the counters kept open under $path (Windows neither removes nor moves a folder with an open file). */
    public static function closeCounters(string $path): void
    {
        foreach (self::$counters as $file => $h) {
            if (str_starts_with($file, $path)) {
                fclose($h);
                unset(self::$counters[$file]);
            }
        }
    }

    /**
     * Removes $path, a folder with all it holds. $free (a user's files, their quota given back): each file deleted is also
     * emptied through a handle of its own, so that its bytes go now even if a session's drive or another request still holds
     * it open. Before, they stayed on the disk until that stream was closed, the quota given back already: delete, write
     * again, delete, past the quota as many times as streams were held open.
     */
    public static function remove(string $path, bool $free = false, float $until = INF): void
    {
        if (microtime(true) > $until) {        // (housekeeping inside somebody's request: the rest another time)
            return;
        }
        self::closeCounters($path);
        if (self::isLink($path)) {             // the link goes, never what it leads to (a junction is removed as a folder)
            @unlink($path) || @rmdir($path);
            return;
        }
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $n) {
                if ($n !== '.' && $n !== '..') {
                    self::remove($path . '/' . $n, $free, $until);
                }
            }
            @rmdir($path);
        } else {
            self::emptied($free ? self::keep($path) : null, @unlink($path));
        }
    }

    /** A deleted user's files: set aside first, so that Maintenance finishes when the request is cut off (before, they stayed for good). */
    public static function removeAll(string $uid): void
    {
        $dir = Config::dir('files/' . $uid);
        self::closeCounters($dir);
        $gone = is_dir($dir) && !self::isLink($dir) ? self::aside($uid, $dir) : null;
        self::remove(self::counterFile($uid));
        self::remove($gone ?? $dir);
    }
}
