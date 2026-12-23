<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk\Rdp;

use MuDesk\{Audit, Files, Settings, Text};

/**
 * Device redirection (MS-RDPEFS / MS-RDPEPC):
 *  - drive: the user's shared folder appears as the "MuDesk" drive in the remote session;
 *  - a folder of this computer, chosen in the browser while the session runs (with the shared folder's option): another drive,
 *    whose requests the browser answers (localdrive.js) and the gateway only passes on, keeping the files read, written,
 *    deleted and renamed for the audit;
 *  - printer: the "MuDeskPDF" printer (driver "Microsoft Print To PDF"); each job is offered to the browser to print or download.
 */
final class Rdpdr implements Channel
{
    use Counted;                                  // (its entries made and audit lines against the session's limits)

    private const OK = 0;
    private const NO_MORE_FILES = 0x80000006;
    private const UNSUCCESSFUL = 0xC0000001;
    private const INVALID_PARAMETER = 0xC000000D;
    private const NO_SUCH_DEVICE = 0xC000000E;
    private const NO_SUCH_FILE = 0xC000000F;
    private const ACCESS_DENIED = 0xC0000022;
    private const OBJECT_NAME_INVALID = 0xC0000033;
    private const COLLISION = 0xC0000035;
    private const PATH_NOT_FOUND = 0xC000003A;
    private const DISK_FULL = 0xC000007F;
    private const IS_DIRECTORY = 0xC00000BA;
    private const NOT_SUPPORTED = 0xC00000BB;
    private const NOT_EMPTY = 0xC0000101;
    private const NOT_DIRECTORY = 0xC0000103;
    private const DRIVE = 1;
    private const PRINTER = 2;
    private const LOCAL = 3;
    /** Requests to this computer's folder the browser may owe at once (each answered, or the session's devices stall) */
    private const LOCAL_WAIT_MAX = 4096;
    private const PRINT_DRIVER = 'Microsoft Print To PDF';
    private const PRINT_MAX = 200 * 1048576;   // all the print jobs of a session together (kept until it ends; in the quota too)
    /** Quota taken from the user's counter at a time (shared with the other sessions and the file manager: a lock at every write was slow) */
    private const BATCH = 8 * 1048576;
    /** With no quota: what a file may not grow into of the disk's free space (the gateway's own data, its logs, the system) */
    private const DISK_RESERVE = 256 * 1048576;
    /** @var array{0: float, 1: int}|null with no quota: when the disk's free space was looked at, and what is left of it since */
    private ?array $free = null;

    private string $root;
    /** @var array{0: float, 1: int}|null when the folder's bytes were counted, and how many (volumeInfo()) */
    private ?array $usage = null;
    private array $handles = [];
    private int $nextId = 1;
    /** @var array{drive_made: int, drive_lines: int} files and folders created by this session, and its audit lines (see Counted) */
    private array $count = ['drive_made' => 0, 'drive_lines' => 0];
    private const MAX_HANDLES = 1024, MAX_STREAMS = 64, MAX_CREATED = 20000, MAX_AUDIT = 2000;
    private const AHEAD_MAX = ['drive_made' => self::MAX_CREATED, 'drive_lines' => self::MAX_AUDIT];   // (the line past it says so)
    private const TOO_MANY_FILES = 0xC000011F;    // STATUS_TOO_MANY_OPENED_FILES
    /** @var array<int, true> the devices the server took (Device Reply with STATUS_SUCCESS), by DeviceId */
    private array $accepted = [];
    private int $minor = 0x000C;             // the protocol's minor version in use: ours (1.12), or the server's when older
    private int $quota;                  // bytes this session took in advance and may still write (PHP_INT_MAX: no quota)
    /** @var array<string, int> each file open made smaller => the bytes that gave back, which it may take again until closed (shrink()) */
    private array $rooms = [];
    /** @var array{int, int} the most that was counted as one of those was made smaller, above the quota (Files::level()) */
    private array $level = [0, 0];
    /** @var resource|null that level kept for the user's other sessions (Files::keepLevel()) */
    private $levelLock = null;
    private int $device = self::DRIVE;
    private array $jobs = [];
    private int $jobNo = 0;
    private int $listed = 0;                 // names of the folder listings kept (all handles)
    private const LIST_MAX = 200000;
    private const MATCH_STEPS = 2000000;     // steps of one listing's pattern of several * (or 100 a name): about 1 s
    private const WILD_MAX = 32;             // its groups of > and its ", past which one of a single * takes those steps too
    private const JOBS_MAX = 500;            // print jobs of a session (each one a file)
    private int $printed = 0;            // bytes of all the print jobs of the session
    /** @var array{name:string, readonly:bool}|null this computer's folder, shared from the browser */
    private ?array $local = null;
    private bool $listSent = false;      // the devices were announced: another one is announced on its own
    /**
     * @var array<int, array{m:int, f:int, p:?string, r:int, x:mixed}> its requests the browser has not answered: completion id =>
     * major, file id, path (a create's, a rename's), the number it went to the browser with, what the audit takes if it is done
     */
    private array $localWaiting = [];
    /** @var array<int, int> its change notifications, never answered (as the shared folder's): completion id => file id */
    private array $localNotify = [];
    /** @var array<int, array{path:string, read:int, written:int, created:bool, overwritten:bool, delete:bool}> its files open, for the audit */
    private array $localFiles = [];
    /** @var array<int, array{class:int, entries:list<string>, i:int, bytes:int}> its folders' listings the browser gave, by FileId */
    private array $localLists = [];
    private int $localListed = 0;        // names of those listings kept (all of them: LIST_MAX at most)
    private int $localListBytes = 0;     // ... and their bytes (LIST_BYTES_MAX at most)
    private const LIST_BYTES_MAX = 32 * 1048576;
    /** A path kept for the audit (bytes of UTF-16): it cuts them to 512 characters; a server's 64 KB paths held hundreds of MB */
    private const LOCAL_PATH_MAX = 2048;
    /**
     * A server's path or pattern (bytes of UTF-16): at most 32,767 characters, Windows' longest path; one longer, or of an odd
     * length, is refused before it is read (a 256 KB path took 27 s of CPU to check)
     */
    private const PATH_MAX = 65534;
    /** Each request to the browser numbered (in this process: also across the connections made again); its answer must say it */
    private static int $localNo = 0;

    /**
     * Windows shows the shared folder as "<drive name> on <client name>" ("en" in Spanish, its own word): "Carpeta compartida
     * en MuDesk" (before: "MuDesk en MUDESK"). The client name is also Windows' CLIENTNAME and is said with the printer.
     */
    public const CLIENT_NAME = 'MuDesk';

    /** Access that changes a file or folder (MS-SMB2 2.2.13.1): write, append, extended attributes, attributes, delete,
     *  security, owner, all, generic write; refused to a folder read only for the remote computer (see way()) */
    private const CHANGE_ACCESS = 0x2 | 0x4 | 0x10 | 0x100 | 0x10000 | 0x40000 | 0x80000 | 0x10000000 | 0x40000000;

    /**
     * $driveName: the shared folder's name in the session, in the user's language (8-bit text: accents are left out).
     * $filesDir: which way the connection's files may go (Connections::DIRECTIONS): only to the remote computer, its folders
     * (this server's and the browser's) are read only for it; only from it, write only (no file read). See way().
     * $folder: whether a folder of this computer may be shared from the browser (null: as the shared folder, $drive).
     */
    public function __construct(private Client $c, private string $uid, private bool $drive, private bool $printer, private string $printDir,
                                private string $sid = '', private string $conn = '', private string $driveName = 'Carpeta compartida',
                                private string $filesDir = 'both', private ?bool $folder = null)
    {
        $this->folder  ??= $drive;
        $this->driveName = trim((string)preg_replace('/[^\x20-\x7E]+/', '', $driveName)) ?: 'MuDesk';
        $this->root  = Files::root($uid);
        $this->quota = Files::quotaLeft($uid) === PHP_INT_MAX ? PHP_INT_MAX : 0;
    }

    /** Gives back the quota taken in advance beyond $keep bytes (all of it when the session ends). */
    public function release(int $keep = 0): void
    {
        if ($this->quota !== PHP_INT_MAX && $this->quota > $keep) {
            Files::charge($this->uid, $keep - $this->quota);
            $this->quota = $keep;
        }
    }

    public function name(): string
    {
        return 'rdpdr';
    }

