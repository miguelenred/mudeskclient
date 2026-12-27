<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/**
 * Audit log: one JSON line per event, one file per day (data/audit/YYYY-MM-DD.jsonl).
 * Every line carries "p", the "h" of the line before, and "h", an HMAC (server key) of the line: an edited line no
 * longer matches its "h", and removed lines leave a "p" that does not match the line before; .last names the last line
 * and the line before the first one kept (the last one purged, see purge()), with a MAC, so lines removed at the end and
 * at the start are noticed too. verify() reports all of them; the entries are still shown. Not noticed: the folder put
 * back whole as it was at an earlier moment (a copy of its files taken then), which takes away the lines written since;
 * only a copy kept elsewhere (a backup, a signed export) shows it. Passwords and the contents of the clipboard or of files
 * are never written.
 */
final class Audit
{
    private const DAY      = '/^\d{4}-\d{2}-\d{2}$/';
    /** A line of the chain: its body up to "p" (1), "p" (2) and "h" (3). */
    private const CHAINED  = '/^(.*,"p":"([0-9a-f]{32})?"),"h":"([0-9a-f]{32})"\}$/';
    private const ANON_IP  = 100;                    // lines an hour about refused requests of someone not signed in, per address (see refused())
    public const KNOWN_IP  = 1000;                   // ... of one known by what the request brought, or of a whole office's sign-ins
    private const ANON_ALL = 5000;                   // and from all addresses
    private const OMITTED  = 1 << 20;                // bytes an hour of whose were those left out, of each event and reason (see omitted())
    /**
     * The longest line written (bytes; see fit()), a clipboard copy's file names as far as it holds them: far below the 1 MB
     * blocks the log is read back in. SEAL: what log() adds to its end, its own "h".
     */
    private const LINE_MAX = 65536, SEAL = 39;
    private const JSON     = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;

    /**
     * $ok: outcome of the event (null when it is not a success/failure kind of event). In $data, a \Traversable is a list of
     * texts (a copy's file names) of which the line keeps the first that fit in it. $own: the application's own line, not of
     * the request that happens to write it: without its address, program and session. Returns the bytes written.
     */
    public static function log(string $event, array $data = [], ?string $user = null, ?bool $ok = null, bool $own = false): int
    {
        $sid  = $own ? '' : session_id();
        $user = $user ?? Auth::username();
        $lead = ['t' => (new \DateTimeImmutable())->format('Y-m-d\TH:i:s.vP'), 'ip' => $own ? '' : Http::clientIp(), 'user' => $user === null ? null : substr($user, 0, 256), 'event' => $event]
              + ($ok === null ? [] : ['ok' => $ok]);
        $tail = ['ua' => $own ? '' : substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 160), 'ws' => $sid === '' || $sid === false ? '' : substr(hash('sha256', $sid), 0, 12)];
        $rec  = $lead + $data + $tail + ['p' => str_repeat('0', 32)];
        foreach ($data as $k => $v) {
            if ($v instanceof \Traversable) {
                $rec[$k] = [];
                $room    = self::LINE_MAX - self::SEAL - strlen((string)json_encode($rec, self::JSON));
                foreach ($v as $text) {
                    $room -= strlen((string)json_encode($text, self::JSON)) + 1;
                    if ($room < 0) {
                        break;
                    }
                    $rec[$k][] = $text;
                }
                $data[$k] = $rec[$k];
            }
        }
        $dir  = Config::dir('audit');
        $lock = Store::hold($dir . '/.lock');
        if ($lock === false) {
            return 0;
        }
        // its files this account's only (umask): before, a day's file was made with the server's umask (0644), readable by
        // the other accounts of a shared server
        $mask = umask(0077);
        try {
            self::migrate($dir);
            [$last, $head, $trusted, $raw] = self::last($dir);
            $cut  = false;                          // (the log's end is a line cut halfway: the next one goes on a line of its own)
            $last = self::lastWritten($dir, $last, $trusted, $cut);
            $rec['p'] = substr($last, 0, 32);
            $body     = json_encode($rec, self::JSON);
            if (strlen($body) > self::LINE_MAX - self::SEAL) {
                $body = self::fit($lead, $data, $tail, $rec['p'], strlen($body));
            }
            $h        = self::mac($body);
            // the line whole or nothing of it, and only then named the last one. Before, a line that could not be written (a
            // full disk) was named by .last all the same, and a part of one stayed: the log said for good it had been cut
            $line = substr($body, 0, -1) . ',"h":"' . $h . "\"}\n";
            // never to an older day than one already written: a process whose time zone is ahead (the WebSocket service's
            // php.ini against the web server's) may have started the next day's file. Before, the lines of both went to two
            // files at once, each to its own, and verify() reported lines missing that never were. Time zones are at most
            // 26 hours apart: two days after this one are looked at
            $day = date('Y-m-d');
            foreach ([2, 1] as $ahead) {
                if (is_file($dir . '/' . ($next = date('Y-m-d', strtotime("+$ahead days"))) . '.jsonl')) {
                    $day = $next;
                    break;
                }
            }
            $fh    = @fopen($dir . '/' . $day . '.jsonl', 'ab');
            $at    = $fh === false ? 0 : (int)(fstat($fh)['size'] ?? 0);
            $line  = $cut && $at > 0 ? "\n" . $line : $line;
            $wrote = $fh !== false && @fwrite($fh, $line) === strlen($line);
            if ($fh !== false) {
                $wrote || ftruncate($fh, $at);
                fclose($fh);
            }
            if (!$wrote) {
                error_log("MuDeskClient: an audit line could not be written ($event)");
                return 0;
            }
            // MAC: a shortened log can not name a new last line. The line before the first one kept goes on as it was: none
            // when the chain starts here, one that can no longer be trusted ('-': never a line's) from a .last altered
            self::putLast($dir, $h, $raw === '' ? '' : ($trusted ? $head : '-'));
        } finally {
            umask($mask);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        if (random_int(1, 500) === 1) {
            self::purge();
        }
        return strlen($line);
    }

