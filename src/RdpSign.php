<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/**
 * .rdp files signed as Windows' rdpsign signs them, so that Remote Desktop Connection names their publisher instead of
 * "Unknown publisher" (Windows' updates of April 2026 warn before every .rdp file, and louder for an unsigned one).
 *
 * The administrator gives a certificate and its private key (Settings 'rdg_sign': the key kept encrypted with the
 * server's key, never sent to the page). The signature covers the settings that decide where and how a client connects
 * (the computer, the gateway, the credentials' source, the redirections: SECURE, as rdpsign takes them), each line as it is
 * in the file, then the signscope line naming them, as UTF-16LE with a NUL at its end; a CMS (PKCS#7) signature of that,
 * detached, without signed attributes, with the certificate, after a header of three DWORDs (two of rdpsign's own and the
 * signature's length), in base64 on one line. A client that does not know signatures (before Remote Desktop Connection
 * 6.1, FreeRDP) skips those two lines; one that does refuses the file if any signed line was changed.
 */
final class RdpSign
{
    /** The settings rdpsign signs, as the lines start and as signscope names them, in its order. */
    private const SECURE = [
        ['full address:s:', 'Full Address'], ['alternate full address:s:', 'Alternate Full Address'], ['pcb:s:', 'PCB'],
        ['use redirection server name:i:', 'Use Redirection Server Name'], ['server port:i:', 'Server Port'],
        ['negotiate security layer:i:', 'Negotiate Security Layer'], ['enablecredsspsupport:i:', 'EnableCredSspSupport'],
        ['disableconnectionsharing:i:', 'DisableConnectionSharing'], ['autoreconnection enabled:i:', 'AutoReconnection Enabled'],
        ['gatewayhostname:s:', 'GatewayHostname'], ['gatewayusagemethod:i:', 'GatewayUsageMethod'],
        ['gatewayprofileusagemethod:i:', 'GatewayProfileUsageMethod'], ['gatewaycredentialssource:i:', 'GatewayCredentialsSource'],
        ['support url:s:', 'Support URL'], ['promptcredentialonce:i:', 'PromptCredentialOnce'],
        ['require pre-authentication:i:', 'Require pre-authentication'], ['pre-authentication server address:s:', 'Pre-authentication server address'],
        ['alternate shell:s:', 'Alternate Shell'], ['shell working directory:s:', 'Shell Working Directory'],
        ['remoteapplicationprogram:s:', 'RemoteApplicationProgram'], ['remoteapplicationexpandworkingdir:s:', 'RemoteApplicationExpandWorkingdir'],
        ['remoteapplicationmode:i:', 'RemoteApplicationMode'], ['remoteapplicationguid:s:', 'RemoteApplicationGuid'],
        ['remoteapplicationname:s:', 'RemoteApplicationName'], ['remoteapplicationicon:s:', 'RemoteApplicationIcon'],
        ['remoteapplicationfile:s:', 'RemoteApplicationFile'], ['remoteapplicationfileextensions:s:', 'RemoteApplicationFileExtensions'],
        ['remoteapplicationcmdline:s:', 'RemoteApplicationCmdLine'], ['remoteapplicationexpandcmdline:s:', 'RemoteApplicationExpandCmdLine'],
        ['prompt for credentials:i:', 'Prompt For Credentials'], ['authentication level:i:', 'Authentication Level'], ['audiomode:i:', 'AudioMode'],
        ['redirectdrives:i:', 'RedirectDrives'], ['redirectprinters:i:', 'RedirectPrinters'], ['redirectcomports:i:', 'RedirectCOMPorts'],
        ['redirectsmartcards:i:', 'RedirectSmartCards'], ['redirectposdevices:i:', 'RedirectPOSDevices'], ['redirectclipboard:i:', 'RedirectClipboard'],
        ['devicestoredirect:s:', 'DevicesToRedirect'], ['drivestoredirect:s:', 'DrivesToRedirect'], ['loadbalanceinfo:s:', 'LoadBalanceInfo'],
        ['redirectdirectx:i:', 'RedirectDirectX'], ['rdgiskdcproxy:i:', 'RDGIsKDCProxy'], ['kdcproxyname:s:', 'KDCProxyName'],
        ['eventloguploadaddress:s:', 'EventLogUploadAddress'],
    ];

