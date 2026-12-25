<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/** Static configuration (config.php). Runtime settings editable by the admin live in Settings. */
final class Config
{
    private static array $c = [];

    /**
     * config.php and what it leaves out. Something wrong in it: the error page; with $live (a program that already runs with
     * a good one: tools/ws-server.php) an exception, and all stays as it was (before, a wrong value saved while the WebSocket
     * service ran ended it, with everybody's sessions).
     */
    public static function load(string $file, bool $live = false): void
    {
        $was  = self::$c;
        $user = is_file($file) ? (array)require $file : [];
        $bad  = static function (string $what) use ($live, $was): void {
            if (!$live) {
                ErrorPage::send(500, $what);
            }
            self::$c = $was;
            throw new \RuntimeException("config.php: $what");
        };
        self::$c = $user + [
            'data_dir'         => dirname(__DIR__) . '/data',
            'trusted_proxies'  => [],     // IPs whose X-Forwarded-For is trusted
            // a text the proxies send as X-MuDesk-Proxy (the one in front of the WebSocket service, those in trusted_proxies):
            // then X-Forwarded-For and X-Forwarded-Proto are believed only with it. '': those made here, asked for once each
            // has come (see ProxySecret)
            'proxy_secret'     => '',
            'force_https'      => true,   // refuse plain HTTP (except localhost)
            // a computer or gateway never seen confirmed by the user (its fingerprints shown) before anything is sent to it;
            // false: trusted on its first use, as before 1.2 (a man in the middle of that first connection is not noticed)
            'confirm_new_certificates' => true,
            // the optional WebSocket service (tools/ws-server.php): the page tries it at <public>/ws and uses it when it answers;
            // false: never tried. Where the service listens, behind the web server
            'websocket'        => true,
            'websocket_listen' => '127.0.0.1:8091',
            // CredSSP 2 to 4 (no 2018 update: CVE-2018-0886) refused, as Windows does; true allows them (see CredSsp)
            'credssp_unpatched' => false,
            'ipc'            => 'auto', // 'auto' (Unix socket if possible) or 'file' (queue file, for restricted hostings)
            'drawing_orders'   => true,   // copy/fill commands and caches instead of bitmaps (less bandwidth); validated with xrdp and Windows 11
            'remoteapp_graphics' => true, // RemoteApp with the graphics pipeline (HiDef: its windows on surfaces, H.264); false: bitmaps
            'bulk_compression' => 'rdp61', // highest bulk compression offered: 'rdp61' (XCRUSH), 'rdp6' (NCRUSH), 'mppc' or false
            // remote sessions one user may start in a minute (0: no limit): an account taken over that opens and closes its
            // sessions in a loop holds PHP processes and connections; reconnections count too, so not too low
            'session_starts_per_minute' => 60,
        ];
        // the proxies trusted with X-Forwarded-For: addresses, kept as PHP writes them (compared with the request's as such).
        // Before, an entry that was none (a range, a name) matched nothing, and nobody was told: every client had the
        // proxy's address, for the sign-in locks and the allow-list of clients
        $proxies = [];
        foreach ((array)self::$c['trusted_proxies'] as $p) {
            $b = is_string($p) ? Access::pton(trim($p, " []")) : false;
            if ($b === false) {
                error_log('MuDeskClient: config.php, trusted_proxies: ' . (is_string($p) ? $p : gettype($p)) . ' is not an IP address (ranges and names are not taken)');
                $bad('config_proxies');
            }
            $proxies[] = (string)inet_ntop($b);
        }
        self::$c['trusted_proxies'] = $proxies;
        // the secret as a header carries it: no spaces at its ends, its control characters (not a tab) a space each. Before, one
        // read from a file with its line end never matched (every client had the proxy's address), and one with lines inside
        // added them to what gateway_tls passes on; a number was as none. One of spaces only, or that is no text: none matches
        $secret = self::$c['proxy_secret'];
        $text   = is_scalar($secret) || $secret === null ? trim((string)preg_replace('/[\x00-\x08\x0a-\x1f\x7f]/', ' ', (string)$secret)) : '';
        self::$c['proxy_secret'] = $text === '' && !in_array($secret, ['', null, false], true) ? ' ' : $text;
        $dir = self::$c['data_dir'];
        if ($live && (!is_string($dir) || !is_dir($dir))) {
            $bad('data_dir');                     // (a new data folder is made by the page, with its setup: never by a service that runs)
        }
        self::folders($dir) || $bad('data_dir');
        // the data folder may sit under the web root: deny it to the web server, whatever folder it is
        foreach (['/.htaccess' => self::DENY, '/web.config' => self::DENY_IIS, '/index.html' => '', '/web-check.txt' => self::WEB_CHECK] as $f => $content) {
            if (!is_file($dir . $f)) {
                @file_put_contents($dir . $f, $content);
            }
        }
    }