    private function send(int $packet, string $data): void
    {
        $this->c->sendChannel('rdpdr', pack('vv', 0x4472, $packet) . $data);
    }

    public function onData(string $data): void
    {
        if (!str_starts_with($data, "\x72\x44")) {
            return;
        }
        $r      = new Reader($data);
        $r->pos = 2;
        $id     = $r->u16();
        if ($id !== 0x4952) {
            $this->c->trace?->log('rdpdr', ['msg' => [0x496E => 'serverAnnounce', 0x5350 => 'serverCapabilities', 0x4343 => 'clientIdConfirm',
                0x554C => 'userLoggedOn', 0x6472 => 'deviceReply'][$id] ?? sprintf('0x%04x', $id), 'data' => Trace::hex(substr($data, 4), 64)]);
        }
        switch ($id) {
            case 0x496E: // server announce
                $this->restart();
                $this->drive   = $this->drive && !in_array('drive', $this->c->denied, true);       // (forbidden by the
                $this->folder  = $this->folder && !in_array('drive', $this->c->denied, true);      // gateway's policy)
                $this->printer = $this->printer && !in_array('printer', $this->c->denied, true);
                // answered in the server's version when it is older than ours (1.10: Windows XP, Server 2003), with an id
                // the client makes up there: such a server gives none of its own (0xFFFFFFFF) and confirms only one the
                // client made. Before, 1.12 and their 0xFFFFFFFF: never confirmed, no device announced, no shared drive
                $r->skip(2);
                $this->minor = min(0x000C, $r->u16());
                $clientId = $r->u32();
                $clientId = $this->minor < 0x000C ? random_int(1, 0x7FFF) : $clientId;
                $this->send(0x4343, pack('vvV', 1, $this->minor, $clientId));
                $name = Text::toUtf16(self::CLIENT_NAME) . "\0\0";
                $this->send(0x434E, pack('VVV', 1, 0, strlen($name)) . $name);
                break;
            case 0x5350: // server capabilities
                $this->send(0x4350, pack('vv', $this->printer ? 3 : 2, 0)
                    . pack('vvVVVvvVVVVVV', 1, 44, 2, 0, 0, 1, $this->minor, 0xFFFF, 0, 0x7, 0, 0, 0)
                    . ($this->printer ? pack('vvV', 2, 8, 1) : '')        // printer capability, version 1
                    . pack('vvV', 4, 8, 2));
                break;
            case 0x4343: // client id confirm
                $this->announce();
                break;
            case 0x554C: // user logged on
                $this->announce();
                break;
            case 0x6472: // device reply: DeviceId, ResultCode (the device taken only with STATUS_SUCCESS)
                if (strlen($data) >= 12 && unpack('V', $data, 8)[1] === 0) {
                    $this->accepted[unpack('V', $data, 4)[1]] = true;
                }
                break;
            case 0x4952: // I/O request
                if (strlen($data) >= 24 && unpack('V', $data, 4)[1] === self::LOCAL) {
                    $this->localIo($data);
                } else {
                    $this->io($r);
                }
                break;
        }
    }

    /**
     * The devices the server has not taken yet: at Client ID Confirm, and again at User Logged On (one refused before the
     * logon, or not answered, is announced again). Before, any Device Reply, an error too, kept every device from being
     * announced again: no shared folder in the session.
     */
    private function announce(): void
    {
        $list = [];
        if ($this->drive && !isset($this->accepted[self::DRIVE])) {
            $label  = $this->driveName . "\0";   // drive name: 8-bit text (Windows showed the UTF-16 name as "M")
            $list[] = pack('VV', 0x08, self::DRIVE) . str_pad('MUDESK', 8, "\0") . pack('V', strlen($label)) . $label;
        }
        if ($this->printer && !isset($this->accepted[self::PRINTER])) {
            $driver = Text::toUtf16(self::PRINT_DRIVER) . "\0\0";
            $name   = Text::toUtf16('MuDeskPDF') . "\0\0";
            $data   = pack('VVVVVV', 0, 0, 0, strlen($driver), strlen($name), 0) . $driver . $name;
            $list[] = pack('VV', 0x04, self::PRINTER) . str_pad('PRN2', 8, "\0") . pack('V', strlen($data)) . $data;
        }
        if ($this->folder && $this->local !== null && !isset($this->accepted[self::LOCAL])) {
            $list[] = $this->localEntry();
        }
        if ($list) {
            $this->send(0x4441, pack('V', count($list)) . implode('', $list));
        }
        $this->listSent = true;                    // (nothing to announce yet too: a folder of this computer shared later goes on its own)
    }

    /**
     * The shared folder's files the server still has open, closed and audited as when it closes them: when the channel starts
     * again, and by rdp.php when the session ends or its connection is made again (a guest joining, a broker's late
     * redirection). Before, only the channel starting again did: a file read or written and never closed by the server left
     * no line in the audit.
     */
    public function closeAll(): void
    {
        foreach ($this->handles as &$h) {
            $this->shut($h);
            $this->closed($h);
        }
        unset($h);
        [$this->handles, $this->listed, $this->rooms] = [[], 0, []];
        $this->settled();
    }

    /**
     * A Server Announce again on the same connection (Windows does so when it moves from its sign-in screen to the user's
     * session that was left open): the channel starts again, its devices to be announced again, the files the server had
     * open gone (audited as when closed). Before, nothing was announced again (no shared folder in the session), and the
     * old files still counted in the limits.
     */
    private function restart(): void
    {
        $this->closeAll();
        foreach ($this->localFiles as $f) {
            $this->localAudit($f);
        }
        [$this->accepted, $this->listSent] = [[], false];
        [$this->localWaiting, $this->localNotify, $this->localFiles, $this->localLists, $this->localListed, $this->localListBytes] = [[], [], [], [], 0, 0];
    }

    // ------------------------------------------------------------ this computer's folder (answered by the browser)

    /** Its DEVICE_ANNOUNCE: a drive named as the folder ("<name> on MuDesk" in Windows), 8-bit text as the shared folder's. */
    private function localEntry(): string
    {
        $label = $this->local['name'] . "\0";
        return pack('VV', 0x08, self::LOCAL) . str_pad('LOCAL', 8, "\0") . pack('V', strlen($label)) . $label;
    }

    /**
     * A folder of this computer chosen in the browser (its name; read only where the browser cannot write it): announced
     * now, or with the devices when the server asks for them. Only where one may be shared ($folder, and the gateway's
     * policy that allows drives); one at a time, a new one in place of the one before. Returns whether it was taken.
     */
    public function addLocal(string $name, bool $readonly): bool
    {
        if (!$this->folder || in_array('drive', $this->c->denied, true)) {
            return false;
        }
        $this->removeLocal();
        $readonly    = $readonly || $this->filesDir === 'to_remote';   // (files only to the remote computer: nothing written here)
        $name        = trim((string)preg_replace('/[^\x20-\x7E]+/', '', $name)) ?: 'Folder';
        $this->local = ['name' => substr($name, 0, 64), 'readonly' => $readonly];
        $this->audit('local_folder_shared', ['folder' => $this->local['name'], 'read_only' => $readonly]);
        if ($this->listSent) {
            $this->send(0x4441, pack('V', 1) . $this->localEntry());
        }
        return true;
    }

    /**
     * The folder no longer shared (or another one in its place): what it owed answered, then the drive removed. With
     * $connected false (the session ended, or its connection is made again), only its files still open audited: the browser
     * saves what they wrote all the same.
     */
    public function removeLocal(bool $connected = true): void
    {
        if ($this->local === null) {
            return;
        }
        if ($connected) {
            foreach ($this->localWaiting + array_fill_keys(array_keys($this->localNotify), ['m' => 0x0C]) as $cid => $w) {
                $this->send(0x4943, pack('VVV', self::LOCAL, $cid, self::NO_SUCH_DEVICE) . (in_array($w['m'], [0x03, 0x05, 0x0A], true) ? pack('V', 0) : pack('VC', 0, 0)));
            }
        }
        foreach ($this->localFiles as $f) {
            $this->localAudit($f);
        }
        if ($connected && $this->listSent) {
            $this->send(0x444D, pack('VV', 1, self::LOCAL));    // DEVICELIST_REMOVE
        }
        $this->audit('local_folder_unshared', ['folder' => $this->local['name']]);
        [$this->local, $this->localWaiting, $this->localNotify, $this->localFiles, $this->localLists, $this->localListed, $this->localListBytes] = [null, [], [], [], [], 0, 0];
        unset($this->accepted[self::LOCAL]);
    }

