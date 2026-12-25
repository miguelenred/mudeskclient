<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/**
 * The certificate of this site and its key, for the gateway's own HTTPS port (tools/ws-tls.php), found where the server has
 * them: the copy docs/WEBSOCKET.md makes for the WebSocket service, the configuration LiteSpeed reads (OpenLiteSpeed's own;
 * LiteSpeed Enterprise, with cPanel too, Apache's) and Let's Encrypt's folder. Everything read as the service's user: what
 * that one cannot read, the key most often, is not found (find() says which files), and nothing a file holds is ever shown.
 *
 * One is taken only when it is for the site's name and its key is its own, whatever the configuration says: another site's
 * certificate, or a key that is not its, is left out. One whose authority this server trusts goes before any other: Remote
 * Desktop clients take no other without asking, and a self-signed one, which often ends later, may be anybody's. Where the
 * site has one of these, but its key cannot be read, none is taken either: a self-signed one of its name may be of another
 * customer of this server. Nor where one that cannot be read has the site's name in its path (Let's Encrypt's folder, shut as
 * certbot makes it; cPanel's files, with the key in the certificate's), save the guide's own copy. What another user of the
 * server can write says nothing of this site: neither a configuration of theirs nor a file in their folder keeps the site
 * without its own one.
 */
final class SiteCertificate
{
    private const COPY    = '/etc/mudesk-gateway/*.pem';
    private const OLS     = '/usr/local/lsws';
    private const MAIN    = self::OLS . '/conf/httpd_config.conf';
    private const APACHE  = ['/etc/apache2/apache2.conf', '/etc/apache2/conf/httpd.conf', '/etc/httpd/conf/httpd.conf', '/usr/local/apache/conf/httpd.conf'];
    private const LETS    = '/etc/letsencrypt/live/*/fullchain.pem';
    private const PEM_MAX = 1 << 20;             // bytes of a certificate's or a key's file
    private const SET_MAX = 64 << 20;            // bytes of a configuration's file (read a line at a time)
    private const FILES   = 20000;               // configuration files read at most
    private const DEEP    = 10;                  // ... and how many inside one another

    /**
     * The files of the site's certificate and of its key ([certificate, key]; null: none), and those named that could not be
     * read (a key with a password neither), this site's first. Of the certificates for $names (a site's names, or its
     * address), those of an authority trusted here before any other, and another user's of this server last; of these, the
     * first name's, then the one that ends last.
     * (Before, the name came first: a visit by a second name, with a self-signed one, took the port from the trusted one.)
     * $root, where the server's folders are, and $trusted, the authorities' files instead of the system's: for the tests.
     *
     * @param string[] $names
     * @param string[] $trusted
     * @return array{0: ?array{0: string, 1: string}, 1: string[]}
     */
    public static function find(array $names, string $root = '', array $trusted = []): array
    {
        $s = ['root' => $root, 'base' => '', 'vars' => [], 'files' => 0, 'in' => [], 'open' => [], 'pairs' => [], 'own' => true, 'ours' => []];
        // (who has this application, and who has the web server's configuration: see ours())
        $main     = array_map(static fn(string $f): string => $root . $f, [self::MAIN, ...self::APACHE]);
        $s['who'] = array_map(static fn(string $f): int|false => @fileowner($f), [__FILE__, ...$main, ...array_map('dirname', $main)]);
        foreach (glob($root . self::COPY) ?: [] as $f) {
            $s['pairs'][] = [$f, [$f], true];
        }
        self::settings(self::MAIN, self::OLS, ['$SERVER_ROOT' => self::OLS], $s);
        foreach (self::APACHE as $f) {
            self::settings($f, dirname($f), [], $s);
        }
        foreach (glob($root . self::LETS) ?: [] as $f) {
            $s['pairs'][] = [$f, [dirname($f) . '/privkey.pem'], true];
        }
        // ($copy: the best of the guide's own; $shutOut: the site's own there, it or its key not read)
        [$best, $rank, $copy, $shutOut] = [null, [], null, false];
        // (LiteSpeed's folder when it is OpenLiteSpeed's, told by its program: LiteSpeed Enterprise's is always shut, but it is
        // Apache's configuration that is looked at there: a site without a certificate was told that it could not be read)
        $dirs = [@is_file($root . self::OLS . '/bin/openlitespeed') ? $root . self::OLS . '/conf' : '', $root . dirname(self::LETS, 2)];
        $shut = array_fill_keys(array_filter($dirs, static fn(string $d): bool => @is_dir($d) && !@is_readable($d)), 0);
        foreach ($s['pairs'] as [$cert, $keys, $conf]) {
            $pem  = self::pem($cert, $shut);
            $x    = $pem === null ? [] : Certificate::read($pem);
            $of   = array_filter($names, static fn(string $n): bool => Certificate::covers($x, $n));
            $site = self::named($cert, $names);
            $ours = $conf && ($site || $of !== []) && self::ours($cert, $s);
            $site = $site && $ours;
            if ($of === []) {
                $shutOut = $shutOut || ($site && isset($shut[$cert]) && !self::gone($cert));
                continue;
            }
            $ca = self::trusted((string)$pem, $cert, $trusted);
            $is = [(int)$ca, (int)($ca || $ours), -array_key_first($of), $x['end'] ?? 0];
            if ($best !== null && $is <= $rank && !$ca && !$site) {   // (these: their key looked at all the same, to say it cannot be read)
                continue;
            }
            [$mine, $closed] = [null, false];
            foreach ($keys as $key) {
                $own = $key === $cert ? $pem : self::pem($key, $shut);
                if ($own !== null && self::pair((string)$pem, $own)) {
                    $mine = $key;
                    break;
                }
                if (isset($shut[$key]) || str_contains((string)$own, 'ENCRYPTED')) {
                    [$shut[$key], $closed] = [2, true];          // (this site's own key: the first one to say)
                }
            }
            if ($mine === null) {
                $shutOut = $shutOut || ($closed && ($site || ($conf && $ca)));
            } elseif ($best === null || $is > $rank) {
                [$best, $rank] = [[$cert, $mine], $is];
                $copy = dirname($cert) === $root . dirname(self::COPY) ? $best : $copy;
            }
        }
        if ($shutOut && $best !== null && !$rank[0]) {
            $best = $copy;
        }
        foreach ($shut as $f => $n) {
            $shut[$f] = $n + (int)self::named((string)$f, $names);
        }
        arsort($shut);
        return [$best, array_keys($shut)];
    }

