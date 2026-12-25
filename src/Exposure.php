<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/**
 * Whether the web server lets browsers read the data folder (users, connections, the audit...). While it does, nothing of
 * MuDeskClient works: every entry point answers a page that says so (503 data_exposed), until the folder is protected.
 *
 * Found in two ways. The server asks itself, as a browser would, for data/web-check.txt beside the page asked for, and at
 * the data folder's own place when it lies elsewhere in the web root (every 10 minutes while it is not readable, every 30 s
 * while it is: it works again soon after the folder is protected). Where it cannot (PHP's built-in server, which answers
 * one request at a time; a hosting that does not let it reach itself), the page's browser reads that file on each load and
 * proves it could: the file carries a random code that changes, and only that code, sent back, stops the gateway (nobody
 * stops it with a false word, nor with a code seen before). Stopped so, it is looked at again after 5 minutes (the next page
 * that loads proves it again while it is still readable). The code changes each time it is looked at; on PHP's built-in
 * server, which never asks itself, every 10 minutes (before, it never had one there, and no browser could stop it).
 *
 * Where this site answered, or was found readable (the address, port, name and folder), is kept, KEPT places of them, and one
 * asked again with the request's: where it was found readable, else each in its turn. So a request with another name or path
 * (another of the server's names, a path after the script's) does not find it protected alone look after look (before, only
 * where it was found readable: with the name of a neighbour's site that gives a copy of OURS, a folder that had just become
 * readable went on as protected). The first ones stay: requests that name one place after another do not push out where this
 * site really is; one that does not answer makes nobody wait more than SOON, and goes after an hour of it (GONE).
 *
 * What a request names can steer where the server asks (a web server builds its name from the request's Host; its port is
 * never taken from the request, see target), so only this site's answers count: readable only with the file's code now (no other site has it), protected only where
 * this site answered (its own script, OURS, read there too). Elsewhere it is not known.
 */
final class Exposure
{
    public const AGAIN_OK = 600, AGAIN_EXPOSED = 30, PROOF_FOR = 300;
    private const KEPT = 3, GONE = 3600, WAIT = 2.0, SOON = 0.3;

    /** A line of public/assets/datacheck.js, read beside the page: the server asked is this site, not another one. */
    private const OURS = 'export async function checkDataFolder(';

    /** Called by Http::guard on every request: stops it while the data folder can be read from the web. */
    public static function guard(): void
    {
        $s = self::state();
        // (a session run by the WebSocket service is no web request: what is known is only read; the web server's own
        // requests look again, and a 'unknown' saved from there would have let the application work while exposed)
        if (self::due($s, time()) && Http::$serviceIn === null) {
            $s = PHP_SAPI === 'cli' || PHP_SAPI === 'cli-server' ? self::save('unknown', 'server', [], 0, $s['token']) : (self::probe($_SERVER, $s['token']) ?? $s);
        }
        if ($s['state'] === 'exposed') {
            ErrorPage::send(503, 'data_exposed');
        }
    }

    /**
     * What is known: ['state' => 'ok'|'exposed'|'unknown', 'at' => when, 'by' => 'server'|'browser', 'token' => the file's code,
     * 'where' => the places where this site answered (see target), 'gone' in each since when it does not (0: it does),
     * the one where it was found readable first, 'seen' => when the server last found it readable].
     */
    public static function state(): array
    {
        $none = ['state' => 'unknown', 'at' => 0, 'by' => 'server', 'token' => '', 'where' => [], 'seen' => 0, 'last' => []];
        $s    = json_decode((string)@file_get_contents(Config::dir('run/exposure.json')), true);
        if (!is_array($s) || !in_array($s['state'] ?? '', ['ok', 'exposed', 'unknown'], true)) {
            return $none;
        }
        $w = (array)($s['where'] ?? []);                       // (1.5.0 kept one place, or none)
        return ['where' => isset($w['SERVER_ADDR']) ? [$w] : array_values(array_filter($w, 'is_array')), 'last' => (array)($s['last'] ?? [])] + $s + $none;
    }