    /**
     * A request to the folder: passed to the browser (F_DRIVE: u32 its number, then the request from its DeviceId on), what
     * the audit needs kept. A change notification is left waiting here, as for the shared folder.
     */
    private function localIo(string $data): void
    {
        ['f' => $fileId, 'c' => $cid, 'm' => $major, 'n' => $minor] = unpack('Vf/Vc/Vm/Vn', $data, 8);
        $this->c->trace?->count(sprintf('rdpdr:local:irp%02x.%x', $major, $minor), strlen($data) - 24);
        $this->device = self::LOCAL;
        if ($this->local === null) {
            $this->reply($cid, self::NO_SUCH_DEVICE, str_repeat("\0", 5));
            return;
        }
        if ($major === 0x0C && $minor === 0x02) {
            // a change notification: never answered, as for the shared folder (the browser could not say when a folder
            // changes); kept only to be answered if the folder goes, forgotten when its file closes, and not counted with
            // the requests the browser owes (a program watching thousands of folders stopped the drive)
            if (count($this->localNotify) < self::LOCAL_WAIT_MAX) {
                $this->localNotify[$cid] = $fileId;
            }
            return;
        }
        if (count($this->localWaiting) >= self::LOCAL_WAIT_MAX) {
            $this->reply($cid, self::TOO_MANY_FILES, str_repeat("\0", 5));
            return;
        }
        // the way the connection's files may go, here (not left to the browser): its existence is the browser's, not known
        if ($this->way($major, strlen($data) >= 56 ? unpack('Va/x16/Vd/Vo', $data, 24) : null, null,
                $major === 0x06 && strlen($data) >= 28 ? unpack('V', $data, 24)[1] : 0, $this->local['name'], $cid)) {
            return;
        }
        $path = $extra = null;
        if ($major === 0x00 && strlen($data) >= 56) {       // create: its path, for the audit; deleted when closed (option)
            $len   = unpack('V', $data, 52)[1];
            $path  = Text::fromUtf16(substr($data, 56, min($len, self::LOCAL_PATH_MAX)));
            $extra = (unpack('V', $data, 48)[1] & 0x1000) !== 0;   // FILE_DELETE_ON_CLOSE
        } elseif ($major === 0x06 && strlen($data) >= 32 && isset($this->localFiles[$fileId])) {   // set information
            ['k' => $class, 'l' => $len] = unpack('Vk/Vl', $data, 24);
            if ($class === 13) {                             // disposition: deleted when closed (no byte, or not 0)
                $extra = ['delete' => $len === 0 || strlen($data) < 57 || ord($data[56]) !== 0];
            } elseif ($class === 20 && strlen($data) >= 64) {   // end of file: emptied at 0
                $extra = ['emptied' => unpack('P', $data, 56)[1] === 0];
            } elseif ($class === 10 && strlen($data) >= 62) {   // rename: ReplaceIfExists, RootDirectory, the new path
                $path = Text::fromUtf16(substr($data, 62, min(unpack('V', $data, 58)[1], self::LOCAL_PATH_MAX)));
            }
        }
        if ($major === 0x0C && $minor === 0x01 && strlen($data) >= 29) {   // a folder listed: one name a request
            $class = unpack('V', $data, 24)[1];
            $l     = $this->localLists[$fileId] ?? null;
            if (ord($data[28]) !== 0) {
                $this->dropList($fileId);                    // (listed anew: the browser gives the new listing)
            } elseif ($l !== null && $l['class'] === $class) {
                // the next name of the listing the browser gave with the first one, answered here: a request each name was a
                // round trip to the browser (a folder of 1,000 files took a minute at 60 ms); at its end, no more names
                $e = $l['entries'][$l['i']] ?? null;
                if ($e !== null) {
                    $this->localLists[$fileId]['i']++;
                }
                $e === null ? $this->reply($cid, self::NO_MORE_FILES, pack('VC', 0, 0)) : $this->reply($cid, self::OK, pack('V', strlen($e)) . $e);
                return;
            }
        } elseif ($major === 0x02) {                         // closed: its listing and its notifications go
            $this->dropList($fileId);
            if ($this->localNotify) {
                $this->localNotify = array_filter($this->localNotify, static fn(int $f): bool => $f !== $fileId);
            }
        }
        $no = self::$localNo = self::$localNo % 0xFFFFFFFF + 1;
        $this->localWaiting[$cid] = ['m' => $major, 'f' => $fileId, 'p' => $path, 'r' => $no, 'x' => $extra];
        $this->c->emit(Client::F_DRIVE, pack('V', $no) . substr($data, 4));
    }

    private function dropList(int $fileId): void
    {
        if (isset($this->localLists[$fileId])) {
            $this->localListed    -= count($this->localLists[$fileId]['entries']);
            $this->localListBytes -= $this->localLists[$fileId]['bytes'];
            unset($this->localLists[$fileId]);
        }
    }

    /**
     * The browser's answer to the first request of a folder's listing, with the rest of its names (u32 the request's number,
     * u32 answer's length, the answer, u32 FileId, u32 information class, u32 count, each name's information as u32 length +
     * bytes): the names kept for the next requests of that listing, answered here; then the answer, as any other.
     */
    public function localList(string $m): void
    {
        if (strlen($m) < 8 || strlen($m) < 8 + ($n = unpack('V', $m, 4)[1]) + 12) {
            return;
        }
        $no   = unpack('V', $m)[1];
        $resp = substr($m, 8, $n);
        $r    = new Reader(substr($m, 8 + $n));
        try {
            [$fileId, $class, $count] = [$r->u32(), $r->u32(), $r->u32()];
            $cid = strlen($resp) >= 8 ? unpack('V', $resp, 4)[1] : -1;
            $w   = $this->localWaiting[$cid] ?? null;
            if ($w !== null && $w['r'] === $no && $w['m'] === 0x0C && $w['f'] === $fileId && $this->localListed + $count <= self::LIST_MAX) {
                [$entries, $bytes] = [[], 0];
                for ($i = 0; $i < $count; $i++) {
                    $bytes += strlen($entries[] = $r->bytes($r->u32()));
                }
                if ($this->localListBytes + $bytes <= self::LIST_BYTES_MAX) {
                    $this->dropList($fileId);
                    $this->localLists[$fileId] = ['class' => $class, 'entries' => $entries, 'i' => 0, 'bytes' => $bytes];
                    $this->localListed        += $count;
                    $this->localListBytes     += $bytes;
                }
            }
        } catch (ProtocolException) {                        // (cut short: the names asked for one by one, as before)
        }
        $this->localAnswer($no, $resp);
    }

    /** The browser's answer to one of them: u32 the request's number, then a Device I/O Response from its DeviceId on. */
    public function localReply(string $m): void
    {
        if (strlen($m) >= 4) {
            $this->localAnswer(unpack('V', $m)[1], substr($m, 4));
        }
    }

    /**
     * Sent to the server if it answers a request waiting, by the number it went with (an answer of a folder shared before, or
     * of a connection before, is left out: the server may have given its CompletionId to another request since). The files
     * read, written, created, emptied and deleted are audited when closed, a rename when made; a deletion when the browser
     * took it.
     */
    private function localAnswer(int $no, string $resp): void
    {
        if (strlen($resp) < 12 || $this->local === null) {
            return;
        }
        ['d' => $dev, 'c' => $cid, 's' => $status] = unpack('Vd/Vc/Vs', $resp);
        $w = $this->localWaiting[$cid] ?? null;
        if ($dev !== self::LOCAL || $w === null || $w['r'] !== $no) {
            return;
        }
        unset($this->localWaiting[$cid]);
        ['m' => $major, 'f' => $fileId, 'p' => $path, 'x' => $extra] = $w;
        $ok   = $status === self::OK;
        $open = isset($this->localFiles[$fileId]);
        if ($major === 0x00 && $ok && strlen($resp) >= 17 && $path !== null) {         // created: FileId, Information
            ['i' => $id, 'x' => $info] = unpack('Vi/Cx', $resp, 12);
            $this->localFiles[$id] = ['path' => '/' . ltrim(str_replace('\\', '/', $path), '/'), 'read' => 0, 'written' => 0, 'created' => $info === 2,
                                      'overwritten' => $info === 3, 'delete' => $extra === true];
        } elseif ($major === 0x03 && $ok && $open && strlen($resp) >= 16) {
            $this->localFiles[$fileId]['read'] += unpack('V', $resp, 12)[1];
        } elseif ($major === 0x04 && $ok && $open && strlen($resp) >= 16) {
            $this->localFiles[$fileId]['written'] += unpack('V', $resp, 12)[1];
        } elseif ($major === 0x06 && $ok && $open && isset($extra['delete'])) {   // (one refused, a folder not empty: not deleted)
            $this->localFiles[$fileId]['delete'] = $extra['delete'];
        } elseif ($major === 0x06 && $ok && $open && !empty($extra['emptied'])) {
            $this->localFiles[$fileId]['overwritten'] = true;
        } elseif ($major === 0x06 && $ok && $open && $path !== null) {
            $to = '/' . ltrim(str_replace('\\', '/', $path), '/');
            $this->audit('local_rename', ['folder' => $this->local['name'], 'from' => $this->localFiles[$fileId]['path'], 'to' => $to]);
            $this->localFiles[$fileId]['path'] = $to;
        } elseif ($major === 0x02 && $open) {                                       // closed (a deletion that failed: not done)
            $this->localAudit($this->localFiles[$fileId], $ok);
            unset($this->localFiles[$fileId]);
        }
        $this->c->trace?->count('rdpdr:local:reply', strlen($resp));
        $this->send(0x4943, $resp);
    }

