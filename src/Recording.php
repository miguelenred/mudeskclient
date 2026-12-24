<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/**
 * Recording of an RDP session (data/recordings/<id>.rec, its details in <id>.json): the frames the browser was sent of
 * the picture and the sound (Recording::TYPES), and what the user's microphone sent (MIC), each with the milliseconds since
 * the start; never the keyboard, the clipboard or printed documents. Encrypted with a key of its own derived from the server key: AES-256-GCM
 * in pieces of up to 1 MB (or one a second), each bound to its recording and its place, so pieces can be neither changed,
 * swapped nor reordered. Kept until deleted by hand, or the days of the settings (record_days, when not 0), at most
 * record_max_mb each (config.php).
 * A connection recorded by the administrator's choice is recorded from the start, its id the session's, from the frames
 * of the stream. One started in the session (an administrator, or its user when allowed: see rdp.php) is made in the
 * user's browser, of what its page shows and plays ("kind": "video"): the gateway keeps the video file the page sends in
 * pieces (VIDEO frames), as it comes; its id is its own, its session in "sid". (A stream's frames cannot start halfway: they
 * build on what came before, which only a new connection sends again.)
 *
 * File: "MDREC1\n", then pieces [u32 length][12-byte nonce][16-byte tag][ciphertext]. Plain piece: frames
 * [u32 ms][u8 type][u32 length][payload], the frame types of the stream (see ARCHITECTURE), or VIDEO.
 */
final class Recording
{
    /**
     * Frame types kept: the picture and its size, the pointer and where the owner's mouse is, the state, the sound, the
     * microphone's format (13: what the browser is told when a program there starts recording) and what it sent (MIC), a
     * connection made again
     */
    public const TYPES = [1 => true, 2 => true, 3 => true, 5 => true, 7 => true, 9 => true, 10 => true, 11 => true, 13 => true, 14 => true,
        15 => true, self::MIC => true];
    /** A recording's own frame type (no frame of the stream has it): the user's microphone as the browser sent it, 16-bit PCM in the format of the last frame 13 */
    public const MIC = 32;
    /** The only frame type of a recording made in the browser: the next bytes of its video file (WebM, or MP4 from Safari) */
    public const VIDEO = 33;
    private const MAGIC = "MDREC1\n";
    private const PIECE = 1 << 20;            // plain bytes kept before they are encrypted and written
    /** Bytes a second a recording made in the browser may grow by at most (its video's highest bit rate is 6 Mbit/s and sound) */
    public const PAGE_RATE = 1 << 20;
    /**
     * Free disk a recording made in the browser leaves to everything else (the connections' recordings, the data, the
     * audit): it stops before (said). Before, the page's recordings could take the disk whole, and then every connection
     * recorded by policy ended for lack of room
     */
    public const RESERVE = 1 << 30;
    private const EVERY = 1.0;                // seconds: a piece at least this often (little is lost if the process dies)
    /**
     * Seconds after one recording made in the browser that its session's user may start the next one: started and stopped
     * in a loop (the page's own requests), each was a recording more, its files and audit lines (before, without end)
     */
    public const GAP = 5;
    /** Pieces after which the recordings made in the browser in a session look again at what its user's take together (record_user_max_mb) */
    private const CAP_EVERY = 10;

    /**
     * Of each session (its sid), when its first recording made in the browser started and the bytes written of them all: the
     * rate a page may send is counted over all its recordings of that session, also two at once (one stopped that sends its
     * rest while the next one is made). Before, each new one could send 10 s more at once, and stopping and starting again
     * without end went past PAGE_RATE. Then the pieces written of them all since what its user's take together was looked at
     * (CAP_EVERY), and whether that was too much: none of them writes more then
     * @var array<string, array{float, int, int, bool}>
     */
    private static array $pages = [];
    /**
     * Of each session (its sid), when its user last started a recording made in the browser (see GAP)
     * @var array<string, float>
     */
    private static array $begun = [];

    /** @var resource|null */
    private $fh;
    private string $buf = '';
    private int $piece = 0;
    private int $size;
    private float $t0;
    private float $last;
    private bool $full = false;
    /** Its session's sid (its own, $sid, is another when it was started in a session) */
    private readonly string $ses;
    /** A piece could not be written (disk full...): the session ends, as without a recording */
    public bool $failed = false;
    /** Made in the browser (its video file), not of the stream's frames */
    public readonly bool $video;

