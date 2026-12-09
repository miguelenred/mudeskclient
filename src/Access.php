<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/** Allow-lists for client IPs and RDP targets (IPs, CIDR ranges, host names and *.domain wildcards). */
final class Access
{
    public static function validRule(string $rule, bool $allowNames): bool
    {
        if (self::parseCidr($rule) !== null) {
            return true;
        }
        return $allowNames && (bool)preg_match('~^(\*\.)?([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$~D', $rule);
    }

    /**
     * inet_pton() of a text someone wrote: false too for one with a NUL in it (there it throws: such a host was answered 500),
     * and for one with a zone (fe80::1%8), as on Linux and Windows: macOS's took it (1.5.0), and counted a link-local address
     * by its /64 there, every computer of the network as one.
     */
    public static function pton(string $ip): string|false
    {
        return strpbrk($ip, "\0%") !== false ? false : @inet_pton($ip);
    }

    /** @return array{0:string,1:int}|null packed network and prefix length */
    private static function parseCidr(string $rule): ?array
    {
        [$ip, $len] = array_pad(explode('/', $rule, 2), 2, null);
        $bin        = self::pton((string)$ip);
        if ($bin === false) {
            return null;
        }
        $max = strlen($bin) * 8;
        if ($len === null) {
            return [$bin, $max];
        }
        if (!preg_match('/^\d{1,3}$/D', $len) || (int)$len > $max) {
            return null;
        }
        return [$bin, (int)$len];
    }

    public static function ipMatches(string $ip, string $rule): bool
    {
        $bin  = self::pton($ip);
        $cidr = self::parseCidr($rule);
        if ($bin === false || $cidr === null || strlen($bin) !== strlen($cidr[0])) {
            return false;
        }
        [$net, $len] = $cidr;
        $bytes       = intdiv($len, 8);
        if (substr($bin, 0, $bytes) !== substr($net, 0, $bytes)) {
            return false;
        }
        $bits = $len % 8;
        if ($bits === 0) {
            return true;
        }
        $mask = (0xff << (8 - $bits)) & 0xff;
        return (ord($bin[$bytes]) & $mask) === (ord($net[$bytes]) & $mask);
    }

    private static function ipAllowed(string $ip, array $list): bool
    {
        foreach ($list as $rule) {
            if (self::ipMatches($ip, $rule)) {
                return true;
            }
        }
        return false;
    }

    public static function clientAllowed(string $ip): bool
    {
        $c = Settings::get('clients');
        return $c['mode'] === 'all' || self::ipAllowed($ip, $c['list']);
    }

    /**
     * Resolves an RDP target and checks it against the allow-list.
     * Returns the address to connect to (so DNS cannot change between check and use) or null.
     */
    public static function resolveTarget(string $host): ?string
    {
        $host = strtolower(trim($host, " []"));
        $ips  = self::pton($host) !== false ? [$host] : self::resolve($host);
        if ($ips === []) {
            return null;
        }
        $t = Settings::get('targets');
        if ($t['mode'] === 'all') {
            return array_filter($ips, static fn(string $ip): bool => self::unsafe($ip) || self::own($ip)) === [] ? $ips[0] : null;
        }
        // a name rule (the name itself, or *.domain) trusts its DNS: what it resolves to is allowed, but this computer,
        // link-local and cloud metadata addresses only when listed themselves too (before, a name listed itself reached them
        // whatever its DNS said: an answer changed to 169.254.169.254 or 127.0.0.1 took the gateway there)
        $unlisted = static fn(string $ip): bool => (self::unsafe($ip) || self::own($ip)) && !self::ipAllowed($ip, $t['list']);
        foreach ($t['list'] as $rule) {
            if (self::parseCidr($rule) === null && ($host === $rule || (str_starts_with($rule, '*.') && str_ends_with($host, substr($rule, 1))))) {
                return array_filter($ips, $unlisted) === [] ? $ips[0] : null;
            }
        }
        foreach ($ips as $ip) {
            if (!self::ipAllowed($ip, $t['list'])) {
                return null;
            }
        }
        return $ips[0];
    }