    /** A file of this computer's folder closed: audited if it was read, written, created, emptied or deleted (not when only looked at). */
    private function localAudit(array $f, bool $ok = true): void
    {
        if ($f['delete']) {
            $this->audit('local_delete', ['folder' => $this->local['name'], 'path' => $f['path']], $ok);
        } elseif ($f['read'] || $f['written'] || $f['created'] || $f['overwritten']) {
            $this->audit('local_file', ['folder' => $this->local['name'], 'path' => $f['path'], 'created' => $f['created'],
                                        'overwritten' => $f['overwritten'], 'read' => $f['read'], 'written' => $f['written']]);
        }
    }

    private function reply(int $completion, int $status, string $data = ''): void
    {
        if ($status !== self::OK && $status !== self::NO_MORE_FILES) {
            $this->c->trace?->count(sprintf('rdpdr:status:0x%08x', $status), 0);
        }
        $this->c->sendChannel('rdpdr', pack('vvVVV', 0x4472, 0x4943, $this->device, $completion, $status) . $data);   // (send()'s, at once)
    }

    /** Server path ("\dir\file") -> local path, or null if invalid. */
    private function local(string $path): ?string
    {
        $rel = Files::clean($path);
        $p   = $rel === null ? null : $this->root . ($rel === '' ? '' : '/' . $rel);
        return $p !== null && Files::confined($this->root, $p) ? $p : null;   // never out of the folder through a link
    }

    /**
     * Quota used ($bytes > 0; false when the user's has not that much left) or given back (< 0) by this session. Taken from
     * the user's counter a batch at a time; what the session frees beyond two batches goes back to it at once. $top: see Files::charge.
     */
    private function charge(int $bytes, int $top = 0): bool
    {
        if ($this->quota === PHP_INT_MAX) {
            // a quota the administrator set since: taken up from now on (looked for every 30 s; before, never in this session)
            if ($bytes > 0 && microtime(true) - ($this->free[0] ?? 0) > 30) {
                Settings::forget();                          // (the settings read again: this process has run for hours)
                if (Files::quotaLeft($this->uid) !== PHP_INT_MAX) {
                    $this->quota = 0;
                    return $this->charge($bytes, $top);
                }
            }
            // none: not past the disk's free space less a reserve (looked at every 30 s, what was written counted meanwhile).
            // Before, any size: one write at 500 GB, or a file's end set there, filled the gateway's disk at once
            if ($bytes > 0) {
                if ($this->free === null || microtime(true) - $this->free[0] > 30 || $bytes > $this->free[1]) {
                    $df = @disk_free_space($this->root);
                    $this->free = [microtime(true), $df === false ? PHP_INT_MAX : (int)max(0, min($df, PHP_INT_MAX) - self::DISK_RESERVE)];
                }
                if ($bytes > $this->free[1]) {
                    return false;
                }
                $this->free[1] -= $this->free[1] === PHP_INT_MAX ? 0 : $bytes;
            }
            return true;
        }
        if ($bytes > $this->quota) {
            $need = $bytes - $this->quota;
            if (Files::charge($this->uid, $need + self::BATCH)) {
                $this->quota += $need + self::BATCH;
            } elseif (Files::charge($this->uid, $need, 0, $top)) {        // the last bytes of the quota
                $this->quota += $need;
            } else {
                return false;
            }
        }
        $this->quota -= $bytes;
        if ($this->quota > 2 * self::BATCH) {
            $this->release(self::BATCH);
        }
        return true;
    }

    /**
     * A file open made smaller by $fn (which returns by how many bytes of the quota) under the counter's lock: their room goes
     * back at once. Until it is closed, the file can take them again up to what the quota counted then, also above it: a program
     * that saves over a file empties it first. Before, someone above the quota (it was made smaller, or their files count more
     * since an update) lost the file: emptied, and every write refused.
     */
    private function shrink(string $path, callable $fn): void
    {
        Files::freed($this->uid, function (int $used, string &$kept) use ($path, $fn): int {
            $level = Files::level($this->uid, $used, $kept);
            $n     = $fn();
            if ($n > 0) {
                $this->rooms[$path] = ($this->rooms[$path] ?? 0) + $n;
                if ($level > $this->level) {
                    $this->level     = $level;
                    $this->levelLock = Files::keepLevel($this->uid, $level, $kept, $this->levelLock);
                }
            }
            return $n;
        });
    }

    /** No file open may take any room again: the level is kept no longer, for this session nor for the others. */
    private function settled(): void
    {
        if ($this->rooms === []) {
            [$this->level, $this->levelLock] = [[0, 0], null];
        }
    }

    /** Quota for $bytes more of the file $path (< 0: not used after all): as charge(), and what it had before it was made smaller (shrink()). */
    private function grow(string $path, int $bytes): bool
    {
        $room = $this->rooms[$path] ?? 0;
        if (!$this->charge($bytes) && ($bytes > $room || $this->level[0] === 0 || !$this->charge($bytes, Files::backTo($this->uid, $this->level)))) {
            return false;
        }
        isset($this->rooms[$path]) && $this->rooms[$path] = max(0, $room - $bytes);
        return true;
    }

    private static function filetime(int $t): int
    {
        return ($t + 11644473600) * 10000000;
    }

    private static function attrs(string $p): int
    {
        return is_dir($p) ? 0x10 : 0x80;
    }

    private function io(Reader $r): void
    {
        clearstatcache(); // long-running process: file sizes change from the session and from web uploads
        [, $this->device, $fileId, $cid, $major, $minor] = unpack('V5', $r->bytes(20));   // (at once: a third of the time)
        $this->c->trace?->count(sprintf('rdpdr:%s:irp%02x.%x', $this->device === self::PRINTER ? 'printer' : 'drive', $major, $minor), $r->left());
        if ($this->device === self::PRINTER ? !$this->printer : ($this->device !== self::DRIVE || !$this->drive)) {
            $this->reply($cid, self::NO_SUCH_DEVICE, str_repeat("\0", 5));   // only the devices announced
            return;
        }
        if ($this->device === self::PRINTER) {
            $this->printIo($r, $fileId, $cid, $major);
            return;
        }
        $h      = $this->handles[$fileId] ?? null;
        if ($major !== 0x00 && $this->filesDir !== 'both' && $this->way($major, null, null, $major === 0x06 && $r->left() >= 4 ? unpack('V', $r->data, $r->pos)[1] : 0,
                $h === null ? '' : $this->rel($h['path']), $cid)) {
            return;                                     // (a create is looked at once its file is known: see create())
        }
        try {
            match ($major) {
                0x00    => $this->create($r, $cid),
                0x02    => $this->close($fileId, $cid),
                0x03    => $this->read($r, $fileId, $cid),
                0x04    => $this->write($r, $fileId, $cid),
                0x05    => $this->queryInfo($r, $h, $cid),
                0x06    => $this->setInfo($r, $fileId, $cid),
                0x0A    => $this->volumeInfo($r, $cid),
                0x0C    => $minor === 0x01 ? $this->queryDir($r, $fileId, $cid) : null, // change notifications stay pending
                0x11    => $this->reply($cid, self::OK, str_repeat("\0", 5)),
                0x0E    => $this->reply($cid, self::NOT_SUPPORTED, pack('V', 0)),
                default => $this->reply($cid, self::NOT_SUPPORTED, str_repeat("\0", 5)),
            };
        } catch (ProtocolException $e) {
            throw $e;
        } catch (\Throwable) {
            $this->reply($cid, self::UNSUCCESSFUL, str_repeat("\0", 5));
        }
    }