    /** The folders of data folder $dir made, those that are not there; false when one cannot be. */
    public static function folders(string $dir): bool
    {
        foreach (['', '/connections', '/hosts', '/audit', '/run', '/sessions', '/files', '/tmp'] as $sub) {
            if (!is_dir($dir . $sub) && in_array($sub, ['/connections', '/hosts', '/audit', '/files'], true)
                && Backup::restoring($dir)) {
                continue;                     // a restore moving it into place (Backup::note): made again, it stood in the way
            }
            if (!is_dir($dir . $sub) && !mkdir($dir . $sub, 0700, true) && !is_dir($dir . $sub)) {
                error_log("MuDeskClient: the web server cannot create $dir$sub: give the account that runs it permission to modify $dir");
                return false;
            }
        }
        return true;
    }

    /** Apache 2.2 and 2.4, LiteSpeed; the rewrite rule also covers OpenLiteSpeed: no access, no listing. The same as data/.htaccess. */
    public const DENY = "# MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0\n"
        . "Options -Indexes\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n"
        . "<IfModule mod_rewrite.c>\n    RewriteEngine On\n    RewriteRule ^ - [F]\n</IfModule>\n";

    /** IIS: no file of the folder is served, no listing (core request filtering, no extra module needed). The same as data/web.config. */
    public const DENY_IIS = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
        . "<!-- MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0 -->\n<configuration>\n  <system.webServer>\n"
        . "    <directoryBrowse enabled=\"false\" />\n    <security>\n      <requestFiltering>\n"
        . "        <fileExtensions allowUnlisted=\"false\" />\n      </requestFiltering>\n    </security>\n"
        . "  </system.webServer>\n</configuration>\n";

    /** Content of data/web-check.txt: if the browser can read it, the data folder is exposed. */
    public const WEB_CHECK = 'MuDeskClient data folder: must not be reachable from the web';

    public static function get(string $key): mixed
    {
        return self::$c[$key] ?? null;
    }

    /**
     * The site's public address from 'public_url' (scheme, host, port and path of public/, no trailing slash), or null when
     * it is not set or not a plain http(s) address: then each request's own Host is used (a proxy that does not pass the
     * public one on broke signing in with OpenID Connect or a passkey). $key: another address read the same way.
     */
    public static function publicUrl(string $key = 'public_url'): ?array
    {
        $u = self::get($key);
        $p = is_string($u) ? parse_url(rtrim($u, '/')) : false;
        if (!is_array($p) || !in_array($p['scheme'] ?? '', ['http', 'https'], true) || ($p['host'] ?? '') === ''
            || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])) {
            return null;
        }
        $host = strtolower($p['host']) . (isset($p['port']) ? ':' . $p['port'] : '');
        return ['origin' => $p['scheme'] . '://' . $host, 'host' => strtolower($p['host']), 'path' => rtrim($p['path'] ?? '', '/')];
    }

    /**
     * The bytes a php.ini size ("128M", "1G", "0x10000000"...) means, as PHP itself reads it; 0: no limit ("-1"). Before, four
     * copies read its digits as decimal ones: "0x10000000" (256 MB) was no limit, and "0256M" (174 MB, octal to PHP) 256 MB.
     */
    public static function bytes(string $size): int
    {
        // (PHP 8.1 has no function for it: it takes its number as C does, then the letter at its end)
        return max(0, function_exists('ini_parse_quantity') ? @ini_parse_quantity($size)
            : intval($size, 0) << (['k' => 10, 'm' => 20, 'g' => 30][strtolower(substr($size, -1))] ?? 0));
    }

    public static function dir(string $sub = ''): string
    {
        return self::$c['data_dir'] . ($sub === '' ? '' : '/' . $sub);
    }
}