    /**
     * A line longer than LINE_MAX ($bytes long) as it is written: its texts cut to 512 bytes and its lists to their first 50
     * entries, at any depth, or, if that is still too long, without its data; "cut" says how long it was. Before (1.5.0), no
     * limit: one click on Download of a hostile RDP server's 55,000 names wrote a line of 40 MB, which every sign-in read
     * back whole (see sinceLogin) and ran out of memory on, the administrators' too.
     */
    private static function fit(array $head, array $data, array $tail, string $p, int $bytes): string
    {
        $head += ['cut' => $bytes];
        $body  = json_encode($head + self::shorten($data) + $tail + ['p' => $p], self::JSON);
        return strlen($body) > self::LINE_MAX - self::SEAL ? json_encode($head + $tail + ['p' => $p], self::JSON) : $body;
    }

    /**
     * $v with its texts cut to 512 bytes and its lists to their first 50 entries, at any depth: a line too long (see fit()), the
     * shared folder's paths (Rdpdr). Bytes, not characters (Text::cut): what it reads is 512 of them whatever comes, any
     * text, valid UTF-8 or not (json_encode makes a sequence cut valid).
     */
    public static function shorten(mixed $v): mixed
    {
        return match (true) {
            is_string($v) => strlen($v) > 512 ? substr($v, 0, 512) . '…' : $v,
            is_array($v)  => array_map(self::shorten(...), array_slice($v, 0, 50, true)),
            default       => $v,
        };
    }

    /**
     * A line about a refused request of someone not signed in, within its limits: each event and reason ($data['reason']) has
     * its own, $each lines an hour from one address (Auth::addressKeys: an IPv6 network's too) and ANON_ALL from all of them.
     * $who: who it is for certain, by what the request brought (the user of a valid gateway identifier, the link of a shared
     * session): counted apart from the others at its address, and KNOWN_IP lines instead of ANON_IP. Past a limit, one line
     * says so (audit_limited), and once the hour is over another says how many were left out and whose (omitted()). Before
     * (1.5.0), one limit for all of them, and none for a sign-in the domain could not check, a tunnel or a guest refused;
     * then theirs in that same one: 101 requests of anybody at the same address, or those of 51 networks, and nobody else's
     * refusals were written.
     */
    public static function refused(string $event, array $data = [], ?string $user = null, string $who = '', ?int $each = null): void
    {
        $each ??= $who === '' ? self::ANON_IP : self::KNOWN_IP;
        $hour = intdiv(time(), 3600);
        $pool = rtrim($event . ' ' . ($data['reason'] ?? ''));
        $mine = rtrim("$pool $who");
        $keys = Auth::addressKeys($each);
        // the limit reached: [its count's name, the lines, whose they are]
        $full = static function (array $a) use ($hour, $keys, $pool, $mine): ?array {
            if (($a['hour'] ?? 0) !== $hour || !is_array($a['all'] ?? null)) {
                return null;
            }
            foreach ($keys as $k => $max) {
                if (($a['ip'][$mine][$k] ?? 0) >= $max) {
                    return ["$mine $k", $max, 'ip'];
                }
            }
            return ($a['all'][$pool] ?? 0) >= self::ANON_ALL ? [$pool, self::ANON_ALL, 'all'] : null;
        };
        $seen  = Store::read('auditlimit');
        $limit = $full($seen);
        $said  = $limit !== null && isset($seen['said'][$limit[0]]);
        $first = false;
        if (!$said) {                                  // (past the limit and said so: nothing more to count there, the file not written again each time)
            $limit = Store::update('auditlimit', static function (array &$a) use ($hour, $keys, $pool, $mine, $full, &$said, &$first): ?array {
                if (($a['hour'] ?? 0) !== $hour || !is_array($a['all'] ?? null)) {
                    [$a, $first] = [['hour' => $hour, 'all' => [], 'ip' => [], 'said' => []], true];
                }
                if (($limit = $full($a)) !== null) {
                    $said = isset($a['said'][$limit[0]]);
                    $a['said'][$limit[0]] = 1;
                    return $limit;
                }
                $a['all'][$pool] = ($a['all'][$pool] ?? 0) + 1;
                foreach ($keys as $k => $_) {      // (so many addresses in all, as before: the file is read at each refusal)
                    if (isset($a['ip'][$mine][$k]) || array_sum(array_map('count', $a['ip'])) < self::ANON_ALL) {
                        $a['ip'][$mine][$k] = ($a['ip'][$mine][$k] ?? 0) + 1;
                    }
                }
                return null;
            });
        }
        $first && self::omitted();                     // (a new hour: those left out in the one before)
        if ($limit === null) {
            self::log($event, $data, $user, false);
            return;
        }
        // counted (without writing the store again, nor taking its lock): whose it was, and past OMITTED bytes a byte each
        $f = @Store::open(Config::dir("run/omitted-$hour-$event-" . preg_replace('/\W/', '_', $data['reason'] ?? '')), 'ab');
        if ($f !== false) {
            $size = (int)(fstat($f)['size'] ?? 0);
            $n    = $data['count'] ?? 1;
            $size < 2 * self::OMITTED && fwrite($f, $size < self::OMITTED || $n > 1 ? json_encode([Auth::addressKey(), Text::cut((string)$user, 64), $n], self::JSON) . "\n" : "\n");
            fclose($f);
        }
        $said || self::log('audit_limited', ['of' => $event] + array_intersect_key($data, ['reason' => 0]) + ['per_hour' => $limit[1], 'scope' => $limit[2]], null, false);
    }