    /**
     * Drive/printer audit: path inside the user's drive, never file contents. At most MAX_AUDIT lines a session (then one
     * that says so), its texts cut (Audit::shorten): a server looping file operations filled the log under its lock.
     */
    private function audit(string $event, array $d, bool $ok = true): void
    {
        if (++$this->count['drive_lines'] > self::MAX_AUDIT) {
            if ($this->count['drive_lines'] === self::MAX_AUDIT + 1) {
                $this->keep(true);
                Audit::log('drive_audit_cut', ['sid' => $this->sid, 'conn' => $this->conn, 'lines' => self::MAX_AUDIT], null, false);
            }
            return;
        }
        $this->keep();
        Audit::log($event, ['sid' => $this->sid, 'conn' => $this->conn] + Audit::shorten($d), null, $ok);
    }

    /**
     * Whether the way the connection's files may go ($filesDir) refuses this request, answered then (access denied): only to
     * the remote computer, nothing made, written, emptied, renamed or deleted in the folder (a create asking to change what it
     * opens, or to make or overwrite a file; $exists null: not known, then only opening what is there); only from it, nothing
     * read from a file. Folders are listed and opened either way. $create: its access, disposition and options; $class: a set
     * information's. Each refusal audited (drive_refused, within the session's lines).
     */
    private function way(int $major, ?array $create, ?bool $exists, int $class, string $path, int $cid): bool
    {
        $no = match ($this->filesDir) {
            'to_remote'   => $major === 0x04 || ($major === 0x06 && in_array($class, [10, 13, 19, 20], true))
                || ($major === 0x00 && ($create === null || ($create['a'] & self::CHANGE_ACCESS) !== 0 || ($create['o'] & 0x1000) !== 0
                    || ($exists ? in_array($create['d'], [0, 4, 5], true) : $create['d'] !== 1))),   // (an overwrite; else made)
            'from_remote' => $major === 0x03,
            'both'        => false,
            default       => true,                     // (any other value: nothing at all)
        };
        if ($no) {
            $this->audit('drive_refused', ['path' => $path, 'request' => [0x00 => 'create', 0x03 => 'read', 0x04 => 'write', 0x06 => 'change'][$major] ?? $major,
                'way' => $this->filesDir], false);
            $this->reply($cid, self::ACCESS_DENIED, match ($major) { 0x03, 0x06 => pack('V', 0), default => pack('VC', 0, 0) });
        }
        return $no;
    }

    private function rel(string $p): string
    {
        return '/' . ltrim(substr($p, strlen($this->root)), '/');
    }

    /** $again: how many times more it is looked at anew when another session made, or deleted, the same file or folder meanwhile. */
    private function create(Reader $r, int $cid, int $again = 3): void
    {
        $at = $r->pos;
        if (count($this->handles) >= self::MAX_HANDLES) {   // a process has some 8000 file handles for all its sessions
            $this->reply($cid, self::TOO_MANY_FILES, str_repeat("\0", 5));
            return;
        }
        $access = $r->u32();
        $r->skip(8);
        $attrs       = $r->u32();
        $r->skip(4);
        $disposition = $r->u32();
        $options     = $r->u32();
        $len         = $r->u32();
        $fail        = pack('VC', 0, 0);
        if ($len > self::PATH_MAX || $len % 2) {
            $this->reply($cid, self::OBJECT_NAME_INVALID, $fail);
            return;
        }
        $path        = Text::fromUtf16($r->bytes($len));
        $p           = $this->local($path);
        if ($p === null) {
            $this->reply($cid, self::ACCESS_DENIED, $fail);
            return;
        }
        $exists = file_exists($p);
        $isDir  = is_dir($p);
        $wantDir = (bool)($options & 0x1) || (!$exists && ($attrs & 0x10));
        if (!is_dir(dirname($p))) {
            $this->reply($cid, self::PATH_NOT_FOUND, $fail);
            return;
        }
        if ($exists && $disposition === 2) {
            $this->reply($cid, self::COLLISION, $fail);
            return;
        }
        if (!$exists && in_array($disposition, [1, 4], true)) {
            $this->reply($cid, self::NO_SUCH_FILE, $fail);
            return;
        }
        if ($exists && ($options & 0x1) && !$isDir) {
            $this->reply($cid, self::NOT_DIRECTORY, $fail);
            return;
        }
        if ($exists && ($options & 0x40) && $isDir) {
            $this->reply($cid, self::IS_DIRECTORY, $fail);
            return;
        }
        if ($this->way(0x00, ['a' => $access, 'd' => $disposition, 'o' => $options], $exists, 0, $this->rel($p), $cid)) {
            return;
        }
        $info = 1;
        if (!$exists) {
            ++$this->count['drive_made'];
            $this->keep();
        }
        if (!$exists && $this->count['drive_made'] > self::MAX_CREATED) {   // (with no quota, or a big one: not millions of them)
            $this->reply($cid, self::ACCESS_DENIED, $fail);
            return;
        }
        if (!$exists) {
            // a folder counts Files::ENTRY against the quota, as in the file manager, and so does a file from the start (see
            // Files::cost; before, none: folders, then empty files, without end), and is made only if it is still not there: two
            // sessions making one file at once both counted it
            $ok = Files::alone($this->uid, function () use ($p, $wantDir): ?bool {   // (null: no room for it)
                if (!$this->charge(Files::ENTRY)) {
                    return null;
                }
                $made = $wantDir ? @mkdir($p) : @fopen($p, 'xb');
                is_resource($made) && fclose($made);
                $made === false && $this->charge(-Files::ENTRY);
                return $made !== false;
            });
            if ($ok === null) {
                $this->reply($cid, self::DISK_FULL, $fail);
                return;
            }
            clearstatcache(true, $p);
            if (!$ok && $again > 0 && file_exists($p)) {
                $this->count['drive_made']--;
                $r->pos = $at;
                $this->create($r, $cid, $again - 1);
                return;
            }
            $info = 2;
            if ($wantDir) {
                $this->audit('drive_mkdir', ['path' => $this->rel($p)], $ok);
            }
            if (!$ok) {
                $this->reply($cid, self::ACCESS_DENIED, $fail);
                return;
            }
        } elseif (!$isDir && in_array($disposition, [0, 4, 5], true)) {
            $ok = null;                                    // emptied first, then its room kept for it (a file that could not be
            $this->shrink($p, static function () use ($p, &$ok): int {   // emptied gave it back on every open: the quota went to 0)
                clearstatcache(true, $p);
                if (!is_file($p)) {                         // (another session deleted it: made again here, it was never counted)
                    return 0;
                }
                $was = (int)@filesize($p);
                $ok  = @file_put_contents($p, '') !== false;
                return $ok ? Files::cost($was) - Files::cost(0) : 0;
            });
            if ($ok === null && $again > 0) {
                $r->pos = $at;
                $this->create($r, $cid, $again - 1);
                return;
            }
            if (!$ok) {
                $this->reply($cid, self::ACCESS_DENIED, $fail);
                return;
            }
            $info = 3;
        }
        $id                 = $this->nextId++;
        $this->handles[$id] = ['path' => $p, 'fh' => null, 'write' => (bool)($access & 0x40000006), 'delete' => (bool)($options & 0x1000) && !$this->isRoot($p), 'list' => null,
                               'new' => !$exists && !$wantDir, 'made' => !$exists, 'truncated' => $info === 3, 'read' => 0, 'written' => 0];
        $this->reply($cid, self::OK, pack('VC', $id, $info));
    }

    private function fh(array &$h, bool $write)
    {
        if ($h['fh'] === null || ($write && !$h['write'])) {
            if ($h['fh']) {
                $this->shut($h);
            } elseif (count(array_filter($this->handles, static fn($x) => $x['fh'] !== null)) >= self::MAX_STREAMS) {
                foreach ($this->handles as &$o) {            // the stream opened first is closed (it opens again when used)
                    if ($o['fh'] !== null && $o !== $h) {
                        $this->shut($o);
                        break;
                    }
                }
                unset($o);
            }
            $h['write'] = $h['write'] || $write;
            // (never made again here: a file gone meanwhile was, uncounted, past MAX_CREATED)
            $h['fh']    = @fopen($h['path'], $h['write'] ? 'r+b' : 'rb') ?: null;
        }
        return $h['fh'];
    }

