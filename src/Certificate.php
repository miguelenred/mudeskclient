<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

use MuDesk\Rdp\{Der, Reader};

/** What an X.509 certificate says (a computer's, a gateway's, the administrator's for signing .rdp files). */
final class Certificate
{
    /**
     * What openssl_x509_parse() reads in it ([] when it is none), without PHP's warning for a date that is none (any
     * computer's certificate may bring one), 'end': when it ends (end()), to use instead of validTo_time_t, and 'names':
     * those it is for (names()), to use instead of the text of its extension.
     *
     * @return array<string, mixed>
     */
    public static function read(\OpenSSLCertificate|string $cert): array
    {
        $cert = @openssl_x509_read($cert);                       // (its text read once: that is what takes the time)
        $x    = $cert === false ? false : @openssl_x509_parse($cert);
        return is_array($x) ? $x + ['end' => self::end((string)($x['validTo'] ?? '')), 'names' => self::names($cert)] : [];
    }

    /**
     * The name a certificate gives in what read() says ($x) of its 'subject' or its 'issuer': its common name, else its
     * organization, else '' (200 characters at most). One said several times comes as a list: all of them, one after another.
     * Before, the word "Array" and a warning of PHP: any computer's certificate may have two.
     */
    public static function name(array $x, string $of = 'subject'): string
    {
        return Text::cut(implode(', ', (array)($x[$of]['CN'] ?? $x[$of]['O'] ?? '')), 200);
    }

    /**
     * The names of the sites a certificate is for, in what read() says ($x): its alternative names (DNS), in lower case;
     * without the wildcards, which name none.
     *
     * @return string[]
     */
    public static function sites(array $x): array
    {
        return array_values(array_filter($x['names']['DNS'] ?? [], static fn(string $n): bool => !str_contains($n, '*')));
    }

    /**
     * Whether a certificate ($x: what read() says) is for the site $name (a name, or an address as a browser writes it): one
     * of its alternative names, a wildcard's ("*.example.com") for a single label; without any, its common name, as Remote
     * Desktop clients take it.
     */
    public static function covers(array $x, string $name): bool
    {
        $name = strtolower(rtrim($name, '.'));
        $ip   = Access::pton(trim($name, '[]'));
        if ($ip !== false) {
            return in_array($ip, array_map([Access::class, 'pton'], $x['names']['IP'] ?? []), true);
        }
        $names = ($x['names']['DNS'] ?? []) ?: array_map('strtolower', array_filter((array)($x['subject']['CN'] ?? []), 'is_string'));
        return $name !== '' && (in_array($name, $names, true) || (($dot = strpos($name, '.')) > 0 && in_array('*' . substr($name, $dot), $names, true)));
    }

    /**
     * The alternative names of a certificate (RFC 5280, 4.2.1.6): its sites' ('DNS', in lower case) and its addresses' ('IP'),
     * each one as it is in it; none when they cannot be read. PHP gives them all in one text, where any other kind of name
     * (a web address, a mail one) may hold ", DNS:" and what looks like one more: before 1.6.0 was released, taken for a site.
     *
     * @return array{DNS: string[], IP: string[]}
     */
    private static function names(\OpenSSLCertificate $cert): array
    {
        $out = ['DNS' => [], 'IP' => []];
        try {
            $pem = '';
            @openssl_x509_export($cert, $pem);
            $all = new Reader(Der::value(Der::fields(Der::value(Der::value((string)base64_decode((string)preg_replace('~-----[^-]+-----|\s~', '', $pem)))))[3] ?? ''));
            while ($all->left() > 0) {
                $e = new Reader(Der::read($all)[1]);             // (an extension: which one, whether critical, and its value)
                if (Der::read($e)[1] !== "\x55\x1D\x11") {
                    continue;
                }
                while (($v = Der::read($e))[0] !== 0x04) {
                }
                for ($names = new Reader(Der::value($v[1])); $names->left() > 0;) {
                    [$kind, $name] = Der::read($names);
                    if ($kind === 0x82 && preg_match('/^[\x21-\x7E]+$/D', $name)) {
                        $out['DNS'][] = strtolower($name);
                    } elseif ($kind === 0x87 && ($ip = @inet_ntop($name)) !== false) {
                        $out['IP'][] = $ip;
                    }
                }
            }
        } catch (Rdp\ProtocolException) {
            return ['DNS' => [], 'IP' => []];
        }
        return $out;
    }

    /**
     * When a certificate ends, by its own text (validTo: YYMMDDhhmmssZ of the years 1950 to 2049, or YYYYMMDDhhmmssZ; RFC
     * 5280, 4.1.2.5); null when that is no date. Before, PHP's reading of it (validTo_time_t): a date made of anything (a
     * month 13, letters) and, on Windows, 1970 for the year 9999, a certificate's way to say that it has no end: one for
     * signing was refused as expired. The same as certificateEnd() of tools/check.php, which is used without this folder.
     */
    public static function end(string $t): ?int
    {
        $t = (strlen($t) === 13 ? ($t[0] < '5' ? '20' : '19') : '') . $t;
        if (!preg_match('/^(\d{4})(\d\d)(\d\d)(\d\d)(\d\d)(\d\d)Z$/D', $t, $m)) {
            return null;
        }
        $end = gmmktime((int)$m[4], (int)$m[5], (int)$m[6], (int)$m[2], (int)$m[3], (int)$m[1]);
        return gmdate('YmdHis\Z', (int)$end) === $t ? $end : null;
    }
}
