<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

use RuntimeException;

/** JSON file storage with locking and atomic replacement. */
final class Store
{
    private static function file(string $name): string
    {
        if (!preg_match('~^[a-z0-9_/-]+$~', $name) || str_contains($name, '..')) {
            throw new RuntimeException('Invalid store name');
        }
        return Config::dir($name . '.json');
    }

    /** @return resource */
    private static function lock(string $file, int $mode)
    {
        return self::hold($file . '.lock', $mode) ?: throw new RuntimeException('Cannot lock store');
    }

    /**
     * Opens file $path (fopen's $mode; 'c', a lock file), made this account's only (umask) when it is not there yet. Before,
     * it was made with the server's umask (0644): another account of a shared server could open a lock file and hold its lock,
     * and every request that needed that store (the users', on each sign-in) waited for as long as it held it; or one made
     * 0600 only once open (a recording, a trace), in the moment between, and read on all that was written after.
     * @return resource|false
     */
    public static function open(string $path, string $mode = 'c')
    {
        $old = umask(0077);
        try {
            return fopen($path, $mode);
        } finally {
            umask($old);
        }
    }

    /**
     * Lock file $path (open()) held as $lock says (LOCK_EX, LOCK_SH; with LOCK_NB, not waited for) until the handle given
     * is closed; false when it cannot be, or another has it ($busy 1 then).
     * @return resource|false
     */
    public static function hold(string $path, int $lock = LOCK_EX, ?int &$busy = null)
    {
        $busy = 0;
        $h    = self::open($path);
        if ($h !== false && !flock($h, $lock, $busy)) {
            fclose($h);
            return false;
        }
        return $h;
    }

    /**
     * Stores that can start again empty when their file is damaged (failed sign-ins, the new web sessions of the hour, the
     * audit's lines of refused requests this hour, how TLS went with each computer, the sessions' starts of the last minute
     * and the cuts seen): the others stop with an error. Before, a damaged auditlimit.json stopped every refused request of
     * someone not signed in with an error (500) instead of answering it, until it was removed by hand.
     */
    private const REBUILT = ['ratelimit', 'sessionlimit', 'auditlimit', 'tls', 'run/starts', 'run/cuts', 'rdg', 'run/rdg-fails', 'run/names'];

    /** Stores written often (failed sign-ins, new web sessions, refused requests): compact JSON. */
    private const COMPACT = ['ratelimit', 'sessionlimit', 'auditlimit', 'rdg', 'run/rdg-fails', 'run/names'];

    /**
     * Stores written too often to wait for the disk on each write (1-3 ms): those of every failed sign-in, new web session,
     * refused request or session start. Every other one is on the disk before it takes the store's place. Before, the
     * memory of how TLS went with each computer (tls) was not either: a crash right after its write left it cut, it started
     * again empty, and a computer that had spoken TLS was taken without it again (the downgrade it is kept to refuse).
     */
    private const NO_SYNC = ['ratelimit', 'sessionlimit', 'auditlimit', 'run/starts', 'run/cuts', 'rdg', 'run/rdg-fails', 'run/names'];

    /**
     * Levels of lists and objects a store may have: read with this depth, written with one less (json_decode counts one
     * level more than json_encode). Before, a store was written as deep as it came (an identity provider's keys, kept as
     * it sent them) and could then never be read again, nor written to put it right.
     */
    private const DEPTH = 64;

    /**
     * The data of $file ([] when it does not exist). A damaged file (cut by a full disk or a crash, edited by hand) stops
     * with an error naming it, instead of an anonymous JSON error, and an empty one is not taken for "no data" (no users
     * would have meant a first run): only the stores in REBUILT start again empty, the damaged file kept aside.
     */
    private static function load(string $file): array
    {
        clearstatcache();                         // (PHP 8.1/8.2: removed meanwhile by another process, still "there" to
                                                  // this one, which had asked before: then read as unreadable, an error)
        if (!is_file($file)) {
            return [];
        }
        $raw = file_get_contents($file);
        try {
            if ($raw === false || $raw === '') {
                throw new \JsonException($raw === false ? 'unreadable' : 'empty file');
            }
            $data = json_decode($raw, true, self::DEPTH, JSON_THROW_ON_ERROR);
            if (!is_array($data)) {               // "null" was taken for no data: no users, and the setup screen again
                throw new \JsonException('no object or list');
            }
            return $data;
        } catch (\JsonException $e) {
            $name = ltrim(substr($file, strlen(Config::dir('')), -5), '/');
            if (in_array($name, self::REBUILT, true)) {
                @rename($file, $file . '.damaged-' . date('Ymd-His'));
                error_log("MuDeskClient: data file $name.json damaged ({$e->getMessage()}), kept aside and started again");
                return [];
            }
            throw new RuntimeException("Data file $name.json damaged ({$e->getMessage()}): restore it from a backup", 0, $e);
        }
    }