    /**
     * Closes a handle's stream. A file deleted while open (emptied, its room given back: Files::emptied) goes with the last
     * stream on it: what was written to it since gives its room back then. Before, it stayed counted against the user's quota
     * until the file manager counted the folder again. (Told by its names on the disk, none now: with a file system that says so
     * of every file, the quota counter's too, never emptied here.)
     */
    private function shut(array &$h): void
    {
        [$fh, $h['fh']] = [$h['fh'], null];
        if (!$fh) {
            return;
        }
        $s = fstat($fh);
        if (($s['nlink'] ?? 1) === 0 && $s['size'] > 0
            && array_filter($this->handles, static fn($o) => $o['fh'] && $o['fh'] !== $fh && fstat($o['fh'])['ino'] === $s['ino']) === []) {
            Files::alone($this->uid, fn($counter) => $counter && fstat($counter)['nlink'] > 0 && Files::freed($this->uid, static function () use ($fh): int {
                $was = (int)fstat($fh)['size'];
                return ftruncate($fh, 0) ? Files::cost($was) - Files::cost(0) : 0;
            }));
        }
        fclose($fh);
    }

    /** The audit of a file closed: read, written, made or emptied (one only looked at, as Explorer does all along, is not logged). */
    private function closed(array $h): void
    {
        if ($h['read'] || $h['written'] || $h['new'] || $h['truncated']) {
            $this->audit('drive_file', ['path' => $this->rel($h['path']), 'created' => $h['new'], 'overwritten' => $h['truncated'],
                                        'read' => $h['read'], 'written' => $h['written'], 'size' => (int)@filesize($h['path'])]);
        }
    }

    private function close(int $id, int $cid): void
    {
        $h = $this->handles[$id] ?? null;
        if ($h) {
            $this->shut($h);
            if ($h['delete']) {
                $dir = is_dir($h['path']);
                $ok  = Files::drop($this->uid, $h['path']);
                // (one this session made: no longer counted in MAX_CREATED; before, a session's temporary files used it up)
                $ok && $h['made'] && $this->count['drive_made'] = max(0, $this->count['drive_made'] - 1);
                $this->audit($dir ? 'drive_rmdir' : 'drive_delete', ['path' => $this->rel($h['path'])], $ok);
            } else {
                $this->closed($h);
            }
            $this->listed -= count($h['list']['names'] ?? []);
            unset($this->handles[$id]);
            if (isset($this->rooms[$h['path']]) && !in_array($h['path'], array_column($this->handles, 'path'), true)) {
                unset($this->rooms[$h['path']]);
                $this->settled();
            }
        }
        $this->reply($cid, self::OK, str_repeat("\0", 5));
    }

    private function read(Reader $r, int $id, int $cid): void
    {
        $len = min($r->u32(), 1048576);
        $off = $r->u64();
        $fh  = isset($this->handles[$id]) && is_file($this->handles[$id]['path']) ? $this->fh($this->handles[$id], false) : null;
        if ($fh === null) {
            $this->reply($cid, self::UNSUCCESSFUL, pack('V', 0));
            return;
        }
        if ($off < 0) {                                     // 2^63 or more (negative in PHP): no data from elsewhere
            $this->reply($cid, self::INVALID_PARAMETER, pack('V', 0));
            return;
        }
        // nothing to read at or past the end, without seeking there: Linux refuses positions past the largest file it can
        // hold (and Windows reads near 2^63), and the size is the open file's, not a stat of its name
        if ($off >= (int)(fstat($fh)['size'] ?? 0)) {
            $this->reply($cid, self::OK, pack('V', 0));
            return;
        }
        if (fseek($fh, $off) !== 0) {                       // refused: no data from elsewhere
            $this->reply($cid, self::INVALID_PARAMETER, pack('V', 0));
            return;
        }
        $data                          = $len > 0 ? (string)fread($fh, $len) : '';
        $this->handles[$id]['read']   += strlen($data);
        $this->reply($cid, self::OK, pack('V', strlen($data)) . $data);
    }

    private function write(Reader $r, int $id, int $cid): void
    {
        ['n' => $len, 'at' => $off] = unpack('Vn/Pat', $r->bytes(32));   // (20 of padding)
        if ($off < 0) {                                     // 2^63 or more: fseek() would fail and fwrite() append, uncharged
            $this->reply($cid, self::INVALID_PARAMETER, pack('VC', 0, 0));
            return;
        }
        $data = substr($r->data, $r->pos, $len);
        $fh   = !empty($this->handles[$id]['write']) ? $this->handles[$id]['fh'] : null;   // (open already, most times)
        $fh ??= isset($this->handles[$id]) ? $this->fh($this->handles[$id], true) : null;
        if ($fh === null) {
            $this->reply($cid, self::ACCESS_DENIED, pack('VC', 0, 0));
            return;
        }
        if ($data === '') {                                 // nothing to write: the file does not grow (before, the quota up to $off
            $this->reply($cid, self::OK, pack('VC', 0, 0)); // was charged, and never given back)
            return;
        }
        // false: its end past 2^63 (no integer: the session ended with a TypeError), or a position the system refuses (Linux,
        // past the largest file it holds: fwrite() then wrote where the file was, after charging the quota); null: no room for it
        $n = $off > PHP_INT_MAX - strlen($data) ? false : Files::alone($this->uid, function () use ($fh, $id, $off, $data): int|false|null {
            $was = fseek($fh, 0, SEEK_END) === 0 ? (int)ftell($fh) : 0;   // (its size: half the time of fstat(), what the lock takes)
            if ($off !== $was && fseek($fh, $off) !== 0) {              // (at its end already)
                return false;
            }
            $end  = $off + strlen($data);
            $grow = $end > $was ? Files::cost($end) - Files::cost($was) : 0;
            if ($grow !== 0 && !$this->grow($this->handles[$id]['path'], $grow)) {
                return null;
            }
            $n = @fwrite($fh, $data);
            if ($n !== strlen($data)) {                     // (the host's disk full, say: before, said done, its quota kept)
                $this->grow($this->handles[$id]['path'], Files::cost(max($was, (int)fstat($fh)['size'])) - Files::cost($was) - $grow);
            }
            return (int)$n;
        });
        if ($n === false) {
            $this->reply($cid, self::INVALID_PARAMETER, pack('VC', 0, 0));
            return;
        }
        if ($n === null) {
            if (empty($this->handles[$id]['full'])) {   // once per file: a server repeating it wrote MB/s of log
                $this->handles[$id]['full'] = true;
                $this->audit('drive_quota_full', ['path' => $this->rel($this->handles[$id]['path'])], false);
            }
            $this->reply($cid, self::DISK_FULL, pack('VC', 0, 0));
            return;
        }
        $this->handles[$id]['written'] += $n;
        if ($n !== strlen($data)) {
            $this->reply($cid, self::DISK_FULL, pack('VC', $n, 0));
            return;
        }
        $this->reply($cid, self::OK, pack('VC', $n, 0));
    }

    private function basic(string $p): string
    {
        $t = self::filetime((int)@filemtime($p));
        return pack('PPPPV', $t, $t, $t, $t, self::attrs($p));
    }

    private function standard(string $p): string
    {
        $size = is_file($p) ? (int)filesize($p) : 0;
        return pack('PPVCC', $size, $size, 1, 0, is_dir($p) ? 1 : 0);
    }

    private function queryInfo(Reader $r, ?array $h, int $cid): void
    {
        $class = $r->u32();
        if ($h === null || !file_exists($h['path'])) {
            $this->reply($cid, self::NO_SUCH_FILE, pack('V', 0));
            return;
        }
        $p   = $h['path'];
        $buf = match ($class) {
            4       => $this->basic($p),
            5       => $this->standard($p),
            35      => pack('VV', self::attrs($p), 0),
            default => null,
        };
        $buf === null ? $this->reply($cid, self::NOT_SUPPORTED, pack('V', 0)) : $this->reply($cid, self::OK, pack('V', strlen($buf)) . $buf);
    }

