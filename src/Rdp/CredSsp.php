<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk\Rdp;

use MuDesk\{Config, Secret, Text};

/** Network Level Authentication (MS-CSSP) over the TLS connection, using Kerberos or NTLM. */
final class CredSsp
{
    /**
     * CredSSP 2 to 4 (Windows 7 and Server 2008 R2 without the updates of May 2018) bind the TLS key itself, without a nonce:
     * someone in the middle taken for the server could have the client seal what it chose with the session's key, and use it
     * against the real server (CVE-2018-0886, an encryption oracle). Refused before the client's NTLM answer or its binding
     * goes, as Windows' own client does since then; 'credssp_unpatched' => true in config.php allows them (Windows'
     * "Vulnerable"). Before, they were taken whenever the server said so.
     */
    private static function refuseUnpatched(int $version): void
    {
        if ($version < 5 && Config::get('credssp_unpatched') !== true) {
            throw new ProtocolException("NLA: CredSSP version $version, without the CVE-2018-0886 update", 'credssp_unpatched');
        }
    }

    private const VERSION = 6;
    // The errorCode (NTSTATUS) of a server's TSRequest. The logon hours and the workstations are the account's
    // restrictions, as Kerberos says them; the last line, the server unable to check the password at all (no domain
    // controller, a broken trust, NTLM blocked, an authentication firewall, its clock): 'protocol', not counted against
    // the user (before, each was said as a wrong password, and Auth counted it)
    private const STATUS  = [
        0xC000006D => 'auth_failed', 0xC0000064 => 'auth_failed', 0xC000006A => 'auth_failed',
        0xC0000071 => 'password_expired', 0xC0000224 => 'password_expired', 0xC0000234 => 'account_locked',
        0xC0000072 => 'account_disabled', 0xC000006E => 'account_restricted', 0xC000015B => 'logon_not_granted',
        0xC0000193 => 'account_expired', 0xC000006F => 'account_restricted', 0xC0000070 => 'account_restricted',
        0xC000005E => 'protocol', 0xC000018C => 'protocol', 0xC000018D => 'protocol', 0xC0000192 => 'protocol',
        0xC0000413 => 'protocol', 0xC0000418 => 'protocol', 0xC0000133 => 'protocol',
    ];

    private static function request(int $version, ?string $token = null, ?string $auth = null, ?string $pubKey = null, ?string $nonce = null): string
    {
        return Der::seq(
            Der::ctx(0, Der::int($version)),
            $token === null ? '' : Der::ctx(1, Der::seq(Der::seq(Der::ctx(0, Der::octet($token))))),
            $auth === null ? '' : Der::ctx(2, Der::octet($auth)),
            $pubKey === null ? '' : Der::ctx(3, Der::octet($pubKey)),
            $nonce === null ? '' : Der::ctx(5, Der::octet($nonce)),
        );
    }

    /** @return array<int,string> fields of a TSRequest; throws on errorCode */
    private static function response(string $der): array
    {
        $f = Der::fields(Der::value($der));
        if (isset($f[4])) {
            $code = Der::toInt($f[4]) & 0xffffffff;
            throw new ProtocolException(sprintf('NLA error 0x%08X', $code), self::STATUS[$code] ?? 'auth_failed');
        }
        return $f;
    }

    private static function token(array $f): string
    {
        if (!isset($f[1])) {
            throw new ProtocolException('NLA: missing token', 'auth_failed');
        }
        // negoTokens: SEQUENCE OF SEQUENCE { [0] OCTET STRING }
        $item = Der::value(Der::value($f[1]));
        return Der::value(Der::fields($item)[0] ?? throw new ProtocolException('NLA: missing token', 'auth_failed'));
    }

    /**
     * Returns the server's Windows version from the NTLM challenge ([major, minor, build]) when it sends it. Without
     * $delegate the credentials are not sent: the server's answer to the NTLM authentication (its key, bound) already says
     * the user name and password are right, which is all a sign-in check needs (WindowsLogin). A null $domain: the one the
     * server belongs to, as its challenge says (NTLM then: Kerberos needs its name beforehand).
     */
    public static function authenticate(Transport $t, string $pubKey, string $user, ?string $domain, #[\SensitiveParameter] string|Secret $password, string $host,
                                        bool $delegate = true, bool $kerberos = true): ?array
    {
        $password = Secret::from($password);
        [self::$kerberos, self::$computer] = [false, ''];
        // Kerberos first (as Windows' Negotiate), when this server can get a ticket for TERMSRV/<host>; else NTLM. The
        // server refusing the ticket throws 'kerberos': the caller connects again and signs in with NTLM ($kerberos false)
        if ($kerberos && $domain !== null && ($krb = Kerberos::forService($user, $domain, $password, 'TERMSRV', $host)) !== null) {
            self::$kerberos = true;
            self::withKerberos($t, $krb, $pubKey, $user, $domain, $password, $delegate);
            return null;
        }
        $ntlm = new Ntlm($user, $domain, $password, 'TERMSRV/' . $host);
        $t->send(self::request(self::VERSION, $ntlm->negotiate()));

        $f       = self::response($t->recvDer());
        $version = self::version($f);
        self::refuseUnpatched($version);
        self::bindKey($t, $version, $ntlm->authenticate(self::token($f)), $pubKey, $ntlm->seal(...), $ntlm->unseal(...));
        self::$computer = $ntlm->computer;
        if (!$delegate) {
            return $ntlm->serverVersion;
        }

        $t->send(self::request($version, null, self::sealedCreds($ntlm->domain, $user, $password, $ntlm->seal(...))));
        return $ntlm->serverVersion;
    }

