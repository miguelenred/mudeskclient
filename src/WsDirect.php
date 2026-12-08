<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/**
 * A session of the WebSocket service that speaks to its browser itself, on the connection the service accepted and handed
 * over: on Linux when it made the session's process (a copy of itself, pcntl_fork); on Windows, with PHP's sockets
 * extension, duplicated for the session's PHP when it connected back (WSADuplicateSocket, see tools/ws-server.php backFor).
 * Its frames go out as binary messages from here, and the browser's messages are read here, with no process between them.
 * Before, every frame and every key crossed the service's own process on its way (a read, a copy and a write there, each
 * time the system woke it): about a tenth of a millisecond each way on Linux, more on Windows, and the service's CPU spent
 * on every byte of every session.
 *
 * The same rules as the service's: the browser's frames are checked by WebSocket::read (masked, the sizes of RFC 6455 and
 * MAX_MESSAGE); its input token once (Sessions::tokenOk), then only messages Sessions::browserOk takes; a browser that
 * takes nothing of what waits for it for $writeStall seconds (STALL_TAKE bytes start them again) is taken as gone; a
 * session refused before its first frame answers with one text message, as over HTTP.
 */
final class WsDirect
{
    /** Seconds the browser may take nothing before it is taken as gone (the service's WRITE_STALL); the tests make it short */
    public static int $writeStall = 90;
    private const STALL_TAKE  = 65536;           // bytes it must take for that time to start again (a trickle does not)
    private const TEXT_MAX    = 1024;            // bytes of a text message once the session is open (its input token)
    private const INPUT_HIGH  = 8 << 20;         // bytes of the browser's waiting for the session past which it is not read
    private const WRITE_MAX   = 1 << 20;         // bytes written at once
    private const CLOSE_TIME  = 5;               // seconds the browser has to take the last bytes at the end
    private const DRAIN_MAX   = 16 << 20;        // bytes read and dropped meanwhile, at most

    /** @var resource|null */
    private static mixed $sock = null;
    private static string $buf = '';             // the browser's bytes not yet whole frames
    private static ?array $frag = null;          // the message whose fragments are being joined
    private static string $sid = '';
    private static bool $verified = false;       // its input token checked
    private static ?string $mode = null;         // 'frames' (the stream) or 'text' (a refusal), by the first byte written
    private static string $text = '';
    private static bool $gone = false;           // the browser left, or a close was sent: nothing more written
    private static bool $closing = false;        // the browser's close came (answered)
    private static bool $writing = false;        // a message being written (the service stopping it halfway: nothing after it)

    /**
     * In the session's process, before rdp.php runs: the browser's connection taken over. $buf: its bytes the service read
     * after the session's request (whole frames or not); $pending: what the service had not yet sent to it (the end of its
     * opening answer, a pong). Its frames from now on: an output buffer of a byte (each echo goes at once, as on the
     * service's other ways), which rdp.php leaves in place (Http::$serviceBuffers).
     *
     * @param resource $sock
     */
    public static function take(mixed $sock, string $buf, string $pending, string $sid): void
    {
        [self::$sock, self::$buf, self::$sid] = [$sock, $buf, $sid];
        stream_set_blocking($sock, false);
        if ($pending !== '' && !self::send($pending)) {
            self::$gone = true;
        }
        Http::$serviceIn   = $sock;
        Http::$serviceReader = self::read(...);
        ob_start(self::out(...), 1);
        Http::$serviceBuffers = ob_get_level();
    }

    /**
     * The output buffer's handler: what rdp.php wrote, as one binary message (the stream: its first frame, the padding, starts
     * with a zero byte) or kept as the text of a refusal; at the end, that text and the close.
     */
    private static function out(string $d, int $phase): string
    {
        if ($d !== '' && !self::$gone) {
            self::$mode ??= $d[0] === "\0" ? 'frames' : 'text';
            if (self::$mode === 'frames') {
                self::send(WebSocket::frame(WebSocket::BINARY, $d));
            } else {
                self::$text .= substr($d, 0, max(0, 65536 - strlen(self::$text)));
            }
        }
        if ($phase & PHP_OUTPUT_HANDLER_FINAL) {
            self::end();
        }
        return '';
    }

