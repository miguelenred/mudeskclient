<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk\Rdp;

/**
 * Microphone (MS-RDPEAI, the AUDIO_INPUT dynamic channel): the browser's microphone recorded on the remote computer.
 * Windows opens the channel when a program there starts recording and closes it when none records any more. The gateway
 * answers the negotiation itself: Windows waits 5 s at most for each answer, and the browser may take longer to be allowed
 * the microphone. IMA ADPCM only, mono when there is, when the server offers it (the browser encodes it: a quarter of the
 * bytes of PCM, an eighth of stereo PCM); else 16-bit PCM, which the browser sends as it is: mono first, then the highest rates.
 */
final class Audin
{
    public const NAME = 'AUDIO_INPUT';
    private const VERSION       = 0x01;
    private const FORMATS       = 0x02;
    private const OPEN          = 0x03;
    private const OPEN_REPLY    = 0x04;
    private const INCOMING      = 0x05;
    private const DATA          = 0x06;
    private const FORMAT_CHANGE = 0x07;
    /** Most microphone audio kept while the server is slow to take it, in seconds: older audio is dropped, not delayed */
    private const BACKLOG = 1;

    private const IMA = 0x0011;        // IMA ADPCM (WAVE_FORMAT_DVI_ADPCM)
    private const IMA_STEP = [7, 8, 9, 10, 11, 12, 13, 14, 16, 17, 19, 21, 23, 25, 28, 31, 34, 37, 41, 45, 50, 55, 60, 66, 73, 80, 88, 97,
        107, 118, 130, 143, 157, 173, 190, 209, 230, 253, 279, 307, 337, 371, 408, 449, 494, 544, 598, 658, 724, 796, 876, 963, 1060,
        1166, 1282, 1411, 1552, 1707, 1878, 2066, 2272, 2499, 2749, 3024, 3327, 3660, 4026, 4428, 4871, 5358, 5894, 6484, 7132, 7845,
        8630, 9493, 10442, 11487, 12635, 13899, 15289, 16818, 18500, 20350, 22385, 24623, 27086, 29794, 32767];
    private const IMA_INDEX = [-1, -1, -1, -1, 2, 4, 6, 8];

    /** @var list<array{tag:int, rate:int, ch:int, align:int, avg:int, spb:int}> formats agreed with the server (Open and Format Change give an index into them) */
    private array $formats = [];
    /** @var array{tag:int, rate:int, ch:int, align:int, avg:int, spb:int}|null the format in use while open */
    private ?array $format = null;
    private int $asked = 0;            // frames in each Data PDU, as the Open PDU asked (FramesPerPacket)
    private int $frames = 0;           // ... as sent: see use()
    private string $pending = '';      // audio from the browser not sent yet: less than a packet

    /** @param \Closure(string):void $send sends one message on the channel */
    public function __construct(private Client $c, private \Closure $send)
    {
    }

    /** One message from the server. A malformed one is left out: it never ends the session. */
    public function onMessage(string $msg): void
    {
        try {
            $r  = new Reader($msg);
            $id = $r->u8();
            match ($id) {
                self::VERSION       => $this->version($r),
                self::FORMATS       => $this->formats($r),
                self::OPEN          => $this->openPdu($r),
                self::FORMAT_CHANGE => $this->formatChange($r),
                default             => $this->c->trace?->log('mic unknown message', ['id' => $id]),
            };
        } catch (ProtocolException $e) {
            $this->c->trace?->log('mic bad message', ['message' => $e->getMessage(), 'data' => Trace::hex(substr($msg, 0, 64))]);
        }
    }

    /** Version 1: version 2 only changes how AAC formats are switched, and AAC is not accepted. */
    private function version(Reader $r): void
    {
        $this->c->trace?->log('mic version', ['server' => $r->u32(), 'answered' => 1]);
        ($this->send)(pack('CV', self::VERSION, 1));
    }

