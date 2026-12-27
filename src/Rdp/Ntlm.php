<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk\Rdp;

use MuDesk\{Secret, Text};

/** NTLMv2 client with session security (MS-NLMP), as used inside CredSSP. */
final class Ntlm
{
    private const FLAGS = 0xE2088235; // 56|KEY_EXCH|128|VERSION|ESS|ALWAYS_SIGN|NTLM|SEAL|SIGN|REQUEST_TARGET|UNICODE
    private const REQUIRED = 0x20080030; // 128|ESS|SEAL|SIGN (see authenticate())
    private const KEY_EXCH = 0x40000000;
    /**
     * NTLMSSP_NEGOTIATE_TARGET_INFO: echoed in the AUTHENTICATE message when the challenge has it, as Windows' own clients do.
     * Windows 7 and Server 2008 R2 as first released (build 7600) refuse an NTLMv2 answer without it (a TLS "access denied",
     * whatever the password): NLA with them failed. Later Windows take it either way.
     */
    private const TARGET_INFO = 0x00800000;
    private const VERSION  = "\x06\x01\xb1\x1d\x00\x00\x00\x0f";

    private string $negotiateMsg = '';
    private int $flags = self::FLAGS;
    private string $sendSign = '';
    private string $recvSign = '';
    private ?Rc4 $sendSeal = null;
    private ?Rc4 $recvSeal = null;
    private int $sendSeq = 0;
    private int $recvSeq = 0;
    public string $sessionBaseKey = '';
    /** Server's Windows version from the challenge ([major, minor, build]), when the server sends it */
    public ?array $serverVersion = null;
    /** The server's own (NetBIOS) name from the challenge, as it came; '' when it says none */
    public string $computer = '';
    public string $exportedKey = '';

    /** MD5 of the channel bindings (RFC 5929 tls-server-end-point) when NTLM goes over TLS to an HTTP server; '' for none */
    public string $bindings = '';

    /** The password, sealed for as long as this is held (see Secret): in the clear only while the response is made. */
    private Secret $password;

