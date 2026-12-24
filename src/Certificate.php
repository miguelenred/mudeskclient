<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/** What an X.509 certificate says (a computer's, a gateway's, the administrator's for signing .rdp files). */
final class Certificate
{
    /**
     * What openssl_x509_parse() reads in it ([] when it is none), without PHP's warning for a date that is none (any
     * computer's certificate may bring one), and 'end': when it ends (end()), to use instead of validTo_time_t.
     *
     * @return array<string, mixed>
     */
    public static function read(\OpenSSLCertificate|string $cert): array
    {
        $x = @openssl_x509_parse($cert);
        return is_array($x) ? $x + ['end' => self::end((string)($x['validTo'] ?? ''))] : [];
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
        return array_values(array_filter(self::alternative($x, 'DNS'), static fn(string $n): bool => !str_contains($n, '*')));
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
            return in_array($ip, array_map([Access::class, 'pton'], self::alternative($x, 'IP Address')), true);
        }
        $names = self::alternative($x, 'DNS') ?: array_map('strtolower', array_filter((array)($x['subject']['CN'] ?? []), 'is_string'));
        return $name !== '' && (in_array($name, $names, true) || (($dot = strpos($name, '.')) > 0 && in_array('*' . substr($name, $dot), $names, true)));
    }

    /** The alternative names of a kind ('DNS', 'IP Address') a certificate has, in what read() says ($x), in lower case. */
    private static function alternative(array $x, string $kind): array
    {
        preg_match_all('/(?:^|, )' . $kind . ':([^,\s]+)/', (string)($x['extensions']['subjectAltName'] ?? ''), $m);
        return array_map('strtolower', $m[1]);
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