    /**
     * The refusals left out of the log in the hours before this one (see refused()), a line for each event and reason: how
     * many, and the 20 addresses and the 20 names (as they were typed) with the most. Written by the first refusal of the next
     * hour, the hourly housekeeping, or whoever opens the audit.
     */
    public static function omitted(): void
    {
        foreach (glob(Config::dir('run/omitted-*')) ?: [] as $f) {
            if (!preg_match('/-(\d+)-(\w+)-(\w*)$/D', $f, $m) || (int)$m[1] >= intdiv(time(), 3600) || !@rename($f, $mine = "$f." . bin2hex(random_bytes(4)) . '.tmp')) {
                continue;                              // (this hour's; another request took it)
            }
            $size  = $rest = (int)@filesize($mine);
            $n     = 0;
            $whose = ['from' => [], 'users' => []];
            foreach (@file($mine, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
                $rest -= strlen($l) + 1;
                $one   = json_decode($l, true);
                if (is_array($one) && count($one) === 3) {
                    $n += $one[2];
                    foreach (['from', 'users'] as $i => $k) {
                        $one[$i] === '' || $whose[$k][$one[$i]] = ($whose[$k][$one[$i]] ?? 0) + $one[2];
                    }
                }
            }
            @unlink($mine);
            foreach ($whose as &$of) {
                arsort($of);
                $of = array_slice($of, 0, 20, true);
            }
            unset($of);
            self::log('audit_omitted', ['of' => $m[2]] + ($m[3] === '' ? [] : ['reason' => $m[3]]) + ['hour' => date('c', (int)$m[1] * 3600), 'lines' => $n + $rest]
                + ($size < 2 * self::OMITTED ? [] : ['at_least' => true]) + array_filter($whose), '', false, true);
        }
    }

    /**
     * A day's file open to be read, or false; $stat: its fstat(). Only a file: before (1.5.0), on Linux a folder in its
     * place opened too, and reading it gave a PHP notice (on Windows it does not open).
     *
     * @return resource|false
     */
    private static function open(string $file, ?array &$stat = null)
    {
        $h    = @fopen($file, 'rb');
        $stat = $h === false ? null : (fstat($h) ?: null);
        if ($h !== false && (($stat['mode'] ?? 0) & 0170000) !== 0100000) {
            fclose($h);
            return false;
        }
        return $h;
    }

    /**
     * Non-empty lines of a day file, one at a time, up to $size bytes (all with -1), as what verify() asks of each: its number
     * (from 1) => its "p", its "h" and whether that is its MAC, or null when it is no line of the chain. One longer than two of
     * LINE_MAX is read and hashed in pieces of that: before, whole, three times over in memory, and one of 40 MB (as 1.5.0
     * could write: see fit()) stopped the check where PHP has 128 MB.
     */
    private static function sealed(string $file, int $size = -1): \Generator
    {
        $h = self::open($file);
        if ($h === false) {
            return;
        }
        $n   = 0;
        $max = 2 * self::LINE_MAX;
        while (($size < 0 || ftell($h) < $size) && ($l = fgets($h, $max)) !== false) {
            $ctx = null;
            while (strlen($l) === $max - 1 && $l[-1] !== "\n" && ($more = fgets($h, $max - 128)) !== false) {
                $ctx ??= hash_init('sha256', HASH_HMAC, Crypto::appKey());
                hash_update($ctx, substr($l, 0, -128));       // (its end, where "p" and "h" are, goes with the next piece)
                $l = substr($l, -128) . $more;
            }
            $l = rtrim($l, "\r\n");
            if ($l === '' && $ctx === null) {
                continue;
            }
            if (!preg_match(self::CHAINED, $l, $m)) {
                yield ++$n => null;
                continue;
            }
            $ctx === null || hash_update($ctx, $m[1] . '}');
            yield ++$n => [$m[2], $m[3], hash_equals($ctx === null ? self::mac($m[1] . '}') : substr(hash_final($ctx), 0, 32), $m[3])];
        }
        fclose($h);
    }

    /**
     * Those lines whole, last first, read from the end in blocks of 1 MB: a day of hundreds of MB no longer goes into memory (it
     * stopped sign-ins). $numbered: the line numbers too (one more pass to count them). $longest: a longer line is passed
     * over without being put together in memory (see sinceLogin).
     */
    private static function backwards(string $file, bool $numbered = true, int $longest = PHP_INT_MAX): \Generator
    {
        $n = $numbered ? self::count($file) : 0;
        $h = self::open($file, $st);
        if ($h === false) {
            return;
        }
        $pos  = (int)$st['size'];
        $tail = '';
        $long = false;                                   // (in a line longer than $longest, whose start is in an earlier block)
        while ($pos > 0) {
            $len  = min(1048576, $pos);
            $pos -= $len;
            fseek($h, $pos);
            $parts = explode("\n", (string)fread($h, $len) . $tail);
            $tail  = array_shift($parts);                // the start of a line that began in an earlier block
            if ($long && $parts !== []) {                // (the long line's start: passed over too, its number counted)
                array_pop($parts);
                [$long, $n] = [false, $n - 1];
            }
            for ($i = count($parts) - 1; $i >= 0; $i--) {
                if (($l = rtrim($parts[$i], "\r")) !== '') {
                    yield $n-- => $l;
                }
            }
            if (strlen($tail) > $longest) {
                [$tail, $long] = ['', true];
            }
        }
        if (!$long && ($l = rtrim($tail, "\r")) !== '') {
            yield $n => $l;
        }
        fclose($h);
    }

    /**
     * How many lines lines() gives (those not empty once their CR and LF are cut), counted in blocks of 1 MB: going
     * through lines() took 40 % of a search. Lines with only CRs, empty lines and a first line that is empty are counted
     * apart, by a regular expression, only in a block that has any.
     */
    private static function count(string $file): int
    {
        $h = self::open($file);
        if ($h === false) {
            return 0;
        }
        $n    = 0;
        $tail = '';
        while (($blk = fread($h, 1048576)) !== false && $blk !== '') {
            $blk = $tail . $blk;
            $cut = strrpos($blk, "\n");
            if ($cut === false) {
                $tail = $blk;
                continue;
            }
            $tail = substr($blk, $cut + 1);
            $odd  = $blk[0] === "\n" || (($r = strpos($blk, "\r")) !== false && $r < $cut) || (($e = strpos($blk, "\n\n")) !== false && $e < $cut);
            $n   += $odd ? preg_match_all('/^[^\n]*?[^\r\n]/m', substr($blk, 0, $cut + 1)) : substr_count($blk, "\n", 0, $cut + 1);
        }
        fclose($h);
        return $n + preg_match('/[^\r\n]/', $tail);
    }

    /** Changed fields between two records, as {field: [old, new]}; secret fields only say that they changed. */
    public static function changes(array $old, array $new, array $secret = []): array
    {
        $c = [];
        foreach ($new as $k => $v) {
            if (($old[$k] ?? null) !== $v) {
                $c[$k] = in_array($k, $secret, true) ? 'changed' : [$old[$k] ?? null, $v];
            }
        }
        return $c;
    }

    private static function mac(string $body): string
    {
        return substr(hash_hmac('sha256', $body, Crypto::appKey()), 0, 32);
    }

    /**
     * What .last says: [the last line's "h", the "h" of the line before the first one kept (null where an earlier version
     * wrote it: not known), whether its MAC is right, the file as it is ('' when there is none: the chain starts)].
     */
    private static function last(string $dir): array
    {
        $raw = (string)@file_get_contents($dir . '/.last');
        [$h, $tag, $head] = explode(':', $raw, 3) + ['', '', null];
        return [$h, $head, hash_equals(self::mac($head === null ? 'last:' . $h : "last:$h:$head"), $tag), $raw];
    }

    /**
     * The "h" the next line goes on from: $last (.last's), or the log's last line's when that one comes after it, by lines of
     * this server (their MAC): a process ended between writing its line and naming it in .last. Before, the next line went on
     * from the one before, and the log said for good that lines were missing. $cut: the log ends in half a line (a power cut);
     * before, the next line was written after it on the same line, and both were lost.
     */
    private static function lastWritten(string $dir, string $last, bool $trusted, bool &$cut): string
    {
        $file = ($d = self::days()[0] ?? null) === null ? null : "$dir/$d.jsonl";
        $h    = $file === null ? false : self::open($file, $st);
        if ($h === false) {
            return $last;
        }
        $size = (int)$st['size'];
        fseek($h, max(0, $size - 64));
        $end = (string)fread($h, 64);
        fclose($h);
        $cut = $size > 0 && !str_ends_with($end, "\n");
        if (!$trusted || $last === '' || str_ends_with($end, '"h":"' . $last . "\"}\n")) {
            return $last;
        }
        $next = $first = null;                      // (the "p" of the line after this one; the newest line's "h")
        $n    = 0;
        foreach (self::backwards($file, false) as $l) {
            if (++$n > 100) {
                break;
            }
            if (!preg_match(self::CHAINED, $l, $m) || ($next !== null && $m[3] !== $next)) {
                if ($cut && $n === 1) {
                    continue;                       // (the half line)
                }
                break;
            }
            if ($m[3] === $last) {
                return $first ?? $last;
            }
            if (!hash_equals(self::mac($m[1] . '}'), $m[3])) {
                break;
            }
            $first ??= $m[3];
            $next    = $m[2];
        }
        return $last;
    }

    /** Writes .last: the last line's "h" and the line before the first one kept ($head, null: not known), with a MAC of both. */
    private static function putLast(string $dir, string $h, ?string $head): void
    {
        // (a file that takes its place whole: written over, a full disk left it empty, and the log said for good it was altered)
        $s   = $h . ':' . ($head === null ? self::mac('last:' . $h) : self::mac("last:$h:$head") . ':' . $head);
        $tmp = $dir . '/last.' . bin2hex(random_bytes(4)) . '.tmp';
        $ok  = @file_put_contents($tmp, $s) === strlen($s);
        for ($i = 0; $ok && !@rename($tmp, $dir . '/.last'); $i++) {   // (Windows: verify() reading it at that moment)
            $ok = $i < 50;
            $ok && usleep(10000);
        }
        $ok || @unlink($tmp);
    }

    /**
     * Monthly files of earlier versions are split into days once. Their lines stay outside the chain; how many there
     * were is kept with a MAC (.legacy), so verify() does not take more unchained lines for old ones.
     */
    private static function migrate(string $dir): void
    {
        foreach (glob($dir . '/[0-9][0-9][0-9][0-9]-[0-9][0-9].jsonl') ?: [] as $f) {
            if (!is_file($f)) {
                continue;                           // (a folder by that name: on Linux, reading it gave a notice)
            }
            $days = [];
            foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
                // its day from the line's time only when that is a day; else the month's first. Before, it was taken as it
                // came: a line altered or damaged with a "t" such as "../../x" wrote a file out of the audit's folder
                $r = json_decode($l, true);
                $d = is_array($r) && is_string($r['t'] ?? null) ? substr($r['t'], 0, 10) : '';
                $days[preg_match(self::DAY, $d) ? $d : basename($f, '.jsonl') . '-01'][] = $l;
            }
            $n = self::legacy($dir);
            foreach ($days as $d => $lines) {
                $old = (string)@file_get_contents("$dir/$d.jsonl");
                file_put_contents("$dir/$d.jsonl", implode("\n", $lines) . "\n" . $old);
                $n += count($lines);
            }
            file_put_contents("$dir/.legacy", $n . ':' . self::mac('legacy:' . $n));
            unlink($f);
        }
    }