    private function __construct(public readonly string $sid, private array $meta, private int $max)
    {
        $this->t0     = $this->last = microtime(true);
        $this->size   = strlen(self::MAGIC);
        $this->video  = ($meta['kind'] ?? '') === 'video';
        $this->ses    = (string)($meta['sid'] ?? '');
        if ($this->video) {
            [$t0, $bytes] = self::$pages[$this->ses] ?? [$this->t0, 0];
            self::$pages[$this->ses] = [$t0, $bytes, self::CAP_EVERY - 1, false];   // (looked at after its first piece; with room, as it could start)
        }
    }

    public static function dir(): string
    {
        return Config::dir('recordings');
    }

    private static function path(string $sid, string $ext): string
    {
        return self::dir() . '/' . $sid . '.' . $ext;
    }

    private static function key(): string
    {
        return hash_hmac('sha256', 'MuDeskClient session recordings', Crypto::appKey(), true);
    }

    /** Largest recording, in bytes (config.php 'record_max_mb', 2048 by default). */
    public static function max(): int
    {
        return max(1, (int)(Config::get('record_max_mb') ?? 2048)) << 20;
    }

    /** A new recording's id (one started in a session: the session's own is taken by one from its start). */
    public static function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * A recording starts, $sid its id ($meta: who, which connection, its session's "sid" when it is not $sid, who started
     * it), or null when its file cannot be made.
     */
    public static function start(string $sid, array $meta): ?self
    {
        if (!Sessions::validSid($sid)) {
            return null;
        }
        $dir = self::dir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        // one made in the browser: not when the disk is near full (RESERVE), nor past what its user's may take together
        // (config.php 'record_user_max_mb', none by default), nor one its session's user starts less than GAP seconds after
        // the last one they started there (an administrator's is not held back)
        $ses = (string)($meta['sid'] ?? $sid);
        $own = ($meta['kind'] ?? '') === 'video' && ($meta['started_as'] ?? '') === 'owner';
        if (self::lowDisk(0)) {
            return null;
        }
        if (($meta['kind'] ?? '') === 'video') {
            if (self::userFull((string)($meta['uid'] ?? ''))) {
                return null;
            }
            if ($own && microtime(true) - (self::$begun[$ses] ?? 0.0) < self::GAP) {
                return null;
            }
        }
        $fh = @fopen(self::path($sid, 'rec'), 'xb');
        if ($fh === false) {
            return null;
        }
        if ($own) {
            self::$begun[$ses] = microtime(true);
        }
        @chmod(self::path($sid, 'rec'), 0600);
        fwrite($fh, self::MAGIC);
        $r     = new self($sid, ['id' => $sid] + $meta + ['sid' => $sid, 'started' => date('c')], self::max());
        $r->fh = $fh;
        $r->meta();
        return $r;
    }

    /**
     * A frame the browser was sent: kept if it is of the picture (and while the recording has room); one made in the
     * browser keeps only its video (VIDEO).
     */
    public function frame(int $type, string $payload): void
    {
        if (($this->video ? $type !== self::VIDEO : !isset(self::TYPES[$type])) || $this->full || $this->failed || $this->fh === null) {
            return;
        }
        if ($type === 2 && strlen($payload) >= 4) {         // the largest desktop, for a video of the recording
            ['w' => $w, 'h' => $h] = unpack('vw/vh', $payload);
            if ($w > (int)($this->meta['width'] ?? 0) || $h > (int)($this->meta['height'] ?? 0)) {   // (written at once: rare)
                $this->meta['width']  = max($w, (int)($this->meta['width'] ?? 0));
                $this->meta['height'] = max($h, (int)($this->meta['height'] ?? 0));
                $this->meta();
            }
        }
        if (($type === 7 || $type === self::MIC) && empty($this->meta['sound'])) {   // it has sound (a video of it gets an audio track)
            $this->meta['sound'] = true;
            $this->meta();
        }
        $this->buf .= pack('VCV', (int)((microtime(true) - $this->t0) * 1000), $type, strlen($payload));
        if (strlen($this->buf) >= self::PIECE) {           // (the header past the piece's end: else the room below was negative,
            $this->write();                                // and a large frame went whole into a piece the reader refuses)
        }
        // in slices up to the size of a piece: a large frame (a graphics message of up to 64 MB) made a piece the reader
        // refused, and the recording stopped playing there; the plain bytes are one stream, so a frame may span pieces
        for ($o = 0, $n = strlen($payload); $o < $n; $o += $room) {
            $room       = self::PIECE - strlen($this->buf);
            $this->buf .= $o === 0 && $n <= $room ? $payload : substr($payload, $o, $room);
            if (strlen($this->buf) >= self::PIECE) {
                $this->write();
            }
        }
    }