    /**
     * The lines of an .rdp file ($lines, no line ends) signed with certificate $cert and private key $key (PEM): the same
     * lines (an alternate full address added when there is none, as rdpsign adds it; a signature already there left out),
     * then signscope and signature. Throws when the key cannot sign with that certificate.
     *
     * @param string[] $lines
     * @return string[]
     */
    public static function sign(array $lines, string $cert, #[\SensitiveParameter] string $key): array
    {
        $lines = array_values(array_filter($lines, static fn(string $l): bool => !str_starts_with($l, 'signscope:s:') && !str_starts_with($l, 'signature:s:')));
        $full  = $alt = null;
        foreach ($lines as $l) {
            str_starts_with($l, 'full address:s:') && $full = substr($l, 15);
            str_starts_with($l, 'alternate full address:s:') && $alt = substr($l, 25);
        }
        if ($full !== null && ($alt === null || $alt === '')) {
            $lines[] = 'alternate full address:s:' . $full;
        }
        [$scope, $message] = self::message($lines);
        $blob = self::cms($message, $cert, $key);
        return [...$lines, $scope, 'signature:s:' . base64_encode(pack('VVV', 0x00010001, 0x00000001, strlen($blob)) . $blob)];
    }

    /**
     * What is signed of $lines: [the signscope line, the bytes signed]. The signed lines in SECURE's order (each that a
     * setting's line starts with, all of them), then signscope, each ended by CRLF, then a NUL; all of it UTF-16LE.
     *
     * @param string[] $lines
     * @return array{0: string, 1: string}
     */
    public static function message(array $lines): array
    {
        $signed = $names = [];
        foreach (self::SECURE as [$prefix, $name]) {
            foreach ($lines as $l) {
                if (str_starts_with($l, $prefix)) {
                    $signed[] = $l;
                    $names[]  = $name;
                }
            }
        }
        $scope = 'signscope:s:' . implode(',', $names);
        return [$scope, Text::toUtf16(implode("\r\n", [...$signed, $scope]) . "\r\n\0")];
    }

    /**
     * The certificate given for signing, checked: ['cert' => PEM (with the chain given after it), 'key' => PEM, 'subject',
     * 'issuer', 'until' (its end, a time), 'sha1' (its thumbprint, as Windows shows it)], or why not: 'sign_cert_unreadable'
     * (no certificate, or a PKCS#12 file that does not open with that password: an old one, of RC2, OpenSSL 3 cannot open
     * either), 'sign_cert_key' (no key, or not the certificate's), 'sign_cert_expired', 'sign_cert_kind' (not RSA: the
     * clients before Windows 7 check RSA signatures only).
     *
     * @return array<string, mixed>|string
     */
    public static function load(string $data, #[\SensitiveParameter] string $password = ''): array|string
    {
        $cert = $key = null;
        $chain = '';
        if (str_contains($data, '-----BEGIN')) {
            preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $data, $certs);
            preg_match('/-----BEGIN (?:RSA |ENCRYPTED )?PRIVATE KEY-----.+?-----END (?:RSA |ENCRYPTED )?PRIVATE KEY-----/s', $data, $k);
            $cert  = $certs[0][0] ?? null;
            $chain = implode("\n", array_slice($certs[0], 1));
            $key   = $k[0] ?? null;
            // (an encrypted key's rounds counted before OpenSSL makes them: see roundsMax)
            if ($key !== null && str_contains($key, 'ENCRYPTED PRIVATE KEY')
                && self::roundsMax((string)base64_decode((string)preg_replace('/-----[^-]+-----|\s+/', '', $key))) > self::ITERATIONS_MAX) {
                return 'sign_cert_key';
            }
        } elseif ((self::macIterations($data) ?? 0) <= self::ITERATIONS_MAX && self::roundsMax($data) <= self::ITERATIONS_MAX && @openssl_pkcs12_read($data, $p12, $password)) {
            [$cert, $key] = [$p12['cert'] ?? null, $p12['pkey'] ?? null];
            $chain = implode("\n", (array)($p12['extracerts'] ?? []));
        }
        $x = $cert === null ? false : @openssl_x509_read($cert);
        if ($x === false) {
            return 'sign_cert_unreadable';
        }
        $pk = $key === null ? false : @openssl_pkey_get_private($key, $password);
        if ($pk === false || !@openssl_x509_check_private_key($x, $pk)) {
            return 'sign_cert_key';
        }
        if ((openssl_pkey_get_details($pk)['type'] ?? -1) !== OPENSSL_KEYTYPE_RSA) {
            return 'sign_cert_kind';
        }
        $info = openssl_x509_parse($x);
        if (!is_array($info) || (int)($info['validTo_time_t'] ?? 0) < time()) {
            return 'sign_cert_expired';
        }
        openssl_x509_export($x, $certPem);
        // (without a password: it is kept encrypted with the server's key; an empty OpenSSL configuration given, PHP for
        // Windows has none and could not write it)
        $cnf = (string)tempnam(Config::dir('tmp'), 'cnf');
        $ok  = openssl_pkey_export($pk, $keyPem, null, ['config' => $cnf]);
        @unlink($cnf);
        if (!$ok) {
            return 'sign_cert_key';
        }
        $name = static fn(array $n): string => (string)($n['CN'] ?? $n['O'] ?? '');
        return ['cert' => $certPem . ($chain !== '' ? "\n" . $chain : ''), 'key' => $keyPem, 'subject' => Text::cut($name((array)($info['subject'] ?? [])), 200),
            'issuer' => Text::cut($name((array)($info['issuer'] ?? [])), 200), 'until' => (int)$info['validTo_time_t'],
            'sha1' => strtoupper((string)openssl_x509_fingerprint($x, 'sha1'))];
    }

    /** Rounds of a PKCS#12 file's password check past which it is not opened (Windows and OpenSSL make 2,000 to 600,000). */
    private const ITERATIONS_MAX = 2000000;

    /**
     * The rounds a PKCS#12 file ($der) asks for its integrity check (its MacData's iterations; 1 when it does not say), null
     * when that cannot be read (not DER of that shape: OpenSSL then says what it is). OpenSSL makes them all before it can
     * refuse a wrong password: a file asking for 2^31 of them held a PHP for minutes.
     */
    public static function macIterations(string $der): ?int
    {
        $tlv = static function (string $s, int $at): ?array {   // [tag, start of the value, its length] of the element at $at
            if ($at + 2 > strlen($s)) {
                return null;
            }
            [$tag, $len, $p] = [ord($s[$at]), ord($s[$at + 1]), $at + 2];
            if ($len & 0x80) {
                $n = $len & 0x7F;
                if ($n < 1 || $n > 4 || $p + $n > strlen($s)) {
                    return null;                       // (an indefinite length, or too long: not read)
                }
                $len = (int)hexdec(bin2hex(substr($s, $p, $n)));
                $p  += $n;
            }
            return $p + $len <= strlen($s) ? [$tag, $p, $len] : null;
        };
        $pfx = $tlv($der, 0);
        if ($pfx === null || $pfx[0] !== 0x30) {
            return null;
        }
        $at = $pfx[1];
        for ($i = 0; $i < 2; $i++) {                  // version, authSafe
            $e = $tlv($der, $at);
            if ($e === null) {
                return null;
            }
            $at = $e[1] + $e[2];
        }
        $mac = $at < $pfx[1] + $pfx[2] ? $tlv($der, $at) : null;
        if ($mac === null || $mac[0] !== 0x30) {
            return $mac === null && $at === $pfx[1] + $pfx[2] ? 1 : null;
        }
        $at = $mac[1];
        for ($i = 0; $i < 2; $i++) {                  // mac (DigestInfo), macSalt
            $e = $tlv($der, $at);
            if ($e === null) {
                return null;
            }
            $at = $e[1] + $e[2];
        }
        if ($at >= $mac[1] + $mac[2]) {
            return 1;
        }
        $it = $tlv($der, $at);
        // (more than 4 bytes: past what any tool makes, and past what an int of PHP holds when it is 8)
        return $it !== null && $it[0] === 0x02 && $it[2] >= 1 && $it[2] <= 8 ? ($it[2] > 4 ? PHP_INT_MAX : (int)hexdec(bin2hex(substr($der, $it[1], $it[2])))) : null;
    }

    /**
     * The most rounds any password-based encryption in DER $der asks for, 0 when none: the parameters of PBKDF2 and of
     * PKCS#12's own encryption are a SEQUENCE of a salt (OCTET STRING) and a count (INTEGER), looked for in every element,
     * also inside OCTET STRINGs that hold DER whole (a PKCS#12 file's contents, its bags). OpenSSL makes them all before it can
     * refuse a wrong password, and no time limit of PHP stops it: a key in PEM, or a PKCS#12 file's key, asking for 2^31 of
     * them held a PHP for good (its file's integrity check, see macIterations, was the only one counted).
     */
    public static function roundsMax(string $der): int
    {
        $max  = 0;
        $seen = 0;
        $tlv  = static function (string $s, int $at, int $to): ?array {   // [tag, start of the value, its length], within $to
            if ($at + 2 > $to) {
                return null;
            }
            [$tag, $len, $p] = [ord($s[$at]), ord($s[$at + 1]), $at + 2];
            if ($len & 0x80) {
                $n = $len & 0x7F;
                if ($n < 1 || $n > 4 || $p + $n > $to) {
                    return null;
                }
                $len = (int)hexdec(bin2hex(substr($s, $p, $n)));
                $p  += $n;
            }
            return $p + $len <= $to ? [$tag, $p, $len] : null;
        };
        $whole = static function (string $s, int $from, int $to) use ($tlv): bool {   // elements that end exactly at $to
            for ($at = $from, $n = 0; $at < $to && $n < 4096; $n++) {
                $e = $tlv($s, $at, $to);
                if ($e === null) {
                    return false;
                }
                $at = $e[1] + $e[2];
            }
            return $at === $to;
        };
        $walk = static function (string $s, int $from, int $to, int $depth) use (&$walk, $tlv, $whole, &$max, &$seen): void {
            for ($at = $from; $at < $to && $seen++ < 20000;) {
                $e = $tlv($s, $at, $to);
                if ($e === null) {
                    return;
                }
                [$tag, $p, $len] = $e;
                if ($tag === 0x30 && ($a = $tlv($s, $p, $p + $len)) !== null && $a[0] === 0x04 && ($b = $tlv($s, $a[1] + $a[2], $p + $len)) !== null
                    && $b[0] === 0x02 && $b[2] >= 1) {
                    $max = max($max, $b[2] > 4 ? PHP_INT_MAX : (int)hexdec(bin2hex(substr($s, $b[1], $b[2]))));
                }
                if ($depth < 24 && (($tag & 0x20) || ($tag === 0x04 && $len >= 2 && $whole($s, $p, $p + $len)))) {
                    $walk($s, $p, $p + $len, $depth + 1);
                }
                $at = $p + $len;
            }
        };
        $walk($der, 0, strlen($der), 0);
        return $max;
    }

    /**
     * $lines signed with the administrator's certificate (Settings 'rdg_sign'), when there is one still valid whose key
     * opens; else as they are.
     *
     * @param string[] $lines
     * @return string[]
     */
    public static function withSettings(array $lines): array
    {
        $c   = Settings::get('rdg_sign');
        $key = is_array($c) && (int)($c['until'] ?? 0) > time() ? Crypto::decrypt(Crypto::appKey(), (string)($c['key'] ?? ''), 'rdg-sign') : null;
        return $key === null ? $lines : self::sign($lines, (string)$c['cert'], $key);
    }

    /** A CMS signature (DER) of $message: detached, binary, no signed attributes, the signer's certificate (and chain) in it. */
    private static function cms(string $message, string $cert, #[\SensitiveParameter] string $key): string
    {
        // (PHP signs files only: the message, which is no secret, and the signature, in this account's own folder for a moment)
        $dir = Config::dir('run');
        $in  = $dir . '/sign-' . bin2hex(random_bytes(8));
        $out = "$in.p7";
        $old = umask(0077);
        try {
            file_put_contents($in, $message);
            $certs = [];
            preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $cert, $certs);
            $extra = count($certs[0]) > 1 ? "$in.chain" : null;
            $extra !== null && file_put_contents($extra, implode("\n", array_slice($certs[0], 1)));
            $ok = @openssl_cms_sign($in, $out, $certs[0][0] ?? $cert, $key, null, OPENSSL_CMS_DETACHED | OPENSSL_CMS_BINARY | OPENSSL_CMS_NOATTR,
                OPENSSL_ENCODING_DER, $extra);
            $der = $ok ? (string)@file_get_contents($out) : '';
        } finally {
            umask($old);
            foreach ([$in, $out, "$in.chain"] as $f) {
                is_file($f) && @unlink($f);
            }
        }
        if ($der === '') {
            throw new \RuntimeException('rdpsign: not signed (' . (openssl_error_string() ?: 'openssl') . ')');
        }
        return $der;
    }
}
