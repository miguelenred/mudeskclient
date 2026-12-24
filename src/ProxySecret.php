<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/**
 * The text a reverse proxy sends as X-MuDesk-Proxy, so that what it says of its clients (X-Forwarded-For,
 * X-Forwarded-Proto, X-Forwarded-Host) is believed of it alone. Without it, any program of the proxy's computer (a user of a
 * Remote Desktop server where the proxy is this same computer, say) could send them as the proxy: any address, past the
 * allowed clients and the sign-in locks, and "HTTPS".
 *
 * There are two, made here, to be copied into the proxies' rules: data/proxy-site.php (its second line), for those of
 * trusted_proxies, and data/proxy-service.php, for the web server in front of the WebSocket service. Not the same one for
 * both: a web server that passes on what a proxy before it sent would be asked for a text its own rule does not add. Each
 * proxy is asked for its own only once it has said it ($at: its address, or 'service'); before, it is believed by its
 * address alone, as when there was no text. The mark, data/run/proxy-asked-<$at>: deleted, not asked again until it is said
 * again. Not made by a request through two of trusted_proxies: either may have put the text, and the one that only passes it
 * on would no longer be believed on what comes straight to it (as before 1.6.0 was released). None of them goes in a backup:
 * another server's proxies do not know them. One written in config.php (proxy_secret) is, instead, the text of all of them,
 * always asked for.
 */
final class ProxySecret
{
    /**
     * Whether the proxy $at that said $given (its X-MuDesk-Proxy header, '' for none) is believed; $alone: no other of
     * trusted_proxies sent it that request (from then on, it is asked for its text).
     */
    public static function vouched(string $given, string $at, bool $alone = true): bool
    {
        $set = (string)Config::get('proxy_secret');
        if ($set !== '') {
            return hash_equals($set, $given);
        }
        if ($given !== '' && hash_equals(self::text($at), $given)) {
            !$alone || self::asked($at) || @touch(self::mark($at));       // (a full disk: not asked for yet, the next one tries again)
            return true;
        }
        return !self::asked($at);
    }

    /** Whether the proxy $at is asked for its text. */
    public static function asked(string $at): bool
    {
        clearstatcache(true, self::mark($at));                 // (the WebSocket service lives for long)
        return Config::get('proxy_secret') !== '' || is_file(self::mark($at));
    }

    /**
     * The text of the proxy $at: config.php's, or the one in its file, made the first time (deleted, another one is). '' when
     * it can be neither read nor written: then nothing said is right.
     */
    public static function text(string $at): string
    {
        $set = (string)Config::get('proxy_secret');
        if ($set !== '') {
            return $set;
        }
        $re = '/^' . preg_quote(Crypto::KEY_HEAD, '/') . '([\x21-\x7e]{32,512})\s*$/D';
        try {
            $c = Crypto::keyFile(Config::dir($at === 'service' ? 'proxy-service.php' : 'proxy-site.php'),
                static fn(): string => Crypto::KEY_HEAD . bin2hex(random_bytes(24)) . "\n", static fn(string $c): bool => preg_match($re, $c) === 1);
        } catch (\RuntimeException $e) {
            error_log('MuDeskClient: ' . $e->getMessage());
            return '';
        }
        return (string)preg_replace($re, '$1', $c);
    }

    private static function mark(string $at): string
    {
        return Config::dir('run/proxy-asked-' . strtr($at, ':', '-'));
    }
}