    /** $domain: ".", the server's own accounts; null, those of the domain it belongs to (each name taken from its challenge). */
    public function __construct(private string $user, public ?string $domain, #[\SensitiveParameter] string|Secret $password, private string $spn = '')
    {
        $this->password = Secret::from($password);
    }

    public function negotiate(): string
    {
        return $this->negotiateMsg = "NTLMSSP\0" . pack('VV', 1, self::FLAGS) . str_repeat("\0", 16) . self::VERSION;
    }

    private static function field(string $msg, int $off): string
    {
        $f = unpack('vlen/vmax/Voff', $msg, $off);
        return substr($msg, $f['off'], $f['len']);
    }

    private static function avPairs(string $info): array
    {
        $r     = new Reader($info);
        $pairs = [];
        while ($r->left() >= 4) {
            $id = $r->u16();
            $v  = $r->bytes($r->u16());
            if ($id === 0) {
                break;
            }
            $pairs[] = [$id, $v];
        }
        return $pairs;
    }

    /**
     * Builds the AUTHENTICATE message. $test allows fixed values (time, client challenge, session key) for spec test vectors.
     */
    public function authenticate(string $challengeMsg, array $test = []): string
    {
        if (strlen($challengeMsg) < 48 || !str_starts_with($challengeMsg, "NTLMSSP\0") || unpack('V', $challengeMsg, 8)[1] !== 2) {
            throw new ProtocolException('Invalid NTLM challenge', 'auth');
        }
        $this->flags     = (self::FLAGS | self::TARGET_INFO) & unpack('V', $challengeMsg, 20)[1];
        // what Windows' own client requires: 128-bit keys, extended session security, signing and sealing. Before, a server
        // (or someone in between) could leave them out: the sealing key cut to 5 bytes
        if (($this->flags & self::REQUIRED) !== self::REQUIRED) {
            throw new ProtocolException('NTLM: the server does not offer 128-bit keys, extended session security, signing and sealing', 'auth');
        }
        if ($this->flags & 0x02000000 && strlen($challengeMsg) >= 56) { // NTLMSSP_NEGOTIATE_VERSION: product version at offset 48
            $this->serverVersion = [ord($challengeMsg[48]), ord($challengeMsg[49]), unpack('v', $challengeMsg, 50)[1]];
        }
        $serverChallenge = substr($challengeMsg, 24, 8);
        $pairs           = self::avPairs(self::field($challengeMsg, 40));

        $timestamp = null;
        $named     = match ($this->domain) { '.' => 1, null => 2, default => 0 };     // its NetBIOS name, or its domain's
        foreach ($pairs as [$id, $v]) {
            if ($id === 1) {
                $this->computer = $v;
            }
            if ($id === 7) {
                $timestamp = $v;
            } elseif ($id === $named) {
                $this->domain = Text::fromUtf16($v);
            }
        }
        $this->domain ??= '';
        // the MIC announced when the challenge has a timestamp (MS-NLMP 3.1.5.1.2); the channel bindings and the target name
        // whatever it has (before, only with a timestamp: a server leaving it out got an answer bound neither to its
        // certificate nor to its name, easier to relay to a service that checks them only when the client sends them)
        $useMic = $timestamp !== null;
        $pairs  = array_values(array_filter($pairs, static fn($p) => !in_array($p[0], [6, 9, 10], true)));
        if ($useMic) {
            $pairs[] = [6, pack('V', 2)];
        }
        if ($useMic || strlen($this->bindings) === 16) {
            $pairs[] = [10, strlen($this->bindings) === 16 ? $this->bindings : str_repeat("\0", 16)];   // (see Gateway::bindings)
        }
        if ($this->spn !== '') {
            $pairs[] = [9, Text::toUtf16($this->spn)];
        }
        $info = '';
        foreach ($pairs as [$id, $v]) {
            $info .= pack('vv', $id, strlen($v)) . $v;
        }
        $info .= "\0\0\0\0";

        $time       = $test['time'] ?? $timestamp ?? pack('P', (time() + 11644473600) * 10000000);
        $clientChal = $test['client'] ?? random_bytes(8);
        $pw         = $this->password->reveal();
        $pw16       = Text::toUtf16($pw);
        $ntHash     = hash('md4', $pw16, true);
        $ntowf      = hash_hmac('md5', Text::toUtf16(Text::upper($this->user)) . Text::toUtf16($this->domain), $ntHash, true);
        Secret::wipe($pw);
        Secret::wipe($pw16);
        Secret::wipe($ntHash);
        $temp       = "\x01\x01" . str_repeat("\0", 6) . $time . $clientChal . "\0\0\0\0" . $info . "\0\0\0\0";
        $proof      = hash_hmac('md5', $serverChallenge . $temp, $ntowf, true);
        $nt         = $proof . $temp;
        $lm         = $useMic ? str_repeat("\0", 24) : hash_hmac('md5', $serverChallenge . $clientChal, $ntowf, true) . $clientChal;

        $this->sessionBaseKey = hash_hmac('md5', $proof, $ntowf, true);
        Secret::wipe($ntowf);
        $encKey               = '';
        $this->exportedKey    = $this->sessionBaseKey;
        if ($this->flags & self::KEY_EXCH) {
            $this->exportedKey = $test['key'] ?? random_bytes(16);
            $encKey            = (new Rc4($this->sessionBaseKey))->crypt($this->exportedKey);
        }

        $domain  = Text::toUtf16($this->domain);
        $user    = Text::toUtf16($this->user);
        $ws      = '';
        $payload = '';
        $off     = 88;
        $fields  = '';
        foreach ([$lm, $nt, $domain, $user, $ws, $encKey] as $v) {
            $fields  .= pack('vvV', strlen($v), strlen($v), $off + strlen($payload));
            $payload .= $v;
        }
        $msg = "NTLMSSP\0" . pack('V', 3) . $fields . pack('V', $this->flags) . self::VERSION . str_repeat("\0", 16) . $payload;
        if ($useMic) {
            $mic = hash_hmac('md5', $this->negotiateMsg . $challengeMsg . $msg, $this->exportedKey, true);
            $msg = substr_replace($msg, $mic, 72, 16);
        }

        $k              = $this->exportedKey;
        $this->sendSign = md5($k . "session key to client-to-server signing key magic constant\0", true);
        $this->recvSign = md5($k . "session key to server-to-client signing key magic constant\0", true);
        // SEALKEY (MS-NLMP 3.4.5.3) with NEGOTIATE_128, required (see authenticate()): the whole key
        $this->sendSeal = new Rc4(md5($k . "session key to client-to-server sealing key magic constant\0", true));
        $this->recvSeal = new Rc4(md5($k . "session key to server-to-client sealing key magic constant\0", true));
        return $msg;
    }

    /** GSS_WrapEx: 16-byte signature followed by the encrypted message. */
    public function seal(string $msg): string
    {
        $enc = $this->sendSeal->crypt($msg);
        $seq = pack('V', $this->sendSeq++);
        $mac = hash_init('md5', HASH_HMAC, $this->sendSign);   // (no copy of the message: it may hold the password, see CredSsp)
        hash_update($mac, $seq);
        hash_update($mac, $msg);
        $sum = substr(hash_final($mac, true), 0, 8);
        if ($this->flags & self::KEY_EXCH) {
            $sum = $this->sendSeal->crypt($sum);
        }
        return pack('V', 1) . $sum . $seq . $enc;
    }

    /**
     * GSS_GetMICEx (MS-NLMP 3.4.4): the 16-byte signature of $msg, which is not encrypted (DCE/RPC's packet integrity). The
     * sealing key's RC4 stream is the one Seal uses: signing and sealing go on from each other.
     */
    public function sign(string $msg): string
    {
        $seq = pack('V', $this->sendSeq++);
        $sum = substr(hash_hmac('md5', $seq . $msg, $this->sendSign, true), 0, 8);
        if ($this->flags & self::KEY_EXCH) {
            $sum = $this->sendSeal->crypt($sum);
        }
        return pack('V', 1) . $sum . $seq;
    }

    /** Whether $signature is the server's for $msg (GSS_VerifyMICEx), its sequence number the next one. */
    public function verify(string $msg, string $signature): bool
    {
        $seq = pack('V', $this->recvSeq++);
        $sum = substr(hash_hmac('md5', $seq . $msg, $this->recvSign, true), 0, 8);
        if ($this->flags & self::KEY_EXCH) {
            $sum = $this->recvSeal->crypt($sum);
        }
        return strlen($signature) === 16 && hash_equals(substr($signature, 4, 8), $sum) && substr($signature, 12, 4) === $seq;
    }

    public function unseal(string $data): ?string
    {
        if (strlen($data) < 16) {
            return null;
        }
        $msg = $this->recvSeal->crypt(substr($data, 16));
        $seq = pack('V', $this->recvSeq++);
        $sum = substr(hash_hmac('md5', $seq . $msg, $this->recvSign, true), 0, 8);
        if ($this->flags & self::KEY_EXCH) {
            $sum = $this->recvSeal->crypt($sum);
        }
        return hash_equals(substr($data, 4, 8), $sum) && substr($data, 12, 4) === $seq ? $msg : null;
    }
}
