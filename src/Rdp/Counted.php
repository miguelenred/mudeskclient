<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk\Rdp;

use MuDesk\Sessions;

/**
 * What a channel counts against its session's limits: its class's $count (named as Sessions::COUNTS: Rdpdr's entries made
 * and audit lines, Cliprdr's audit lines), each kept ahead in the registration up to its class's AHEAD_MAX, and carried to
 * the connection made again and to the session that takes its place.
 */
trait Counted
{
    /** @var array<string, int> what its registration holds of $count: never fewer (see keep) */
    private array $kept = [];

    /**
     * What this session's connection before counted (a guest joining, a broker's late redirection make it again), or the
     * session this one replaces (Sessions::$counted: the page connected again by itself, after a cut or after its server
     * ended it): it goes on being counted against the limits. Before, counted again from 0 at each, and only within one
     * process: a server that cut the connection again and again had entries and lines without end; in 1.5.0 still so when
     * the server ended the session (its registration went with it), and the clipboard's lines at each connection. Null:
     * neither, nothing to carry.
     */
    public function carry(self|array|null $before): void
    {
        if ($before === null) {
            return;
        }
        foreach ($this->count as $k => $_) {
            $this->count[$k] = $before instanceof self ? $before->count[$k] : max(0, (int)($before[$k] ?? 0));
        }
        $this->keep(true);
    }

    /** What this connection counted against the session's limits (see carry and Sessions::close). */
    public function counts(): array
    {
        return $this->count;
    }

    /**
     * Keeps $count in the session's registration (Sessions::report): as it is when $now, else each one 31 ahead, every 32,
     * up to AHEAD_MAX (the last count before the line that says a limit was reached, which is kept as it is: that line written
     * once, by whichever connection gets there): a session that replaces this one, even while it still runs, goes on from no
     * fewer than it reached (see carry). Nothing past what it holds, or past AHEAD_MAX, rewrites it. Before (1.5.0), the
     * shared folder's as it was at its last multiple of 32 (up to 31 entries and lines more at each replacement of a session
     * still running, without end), the clipboard's not at all.
     */
    private function keep(bool $now = false): void
    {
        if ($this->sid === '') {
            return;
        }
        $kept = $now ? $this->count : $this->kept;
        foreach ($now ? [] : self::AHEAD_MAX as $k => $max) {
            if ($this->count[$k] > ($kept[$k] ?? 0) && ($kept[$k] ?? 0) < $max) {
                $kept[$k] = min($max, $this->count[$k] + 31);
            }
        }
        if ($now || $kept !== $this->kept) {
            $this->kept = $kept;
            Sessions::report($this->sid, $kept);
        }
    }
}