    /** Whether the certificate $cert and the key $key (their files' text) are a pair, and that key opens without a password. */
    public static function pair(string $cert, string $key): bool
    {
        return @openssl_x509_check_private_key($cert, [$key, '']);
    }

    /** Whether an authority that this server trusts (or of $trusted's files) gave a site the certificate $pem, of the file $file. */
    public static function trusted(string $pem, string $file, array $trusted = []): bool
    {
        return @openssl_x509_checkpurpose($pem, X509_PURPOSE_SSL_SERVER, $trusted, $file) === true;
    }

    /**
     * Whether the path $file has a name of the site ($names) in it, with or without www.: a whole part of it, that may have a
     * certificate file's endings (example.com-0001, example.com.crt, example.com_ecc). Not another site's that only looks like
     * it (notexample.com, example.com.evil.test).
     */
    private static function named(string $file, array $names): bool
    {
        $of = array_map(static fn(string $n): string => preg_quote((string)preg_replace('/^www\.(?=.+\.)/i', '', rtrim($n, '.')), '~'), $names);
        return preg_match('~/(?:www\.)?(?:' . implode('|', $of) . ')(?:[-_.](?:\d{1,4}|pem|crt|cer|cert|key|chain|fullchain|bundle|combined|rsa|ecc))*(?:/|$)~iD', $file) === 1;
    }

    /** Whether the file $file, not read, is not there: not that it, or a folder on its way, is shut to this user. */
    private static function gone(string $file): bool
    {
        for ($f = $file; @lstat($f) === false && strlen(dirname($f)) < strlen($f); $f = dirname($f)) {
        }
        return $f !== $file && @is_executable($f);
    }

    /**
     * Whether no other user of this server can have put the file $file where it is: it, a link and each folder on its way, as
     * far as they are seen, are of the system (root, the web server's or a panel's accounts: below 1000), of who has the web
     * server's configuration or of who has this application. (On Windows, always so; $s['ours']: the folders looked at already)
     */
    private static function ours(string $file, array &$s): bool
    {
        if (strlen($file) <= max(1, strlen($s['root']))) {
            return true;
        }
        $is = @lstat($file);
        return ($is === false || $is['uid'] < 1000 || in_array($is['uid'], $s['who'], true)) && ($s['ours'][$dir = dirname($file)] ??= self::ours($dir, $s));
    }

    /** Whether $file is a file as such (or a link to one: Let's Encrypt's are; no device or pipe) of 1 to $max bytes. */
    private static function plain(string $file, int $max): bool
    {
        return @is_file($file) && ($n = (int)@filesize($file)) > 0 && $n <= $max;
    }

    /** The text of a certificate's or key's file; null when it is none, or cannot be read (or is not there: then noted in $shut). */
    private static function pem(string $file, array &$shut): ?string
    {
        clearstatcache(true, $file);
        if (@file_exists($file) && !self::plain($file, self::PEM_MAX)) {
            return null;                         // (no file of these)
        }
        $c = @file_get_contents($file, false, null, 0, self::PEM_MAX);
        if ($c === false) {
            $shut[$file] ??= 0;
            return null;
        }
        return $c;
    }

    /** A web server's configuration, from its main file $file (its relative paths from $base): its certificates in $s['pairs']. */
    private static function settings(string $file, string $base, array $vars, array &$s): void
    {
        [$s['base'], $s['vars'], $s['open']] = [$s['root'] . $base, $vars, [self::block()]];
        self::scan($s['root'] . $file, $s, 0);
        self::close($s, 0);
    }