    /** The session's end: its refusal's text and the close sent, then the connection let go once the browser took them. */
    private static function end(): void
    {
        if (!is_resource(self::$sock)) {
            return;
        }
        // (its web session's lock let go first, if a refusal ended it before rdp.php did: held while the browser takes the
        // last bytes, it kept the user's other requests waiting, and on Windows, where the lock keeps the file from being
        // read, the service saw no signed-in session for the next one and refused it)
        Auth::release();
        if (!self::$gone && !self::$writing) {
            self::send((self::$mode === 'text' ? WebSocket::frame(WebSocket::TEXT, self::$text) : '') . WebSocket::frame(WebSocket::CLOSE, pack('n', 1000)));
            self::$gone = true;
        }
        // (the browser's last bytes read and dropped until it closes too, CLOSE_TIME at most: closed with them unread, the
        // system would cut the connection and could lose the close just sent)
        @stream_socket_shutdown(self::$sock, STREAM_SHUT_WR);
        $until   = hrtime(true) + self::CLOSE_TIME * 1000000000;
        $drained = 0;
        while (hrtime(true) < $until && $drained < self::DRAIN_MAX) {
            $r = [self::$sock];
            $w = $e = null;
            if (@stream_select($r, $w, $e, 0, 200000) === false) {
                break;
            }
            if ($r !== []) {
                $d = @fread(self::$sock, 65536);
                if ($d === false || ($d === '' && feof(self::$sock))) {
                    break;
                }
                $drained += strlen($d);
            }
        }
        @fclose(self::$sock);
        self::$sock = null;
    }

    /**
     * $b written to the browser, waiting for it to take it (the session waits, as on a pipe); false once it is gone or has
     * taken nothing (STALL_TAKE bytes) for WRITE_STALL seconds.
     */
    private static function send(string $b): bool
    {
        $len   = strlen($b);
        $at    = 0;
        $since = hrtime(true);
        $took  = 0;
        self::$writing = true;
        try {
            return self::sendLoop($b, $len, $at, $since, $took);
        } finally {
            self::$writing = false;
        }
    }

    private static function sendLoop(string $b, int $len, int $at, int $since, int $took): bool
    {
        while ($at < $len) {
            if (self::$gone || !is_resource(self::$sock)) {
                return false;
            }
            $n = @fwrite(self::$sock, $at === 0 && $len <= self::WRITE_MAX ? $b : substr($b, $at, self::WRITE_MAX));
            if ($n === false) {
                self::$gone = true;
                return false;
            }
            if ($n > 0) {
                $at += $n;
                if (($took += $n) >= self::STALL_TAKE) {
                    [$since, $took] = [hrtime(true), 0];
                }
                continue;
            }
            if (hrtime(true) - $since > self::$writeStall * 1000000000) {
                self::$gone = true;
                return false;
            }
            $r = $e = null;
            $w = [self::$sock];
            @stream_select($r, $w, $e, 1);
        }
        return true;
    }

    /**
     * The browser's messages so far, without waiting (Http::serviceRead): its input added to Http::$serviceInput as the
     * service gave it ([its length, 4 bytes LE][it]); false once it left, closed, or sent what a browser does not send.
     */
    public static function read(): bool
    {
        // (gone: it left, or took nothing of what waited for it for WRITE_STALL seconds; the session then ends as when its
        // browser leaves, as the service ends one that does not read)
        if (self::$closing || self::$gone || !is_resource(self::$sock)) {
            return false;
        }
        $ended = false;
        while (strlen(Http::$serviceInput) + strlen(self::$buf) < self::INPUT_HIGH) {
            $d = @fread(self::$sock, 65536);
            if ($d === false || ($d === '' && feof(self::$sock))) {
                $ended = true;
                break;
            }
            if ($d === '') {
                break;
            }
            self::$buf .= $d;
        }
        try {
            foreach (WebSocket::read(self::$buf, self::$frag) as [$op, $data]) {
                if ($op === WebSocket::BINARY) {
                    if (self::$verified && Sessions::browserOk($data)) {
                        Http::$serviceInput .= pack('V', strlen($data));
                        Http::$serviceInput .= $data;
                    }
                } elseif ($op === WebSocket::TEXT) {
                    // only its input token, once (the session's file read once); a wrong one, or a larger message, ends it
                    if (strlen($data) > self::TEXT_MAX) {
                        return self::refuse(1009);
                    }
                    $m = json_decode($data, true, 8);
                    if (!self::$verified && is_array($m) && is_string($m['token'] ?? null)) {
                        if (!Sessions::tokenOk(self::$sid, $m['token'])) {
                            return self::refuse(1008);
                        }
                        self::$verified = true;
                    }
                } elseif ($op === WebSocket::PING) {
                    self::$gone || self::send(WebSocket::frame(WebSocket::PONG, $data));
                } elseif ($op === WebSocket::CLOSE) {
                    self::$gone || self::send(WebSocket::closeAnswer($data));
                    [self::$gone, self::$closing] = [true, true];
                    return false;
                }
            }
        } catch (\RuntimeException) {                 // (a frame a browser does not send: the connection ends)
            return self::refuse(1002);
        }
        return !$ended;
    }

    /** The connection closed with $code (the browser broke the rules): false, as for a browser that left. */
    private static function refuse(int $code): bool
    {
        self::$gone || self::send(WebSocket::frame(WebSocket::CLOSE, pack('n', $code)));
        [self::$gone, self::$closing] = [true, true];
        return false;
    }
}