    /**
     * A recording made in the browser: what its page says of its video (its type, its size, whether it has sound), kept
     * in its details for the player and the lists.
     */
    public function describe(array $d): void
    {
        $this->meta['mime'] = is_string($d['mime'] ?? null) && str_starts_with($d['mime'], 'video/mp4') ? 'video/mp4' : 'video/webm';
        $w = is_int($d['w'] ?? null) ? $d['w'] : 0;
        $h = is_int($d['h'] ?? null) ? $d['h'] : 0;
        if ($w >= 1 && $w <= 32766 && $h >= 1 && $h <= 32766) {
            [$this->meta['width'], $this->meta['height']] = [$w, $h];
        }
        if (!empty($d['sound'])) {
            $this->meta['sound'] = true;
        }
        $this->meta();
    }

    /**
     * A recording made in the browser that grew faster than its video can (PAGE_RATE a second since it started, and 10 s
     * more): a page sending what it likes, filling the disk. Pieces held back by the network and sent at once later are
     * not: they were made in their time.
     */
    public function overRate(): bool
    {
        [$t0, $bytes] = self::$pages[$this->ses] ?? [0.0, 0];
        return $this->video && $bytes + strlen($this->buf) > (microtime(true) - $t0 + 10) * self::PAGE_RATE;
    }

    /**
     * Whether the recordings made in the browser of user $uid take together what config.php 'record_user_max_mb' lets them
     * (none by default): no new one starts then, and one being made stops (see write()).
     */
    private static function userFull(string $uid): bool
    {
        $cap = max(0, (int)(Config::get('record_user_max_mb') ?? 0)) << 20;
        if ($cap === 0) {
            return false;
        }
        clearstatcache();                           // (the sizes PHP kept for this process: one being made grows)
        return array_sum(array_map(static fn(array $m): int => (int)@filesize(self::path((string)$m['id'], 'rec')),
            self::all(static fn(array $m): bool => ($m['uid'] ?? null) === $uid && ($m['kind'] ?? '') === 'video'))) >= $cap;
    }

    /** Whether the disk of the recordings would keep less than RESERVE free once $bytes more are written. */
    private static function lowDisk(int $bytes): bool
    {
        $free = @disk_free_space(self::dir());
        return $free !== false && $free - $bytes < self::RESERVE;
    }

    /** Called from the session's loop: what waits is written once a second. */
    public function tick(): void
    {
        if ($this->buf !== '' && microtime(true) - $this->last >= self::EVERY) {
            $this->write();
        }
    }

    private function write(): void
    {
        $this->last = microtime(true);
        if ($this->full) {
            $this->buf = '';                       // full: nothing more is kept (a smaller last piece was written after it)
            return;
        }
        if ($this->fh === null || $this->buf === '') {
            return;
        }
        if ($this->video && self::$pages[$this->ses][3]) {
            $this->noRoom(true);
            return;
        }
        $iv = random_bytes(12);
        $ct = openssl_encrypt($this->buf, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, $this->sid . ':' . $this->piece, 16);
        $this->buf = '';
        if ($ct === false) {
            $this->failed = true;
            return;
        }
        $rec = pack('V', 28 + strlen($ct)) . $iv . $tag . $ct;
        // full: what comes later is not kept (said in its details); one made in the browser also when the disk would keep
        // less than RESERVE free (looked at once a piece), and then it stops (failed: rdp.php stops it, the session goes on)
        // (a connection's own too, whose session ends then: before, they took the disk whole, and nothing could be written)
        $low = self::lowDisk(strlen($rec));
        if ($low || $this->size + strlen($rec) > $this->max) {
            $this->noRoom($low);
            return;
        }
        if (@fwrite($this->fh, $rec) !== strlen($rec)) {
            $this->failed = true;
            $this->meta['failed'] = true;
            $this->meta();
            return;
        }
        $this->size += strlen($rec);
        $this->piece++;
        if (!$this->video) {
            return;
        }
        // one made in the browser, once its user's take together what they may (userFull, looked at after its first piece and
        // then each CAP_EVERY of its session's, whichever of its recordings writes them): it stops there, whole up to it, and
        // with it the others of its session, stopped ones whose rest is still coming (failed: rdp.php stops the one being
        // made, the session goes on). Before, only when one started: one already running went on past it for as long as its
        // session lasted
        $of     = &self::$pages[$this->ses];
        $of[1] += strlen($rec);
        if (++$of[2] >= self::CAP_EVERY) {
            $of[2] = 0;
            if ($of[3] = self::userFull((string)($this->meta['uid'] ?? ''))) {
                $this->noRoom(true);
            }
        }
    }