    /** Where $place is among those $kept, however long it has not answered; their number when it is not. */
    private static function at(array $kept, array $place): int
    {
        for ($i = 0; $i < count($kept) && ['gone' => 0] + $kept[$i] !== ['gone' => 0] + $place; $i++);
        return $i;
    }

    /**
     * The places $kept after $place was asked and said $state (see look): there when this site answered, the first one when the
     * folder is readable there; one that did not answer, out when that has lasted GONE.
     */
    private static function keep(array $kept, array $place, string $state): array
    {
        $i = self::at($kept, $place);
        if ($state === 'unknown') {
            if (isset($kept[$i])) {
                $gone     = (int)($kept[$i]['gone'] ?? 0) ?: time();
                $kept[$i] = ['gone' => $gone] + $place;
                time() - $gone >= self::GONE && array_splice($kept, $i, 1);
            }
            return $kept;
        }
        $i        = $state === 'exposed' ? min($i, self::KEPT - 1) : $i;
        $kept[$i] = ['gone' => 0] + $place;
        return $state === 'exposed' ? [...array_splice($kept, $i, 1), ...$kept] : array_slice($kept, 0, self::KEPT);
    }

    /**
     * Where request $srv ($_SERVER) came: the address it came to, the site's port and TLS, its name, and its script's folder
     * (from SCRIPT_NAME, the server's: never a path the client adds after the script). The name is public_url's when set,
     * else the server's own (SERVER_NAME), never the request's Host: with another site's (a neighbour on a shared server that
     * serves such a file), the gateway asked that site, and stopped for everyone. The port and TLS are public_url's too when
     * set, else 443 or 80 as the request came with TLS or not: never SERVER_PORT, which a web server may build from the
     * request's Host (Apache does by default; before, a request with "Host: name:25" made the server ask its own port 25).
     * A web server may still build SERVER_NAME from the Host: what is found there counts only as probe() says (this site's
     * answers).
     */
    public static function target(array $srv): array
    {
        $script = (string)($srv['SCRIPT_NAME'] ?? '');
        $path   = $script !== '' ? $script : (string)parse_url((string)($srv['REQUEST_URI'] ?? '/'), PHP_URL_PATH) . 'x';
        $pub    = Config::publicUrl();
        $tls    = $pub !== null ? str_starts_with($pub['origin'], 'https:') : (($srv['HTTPS'] ?? '') !== '' && ($srv['HTTPS'] ?? '') !== 'off');
        $port   = $pub !== null && preg_match('~:(\d+)$~', $pub['origin'], $m) ? (int)$m[1] : ($tls ? 443 : 80);
        return ['SERVER_ADDR' => (string)($srv['SERVER_ADDR'] ?? ''), 'SERVER_PORT' => $port,
            'HTTPS' => $tls ? 'on' : '', 'HTTP_HOST' => $pub['host'] ?? (string)($srv['SERVER_NAME'] ?? ''),
            'dir' => rtrim(str_replace('\\', '/', dirname('/' . ltrim($path, '/'))), '/')];
    }

    /**
     * The path of data/web-check.txt at the data folder's own place, when it lies inside the web root of request $srv
     * (DOCUMENT_ROOT, the server's) under another name or in another place than beside the page (data_dir in config.php);
     * null when it does not. Before, only the places beside the page were asked: a data folder put elsewhere in the web root
     * was never found readable, and everything worked while its users, keys and audit could be downloaded.
     */
    public static function ownPath(array $srv): ?string
    {
        $real = static fn(string $p): string => $p === '' ? '' : rtrim(str_replace('\\', '/', (string)@Files::real($p)), '/');
        $root = $real((string)($srv['DOCUMENT_ROOT'] ?? ''));
        $data = $real(Config::dir(''));
        $win  = DIRECTORY_SEPARATOR === '\\';                // (Windows: a name in any case is the same)
        if ($root === '' || $data === '' || !str_starts_with($win ? strtolower($data) : $data, ($win ? strtolower($root) : $root) . '/')) {
            return null;
        }
        return self::path(substr($data, strlen($root)) . '/web-check.txt');
    }