    private function setInfo(Reader $r, int $id, int $cid): void
    {
        $class = $r->u32();
        $len   = $r->u32();
        $r->skip(24);
        $h = $this->handles[$id] ?? null;
        if ($h === null) {
            $this->reply($cid, self::UNSUCCESSFUL, pack('V', 0));
            return;
        }
        $status = self::OK;
        switch ($class) {
            case 19: // allocation
            case 20: // end of file
                $size = $r->u64();
                // the size of what ftruncate() below changes: an open write stream follows its file, which another handle
                // may have renamed (or, on Linux, deleted) meanwhile; without one, fh() opens the path itself. Before, the
                // size at the path was given back while another file was cut: the quota passed without end
                $fh = $size >= 0 ? $this->fh($this->handles[$id], true) : null;
                if (!$fh) {
                    $status = $size < 0 ? self::DISK_FULL : ($class === 20 ? self::UNSUCCESSFUL : self::OK);
                    break;
                }
                $status = Files::alone($this->uid, function () use ($fh, $size, $class, $h): int {
                    $cut = null;                           // made smaller (an allocation does no more): whether it was
                    $cur = 0;
                    $this->shrink($h['path'], static function () use ($fh, $size, &$cut, &$cur): int {
                        $cur = (int)(fstat($fh)['size'] ?? 0);
                        $cut = $size < $cur ? ftruncate($fh, $size) : null;
                        return $cut ? Files::cost($cur) - Files::cost($size) : 0;
                    });
                    $grow = Files::cost($size) - Files::cost($cur);
                    if ($cut === null && $class === 20 && !$this->grow($h['path'], $grow)) {
                        return self::DISK_FULL;
                    }
                    if ($cut === false || ($cut === null && $class === 20 && !ftruncate($fh, $size))) {
                        $cut === null && $this->grow($h['path'], -$grow);   // not changed: the quota goes back, and said (before, as done)
                        return self::UNSUCCESSFUL;
                    }
                    return self::OK;
                });
                break;
            case 13: // disposition (delete)
                $del = $len === 0 || $r->u8() !== 0;
                if ($del && $this->isRoot($h['path'])) {
                    $status = self::ACCESS_DENIED;
                } elseif ($del && is_dir($h['path']) && count(@scandir($h['path']) ?: []) > 2) {
                    $status = self::NOT_EMPTY;
                } else {
                    $this->handles[$id]['delete'] = $del;
                }
                break;
            case 10: // rename
                $replace = $r->u8() !== 0;
                $r->skip(1);
                $nameLen = $r->u32();
                if ($nameLen > self::PATH_MAX || $nameLen % 2) {
                    $status = self::OBJECT_NAME_INVALID;
                    break;
                }
                $target = $this->local(Text::fromUtf16($r->bytes($nameLen)));
                // the target may be the file itself under another name: another case (accents too: strcasecmp knows ASCII
                // only; on Windows and macOS) or its 8.3 short name; giving its size back made the quota endless
                $same = $target !== null && file_exists($target) && Files::sameEntry($target, $h['path']);
                if ($target === null || $this->isRoot($h['path'])) {
                    $status = self::ACCESS_DENIED;
                } elseif (file_exists($target) && !$same && !$replace) {
                    $status = self::COLLISION;
                } else {
                    $this->shut($this->handles[$id]);
                    // (a file there replaced gives its room back: Files::replace)
                    $ok = Files::rename($this->uid, $h['path'], $target, static fn() => Transport::tick());
                    $this->audit('drive_rename', ['from' => $this->rel($h['path']), 'to' => $this->rel($target)], $ok);
                    if ($ok) {
                        $room = $this->rooms[$h['path']] ?? null;         // (what it may take again goes on with it)
                        unset($this->rooms[$h['path']], $this->rooms[$target]);   // (first: renamed to its own name, it is the same one)
                        $room !== null && $this->rooms[$target] = $room;
                        $this->settled();
                        $this->handles[$id]['path'] = $target;
                    } else {
                        $status = self::ACCESS_DENIED;
                    }
                }
                break;
        }
        $this->reply($cid, $status, pack('V', $len));
    }

    /**
     * Whether $path is the shared folder itself: never deleted nor renamed (the server asked for it with an empty path, or
     * "\", and delete-on-close; the folder went for the rest of the session).
     */
    private function isRoot(string $path): bool
    {
        $real = realpath($path);
        return $real !== false && $real === realpath($this->root);
    }

    private function volumeInfo(Reader $r, int $cid): void
    {
        $class = $r->u32();
        $limit = $this->quota === PHP_INT_MAX ? 0 : Settings::get('files_quota_mb') * 1048576;
        $free  = max(0, (int)min($limit === 0 ? (int)@disk_free_space($this->root) : $this->quota + Files::quotaLeft($this->uid), 1 << 50));
        // the folder's bytes counted again at most every 30 s (each count walks it: 7-17 s with 20,000 files, and the server
        // asks for the volume's size as often as it likes)
        if ($limit === 0 && ($this->usage === null || microtime(true) - $this->usage[0] > 30)) {
            $this->usage = [microtime(true), Files::usage($this->uid)];
        }
        $total = $limit === 0 ? $free + $this->usage[1] : max($limit, $free);
        $label = Text::toUtf16($this->driveName);       // the volume label (the drive's properties)
        $fs    = Text::toUtf16('NTFS');
        $buf   = match ($class) {
            // (no Reserved byte after SupportsObjects: Windows reads it this way, as FileBothDirectoryInformation's below; with
            // it, the label came one byte off)
            1       => pack('PVVC', self::filetime(time()), 0x4D554445, strlen($label), 0) . $label,
            3       => pack('PPVV', intdiv($total, 4096), intdiv($free, 4096), 8, 512),
            5       => pack('VVV', 0x00000007 | ($this->filesDir === 'to_remote' ? 0x00080000 : 0), 255, strlen($fs)) . $fs,   // (FILE_READ_ONLY_VOLUME)
            7       => pack('PPPVV', intdiv($total, 4096), intdiv($free, 4096), intdiv($free, 4096), 8, 512),
            4       => pack('VV', 7, 0),
            default => null,
        };
        $buf === null ? $this->reply($cid, self::NOT_SUPPORTED, pack('V', 0)) : $this->reply($cid, self::OK, pack('V', strlen($buf)) . $buf);
    }

    private function queryDir(Reader $r, int $id, int $cid): void
    {
        $class   = $r->u32();
        $initial = $r->u8() !== 0;
        $plen    = $r->u32();
        $r->skip(23);
        if ($plen > self::PATH_MAX || $plen % 2) {
            $this->reply($cid, self::OBJECT_NAME_INVALID, pack('VC', 0, 0));
            return;
        }
        $pattern = Text::fromUtf16($r->bytes($plen));
        if (!isset($this->handles[$id])) {
            $this->reply($cid, self::UNSUCCESSFUL, pack('VC', 0, 0));
            return;
        }
        if ($initial || $this->handles[$id]['list'] === null) {
            $norm   = str_replace('\\', '/', $pattern);
            $mask   = basename($norm);
            $mask   = $mask === '' ? '*' : (strlen($mask) > 255 ? "\0" : $mask);
            $dir    = $this->local(dirname($norm) === '.' ? '' : dirname($norm));
            $names  = $dir !== null && is_dir($dir) ? (@scandir($dir) ?: []) : [];
            $this->listed -= count($this->handles[$id]['list']['names'] ?? []);
            $steps  = max(self::MATCH_STEPS, 100 * count($names));
            $stars  = substr_count($mask, '*') + substr_count($mask, '<');
            if ($mask === '*' || $mask === '*.*') {
                $list = $names;
            } elseif ($stars === 0 || ($stars === 1 && preg_match_all('/>+|"/', $mask) <= self::WILD_MAX)) {
                // (one *: what follows it tried at each character of the name, quick but for a hostile server's hundreds of
                // DOS wildcards, a minute of 20,000 long names each time it asked. Told by the pattern alone: before 1.6.0
                // was released, by the names' length too, and "*report-2024.pdf" was refused in a folder of 9,000 long ones)
                $regex = self::maskRegex($mask);
                // (a name that is not UTF-8: compared byte by byte, ASCII letters in any case)
                $list  = array_values(array_filter($names, static fn($n) => (bool)(@preg_match($regex . 'u', $n) ?: preg_match($regex, $n))));
            } else {
                $m    = self::chars($mask);
                $list = array_values(array_filter($names, static function ($n) use ($m, &$steps): bool {
                    return self::matches(self::chars((string)$n), $m, $steps);
                }));
            }
            if ($steps < 0 || $this->listed + count($list) > self::LIST_MAX) {   // listings kept across handles: a server listing one big folder
                $this->handles[$id]['list'] = null;              // on 1,000 handles held gigabytes
                $this->reply($cid, self::TOO_MANY_FILES, pack('VC', 0, 0));
                return;
            }
            $this->listed += count($list);
            $this->handles[$id]['list'] = ['dir' => $dir, 'names' => $list, 'i' => 0];   // names walked by index (array_shift was O(n))
        }
        $l    = &$this->handles[$id]['list'];
        $name = $l['names'][$l['i']] ?? null;
        if ($name === null) {
            $this->listed -= count($l['names']);
            $l['names'] = [];                              // done: its names go
            $l['i'] = 0;
            unset($l);
            $this->reply($cid, self::NO_MORE_FILES, pack('VC', 0, 0));
            return;
        }
        $l['i']++;
        $p = $l['dir'] . '/' . $name;
        unset($l);
        $n    = Text::toUtf16($name);
        $t    = self::filetime((int)@filemtime($p));
        $size = is_file($p) ? (int)filesize($p) : 0;
        $common = pack('VVPPPPPPV', 0, 0, $t, $t, $t, $t, $size, $size, self::attrs($p));
        $buf  = match ($class) {
            1       => $common . pack('V', strlen($n)) . $n,
            2       => $common . pack('VV', strlen($n), 0) . $n,
            3       => $common . pack('VVC', strlen($n), 0, 0) . str_repeat("\0", 24) . $n, // no Reserved byte: Windows reads it this way
            12      => pack('VVV', 0, 0, strlen($n)) . $n,
            default => null,
        };
        $buf === null ? $this->reply($cid, self::NOT_SUPPORTED, pack('VC', 0, 0)) : $this->reply($cid, self::OK, pack('V', strlen($buf)) . $buf);
    }