    /** Nothing more of it is kept, said in its details ($failed: it cannot go on either, see $failed). */
    private function noRoom(bool $failed): void
    {
        $this->buf    = '';
        $this->full   = true;
        $this->failed = $this->failed || $failed;
        $this->meta['truncated'] = true;
        $this->meta();
    }

    /**
     * The session ended, or the recording was stopped: what waits is written and the details completed (end, duration, size);
     * one made in the browser of which no video came is removed.
     */
    public function close(array $end = []): void
    {
        if ($this->fh === null) {
            return;
        }
        $this->write();
        fclose($this->fh);
        $this->fh   = null;
        // one made in the browser of which no video came (stopped at once, or its page could not record): nothing to watch,
        // removed with its details (its start and stop stay in the audit). Before, kept: started and stopped in a loop, a
        // recording more each time
        if ($this->video && $this->piece === 0 && @unlink(self::path($this->sid, 'rec'))) {
            @unlink(self::path($this->sid, 'json'));
            return;
        }
        $this->meta = $end + ['ended' => date('c'), 'seconds' => (int)round(microtime(true) - $this->t0), 'bytes' => $this->size] + $this->meta;
        $this->meta();
    }

    private function meta(): void
    {
        $tmp = self::path($this->sid, 'json') . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $j = (string)json_encode($this->meta, JSON_INVALID_UTF8_SUBSTITUTE);
        $h = @fopen($tmp, 'xb');                    // (on the disk before it takes the place of the one there, as the stores)
        $w = $h !== false && fwrite($h, $j) === strlen($j) && fflush($h) && fsync($h);
        $h && fclose($h);
        if (!$w) {
            @unlink($tmp);
            return;
        }
        @chmod($tmp, 0600);
        for ($i = 0; !@rename($tmp, self::path($this->sid, 'json')); $i++) {   // (Windows: an auditor reading it at that moment)
            if ($i >= 50) {
                @unlink($tmp);
                return;
            }
            usleep(10000);
        }
    }

    /** The details of a recording (who, connection, start, end, seconds, bytes), or null when there is none. */
    public static function info(string $sid): ?array
    {
        clearstatcache();                           // (PHP 8.1/8.2: one removed by another process was still there to a
                                                    // process that had asked before, until it asked about another file)
        if (!Sessions::validSid($sid) || !is_file(self::path($sid, 'rec'))) {
            return null;
        }
        $m = json_decode((string)@file_get_contents(self::path($sid, 'json')), true);
        return is_array($m) ? $m : ['sid' => $sid];
    }