    private function formats(Reader $r): void
    {
        $n = $r->u32();
        $r->skip(4);                                // cbSizeFormatsPacket: reserved from the server
        $offered = [];
        $taken   = [];
        $body    = '';
        for ($i = 0; $i < min($n, 1000); $i++) {    // (read whole first: one cut short changes nothing)
            $f   = unpack('vtag/vch/Vrate/Vavg/valign/vbits/vextra', $r->bytes(18));
            $ext = $r->bytes($f['extra']);
            $offered[] = sprintf('0x%04x %d Hz %d ch %d bits %d align', $f['tag'], $f['rate'], $f['ch'], $f['bits'], $f['align']);
            $chOk = ($f['ch'] === 1 || $f['ch'] === 2) && $f['rate'] >= 8000 && $f['rate'] <= 48000;
            if ($chOk && $f['tag'] === 0x0001 && $f['bits'] === 16) {
                $taken[] = ['tag' => 0x0001, 'rate' => $f['rate'], 'ch' => $f['ch'], 'align' => $f['ch'] * 2, 'avg' => $f['rate'] * $f['ch'] * 2, 'spb' => 1];
            }
            // IMA ADPCM as the browser encodes it: 4 bits, blocks of a 4-byte header per channel and 4-byte groups, at most
            // 8 KB, its samples per block (cbSize 2) those of its size
            $data = $f['align'] - 4 * $f['ch'];
            $spb  = $chOk && $data > 0 && $data % (4 * $f['ch']) === 0 ? intdiv($data * 2, $f['ch']) + 1 : 0;
            if ($spb > 1 && $f['tag'] === self::IMA && $f['bits'] === 4 && $f['align'] <= 8192 && strlen($ext) >= 2 && unpack('v', $ext)[1] === $spb) {
                $taken[] = ['tag' => self::IMA, 'rate' => $f['rate'], 'ch' => $f['ch'], 'align' => $f['align'], 'avg' => $f['avg'], 'spb' => $spb];
            }
        }
        $this->stop();
        // IMA ADPCM first (a quarter of the bytes), then mono (a microphone is), then the highest rate: the server takes one
        // of them, at most 96 KB/s
        usort($taken, static fn($a, $b) => [$a['tag'] !== self::IMA, $a['ch'], -$a['rate']] <=> [$b['tag'] !== self::IMA, $b['ch'], -$b['rate']]);
        // only those when the server offers IMA ADPCM, mono ones if any: Windows chooses by its own order, and took stereo
        // PCM at 44.1 kHz (1.4 Mbit/s) when it was accepted too; IMA ADPCM mono at 44.1 kHz is 176 kbit/s
        foreach ([static fn(array $f): bool => $f['tag'] === self::IMA && $f['ch'] === 1, static fn(array $f): bool => $f['tag'] === self::IMA] as $best) {
            if (($some = array_values(array_filter($taken, $best))) !== []) {
                $taken = $some;
                break;
            }
        }
        $this->formats = array_values(array_unique($taken, SORT_REGULAR));
        foreach ($this->formats as $f) {
            $body .= $f['tag'] === self::IMA
                ? pack('vvVVvvvv', self::IMA, $f['ch'], $f['rate'], $f['avg'], $f['align'], 4, 2, $f['spb'])
                : pack('vvVVvvv', 0x0001, $f['ch'], $f['rate'], $f['avg'], $f['align'], 16, 0);
        }
        $this->c->trace?->log('mic formats', ['offered' => $offered, 'accepted' => array_map(static fn($f) => self::name($f), $this->formats)]);
        ($this->send)(chr(self::INCOMING));          // as the client sends it before a Sound Formats or Data PDU
        ($this->send)(pack('CVV', self::FORMATS, count($this->formats), 9 + strlen($body)) . $body);
    }

    private function openPdu(Reader $r): void
    {
        $frames = $r->u32();
        $index  = $r->u32();
        if (!isset($this->formats[$index])) {
            $this->c->trace?->log('mic open', ['format' => $index, 'error' => 'no such format']);
            ($this->send)(pack('CV', self::OPEN_REPLY, 0x80070057));   // E_INVALIDARG
            return;
        }
        $this->asked = $frames;
        $this->use($index);
        $this->c->trace?->log('mic open', ['format' => self::name($this->format), 'framesPerPacket' => $frames]);
        ($this->send)(pack('CV', self::FORMAT_CHANGE, $index));      // the initial format confirmed, then the result
        ($this->send)(pack('CV', self::OPEN_REPLY, 0));
    }

    private function formatChange(Reader $r): void
    {
        $index = $r->u32();
        if (!isset($this->formats[$index]) || $this->format === null) {   // (before an Open there was no packet size: an endless loop)
            $this->c->trace?->log('mic format change', ['format' => $index, 'error' => $this->format === null ? 'not open' : 'no such format']);
            return;
        }
        $this->use($index);
        $this->c->trace?->log('mic format change', ['format' => self::name($this->format)]);
        ($this->send)(pack('CV', self::FORMAT_CHANGE, $index));
    }

    private static function name(array $f): string
    {
        return ($f['tag'] === self::IMA ? 'IMA ADPCM ' : 'PCM ') . "{$f['rate']} Hz {$f['ch']} ch";
    }