    /**
     * Refused while all targets are allowed (list them to reach them): loopback (the gateway itself), link-local (cloud
     * metadata at 169.254.169.254 too), unspecified addresses and the other cloud metadata addresses (100.100.100.200,
     * fd00:ec2::254), also as IPv4 inside IPv6 (::ffff:a.b.c.d, ::a.b.c.d, NAT64 64:ff9b::/96).
     */
    public static function unsafe(string $ip): bool
    {
        $b = self::plain((string)self::pton($ip));                    // (:: and ::1 are 0.0.0.0/8 then: refused too)
        if ($b === inet_pton('fd00:ec2::254')) {
            return true;
        }
        if (strlen($b) === 4) {                                       // 0.0.0.0/8, 127.0.0.0/8, 169.254.0.0/16, 100.100.100.200
            return $b[0] === "\0" || $b[0] === "\x7f" || str_starts_with($b, "\xa9\xfe") || $b === "\x64\x64\x64\xc8";
        }
        return ltrim($b, "\0") === '' || ltrim($b, "\0") === "\1" || ($b[0] === "\xfe" && (ord($b[1]) & 0xc0) === 0x80);   // ::, ::1, fe80::/10
    }

    /** A binary address, one of IPv4 inside IPv6 (::ffff:a.b.c.d, ::a.b.c.d, NAT64 64:ff9b::/96) as the IPv4 one. */
    public static function plain(string $b): string
    {
        return strlen($b) === 16 && (str_starts_with($b, "\0\0\0\0\0\0\0\0\0\0\xff\xff") || str_starts_with($b, "\0\x64\xff\x9b\0\0\0\0\0\0\0\0")
            || str_starts_with($b, str_repeat("\0", 12))) ? substr($b, 12) : $b;
    }

    /** This computer's own addresses, as given here (the tests'); null: its network interfaces' (see own()). */
    public static ?array $ownAddresses = null;

    /**
     * Whether $ip is one of this computer's own addresses (its network interfaces', and the one the request came to): a
     * connection to one stays on this computer, as one to 127.0.0.1 does, and its own firewall does not filter it on most
     * systems. Refused as loopback is while all targets are allowed, or reached through a name rule, unless listed (before,
     * only loopback was: through the server's LAN address a user reached what it serves to itself alone). The interfaces
     * are read once every 10 minutes (run/own-addresses.json): net_get_interfaces() takes some 60 ms on Windows.
     */
    public static function own(string $ip): bool
    {
        static $own = null;
        $b = self::pton($ip);
        if ($b === false) {
            return false;
        }
        if (self::$ownAddresses !== null) {
            $list = array_map(static fn(string $a): string => bin2hex(self::plain((string)self::pton($a))), self::$ownAddresses);
        } else {
            if ($own === null) {
                $f = Config::dir('run/own-addresses.json');
                $c = json_decode((string)@file_get_contents($f), true);
                if (!is_array($c) || !is_int($c['at'] ?? null) || abs(time() - $c['at']) > 600 || !is_array($c['ips'] ?? null)) {
                    $c = ['at' => time(), 'ips' => []];
                    foreach (function_exists('net_get_interfaces') ? (@net_get_interfaces() ?: []) : [] as $if) {
                        foreach ((array)($if['unicast'] ?? []) as $u) {
                            $a = self::pton((string)($u['address'] ?? ''));   // (an IPv6 link-local one with its zone: refused anyway)
                            $a !== false && $c['ips'][] = bin2hex(self::plain($a));
                        }
                    }
                    $tmp = $f . '.' . bin2hex(random_bytes(4)) . '.tmp';
                    if (@file_put_contents($tmp, json_encode($c)) !== false && !@rename($tmp, $f)) {
                        @unlink($tmp);
                    }
                }
                $own = array_values(array_filter($c['ips'], 'is_string'));
            }
            $list = $own;
            $at   = self::pton((string)($_SERVER['SERVER_ADDR'] ?? ''));
            $at !== false && $list[] = bin2hex(self::plain($at));
        }
        return in_array(bin2hex(self::plain($b)), $list, true);
    }

    /** The addresses of $host (itself when it is one), IPv4 and IPv6, with no allow-list applied (a computer the administrator set). */
    public static function addresses(string $host): array
    {
        $host = strtolower(trim($host, " []"));
        return self::pton($host) !== false ? [$host] : self::resolve($host);
    }

    /** Names looked up so far (the tests count them). */
    public static int $lookups = 0;