    /** The version both sides speak, as the server's first answer says. */
    private static function version(array $f): int
    {
        return min(self::VERSION, Der::toInt($f[0] ?? throw new ProtocolException('NLA: missing version', 'protocol')));
    }

    /**
     * The TLS certificate's public key bound to the sign-in (MS-CSSP 3.1.5): sent sealed by $seal with the sign-in's last
     * token, and the server's own proof of it, opened by $unseal, checked. Another one in between has other keys: 'mitm'.
     */
    private static function bindKey(Transport $t, int $version, ?string $token, string $pubKey, callable $seal, callable $unseal): void
    {
        $nonce   = $version >= 5 ? random_bytes(32) : null;
        $binding = $nonce === null ? $pubKey : hash('sha256', "CredSSP Client-To-Server Binding Hash\0" . $nonce . $pubKey, true);
        $t->send(self::request($version, $token, null, $seal($binding), $nonce));

        $f      = self::response($t->recvDer());
        $server = isset($f[3]) ? $unseal(Der::value($f[3])) : null;
        $expect = $nonce === null
            ? chr((ord($pubKey[0]) + 1) & 0xff) . substr($pubKey, 1)
            : hash('sha256', "CredSSP Server-To-Client Binding Hash\0" . $nonce . $pubKey, true);
        if ($server === null || !hash_equals($expect, $server)) {
            throw new ProtocolException('NLA: server key binding mismatch', 'mitm');
        }
    }

    /**
     * The credentials (TSCredentials with TSPasswordCreds, MS-CSSP 2.2.1.2) sealed by $seal: the password in the clear only
     * while they are made, its copies wiped (see Secret).
     */
    private static function sealedCreds(string $dom, string $name, Secret $password, callable $seal): string
    {
        $pw    = $password->reveal();
        $pw16  = Text::toUtf16($pw);
        Secret::wipe($pw);
        // DER built around it, its headers from the lengths: the password copied once, into $ts (before, each step of Der::
        // made another copy of it, left in memory)
        $n     = strlen($pw16);
        $last  = "\xA2" . Der::len(1 + strlen(Der::len($n)) + $n) . "\x04" . Der::len($n);   // [2] OCTET STRING: the password
        $first = Der::ctx(0, Der::octet(Text::toUtf16($dom))) . Der::ctx(1, Der::octet(Text::toUtf16($name)));
        $creds = strlen($first) + strlen($last) + $n;                                            // TSPasswordCreds' content
        $credsLen = 1 + strlen(Der::len($creds)) + $creds;                                       // ... as a SEQUENCE
        $inner = "\xA1" . Der::len(1 + strlen(Der::len($credsLen)) + $credsLen) . "\x04" . Der::len($credsLen) . "\x30" . Der::len($creds);
        $head  = Der::ctx(0, Der::int(1));
        $ts    = "\x30" . Der::len(strlen($head) + strlen($inner) + strlen($first) + strlen($last) + $n) . $head . $inner . $first . $last . $pw16;
        Secret::wipe($pw16);
        try {
            return $seal($ts);
        } finally {
            Secret::wipe($ts);
        }
    }

    /** Whether the last authenticate() signed in with Kerberos (it gives no Windows version, as NTLM's challenge does). */
    public static bool $kerberos = false;
    /** The name the computer of the last authenticate() gives itself in NTLM's challenge; '' with Kerberos. */
    public static string $computer = '';

    /**
     * CredSSP with Kerberos (MS-CSSP 3.1.5): the SPNEGO token with the AP-REP, the server's AP-REP (and mechListMIC) checked,
     * then the public key binding and the credentials sealed with GSS Wrap (the context's key), as with NTLM.
     */
    private static function withKerberos(Transport $t, Kerberos $krb, string $pubKey, string $user, string $domain, Secret $password,
                                         bool $delegate): void
    {
        // its tickets and keys overwritten once signed in, or once it failed (before, never: the user's ticket and the
        // context's keys stayed in this process's memory for the whole session)
        try {
            try {
                $t->send(self::request(self::VERSION, $krb->initToken('', Kerberos::SEQUENCED)));   // (its answer checked in order)
                $f       = self::response($t->recvDer());
                $version = self::version($f);
                $mic     = $krb->accept(self::token($f));
                if (!$krb->established()) {
                    throw new ProtocolException('NLA: no AP-REP from the server', 'kerberos');
                }
            } catch (ProtocolException $e) {
                // the server refused the ticket (an SPN that is another computer's, a DNS alias, its clock...) after the
                // KDC said the password is right: not the user's failure, NTLM instead (an account's own state, e.g.
                // locked, stays)
                throw in_array($e->key, ['auth_failed', 'closed', 'kerberos', 'kerberos_integrity', 'protocol'], true)
                    ? new ProtocolException('NLA: Kerberos refused by the server (' . $e->getMessage() . ')', 'kerberos') : $e;
            }
            self::refuseUnpatched($version);
            self::bindKey($t, $version, $mic, $pubKey, $krb->wrap(...), $krb->unwrap(...));
            if (!$delegate) {
                return;
            }
            if (str_contains($user, '@') && $domain === '') {   // (user@domain: the name as given, no domain)
                [$name, $dom] = [$user, ''];
            } else {
                [$name, $dom] = [$user, $domain];
            }
            $t->send(self::request($version, null, self::sealedCreds($dom, $name, $password, $krb->wrap(...))));
        } finally {
            $krb->forget();
        }
    }
}