    /**
     * A new id for a record kept as a key of a data file (users, a user's connections): 16 hex digits, never all of them
     * decimal. A key of only digits ("1234567890123456", about 1 in 1,800 ids) comes back from json_decode() as an
     * integer, not the text that was saved: a lookup by that id then compared differently (it showed at random in the tests).
     */
    public static function newId(): string
    {
        do {
            $id = bin2hex(random_bytes(8));
        } while (preg_match('/^[0-9]+$/D', $id));
        return $id;
    }

    public static function read(string $name): array
    {
        $file = self::file($name);
        clearstatcache();                             // (as in load(): what PHP 8.1/8.2 kept of it, not taken)
        if (!is_file($file) && !is_file($file . '.lock')) {
            return [];                                // (never written)
        }
        // (whether it is there, seen under its lock: a writer replacing it holds that, and on some file systems, as WSL's
        // /mnt/c, its name is missing for a moment meanwhile; before, it was read as empty then: "unknown connection")
        $l = self::lock($file, LOCK_SH);
        try {
            return self::load($file);
        } finally {
            flock($l, LOCK_UN);
            fclose($l);
        }
    }

    /**
     * Writes $data whole to $tmp, a new file that will take another's place; false when it could not (a full disk: a part
     * written is no store, no key). With $sync, on the disk before it takes that place: a power cut or a crash right after the
     * rename left an empty or cut users.json, settings.json... (the rename can reach the disk before the data).
     */
    public static function writeNew(string $tmp, string $data, bool $sync = true): bool
    {
        // made this account's only (umask), not only after it is written: before, another account of a shared server could
        // open it in the moment between (the users' store, password hashes and two-step secrets; a key) and read it whole
        $old = umask(0077);
        try {
            $h  = @fopen($tmp, 'xb');
            $ok = $h !== false && fwrite($h, $data) === strlen($data) && fflush($h) && (!$sync || fsync($h));
            $h !== false && fclose($h);
        } finally {
            umask($old);
        }
        @chmod($tmp, 0600);                           // (also where umask is not honoured) before it takes the file's place
        return $ok;
    }

    /** Read-modify-write under an exclusive lock. $fn receives the data by reference and may return a value. */
    public static function update(string $name, callable $fn): mixed
    {
        $file = self::file($name);
        $l    = self::lock($file, LOCK_EX);
        try {
            $data   = self::load($file);
            $result = $fn($data);
            $tmp    = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            // the stores written on every failed sign-in or refused request are kept compact (smaller, quicker under their
            // lock); the others indented, to be read by a person
            $pretty = in_array($name, self::COMPACT, true) ? 0 : JSON_PRETTY_PRINT;
            try {
                $json = json_encode($data, $pretty | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR, self::DEPTH - 1);
            } catch (\JsonException $e) {               // (written, "false" was an empty file that replaced the store; too deep, the store kept as it was)
                throw new RuntimeException('Cannot encode store ' . $name . ': ' . $e->getMessage(), 0, $e);
            }
            // (on the disk first, but for the stores written on every failed sign-in, refused request or session start)
            $durable = !in_array($name, self::NO_SYNC, true);
            $ok      = self::writeNew($tmp, $json, $durable);
            // on Windows a file another process has open cannot be replaced ("Access denied"): a reader that does not take the
            // lock (a backup being made, an antivirus) made the update fail at once (500). Tried again for up to half a second
            for ($i = 0; $ok && !@rename($tmp, $file); $i++) {   // (said by the exception below, not by a warning as well)
                $ok = $i < 50;
                $ok && usleep(10000);
            }
            if (!$ok) {
                @unlink($tmp);
                throw new RuntimeException('Cannot write store');
            }
            // and the rename itself, on Linux and macOS: the folder's entry flushed (Windows has no handle for a folder here;
            // NTFS logs the rename)
            if ($durable && DIRECTORY_SEPARATOR === '/' && ($d = @fopen(dirname($file), 'r')) !== false) {
                @fsync($d);
                fclose($d);
            }
            return $result;
        } finally {
            flock($l, LOCK_UN);
            fclose($l);
        }
    }

    /**
     * Deletes a store under its lock; the lock file stays (removed while another request waited on it, that one locked a
     * file no other request saw on Linux, or could not open it on Windows).
     */
    public static function delete(string $name): void
    {
        $file = self::file($name);
        if (!is_file($file)) {
            return;
        }
        $l = self::lock($file, LOCK_EX);
        try {
            @unlink($file);
        } finally {
            flock($l, LOCK_UN);
            fclose($l);
        }
    }
}
