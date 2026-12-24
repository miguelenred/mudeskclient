<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

use MuDesk\Rdp\CredSsp;
use MuDesk\Rdp\Der;
use MuDesk\Rdp\ProtocolException;
use MuDesk\Rdp\Transport;

/**
 * Signing in to MuDeskClient with a Windows account (Active Directory): the user name and password are checked the way
 * Remote Desktop checks them before a session, with NLA (CredSSP, Kerberos or NTLM) against an RDP computer of the domain chosen in the
 * settings, and nothing more: the connection is closed once the server has accepted them, without sending them on (no
 * session opens there). No PHP extension or LDAP is needed, so it works on any hosting that reaches that computer; AD groups
 * are not read.
 */
final class WindowsLogin
{
    /** Tests replace the check: fn(string $user, string $domain, string $password): string. */
    public static ?\Closure $check = null;

    public static function enabled(): bool
    {
        return Settings::get('ad_host') !== '';
    }

    /**
     * "ok", or why not: auth_failed (wrong name or password), account_locked, account_disabled, password_expired...,
     * unreachable (the computer did not answer), nla_unavailable, mitm, ad_cert (not the computer pinned in the settings).
     *
     * NTLM proves to each side that the other knows the password, so a computer that is not the domain's (a name pointed
     * elsewhere) would "accept" any password whoever typed it gave it: the certificate of the computer is pinned when the
     * administrator sets it (ad_cert, see fingerprint()) and any other one is refused before the password is used.
     */
    public static function check(string $user, #[\SensitiveParameter] string $password): string
    {
        $domain = (string)Settings::get('ad_domain');
        if (self::$check !== null) {
            return (self::$check)($user, $domain, $password);
        }
        for ($kerberos = true; ; $kerberos = false) {
            try {
                $t = self::secured();
                if (is_string($t)) {
                    return $t;
                }
                [$t, $cert, $tlsKey] = $t;
                $pin  = (string)Settings::get('ad_cert');
                if ($pin === '' || !hash_equals($pin, (string)openssl_x509_fingerprint($cert, 'sha256'))) {
                    fclose($t->sock);
                    return 'ad_cert';
                }
                Transport::tlsWorked($tlsKey, $t->tlsInfo()['protocol']);
                CredSsp::authenticate($t, Der::subjectPublicKey($cert), $user, $domain !== '' ? $domain : null, $password,
                    (string)Settings::get('ad_host'), false, $kerberos);
                fclose($t->sock);
                return 'ok';
            } catch (ProtocolException $e) {
                if ($e->key === 'kerberos' && $kerberos) {
                    continue;                          // the computer refused the Kerberos ticket: again, with NTLM
                }
                return $e->key === 'closed' ? 'auth_failed' : $e->key;   // Windows drops the connection on a wrong password
            }
        }
    }

    /** The SHA-256 of the certificate of the computer of the settings (pinned when the administrator sets it), or null. */
    public static function fingerprint(): ?string
    {
        try {
            $t = self::secured();
            if (is_string($t)) {
                return null;
            }
            $fp = (string)openssl_x509_fingerprint($t[1], 'sha256');
            fclose($t[0]->sock);
            return $fp !== '' ? $fp : null;
        } catch (ProtocolException) {
            return null;
        }
    }

    /**
     * The connection to the computer of the settings with its TLS handshake: [Transport, certificate, its key for
     * Transport::tlsWorked()]; or why not (as connect()). TLS 1.2 or later first, TLS 1.0 and
     * triple DES on a new connection only to a computer never seen with it (as Client: see Transport::tlsSeen()).
     */
    private static function secured(): array|string
    {
        $key  = strtolower((string)Settings::get('ad_host')) . ':' . (int)Settings::get('ad_port');
        $seen = Transport::tlsSeen($key);
        for ($legacy = $seen === 'legacy'; ; $legacy = true) {
            $t = self::connect();
            if (is_string($t)) {
                return $t;
            }
            try {
                return [$t, $t->startTls($legacy), $key];
            } catch (ProtocolException $e) {
                fclose($t->sock);
                if ($legacy || $seen !== null) {
                    throw $e;
                }
            }
        }
    }

    /** The connection to the computer of the settings, NLA agreed (X.224); or why not: unreachable, nla_unavailable. */
    private static function connect(): Transport|string
    {
        $host = (string)Settings::get('ad_host');
        $ip   = Access::addresses($host)[0] ?? null;          // (IPv6 too: gethostbyname() only gave IPv4 addresses)
        if ($ip === null) {
            return 'unreachable';
        }
        $t = new Transport($ip, (int)Settings::get('ad_port'));
        $x = "\xe0\x00\x00\x00\x00\x00" . pack('CCvV', 1, 0, 8, 3);   // X.224 Connection Request asking for NLA
        $t->send("\x03\x00" . pack('n', strlen($x) + 5) . chr(strlen($x)) . $x);
        $r = $t->recvPdu();
        if (strlen($r) < 19 || ord($r[5]) !== 0xD0 || ord($r[11]) !== 2 || unpack('V', $r, 15)[1] !== 2) {
            fclose($t->sock);
            return 'nla_unavailable';                        // no NLA there: nothing to check the password with
        }
        return $t;
    }

    /**
     * The name of the MuDeskClient user for what was typed: "user", "DOMAIN\user" or "user@domain" give "user"; given again,
     * the same. Before, only the last "@..." went, each time it was asked: "alice@1@x" was locked as alice@1 and checked as
     * alice (as many tries as numbers), and one disabled here came back in as alice@her.domain.
     */
    public static function userName(string $typed): string
    {
        $at = strrpos($typed, '\\');
        return trim(explode('@', $at === false ? $typed : substr($typed, $at + 1), 2)[0]);
    }

    /**
     * The domain's computer did not answer twice in a row, the last time DOWN seconds ago at most: why ('unreachable',
     * 'timeout'), or null. A sign-in then does not wait for it again (before, each name that is not a local user's took 8 s, a
     * local user's 3 s: told apart). Once alone, a packet lost, says nothing.
     */
    public static function down(): ?string
    {
        $d = self::noted(self::DOWN);
        return ($d['n'] ?? 0) >= 2 && in_array($d['why'] ?? null, ['unreachable', 'timeout'], true) ? $d['why'] : null;
    }

    /** What noteDown() left of the domain's computer the settings name now, $seconds ago at most; [] when nothing. */
    private static function noted(int $seconds): array
    {
        $d = json_decode((string)@file_get_contents(Config::dir('run/ad-down')), true);
        return is_array($d) && ($d['to'] ?? null) === self::to() && is_int($d['at'] ?? null) && abs(time() - $d['at']) < $seconds ? $d : [];
    }

    public static function noteDown(string $why): void
    {
        is_dir(Config::dir('run')) || @mkdir(Config::dir('run'), 0700, true);
        $n = (int)(self::noted(300)['n'] ?? 0);
        @file_put_contents(Config::dir('run/ad-down'), json_encode(['to' => self::to(), 'at' => time(), 'why' => $why, 'n' => min(2, $n + 1)]), LOCK_EX);
    }

    /** It answered: the next failure is the first again. */
    public static function noteUp(): void
    {
        is_file(Config::dir('run/ad-down')) && @unlink(Config::dir('run/ad-down'));
    }

    private const DOWN = 15;

    private static function to(): string
    {
        return Settings::get('ad_host') . ':' . Settings::get('ad_port');
    }
}