    /** Number of lines of earlier versions (0 if .legacy is missing or altered). */
    private static function legacy(string $dir): int
    {
        [$n, $tag] = explode(':', (string)@file_get_contents($dir . '/.legacy'), 2) + ['0', ''];
        return hash_equals(self::mac('legacy:' . $n), $tag) ? (int)$n : 0;
    }

    /**
     * Deletes the days older than the retention (0 = keep everything) and records it in the log itself. The last line of
     * the days deleted is named in .last (with its MAC) as the line before the first one kept: verify() so notices lines
     * removed at the start too. Before, any line could come first after a purge: the oldest lines kept could be taken
     * away unnoticed.
     */
    public static function purge(): void
    {
        $keep = (int)Settings::get('audit_retention_days');
        if ($keep <= 0) {
            return;
        }
        $limit = date('Y-m-d', strtotime("-$keep days"));
        if (array_filter(self::days(), static fn($d) => $d < $limit) === []) {
            return;
        }
        $dir  = Config::dir('audit');
        $all  = self::holdDays(LOCK_EX | LOCK_NB);   // (somebody reads them now: at the next purge)
        $lock = $all ? Store::hold($dir . '/.lock') : false;
        if ($lock === false) {
            $all && fclose($all);
            return;
        }
        $mask = umask(0077);
        try {
            $gone = array_values(array_filter(self::days(), static fn($d) => $d < $limit));   // (newest first; again, under the lock)
            // named before the days go, and the newest of them goes last: a purge cut off half way leaves that line there,
            // and verify() takes it so. Never in a .last altered, whose MAC is not made right again
            [$last, , $trusted] = self::last($dir);
            foreach ($gone as $d) {
                foreach (self::backwards("$dir/$d.jsonl", false) as $l) {
                    if (preg_match(self::CHAINED, $l, $m)) {
                        if ($trusted) {
                            self::putLast($dir, $last, $m[3]);
                        }
                        break 2;
                    }
                }
            }
            foreach (array_reverse($gone) as $d) {
                if (is_file("$dir/$d.jsonl") && !@unlink("$dir/$d.jsonl")) {
                    break;                                       // (the newer ones left for the next purge too)
                }
            }
        } finally {
            umask($mask);
            flock($lock, LOCK_UN);
            fclose($lock);
            fclose($all);
        }
        if ($gone !== []) {
            self::log('audit_purge', ['from' => $gone[count($gone) - 1], 'to' => $gone[0], 'days' => count($gone), 'kept_from' => $limit]);
        }
    }