    /**
     * Records in this format from now on: the browser is told (F_MIC: 1, u32 rate, u8 channels; then, for IMA ADPCM, u8 1,
     * u16 block bytes, u16 samples per block).
     */
    private function use(int $index): void
    {
        $this->format  = $this->formats[$index];
        $this->pending = '';
        // as many frames as asked in each packet, from 10 ms to a second (20 ms for none): 1 frame a packet sent two messages
        // for every 2 bytes, 88,200 a second of audio, and took the gateway's time (IMA ADPCM: in whole blocks)
        $rate          = $this->format['rate'];
        $this->frames  = $this->asked === 0 ? intdiv($rate, 50) : max(intdiv($rate, 100), min($rate, $this->asked));
        $this->c->emit(Client::F_MIC, pack('CVC', 1, $this->format['rate'], $this->format['ch'])
            . ($this->format['tag'] === self::IMA ? pack('Cvv', 1, $this->format['align'], $this->format['spb']) : ''));
    }

    /**
     * Audio from the browser in the format in use (16-bit PCM, or IMA ADPCM blocks), sent in packets of the size the server
     * asked for (in whole blocks). Returns what the remote computer was sent of it now (whole packets; what waits goes with
     * the next), as it went: pcm() gives it as 16-bit PCM, as a recording keeps it.
     */
    public function fromBrowser(string $pcm): string
    {
        if ($this->format === null) {
            return '';                                // closed meanwhile: audio recorded before the browser knew
        }
        $ima   = $this->format['tag'] === self::IMA;
        $frame = $ima ? $this->format['align'] : $this->format['ch'] * 2;
        $max   = $ima ? (intdiv($this->format['rate'] * self::BACKLOG, $this->format['spb']) + 1) * $frame : $this->format['rate'] * $frame * self::BACKLOG;
        $this->pending .= $pcm;
        if (strlen($this->pending) > $max) {          // the oldest goes: the remote computer hears now, not a growing delay
            $this->pending = substr($this->pending, -intdiv($max, $frame) * $frame);
        }
        $size = $ima ? intdiv($this->frames + $this->format['spb'] - 1, $this->format['spb']) * $frame : $this->frames * $frame;
        $sent = 0;
        while (strlen($this->pending) - $sent >= $size) {
            ($this->send)(chr(self::INCOMING));
            ($this->send)(chr(self::DATA) . substr($this->pending, $sent, $size));
            $sent += $size;
        }
        $heard         = substr($this->pending, 0, $sent);
        $this->pending = (string)substr($this->pending, $sent);
        $this->c->trace?->count('mic:sent', $sent);
        return $heard;
    }

    /**
     * What fromBrowser() gave, as 16-bit PCM (a recording keeps PCM): IMA ADPCM blocks decoded as the remote computer does,
     * interleaved; PCM as it is.
     */
    public function pcm(string $sent): string
    {
        if ($this->format === null || $this->format['tag'] !== self::IMA || $sent === '') {
            return $sent;
        }
        [$ch, $align] = [$this->format['ch'], $this->format['align']];
        $groups = intdiv($align - 4 * $ch, 4 * $ch);
        $out    = '';
        for ($b = 0; $b + $align <= strlen($sent); $b += $align) {
            $chans = [];
            for ($c = 0; $c < $ch; $c++) {
                $h    = unpack('vp/Ci', $sent, $b + 4 * $c);
                $pred = $h['p'] >= 0x8000 ? $h['p'] - 0x10000 : $h['p'];
                $idx  = min(88, $h['i']);
                $s    = [$pred];
                for ($g = 0; $g < $groups; $g++) {
                    $o = $b + 4 * $ch + ($g * $ch + $c) * 4;
                    for ($k = 0; $k < 8; $k++) {
                        $nib  = (ord($sent[$o + ($k >> 1)]) >> (($k & 1) * 4)) & 0x0f;
                        $step = self::IMA_STEP[$idx];
                        $diff = $step >> 3;
                        if ($nib & 4) {
                            $diff += $step;
                        }
                        if ($nib & 2) {
                            $diff += $step >> 1;
                        }
                        if ($nib & 1) {
                            $diff += $step >> 2;
                        }
                        $pred = max(-32768, min(32767, $nib & 8 ? $pred - $diff : $pred + $diff));
                        $idx  = max(0, min(88, $idx + self::IMA_INDEX[$nib & 7]));
                        $s[]  = $pred;
                    }
                }
                $chans[] = $s;
            }
            $out .= $ch === 1 ? pack('v*', ...$chans[0]) : pack('v*', ...array_merge(...array_map(null, $chans[0], $chans[1])));
        }
        return $out;
    }

    /** The channel closed (or the formats start over): the browser stops recording. */
    public function stop(): void
    {
        if ($this->format !== null) {
            $this->c->emit(Client::F_MIC, "\0");
        }
        $this->format  = null;
        $this->pending = '';
    }
}