    /** What a block of the configuration names: certificates, keys ('own': no other user's file said any) and, in an OpenLiteSpeed's virtual host, its own file. */
    private static function block(?string $host = null): array
    {
        return ['cert' => [], 'key' => [], 'own' => true, 'host' => $host, 'root' => '', 'file' => null];
    }

    /**
     * Reads a file of a web server's configuration and those it includes. OpenLiteSpeed's ("certFile path" in a listener's or a
     * virtual host's block { }) and Apache's ("SSLCertificateFile path" in a <VirtualHost>) alike: a directive and its value a
     * line, the certificates and the keys of a same block going together. One that includes itself is not read again inside.
     * Of another user's file (ours()), only the certificates it names, and those as theirs.
     */
    private static function scan(string $file, array &$s, int $deep): void
    {
        if ($deep > self::DEEP || isset($s['in'][$file]) || ++$s['files'] > self::FILES || !self::plain($file, self::SET_MAX) || ($h = @fopen($file, 'rb')) === false) {
            return;
        }
        $s['in'][$file] = true;
        [$n, $was, $s['own']] = [count($s['open']), $s['own'], $s['own'] && ($deep === 0 || self::ours($file, $s))];
        while (($line = fgets($h, 65536)) !== false) {
            $line = trim($line);
            if (preg_match('/<<<(\w+)$/D', $line, $m)) {       // (OpenLiteSpeed's text of several lines, to the one that is its mark)
                while (($line = fgets($h, 65536)) !== false && trim($line) !== $m[1]) {
                }
            } elseif (preg_match('/^(?:<VirtualHost\b.*>|(\w+)(?:\s+([^\s{]+))?\s*\{)$/iD', $line, $m)) {
                $s['open'][] = self::block(strcasecmp($m[1] ?? '', 'virtualhost') === 0 ? ($m[2] ?? '') : null);
            } elseif ($line === '}' || strcasecmp($line, '</VirtualHost>') === 0) {
                count($s['open']) > $n && self::close($s, $deep);
            } elseif (preg_match('/^([a-z]\w*)\s+(.+)$/iD', $line, $m)) {
                self::directive(strtolower($m[1]), trim($m[2], " \t\"'"), $s, $deep);
            }
        }
        fclose($h);
        while (count($s['open']) > $n) {
            self::close($s, $deep);              // (one cut in the middle of a block)
        }
        unset($s['in'][$file]);
        $s['own'] = $was;
    }

    private static function directive(string $what, string $value, array &$s, int $deep): void
    {
        $in = &$s['open'][count($s['open']) - 1];
        if (!$s['own']) {
            $in['own'] = false;
            if (!in_array($what, ['certfile', 'sslcertificatefile', 'keyfile', 'sslcertificatekeyfile'], true)) {
                return;                          // (no other file read for them, nor the paths of the site's own changed)
            }
        }
        switch ($what) {
            case 'certfile':
            case 'sslcertificatefile':
                $in['cert'][] = self::path($value, $s);
                break;
            case 'keyfile':
            case 'sslcertificatekeyfile':
                $in['key'][] = self::path($value, $s);
                break;
            case 'vhroot':
                $in['root'] = strtr($value, $s['vars']);
                break;
            case 'configfile':
                $in['file'] = $value;
                break;
            case 'serverroot':
                $s['base'] = self::path($value, $s);
                break;
            case 'define':
                $d = preg_split('/\s+/', $value, 2) ?: [];
                isset($d[1]) && $s['vars']['${' . $d[0] . '}'] = trim($d[1], "\"'");
                break;
            case 'include':
            case 'includeoptional':
                $f = self::path($value, $s);
                unset($in);
                foreach (glob(is_dir($f) ? rtrim($f, '/') . '/*' : $f) ?: [] as $one) {
                    self::scan($one, $s, $deep + 1);
                }
                break;
        }
    }

    /** The last block opened ends: its certificates, each with its keys (none: the key in the certificate's own file). */
    private static function close(array &$s, int $deep): void
    {
        $b = array_pop($s['open']);
        foreach ($b['cert'] as $cert) {
            $s['pairs'][] = [$cert, $b['key'] !== [] ? $b['key'] : [$cert], $b['own']];
        }
        if ($b['host'] !== null && $b['file'] !== null) {       // (OpenLiteSpeed's virtual host: the rest in a file of its own)
            $was       = $s['vars'];
            $s['vars'] = ['$VH_NAME' => $b['host'], '$VH_ROOT' => rtrim($b['root'], '/')] + $was;
            $s['open'][] = self::block();
            self::scan(self::path($b['file'], $s), $s, $deep + 1);
            self::close($s, $deep);
            $s['vars'] = $was;
        }
    }

    /** A path of the configuration: its variables put, and from the server's folder when it is not a whole one. */
    private static function path(string $value, array $s): string
    {
        $p = strtr($value, $s['vars']);
        return str_starts_with($p, '/') ? $s['root'] . $p : $s['base'] . '/' . $p;
    }
}