    /**
     * The days held as they are (no purge deletes one) until the handle given is closed: by who reads them one after another
     * and needs them all, a backup or verify(). Before, a day purged meanwhile was missing from what it had read and not from
     * its .last: a restored log failed its verification for as long as its days were kept. (In run/, which a restore does
     * not move, and apart from the writers' lock: lines go on being written.)
     * @return resource|false
     */
    public static function holdDays(int $mode = LOCK_SH)
    {
        return @Store::hold(Config::dir('run/audit-days.lock'), $mode);
    }

    /** Days with entries, newest first. */
    public static function days(): array
    {
        $d = array_map(static fn($f) => basename($f, '.jsonl'), glob(Config::dir('audit/[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9].jsonl')) ?: []);
        rsort($d);
        return $d;
    }

    /**
     * Search, newest first. $f: from, to (YYYY-MM-DD), user, event (prefix), ip, q (free text), ok ('1'/'0'/'').
     * Returns the page of rows, the number of matches, totals per event and failures of the matches. With $emit the
     * rows of the page go to it one by one, with their line as stored, and are not kept (an export of 20,000 rows took
     * about 45 MB kept together).
     */
    public static function search(array $f, int $offset = 0, int $limit = 100, ?callable $emit = null): array
    {
        $from  = preg_match(self::DAY, (string)($f['from'] ?? '')) ? $f['from'] : date('Y-m-d', strtotime('-6 days'));
        $to    = preg_match(self::DAY, (string)($f['to'] ?? '')) ? $f['to'] : date('Y-m-d');
        // up to today is up to now: the two days after it too, which a process in a time zone ahead may have started (log())
        $upTo  = $to >= date('Y-m-d') ? max($to, date('Y-m-d', strtotime('+2 days'))) : $to;
        $q     = Text::valid(trim((string)($f['q'] ?? '')));
        $user  = Text::valid(trim((string)($f['user'] ?? '')));
        $event = trim((string)($f['event'] ?? ''));
        $ip    = trim((string)($f['ip'] ?? ''));
        $ok    = (string)($f['ok'] ?? '');
        $rows  = [];
        $total = 0;
        $per   = [];
        $fails = 0;
        // the text is looked for in what the viewer shows of a line (see shows()), in upper or lower case of any alphabet;
        // first, quickly, in the raw line, where it must be as JSON writes it (the part after "key=", if any). Looked for
        // in the raw line alone, it was found in the field names ("ok", "event"), the date and the chain's hashes, and
        // not found with quotes, "key=value" or another case of an accented letter
        $qIn     = $q === '' ? null : self::finder($q);
        // plain ASCII text without JSON's punctuation (most searches): one search in the raw line, then rawShows() tells
        // where it is; anything else through rawFinder() and, on the lines found, shows()
        $qFast   = $q !== '' && !preg_match('~[^\x20-\x7e]|["\\\\:,{}\[\]=]~', $q);
        $qRaw    = $q === '' || $qFast ? null : self::rawFinder(str_contains($q, '=') ? substr($q, strpos($q, '=') + 1) : $q);
        $uFast   = $user !== '' && !preg_match('~[^\x20-\x7e]|["\\\\]~', $user);
        $userRaw = $user === '' || $uFast ? null : self::rawFinder($user);
        $userIs  = preg_match('/[\x80-\xff]/', $user) ? static fn(string $u): bool => preg_match('~^' . preg_quote($user, '~') . '$~iu', $u) === 1
                 : static fn(string $u): bool => strcasecmp($u, $user) === 0;
        foreach (self::days() as $d) {
            if ($d > $upTo || $d < $from) {
                continue;
            }
            foreach (self::backwards(Config::dir("audit/$d.jsonl")) as $num => $l) {
                // text checks first; JSON is decoded only for the rows shown and for the text, user and IP checks.
                // ',"event":"' can only be the top-level key: inside strings quotes are escaped, and 'ok' follows it.
                $at = $qFast ? stripos($l, $q) : 0;
                if ($at === false || ($qRaw !== null && !$qRaw($l)) || ($uFast ? stripos($l, $user) === false : $userRaw !== null && !$userRaw($l))
                    || ($ip !== '' && !str_contains($l, $ip))) {
                    continue;
                }
                $e  = strpos($l, ',"event":"');
                $ev = $e === false ? '' : substr($l, $e + 10, strcspn($l, '"', $e + 10));
                $o  = $e + 11 + strlen($ev);                   // substr, not substr_compare: a cut line must not throw
                $st = $e === false ? null : match (true) {
                    substr($l, $o, 10) === ',"ok":true'  => true,
                    substr($l, $o, 11) === ',"ok":false' => false,
                    default                              => null,
                };
                if (($event !== '' && !str_starts_with($ev, $event)) || ($ok === '1' && $st !== true) || ($ok === '0' && $st !== false)) {
                    continue;
                }
                $show = $total >= $offset && $total < $offset + $limit;
                $hit  = $qIn === null ? true : ($qFast ? self::rawShows($l, $q, $at, $st === null ? -9 : $o + 6) : null);
                if ($hit === false) {
                    continue;
                }
                if ($show || $hit === null || $user !== '' || $ip !== '') {
                    $r = json_decode($l, true);
                    if (!is_array($r) || ($hit === null && !self::shows($r, $qIn, str_contains($q, '='))) || ($user !== '' && !$userIs((string)($r['user'] ?? '')))
                        || ($ip !== '' && !str_starts_with((string)($r['ip'] ?? ''), $ip))) {
                        continue;
                    }
                    if ($show) {
                        $r += ['_d' => $d, '_n' => $num];   // day and line: lets the viewer mark lines that verify() reports
                        $emit === null ? $rows[] = $r : $emit($r, $l);
                    }
                }
                $per[$ev] = ($per[$ev] ?? 0) + 1;
                $fails   += $st === false ? 1 : 0;
                $total++;
            }
        }
        arsort($per);
        return ['rows' => $rows, 'total' => $total, 'events' => $per, 'failures' => $fails, 'from' => $from, 'to' => $to];
    }