    /** Whether the server should look again now: after 10 minutes, or 30 s while exposed (5 minutes when a browser proved it). */
    public static function due(array $s, int $now): bool
    {
        if ($s['state'] === 'exposed') {
            return $now - (int)$s['at'] >= ($s['by'] === 'browser' ? self::PROOF_FOR : self::AGAIN_EXPOSED);
        }
        return $now - (int)$s['at'] >= self::AGAIN_OK;
    }

    /**
     * Looks now, from the request $srv describes ($_SERVER): data/web-check.txt asked for at the address the request came to,
     * with the site's port and name (see target), next to the page's folder and one above it (where the project's root is
     * served, or public/ under it), and at the data folder's own place when it lies elsewhere in the web root (ownPath). One
     * reader at a time (the others keep what is known: null). The file gets a new code each time.
     *
     * Readable only when the file comes with its code now (before, any file with its first line counted: a neighbour's
     * site, or another installation, asked through a Host the client chose, stopped this one); protected only where this
     * site answered, its own script read beside the page (before, any other answer counted: a port of another server,
     * named in the Host, made an exposed folder look protected for 10 minutes). Found readable by the server, a look that
     * cannot tell (no answer, or not this site's) keeps it so while it was seen within AGAIN_OK (before, one such look made
     * it work again, 10 minutes). A browser's proof that comes while it looks stands, whatever it finds (before, it was
     * written over: exposed, it worked until the next page or look). With $token, only while what is known is still what the
     * caller read (its code): another request that looked, or a browser's proof, since then stands too.
     */
    public static function probe(array $srv, ?string $token = null): ?array
    {
        $lock = @Store::hold(Config::dir('run/exposure.lock'), LOCK_EX | LOCK_NB);
        if ($lock === false) {
            return null;
        }
        try {
            $was = self::state();
            if ($token !== null && $was['token'] !== $token) {
                return $was;
            }
            $seenAt = (int)$was['seen'] ?: (int)$was['at'];   // (when found readable; kept by an earlier version: its time)
            if (($code = self::code()) === '') {              // (none yet, as the folder is made: one now)
                $was  = self::save($was['state'], $was['by'], $was['where'], $seenAt, $was['token']);
                $code = $was['token'];
            }
            // here, and at one of the places kept: protected only when the one where it was found readable (the first) says so too,
            // else one of the others in its turn, the next to the last one asked so (all of them at once: 2 s each that did not
            // answer, for who came then). Before, one place alone was kept while it answered: a neighbour's kept first, or this
            // one's lost by an answer that failed once, and it was never asked at its own again with the other's name
            [$here, $own, $last] = [self::target($srv), self::ownPath($srv), $was['last']];
            $state = self::look($here, $own, $code);
            $where = self::keep($was['where'], $here, $state);
            $kept  = $was['where'];
            unset($kept[self::at($kept, $here)]);
            if ($state !== 'exposed' && $kept !== []) {
                $found = $was['state'] === 'exposed' && isset($kept[0]);
                $next  = array_filter($kept, static fn(int $i): bool => $i > self::at($was['where'], $last), ARRAY_FILTER_USE_KEY);
                $w     = $found ? $kept[0] : ($last = reset($next) ?: reset($kept));
                $there = self::look($w, $own, $code, $found ? null : self::SOON);
                $where = self::keep($where, $w, $there);
                $state = $there === 'exposed' || ($there === 'unknown' && $found) ? $there : $state;
            }
            if ($state === 'unknown' && $was['state'] === 'exposed' && $was['by'] === 'server' && time() - $seenAt < self::AGAIN_OK) {
                return self::save('exposed', 'server', $was['where'], $seenAt, $was['token']);
            }
            return self::save($state, 'server', $where, time(), $was['token'], $last);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Whether the file with $code can be read at $w (see target), beside the page's folder, one above it or at $own (ownPath):
     * 'exposed', 'ok' (this site is there and does not give it) or 'unknown'. $soon: the seconds it has to answer them all;
     * when it does not answer one, it is not asked more.
     */
    private static function look(array $w, ?string $own, string $code, ?float $soon = null): string
    {
        $end  = microtime(true) + ($soon ?? 0.0);
        $wait = static fn(): float => $soon === null ? self::WAIT : max(0.01, $end - microtime(true));
        $seen = [];
        foreach (array_unique(array_filter([self::path("{$w['dir']}/../data/web-check.txt"), self::path("{$w['dir']}/data/web-check.txt"), $own])) as $path) {
            $seen[] = $got = self::fetch($w, $path, Config::WEB_CHECK . "\n" . $code, $wait());
            if ($got === null && $soon !== null) {
                return 'unknown';
            }
        }
        return in_array(true, $seen, true) ? 'exposed'
            : (in_array(false, $seen, true) && self::fetch($w, self::path("{$w['dir']}/assets/datacheck.js"), self::OURS, $wait()) === true ? 'ok' : 'unknown');
    }

    /**
     * A browser's proof: what it read at data/web-check.txt. Only the code the file has now stops the gateway (a false word,
     * or a code read before, does nothing). True when it did.
     */
    public static function proof(string $read, ?array $srv = null): bool
    {
        $token = self::state()['token'];
        if ($token === '' || !str_contains($read, Config::WEB_CHECK . "\n" . $token)) {
            return false;
        }
        // (the page's place: where its browser read it)
        return self::save('exposed', 'browser', self::keep(self::state()['where'], self::target($srv ?? $_SERVER), 'exposed'), 0, $token)['state'] === 'exposed';
    }

    /**
     * Keeps what was found and writes the file again with a new code (the old one no longer proves anything); $seen: when
     * the server found it readable. With $token, only while the code is still that one, the one what was found is about: else
     * another request has said something since, and that stands. $where: the places, as state() has them; $last: the one of
     * them asked last in its turn (probe()), as it was unless given. What is known now.
     */
    public static function save(string $state, string $by, array $where = [], int $seen = 0, ?string $token = null, ?array $last = null): array
    {
        $lock = @Store::hold(Config::dir('run/exposure-save.lock'));   // (held for these writes alone; exposure.lock, for a whole look)
        try {
            $now = self::state();
            if ($token !== null && $now['token'] !== $token) {
                return $now;
            }
            $s = ['state' => $state, 'at' => time(), 'by' => $by, 'token' => bin2hex(random_bytes(16)), 'where' => $where,
                  'seen' => $state === 'exposed' ? $seen : 0, 'last' => $last ?? $now['last']];
            self::put(Config::dir('web-check.txt'), Config::WEB_CHECK . "\n" . $s['token'] . "\n");
            self::put(Config::dir('run/exposure.json'), (string)json_encode($s));
            return $s;
        } finally {
            $lock && fclose($lock);
        }
    }

    /**
     * Writes $file whole, in one step (a file beside it put in its place): before, it was emptied and then written, and a
     * request that read it meanwhile found nothing known ('unknown': the application worked, exposed). Where it cannot be
     * replaced (Windows, read meanwhile), written in place, as before.
     */
    public static function put(string $file, string $data): void
    {
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $data) !== strlen($data) || !@rename($tmp, $file)) {
            @unlink($tmp);
            @file_put_contents($file, $data, LOCK_EX);
        }
    }