    /**
     * A host's addresses for telling whether two connections go to the same computer: as addresses(), and a name's IPv6
     * ones also when it has IPv4 ones (addresses() looks them up only without, to connect). Before, a connection of the
     * user's own to a computer's IPv6 address went past the rules of the administrator's connection to its name (recorded,
     * the clipboard and files one way only).
     */
    public static function allAddresses(string $host): array
    {
        $h = strtolower(trim($host, " []"));
        if (isset(self::$all[$h])) {
            return self::$all[$h];
        }
        $ips = self::addresses($host);
        if (self::pton($h) === false && preg_match('~^[a-z0-9.-]+$~D', $h) && array_filter($ips, static fn(string $ip): bool => !str_contains($ip, ':')) !== []) {
            foreach ((self::$aaaa ?? static fn(string $n): array => @dns_get_record($n, DNS_AAAA) ?: [])($h) as $r) {
                is_string($r['ipv6'] ?? null) && $ips[] = $r['ipv6'];
            }
        }
        return self::$all[$h] = array_values(array_unique($ips));
    }

    /**
     * As allAddresses(), for the other side of that comparison (the administrator's connections with rules, up to thousands):
     * a name's answer kept SHARED seconds for every process (run/names), none for NONE (a lookup that failed once: the computer
     * was not known by its address meanwhile). Before, each session start looked all of them up, and one that no longer
     * resolved took seconds each time.
     */
    public static function sharedAddresses(string $host): array
    {
        $h = strtolower(trim($host, " []"));
        if (isset(self::$all[$h]) || self::pton($h) !== false) {
            return self::allAddresses($host);
        }
        if (self::$shared === null) {
            try {
                self::$shared = Store::read('run/names');
            } catch (\RuntimeException) {
                self::$shared = [];
            }
        }
        $e = self::$shared[$h] ?? null;
        if (is_array($e) && is_array($e[0] ?? null) && is_int($e[1] ?? null) && $e[1] > time() && $e[1] <= time() + self::SHARED) {
            return $e[0];
        }
        $ips = self::allAddresses($host);
        self::$fresh[$h] = self::$shared[$h] = [$ips, time() + ($ips === [] ? self::NONE : self::SHARED)];
        return $ips;
    }

    /** What sharedAddresses() looked up since the last time, kept for the other processes (once for a whole list). */
    public static function keepNames(): void
    {
        if (self::$fresh === []) {
            return;
        }
        [$new, self::$fresh] = [self::$fresh, []];
        try {
            Store::update('run/names', static function (array &$d) use ($new): void {
                $d = array_slice($new + array_filter($d, static fn($e): bool => is_array($e) && ($e[1] ?? 0) > time()), 0, 20000, true);
            });
        } catch (\RuntimeException $e) {
            error_log('MuDeskClient: ' . $e->getMessage());
        }
    }

    /**
     * Every name looked up anew from now on: a copy of a process that lives on (the WebSocket service), or a session sent to
     * another computer long after it started.
     */
    public static function forget(): void
    {
        self::$seen   = self::$all = self::$fresh = [];
        self::$shared = null;
    }

    /** (the tests: a name's IPv6 records, as dns_get_record gives them, and its IPv4 ones; null: the system's) */
    public static ?\Closure $aaaa = null;
    public static ?\Closure $a = null;

    /** The names this process looked up: name => their addresses (none too); and with the IPv6 ones (allAddresses()) */
    private static array $seen = [];
    private static array $all  = [];
    /** Those kept for every process, name => [addresses, until when], as read; and the ones this process adds */
    private static ?array $shared = null;
    private static array $fresh   = [];

    private const SHARED = 120;
    private const NONE   = 30;

    /**
     * A name's addresses; the same ones in all of this process (see forget()), also when it has none: what the rules of a
     * computer were checked against (recorded, one way only, its limit: Connections) is what is connected to. Before, looked
     * up again for the connection, a name whose answer changed in between went to a recorded computer unrecorded.
     */
    private static function resolve(string $host): array
    {
        if (!preg_match('~^[a-z0-9.-]+$~D', $host)) {
            return [];
        }
        if (isset(self::$seen[$host])) {
            return self::$seen[$host];
        }
        self::$lookups++;
        $ips = (self::$a ?? 'gethostbynamel')($host) ?: [];
        if ($ips === []) {
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $r) {
                $ips[] = $r['ipv6'];
            }
        }
        return self::$seen[$host] = $ips;
    }
}