    /**
     * The recording's frames, piece by piece, to $out (plain bytes, as written: [u32 ms][u8 type][u32 length][payload]...);
     * false when there is none, or a piece was changed, swapped or cut (what came before it was given). $out returning
     * false stops it.
     */
    public static function read(string $sid, callable $out): bool
    {
        $fh = self::info($sid) === null ? false : @fopen(self::path($sid, 'rec'), 'rb');
        if ($fh === false || fread($fh, strlen(self::MAGIC)) !== self::MAGIC) {
            return false;
        }
        $key = self::key();
        for ($n = 0; ($h = fread($fh, 4)) !== false && strlen($h) === 4; $n++) {
            $len = unpack('V', $h)[1];
            $rec = $len >= 28 && $len <= self::PIECE + 1048576 ? (string)fread($fh, $len) : '';
            $pt  = strlen($rec) === $len && $len >= 28
                ? openssl_decrypt(substr($rec, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($rec, 0, 12), substr($rec, 12, 16), $sid . ':' . $n) : false;
            if ($pt === false) {
                fclose($fh);
                return false;
            }
            if ($out($pt) === false) {             // (the browser left)
                break;
            }
        }
        fclose($fh);
        return true;
    }

    /**
     * Whether user $u started recording $info in their own session (as its user, or, an administrator, as such): theirs to
     * watch, make into a video and delete. One of a connection always recorded, or one another administrator started, is
     * for administrators and auditors only.
     */
    public static function ownedBy(array $info, array $u): bool
    {
        $as = $info['started_as'] ?? '';
        return ($info['uid'] ?? null) === ($u['id'] ?? false)
            && ($as === 'owner' || ($as === 'admin' && ($info['by'] ?? null) === ($u['username'] ?? false)));
    }

    /**
     * What is known of recording $sid, for user $u to play: any for administrators and auditors, their own for the others;
     * else the request ends here. One still being made, only for the user who started it in their own session: an
     * administrator's or an auditor's view of it, played again and again, followed the session a second behind (no
     * administrator watches a live session). Nor one that ended while its session goes on (before, started and stopped again
     * and again, its pieces followed the session).
     */
    public static function toPlay(string $sid, array $u): array
    {
        $info = self::info($sid);
        if ($info === null || (!in_array($u['role'], ['admin', 'auditor'], true) && !self::ownedBy($info, $u))) {
            Http::fail('not_found', 404);
        }
        if (self::live($info) && !self::ownedBy($info, $u)) {
            Http::fail('recording_live', 409);
        }
        return $info;
    }

    /** The recordings user $u started in their own sessions (their details, with their id), the newest first. */
    public static function mine(array $u): array
    {
        return self::all(static fn(array $m): bool => self::ownedBy($m, $u));
    }

    /**
     * Every recording (its details, with its id; one of before 1.2 says nothing of who started it: its connection's), the
     * newest first; $only picks some by their details.
     */
    public static function all(?callable $only = null): array
    {
        $out = [];
        foreach (glob(self::dir() . '/*.rec') ?: [] as $f) {
            $id = basename($f, '.rec');
            if (!Sessions::validSid($id)) {
                continue;
            }
            $m = json_decode((string)@file_get_contents(self::path($id, 'json')), true);
            // its details lost (a power cut): shown all the same, with what is left, to be watched or deleted (before, kept for
            // good and never shown). Not one whose details are about to be written
            $m = is_array($m) ? $m : (($at = (int)@filemtime($f)) > 0 && $at < time() - 60 ? ['sid' => $id, 'started' => date('c', $at)] : null);
            if ($m !== null && ($only === null || $only($m)) && is_file($f)) {
                $out[] = ['id' => $id] + $m + ['started_as' => 'policy', 'running' => self::running($m)];
            }
        }
        usort($out, static fn(array $a, array $b): int => strcmp((string)($b['started'] ?? ''), (string)($a['started'] ?? '')));
        return $out;
    }

    /**
     * Whether recording $info is still being made: not ended, and its session runs (one left behind by a process the hosting
     * killed, never closed, is not: it can be deleted).
     */
    public static function running(array $info): bool
    {
        return !isset($info['ended']) && Sessions::alive((string)($info['sid'] ?? ''));
    }

    /** Whether recording $info's session goes on, whether the recording itself ended or not. */
    public static function live(array $info): bool
    {
        return Sessions::alive((string)($info['sid'] ?? ''));
    }

    /** Removes recording $id and its details; one still being written is not (false). */
    public static function delete(string $id): bool
    {
        $info = self::info($id);
        if ($info === null || self::running($info)) {
            return false;
        }
        @unlink(self::path($id, 'rec'));
        @unlink(self::path($id, 'json'));
        clearstatcache();
        return !is_file(self::path($id, 'rec'));
    }

    /**
     * Recordings older than the days of the settings go; with 0 (by default), none: kept until deleted by hand (called when
     * a session starts, when one is listed and by the hourly housekeeping). Said in the audit, one line a run (before, they
     * went without a trace, while one deleted by hand had its line).
     */
    public static function cleanup(): void
    {
        $days = (int)Settings::get('record_days');
        if ($days <= 0) {
            return;                                 // (kept until deleted by hand)
        }
        clearstatcache();                           // (the dates PHP kept for this process: a recording just ended looked old, or the reverse)
        $gone = [];
        foreach (glob(self::dir() . '/*.rec') ?: [] as $f) {
            if ((int)@filemtime($f) < time() - $days * 86400 && @unlink($f)) {
                @unlink(substr($f, 0, -4) . '.json');
                $gone[] = basename($f, '.rec');
            }
        }
        if ($gone !== []) {
            Audit::log('recording_purge', ['count' => count($gone), 'days' => $days, 'recs' => array_slice($gone, 0, 50)], null, true);
        }
    }
}