    /** Fields of a line not looked into by the text search: its date (it has its own filter), outcome and hashes. */
    private const UNSEARCHED = ['t', 'ok', 'ws', 'p', 'h'];
    /** Fields the viewer shows as they are; the others as key=value. */
    private const PLAIN = ['user', 'ip', 'event', 'ua'];

    /**
     * Whether $in finds its text in what the viewer shows of a line: user, IP, event, browser and each detail, as key=value
     * when the text has a "=" ($named), else its value (before, a line with a backslash or quotes was found by its field names).
     */
    private static function shows(array $r, \Closure $in, bool $named): bool
    {
        foreach ($r as $k => $v) {
            if (in_array($k, self::UNSEARCHED, true)) {
                continue;
            }
            $plain = in_array($k, self::PLAIN, true);
            $s     = match (true) {
                is_string($v) => $v,
                $v === null   => $plain ? '' : 'null',
                is_bool($v)   => $v ? 'true' : 'false',
                default       => (string)json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            };
            if ($in($plain || !$named ? $s : $k . '=' . $s)) {
                return true;
            }
        }
        return false;
    }

    /** Characters of a field's name. */
    private const NAME = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_';

    /**
     * The same as shows() told on the raw line, for a text of plain ASCII without JSON's quotes, backslash, punctuation or
     * "=", found first at $p: true when it is in a value shown, false when only in the date, the field names, the outcome
     * (at $okAt) or the hashes, null when that cannot be told quickly (a line with escapes; a field name, where a list or
     * an object is shown with its names): then the line is decoded. Decoding every line found was 50 % slower than the
     * search before; this is as fast.
     */
    private static function rawShows(string $l, string $s, int $p, int $okAt): ?bool
    {
        $from = strpos($l, '","ip":"');              // the end of the date
        $to   = strrpos($l, ',"ws":"');              // the hashes after
        if ($from === false || $to === false || (($b = strpos($l, '\\', $from)) !== false && $b < $to)) {
            return null;
        }
        $n      = strlen($s);
        $unsure = false;
        for ($p = $p > $from ? $p : stripos($l, $s, $from + 2); $p !== false && $p + $n <= $to; $p = stripos($l, $s, $p + 1)) {
            if ($p >= $okAt && $p < $okAt + 5) {
                continue;                            // the outcome's true or false: shown as a colour, not as text
            }
            $k = $p + $n + strspn($l, self::NAME, $p + $n);
            if (($l[$k] ?? '') === '"' && ($l[$k + 1] ?? '') === ':') {   // in a field's name (a value's quote is never
                if (strcspn($l, '{[', $from, $to - $from) < $to - $from) {  // followed by ':'): not shown, unless lists or
                    $unsure = true;                                       // objects shown with their names are there
                }
                continue;
            }
            if (stripos('null', $s) !== false && ($u = strpos($l, '"user":null,')) !== false && $p >= $u + 7 && $p < $u + 11) {
                continue;                            // no user: shown as nothing
            }
            return true;
        }
        return $unsure ? null : false;
    }

