<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk\Rdp;

use MuDesk\Audit;

/**
 * What a session's channels count against its limits: the files and folders its shared folder made ('drive_made', see
 * Rdpdr), and the audit lines of the shared folder ('drive') and of the clipboard ('clip'), an hour at a time (see audit()).
 * One for the session, whatever connections it makes again (a guest joining, a broker's late redirection), and the session
 * that takes its place (Sessions::register: its page connected again by itself, after a cut or after its server ended it)
 * goes on from there: they are kept, exact, in run/<sid>.carry, written in place at each count, so also when its process is
 * killed. Before, counted again from 0 at each, and only within one process: a server that cut the connection again and
 * again had entries and lines without end; in 1.5.0 the shared folder's went to the session's registration every 32 (up to 31
 * more at each replacement, and none left when the server ended it), the clipboard's nowhere.
 */
final class Counted
{
    /** Audit lines an hour of each channel, and their bytes: a line may take 64 KB (the names of the files copied). */
    public const LINES = 2000, BYTES = 16 << 20;
    /** @var array<string, int> in the order the file holds them; _hour: the one _lines, _lost (of them, not written), _bytes and _cut (said) are of; _missed: this session's lines not written */
    private const NONE = ['drive_made' => 0, 'drive_hour' => 0, 'drive_lines' => 0, 'drive_lost' => 0, 'drive_bytes' => 0, 'drive_cut' => 0, 'drive_missed' => 0,
        'clip_hour' => 0, 'clip_lines' => 0, 'clip_lost' => 0, 'clip_bytes' => 0, 'clip_cut' => 0, 'clip_missed' => 0];
    private array $n = self::NONE;
    /** @var resource|null */
    private $h = null;

    /**
     * $file: where they are kept ('': nowhere); $of: whose they are (what register() checks before it gives them to another
     * session); $before: what the session it takes the place of counted (left()), kept at once.
     */
    public function __construct(private string $file = '', private array $of = [], ?array $before = null)
    {
        if ($before !== null) {
            $this->n = array_replace(self::NONE, array_intersect_key($before, self::NONE), ['drive_missed' => 0, 'clip_missed' => 0]);
            $this->keep();
        }
    }

    /** What session file $file holds (see keep()): its counts and whose they are; null: nothing, or not one of these. */
    public static function left(string $file): ?array
    {
        $b  = (string)@file_get_contents($file);
        $z  = 8 * count(self::NONE);
        $of = strlen($b) > $z ? json_decode(substr($b, $z), true) : null;
        return is_array($of) ? array_combine(array_keys(self::NONE), unpack('J*', substr($b, 0, $z))) + $of : null;
    }

    /** The lines counts $n say were not written, for the session's end in the audit: 'drive_missed', 'clip_missed', those it has. */
    public static function missed(array $n): array
    {
        return array_filter(array_intersect_key($n, ['drive_missed' => 0, 'clip_missed' => 0]));
    }

    public function counts(): array
    {
        return $this->n;
    }

    /** $by more files or folders made by the shared folder (-1: one it made is gone): how many now. */
    public function made(int $by): int
    {
        $this->n['drive_made'] = max(0, $this->n['drive_made'] + $by);
        $this->keep();
        return $this->n['drive_made'];
    }

    /**
     * An audit line of channel $k ('drive' or 'clip'), $of saying which session it is of: at most LINES and BYTES an hour, then
     * one that says so (<$k>_audit_cut, with how many were written) and those left out, or that could not be written, counted for
     * the session's end (missed()).
     * An hour at a time, and not once for all (1.5.0, at each connection): each connection made again writes a few by itself (the
     * clipboard of both sides, told again), and a session of days with cuts used the limit up without anybody copying anything.
     */
    public function audit(string $k, string $event, array $of, array $d, bool $ok = true): void
    {
        if ($this->n[$k . '_hour'] !== ($hour = intdiv(time(), 3600))) {
            $this->n = array_replace($this->n, [$k . '_hour' => $hour, $k . '_lines' => 0, $k . '_lost' => 0, $k . '_bytes' => 0, $k . '_cut' => 0]);
        }
        if ($this->n[$k . '_lines'] < self::LINES && $this->n[$k . '_bytes'] < self::BYTES) {
            $bytes = Audit::log($event, $of + $d, null, $ok);
            $lost  = $bytes > 0 ? 0 : 1;               // (it could not be written, a full disk: tried 2,000 times an hour all the same, no more)
            $this->n[$k . '_lines']++;
            $this->n[$k . '_lost']   += $lost;
            $this->n[$k . '_missed'] += $lost;
            $this->n[$k . '_bytes']  += $bytes;
        } else {
            $this->n[$k . '_missed']++;
            if ($this->n[$k . '_cut'] === 0) {
                $this->n[$k . '_cut'] = 1;
                Audit::log($k . '_audit_cut', $of + ['lines' => $this->n[$k . '_lines'] - $this->n[$k . '_lost']], null, false);
            }
        }
        $this->keep();
    }

    /**
     * Writes them in place (13 numbers of 8 bytes, then whose they are, written once), the file made at the first count: a few
     * microseconds, against the milliseconds of the session's registration. One that could not be written whole (a full disk)
     * is made again at the next.
     */
    private function keep(): void
    {
        if ($this->file === '') {
            return;
        }
        $of = '';
        if ($this->h === null) {
            $of      = (string)json_encode($this->of);
            $mask    = umask(0077);                // (this account's only, as the session's other files)
            $this->h = @fopen($this->file, 'wb') ?: null;
            umask($mask);
        }
        $b = pack('J*', ...array_values($this->n)) . $of;
        if ($this->h !== null && (fseek($this->h, 0) !== 0 || @fwrite($this->h, $b) !== strlen($b))) {
            fclose($this->h);
            $this->h = null;
        }
    }

    /** The session's end: nothing more is kept, and what is there is left for the one that takes its place (else removed after an hour: see Maintenance). */
    public function close(): void
    {
        $this->h !== null && fclose($this->h);
        [$this->h, $this->file] = [null, ''];
    }
}