    /**
     * A listing's pattern with one * at most as a regular expression (case aside; 'u' added for names in UTF-8): * and ?,
     * and the DOS wildcards that Windows' own programs send (MS-FSCC 2.1.4.4: "*.txt" from cmd comes as "<.txt", "file?.doc"
     * as "file>.doc", "*." as '<"'): < any characters, > one that is not a dot (or none before a dot or the end), " a dot
     * (or none at the end). Before, those three were taken as themselves: "dir *.txt" or "del *.tmp" in the shared folder
     * found nothing. Several * (or one and more than WILD_MAX of > and ") go to matches() instead: a regular expression of four
     * took 150 ms for each long name.
     */
    private static function maskRegex(string $mask): string
    {
        $re = strtr(preg_quote($mask, '/'), ['\*' => '.*', '\?' => '.', '\<' => '.*', '"' => '(?:\.|$)']);
        // (several > one after another at once: 250 of them each tried apart took ten times as long)
        return '/^' . preg_replace_callback('/(?:\\\\>)+/', static fn(array $r): string => '[^.]{0,' . intdiv(strlen($r[0]), 2) . '}+', $re) . '$/iD';
    }

    /**
     * A name or a pattern in lower case, as a string when it is ASCII or not UTF-8 (byte by byte, ASCII letters in any case),
     * else as its characters: matches() takes either.
     */
    private static function chars(string $s): string|array
    {
        if (!preg_match('/[\x80-\xff]/', $s) || !preg_match('//u', $s)) {
            return strtolower($s);
        }
        return preg_split('//u', strtolower($s), -1, PREG_SPLIT_NO_EMPTY) ?: [];   // (other letters: same() compares their case)
    }

    /**
     * Whether a name matches a listing's pattern of several * (both from chars()), with the wildcards of maskRegex(), going
     * back only to the last * (as localdrive.js): at most name × pattern steps, taken from the listing's $steps (below zero:
     * given up, the listing refused). Before, a regular expression: a hostile server's pattern of four * took 150 ms for each
     * long name, and its 20,000 files nearly an hour of one listing.
     */
    private static function matches(string|array $n, string|array $m, int &$steps): bool
    {
        [$i, $j, $star, $back] = [0, 0, -1, 0];
        $nl = is_string($n) ? strlen($n) : count($n);
        $ml = is_string($m) ? strlen($m) : count($m);
        while ($i < $nl) {
            if (--$steps < 0) {
                return false;
            }
            $c = $m[$j] ?? '';
            $d = $n[$i];
            if ($c === '?' || ($c === '>' && $d !== '.') || ($c === '"' && $d === '.')
                || ($c !== '' && !str_contains('*<>"', $c) && ($c === $d || (isset($c[1], $d[1]) && self::same($c, $d))))) {
                $i++;
                $j++;
            } elseif ($c === '>') {
                $j++;                                      // (none before a dot)
            } elseif ($c === '*' || $c === '<') {
                $star = $j++;
                $back = $i;
            } elseif ($star >= 0) {
                $j = $star + 1;
                $i = ++$back;
            } else {
                return false;
            }
        }
        while ($j < $ml && str_contains('*<>"', $m[$j])) {   // (none at the end)
            $j++;
        }
        return $j === $ml;
    }

    /** Two characters out of ASCII the same but for their case (chars() leaves them as they are: no mbstring needed). */
    private static function same(string $a, string $b): bool
    {
        return preg_match('/^' . preg_quote($a, '/') . '$/iu', $b) === 1;
    }

    // ------------------------------------------------------------ printer

    private function printIo(Reader $r, int $fileId, int $cid, int $major): void
    {
        switch ($major) {
            case 0x00: // create: a new print job
                if ($this->jobNo === 0) {               // numbered after those of this session before a reconnection (not overwritten),
                    foreach (glob($this->printDir . '/print-*') ?: [] as $f) {   // their bytes counted in PRINT_MAX (before, from 0)
                        $this->jobNo    = max($this->jobNo, (int)substr((string)strrchr($f, '-'), 1));
                        $this->printed += (int)@filesize($f);
                    }
                }
                if (count($this->jobs) >= 32 || $this->jobNo >= self::JOBS_MAX) {
                    $this->reply($cid, self::TOO_MANY_FILES, pack('VC', 0, 0));
                    break;
                }
                $id              = ++$this->jobNo;
                $path            = $this->printDir . '/print-' . $id;
                if (!is_dir($this->printDir)) {
                    @mkdir($this->printDir, 0700, true);
                }
                if (@file_put_contents($path, '') === false) {
                    $this->reply($cid, self::ACCESS_DENIED, pack('VC', 0, 0));
                    break;
                }
                $this->jobs[$id] = $path;
                $this->reply($cid, self::OK, pack('VC', $id, 2));
                break;
            case 0x04: // write
                $len = $r->u32();
                $r->skip(28);
                $data = $r->bytes(min($len, $r->left()));
                $path = $this->jobs[$fileId] ?? null;
                // counted in the user's quota too until the session ends (as clipboard files): sessions printing at once
                // filled the disk otherwise, 200 MB each
                if ($path === null || $this->printed + strlen($data) > self::PRINT_MAX || !$this->charge(strlen($data))) {
                    $this->reply($cid, self::DISK_FULL, pack('VC', 0, 0));
                    break;
                }
                @file_put_contents($path, $data, FILE_APPEND);
                $this->printed += strlen($data);
                $this->reply($cid, self::OK, pack('VC', strlen($data), 0));
                break;
            case 0x02: // close: job finished
                $path = $this->jobs[$fileId] ?? null;
                unset($this->jobs[$fileId]);
                if ($path !== null) {
                    clearstatcache(true, $path);
                }
                if ($path !== null && (int)@filesize($path) > 0) {
                    $head = (string)file_get_contents($path, false, null, 0, 64);
                    $type = match (true) {
                        str_starts_with($head, '%PDF')                                     => 'pdf',
                        str_starts_with($head, '%!PS') || str_contains($head, '@PJL')       => 'ps',
                        str_starts_with($head, "PK\x03\x04")                               => 'xps',
                        default                                                            => 'prn',
                    };
                    $this->audit('print_job', ['job' => $fileId, 'size' => filesize($path), 'type' => $type]);
                    $this->c->emit(Client::F_PRINT, json_encode(['job' => $fileId, 'size' => filesize($path), 'type' => $type]));
                }
                $this->reply($cid, self::OK, str_repeat("\0", 5));
                break;
            default:
                $this->reply($cid, self::OK, pack('V', 0));
        }
    }
}