    /**
     * A test that a text holds $s in upper or lower case: by bytes for ASCII (as fast as before: a third of the time of
     * Unicode case folding), with Unicode case folding otherwise ("JOSÉ" finds "josé").
     */
    private static function finder(string $s): \Closure
    {
        if (!preg_match('/[\x80-\xff]/', $s)) {
            return static fn(string $in): bool => stripos($in, $s) !== false;
        }
        $re = '~' . preg_quote($s, '~') . '~iu';
        return static fn(string $in): bool => preg_match($re, $in) === 1;
    }

    /** A test that the raw line can hold $s: as JSON writes it inside a string, or as it is (numbers, a list's JSON). */
    private static function rawFinder(string $s): \Closure
    {
        $json = substr((string)json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 1, -1);
        $a    = self::finder($json);
        if ($json === $s) {
            return $a;
        }
        $b = self::finder($s);
        return static fn(string $in): bool => $a($in) || $b($in);
    }

    /**
     * The last successful sign-in of $user (time, IP) and the sign-ins that failed with that user name after it (how
     * many, the last one), read newest first back to the day of $since and only until $deadline (hrtime): when it comes
     * first, 'partial' says the count may be short. Lines are matched by their start, written by log() as t, ip, user,
     * event (a regular expression per day: about twice as fast as search()).
     */
    public static function sinceLogin(string $user, int $since, int $deadline = PHP_INT_MAX): array
    {
        $re  = '~^\{"t":"([^"]*)","ip":"([^"]*)","user":' . preg_quote(json_encode($user, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), '~')
             . ',"event":"login_(ok|fail)"~i';
        $out = ['login' => null, 'ip' => null, 'failures' => 0, 'failed' => null, 'partial' => false];
        foreach (self::days() as $d) {
            if ($d < date('Y-m-d', $since)) {
                break;
            }
            if (hrtime(true) > $deadline) {
                $out['partial'] = true;
                break;
            }
            // (a line longer than log() writes passed over, never put together: before, one of 40 MB written by 1.5.0 stopped
            // every sign-in for as long as its day was kept, also once log() cut them)
            foreach (self::backwards(Config::dir("audit/$d.jsonl"), false, self::LINE_MAX) as $l) {
                if (!preg_match($re, $l, $m)) {
                    continue;
                }
                [, $t, $ip, $ev] = $m;
                if ($ev === 'ok') {
                    return ['login' => $t, 'ip' => $ip] + $out;
                }
                $out['failures']++;
                $out['failed'] ??= ['t' => $t, 'ip' => $ip];
                if ($out['failures'] % 256 === 0 && hrtime(true) > $deadline) {   // within the fixed time of the answer
                    $out['partial'] = true;
                    return $out;
                }
            }
        }
        return $out;
    }

    /**
     * A search (newest first, up to 20,000 rows) as a JSON file written to $out in pieces of 64 KB: the rows, one per
     * line as stored, then the totals, the filter, and when and by whom it was exported. With $sign its SHA-256 is
     * computed piece by piece as it goes out (no copy of the file) and signed at the end with the server's RSA key,
     * PKCS#1 v1.5 (what "openssl dgst -sha256 -verify" checks): the signature and the SHA-256 come back with the totals
     * and the number of rows sent.
     */
    public static function export(array $f, callable $out, bool $sign): array
    {
        $key = $sign ? self::signingKey() : null;            // before anything is sent: no key is a clear error
        $ctx = $sign ? hash_init('sha256') : null;
        $buf = "{\"rows\":[\n";
        $put = static function (bool $end = false) use (&$buf, $out, $ctx): void {
            if ($end || strlen($buf) >= 65536) {
                $out($buf);
                if ($ctx !== null) {
                    hash_update($ctx, $buf);
                }
                $buf = '';
            }
        };
        $n   = 0;
        $res = self::search($f, 0, 20000, static function (array $r, string $line) use (&$n, &$buf, $put): void {
            $buf .= ($n++ ? ",\n" : '') . $line;
            $put();
        });
        $buf .= "\n]," . substr(json_encode(['total' => $res['total'], 'from' => $res['from'], 'to' => $res['to'],
            'filter' => (object)array_filter($f, 'strlen'), 'exported' => date('c'), 'by' => Auth::username()], Http::JSON), 1) . "\n";
        $put(true);
        $sig = $sha = null;
        if ($ctx !== null) {
            $sha = hash_final($ctx, true);                    // DigestInfo of SHA-256 (DER) + the hash, padded and signed
            if (!openssl_private_encrypt("\x30\x31\x30\x0d\x06\x09\x60\x86\x48\x01\x65\x03\x04\x02\x01\x05\x00\x04\x20" . $sha, $sig, $key, OPENSSL_PKCS1_PADDING)) {
                throw new \RuntimeException('Cannot sign the audit export: ' . openssl_error_string());
            }
            $sha = bin2hex($sha);                             // for the audit: which file was exported
        }
        return ['rows' => $n, 'sig' => $sig, 'sha256' => $sha] + $res;
    }