    /** The code data/web-check.txt has now: '' when it has none (as the data folder is first made: see Config). */
    private static function code(): string
    {
        $f = explode("\n", (string)@file_get_contents(Config::dir('web-check.txt')));
        return $f[0] === Config::WEB_CHECK && preg_match('~^[0-9a-f]{32}$~D', $f[1] ?? '') ? $f[1] : '';
    }

    /** A URL path with its "." and ".." resolved (never above the root). */
    public static function path(string $p): string
    {
        $out = [];
        foreach (explode('/', $p) as $seg) {
            if ($seg === '..') {
                array_pop($out);
            } elseif ($seg !== '' && $seg !== '.') {
                $out[] = $seg;
            }
        }
        return '/' . implode('/', $out);
    }

    /**
     * Asks the server the request came to ($srv: SERVER_ADDR, SERVER_PORT, HTTPS, HTTP_HOST) for $path: true when it gives
     * the file with $expect (the check file's first line, unless said), false when it answers anything else, null when it
     * could not be asked ($wait seconds at most in all: to connect, TLS's handshake and the answer). Each part of the path is
     * sent encoded: before, a folder with a space ("/Mu Desk/") made a request a strict server refused (400), taken for
     * "protected". Before, each of the three had $wait, and over TLS there was no end to it on Linux: feof() asked before
     * anything was read waits as long as the server likes once something that is no answer has come (the tickets of TLS 1.3).
     */
    public static function fetch(array $srv, string $path, string $expect = Config::WEB_CHECK, float $wait = self::WAIT): ?bool
    {
        $path = implode('/', array_map('rawurlencode', explode('/', $path)));
        $addr = (string)($srv['SERVER_ADDR'] ?? '');
        $addr = $addr === '' || $addr === '0.0.0.0' || $addr === '::' ? '127.0.0.1' : $addr;
        $tls  = ($srv['HTTPS'] ?? '') !== '' && ($srv['HTTPS'] ?? '') !== 'off';
        $host = (string)($srv['HTTP_HOST'] ?? '') !== '' ? (string)$srv['HTTP_HOST'] : $addr;
        $name = (string)preg_replace('~:\d+$~', '', trim($host, '[]'));
        $ctx  = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true, 'SNI_enabled' => true,
            'peer_name' => $name, 'security_level' => 1]]);   // (this site's own certificate: a key of 1024 bits or more)
        $end = microtime(true) + $wait;
        $s   = @stream_socket_client('tcp://' . (str_contains($addr, ':') ? "[$addr]" : $addr) . ':' . ((int)($srv['SERVER_PORT'] ?? 0) ?: ($tls ? 443 : 80)),
            $en, $es, $wait, STREAM_CLIENT_CONNECT, $ctx);
        if ($s === false) {
            return null;
        }
        stream_set_blocking($s, false);
        $more = static function () use ($s, $end): bool {      // (something has come, or its end; false: the time is over)
            $r    = [$s];
            $w    = $e = null;
            $left = (int)(($end - microtime(true)) * 1e6);
            return $left > 0 && @stream_select($r, $w, $e, intdiv($left, 1000000), $left % 1000000) > 0;
        };
        while ($tls && ($ok = @stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) !== true) {
            if ($ok === false || !$more()) {
                fclose($s);
                return null;
            }
        }
        @fwrite($s, "GET $path HTTP/1.1\r\nHost: $host\r\nUser-Agent: MuDeskClient data check\r\nAccept: */*\r\nConnection: close\r\n\r\n");
        for ($r = ''; strlen($r) < 65536 && $more();) {
            $d = @fread($s, 8192);
            if ($d === false || ($d === '' && feof($s))) {
                break;
            }
            $r .= $d;
        }
        fclose($s);
        if (!preg_match('~^HTTP/\d(?:\.\d)? (\d{3})~', $r, $m)) {
            return null;
        }
        return (int)$m[1] === 200 && str_contains($r, $expect);
    }
}
