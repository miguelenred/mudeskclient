<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/**
 * A password kept encrypted in this process's memory for as long as the session holds it, and in the clear only while it is
 * used (NLA, the Client Info, the gateway's sign-in, each of them again when the session connects again): AES-256-GCM with
 * a key of this process, random, made with the first one and never written anywhere. Whoever can read this process's
 * memory at will (root, a debugger) finds the key there too: what it keeps out is the password in the clear, for the whole
 * session, in a dump of the memory, the swap, a crash report or a var_dump. Its copies in the clear are overwritten once
 * used (see wipe); it is never serialized, printed or compared.
 */
final class Secret
{
    private static ?string $key = null;

    private function __construct(private readonly string $box)
    {
    }

    /** $plain sealed, and overwritten (the caller's variable is empty then: see wipe). */
    public static function of(#[\SensitiveParameter] string &$plain): self
    {
        self::$key ??= random_bytes(32);
        $iv  = random_bytes(12);
        $box = $iv . (string)openssl_encrypt($plain, 'aes-256-gcm', self::$key, OPENSSL_RAW_DATA, $iv, $tag) . $tag;
        self::wipe($plain);
        return new self($box);
    }

    /** A copy of a password given as text (a caller of before, a test): sealed, the caller's own copy left as it is. */
    public static function from(#[\SensitiveParameter] string|self $p): self
    {
        if ($p instanceof self) {
            return $p;
        }
        return self::of($p);                                  // ($p is this function's own copy: wiped, not the caller's)
    }

    /** The password in the clear, for the caller to use at once and wipe (see wipe()). */
    public function reveal(): string
    {
        $n = strlen($this->box) - 28;
        $p = openssl_decrypt(substr($this->box, 12, $n), 'aes-256-gcm', (string)self::$key, OPENSSL_RAW_DATA, substr($this->box, 0, 12), substr($this->box, -16));
        if ($p === false) {
            throw new \RuntimeException('Secret: its key is not this process\'s');
        }
        return $p;
    }

    /** Whether it is empty (no password given), without revealing it. */
    public function isEmpty(): bool
    {
        return strlen($this->box) === 28;
    }

    /** Bytes of what a browser says before its session overwritten once used where there is no sodium (a page's is some 2 KB). */
    public const SAID_MAX = 4096;
    /** ... and times one that is longer grows overwritten there too: what comes in pieces of 1 KB or more, whole (see append()). */
    private const GROWN = 32;

    /**
     * $s overwritten with zeros, then emptied: in place when nothing else holds that text (PHP changes a string's bytes in
     * place then; one held elsewhere too is left as it is there). At once with the sodium extension; without it, which is not
     * needed, byte by byte (some 10 to 20 ms a megabyte): its first $most bytes then, where what follows is no secret.
     */
    public static function wipe(#[\SensitiveParameter] mixed &$s, int $most = PHP_INT_MAX): void
    {
        if (is_string($s)) {
            if (function_exists('sodium_memzero')) {
                sodium_memzero($s);
            } else {
                for ($i = min($most, strlen($s)) - 1; $i >= 0; $i--) {
                    $s[$i] = "\0";
                }
            }
            $s = '';
        }
    }

    /**
     * $more put after $s, with neither the text $s was nor $more left where they were (see wipe, $most too): with .= PHP
     * moves a text that grows, and leaves the one it was as it is. As .= does once $s is over $most without sodium and grew
     * GROWN times so ($times counts them): going over that much again for each byte that comes would be a way for anybody to
     * hold the service.
     */
    public static function append(#[\SensitiveParameter] string &$s, #[\SensitiveParameter] string &$more, int $most = PHP_INT_MAX, int &$times = 0): void
    {
        if ($s === '') {
            [$s, $more] = [$more, ''];
            return;
        }
        if (strlen($s) > $most && ++$times > self::GROWN && !function_exists('sodium_memzero')) {
            $s .= $more;
            return;
        }
        $was = $s;
        $s   = $was . $more;
        self::wipe($was, $most);
        self::wipe($more, $most);
    }

    public function __debugInfo(): array
    {
        return ['secret' => '(hidden)'];
    }

    public function __serialize(): array
    {
        throw new \LogicException('A Secret is never serialized');
    }

    public function __unserialize(array $data): void
    {
        throw new \LogicException('A Secret is never unserialized');
    }
}