    /**
     * The server's key for signing exports (RSA 3072: with it a hash computed piece by piece can be signed), made the
     * first time in data/audit-key.php: behind exit, for the owner only. An empty OpenSSL configuration is given (PHP
     * for Windows has none and could not make keys).
     */
    private static function signingKey(): \OpenSSLAsymmetricKey
    {
        // made as the server key (Crypto::keyFile: never seen empty or cut); one found damaged is made again (only exports
        // signed before depend on it, and they can no longer be checked with it anyway)
        $parse = static fn(string $c) => openssl_pkey_get_private(substr($c, strlen(Crypto::KEY_HEAD)));
        $c     = Crypto::keyFile(Config::dir('audit-key.php'), static function (): string {
            $cnf = (string)tempnam(Config::dir('tmp'), 'cnf');
            $opt = ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072, 'config' => $cnf];
            $key = openssl_pkey_new($opt);
            $ok  = $key !== false && openssl_pkey_export($key, $pem, null, $opt);
            @unlink($cnf);
            return $ok ? Crypto::KEY_HEAD . $pem : throw new \RuntimeException('Cannot create the audit signing key (OpenSSL): ' . openssl_error_string());
        }, static fn(string $c): bool => $parse($c) !== false);
        return $parse($c) ?: throw new \RuntimeException('Invalid audit-key.php');
    }

    /** Public key of the export signatures (PEM), for whoever checks an exported file. */
    public static function publicKey(): string
    {
        return openssl_pkey_get_details(self::signingKey())['key'];
    }

    /**
     * Checks every stored day, oldest first. Returns ok, number of lines, the first day, lines outside the chain
     * (earlier versions) and the problems found: [day, line number, 'changed' | 'missing_before' | 'missing_after'].
     */
    public static function verify(): array
    {
        $dir    = Config::dir('audit');
        $legacy = self::legacy($dir);
        $all    = self::holdDays();            // (until it returns)
        // the end of the check, taken under the writers' lock and only for that moment: the days, the size of the newest
        // and its last line (.last, with its MAC: if that line is not found, lines were removed at the end), and the line
        // before the first one kept (if the first line does not follow it, lines were removed at the start). Lines
        // written while checking are left for the next check (a line still being written was reported as changed).
        $lock = Store::hold($dir . '/.lock', LOCK_SH);   // (without it, nothing can be written either)
        $days = array_reverse(self::days());
        clearstatcache();
        $size = $days === [] ? 0 : (int)filesize("$dir/" . end($days) . '.jsonl');
        [$last, $head, $trusted] = self::last($dir);
        if ($lock !== false) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $seen   = $trusted ? null : false;
        $head   = $trusted ? $head : null;       // (a .last altered: its end is reported, its start not known)
        $start  = null;
        $prev   = null;
        $end    = null;
        $lines  = 0;
        $plain  = 0;
        $bad    = [];
        $count  = 0;
        $add    = static function (array $p) use (&$bad, &$count): void {   // listed up to 1000 (a day of bad lines took its size in memory)
            if ($count++ < 1000) {
                $bad[] = $p;
            }
        };
        foreach ($days as $i => $d) {
            // a line at a time; the newest day up to $size (the line numbers are the same as search())
            foreach (self::sealed("$dir/$d.jsonl", $i < count($days) - 1 ? -1 : $size) as $num => $line) {
                $n = $num - 1;
                $lines++;
                $end = [$d, $n + 2];
                if ($line === null) {
                    if ($prev === null && $plain < $legacy) {   // lines of earlier versions, written before the chain existed
                        $plain++;
                    } else {
                        $add([$d, $n + 1, 'changed']);
                        $start ??= false;                       // (the first line, reported already)
                    }
                    continue;
                }
                [$p, $h, $good] = $line;
                if (!$good) {
                    $add([$d, $n + 1, 'changed']);
                } elseif ($prev !== null && $p !== $prev) {        // (the first kept line: see below)
                    $add([$d, $n + 1, 'missing_before']);
                }
                $start ??= [$d, $n + 1, $p];
                $head = $head === $h ? null : $head;            // (still there: a purge cut off half way, nothing missing)
                $prev = $h;
                $seen ??= $h === $last ? true : null;
            }
        }
        // the first line kept follows the last one purged (or none: the chain started there). Before, any line could be
        // the first: the oldest lines could be taken away unnoticed. Not known where .last comes from an earlier version
        if (is_array($start) && $head !== null && $start[2] !== $head) {
            array_unshift($bad, [$start[0], $start[1], 'missing_before']);
            $count++ >= 1000 && array_pop($bad);
        }
        if ($prev !== null && $seen !== true) {
            $add([...$end, 'missing_after']);
        }
        return ['ok' => $count === 0, 'lines' => $lines, 'first' => $days[0] ?? null, 'unchained' => $plain, 'problems' => $bad, 'problem_count' => $count];
    }
}
