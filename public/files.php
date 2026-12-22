<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

use MuDesk\{Audit, Auth, Config, Files, Http, Store, ZipStream};

require __DIR__ . '/../src/bootstrap.php';

Http::guard();
if (!Auth::hasCookie()) {             // signed out: no session file is made for the request
    Http::fail('auth', 401);
}
Auth::start();
$u = Auth::require();
$q = static fn(string $k): string => is_string($_GET[$k] ?? null) ? $_GET[$k] : '';   // a list (a[]=x) is not text: no warning
$a = $q('a');
$p = $q('p');

// a file replaced by an upload is written beside it first, under a name of its own (in its folder: put in its place by a
// rename at the last chunk). While that part is there, the user's quota counts both, and may be passed by the old file's
// size (a new version that fits once the old one is gone is taken near the quota); the old file's room comes back when the
// new one takes its place, the part's when it is removed. Before, the old file's room was given back with the first chunk
// and charged again when the part was dropped, which failed silently past the quota: a replacement started and dropped,
// again and again, gave endless room. One left half way is removed by the housekeeping after a day (Files::notePart)
$partOf   = static fn(string $path): string => Files::partOf($path);
$dropPart = static function (string $path) use ($u, $partOf): void {
    if (is_file($partOf($path))) {
        Files::delete($u['id'], $partOf($path));
    }
};

// images shown as such in the file manager (its thumbnails): only bitmap types, never as a page (no SVG, no HTML)
const VIEW = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp',
              'bmp' => 'image/bmp', 'avif' => 'image/avif'];

if ($a === 'download') {
    Auth::release();
    $file = Files::path($u['id'], $p);
    if ($file === null || !is_file($file)) {
        Http::fail('not_found', 404);
    }
    $type = !empty($_GET['view']) ? (VIEW[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? null) : null;
    if (!empty($_GET['view']) && $type === null) {
        Http::fail('not_found', 404);
    }
    @set_time_limit(0);                                   // wall time on Windows: a big file takes longer
    if ($type !== null) {                                 // a thumbnail: not a download each time the folder is shown
        // revalidated each time (Last-Modified, 304): kept for minutes, the next user of the browser could see it after sign-out
        $mtime = gmdate('D, d M Y H:i:s', (int)filemtime($file)) . ' GMT';
        header('Cache-Control: private, no-cache');
        header('Last-Modified: ' . $mtime);
        if (($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '') === $mtime) {
            http_response_code(304);
            exit;
        }
        header('Content-Type: ' . $type);
        header('Content-Length: ' . filesize($file));
        header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode(basename($file)));
        header("Content-Security-Policy: default-src 'none'; sandbox");
        // audited when sent whole, not when revalidated (304: a folder shown again writes nothing). Before, never: any file
        // renamed to .png, or written so by the remote computer through the drive, left without an audit line
        Audit::log('file_download', ['path' => $p, 'size' => filesize($file), 'view' => true], null, true);
        readfile($file);
        exit;
    }
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . filesize($file));
    header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode(basename($file)));
    header('Cache-Control: no-store');
    Audit::log('file_download', ['path' => $p, 'size' => filesize($file)], null, true);   // before sending: a download cut short counts too
    readfile($file);
    exit;
}

// the list of a request's body (null when it is no JSON, or has other lists in it: before, 4 MB of those took 245 MB)
$list = static fn(): mixed => json_decode(Http::body(), true, 2);

// ?p=folder&n[]=name...: those items of the folder (folders with all they hold) in one ZIP, made as it is sent. The page asks
// first (check=1, the names in the body: hundreds of names do not fit in an address, IIS takes 2 KB) and gets an id kept in
// the session for the download (z=id)
if ($a === 'zip') {
    if (!empty($_GET['check'])) {
        Auth::checkCsrf();
        $names = $list();
    } elseif (isset($_SESSION['zips'][$q('z')])) {
        [$p, $names] = $_SESSION['zips'][$q('z')];
        unset($_SESSION['zips'][$q('z')]);                  // used once: kept, 8 lists of 10,000 names weighed on every request
    } else {
        $names = $_GET['n'] ?? [];
    }
    $names   = is_array($names) && array_is_list($names) && count($names) <= 10000 ? $names : [];
    $entries = Files::zipEntries($u['id'], $p, $names);
    if ($entries === null) {
        Auth::release();
        Http::fail('not_found', 404);
    }
    $length = $entries === false ? null : ZipStream::length($entries);
    if ($length === null) {
        Auth::release();
        Http::fail('too_big');
    }
    if (!empty($_GET['check'])) {                          // asked first by the page: an error is shown there, not saved as a file
        $id = bin2hex(random_bytes(8));
        $_SESSION['zips'] = array_slice(($_SESSION['zips'] ?? []) + [$id => [$p, $names]], -8, null, true);
        Auth::release();
        Http::json(['size' => $length, 'id' => $id]);
    }
    Auth::release();
    $name   = count($names) === 1 ? (string)Files::clean((string)reset($names)) : (basename(Files::clean($p) ?: '') ?: 'MuDesk');
    @set_time_limit(0);
    header('Content-Type: application/zip');
    header('Content-Length: ' . $length);
    header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($name . '.zip'));
    header('Cache-Control: no-store');
    Audit::log('file_download', ['path' => $p, 'names' => array_slice(array_values($names), 0, 50), 'zip' => true,
        'size' => $length], null, true);
    $out = fopen('php://output', 'wb');
    ZipStream::write($entries, $out);
    fclose($out);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Http::fail('method', 405);
}
Auth::checkCsrf();
Auth::release();
$path = Files::path($u['id'], $p) ?? Http::fail('invalid_path');

switch ($a) {
    case 'list':      // ?count=1 (opened, refreshed): the folder counted again, so the quota counter takes in what changed by other means
        $items = Files::list($u['id'], $p) ?? Http::fail('not_found', 404);
        Http::json(['items' => $items, 'quota' => Files::quota()] + array_filter(['usage' => Files::listedUsage($u['id'], !empty($_GET['count']))],
            static fn($v) => $v !== null));

    case 'tree':      // body: JSON list of the folders open in the tree; their folders: [[folder, [names], more]...]
        $open = $list();
        if (!is_array($open) || !array_is_list($open) || count($open) > 200) {
            Http::fail('invalid_input');
        }
        Http::json(['dirs' => Files::subdirs($u['id'], $open, 2000)]);

    case 'move':      // ?p=from&to=destination: moved or renamed (the destination must not exist)
        // under the lock of the user's uploads: a file uploaded meanwhile to the destination was replaced by the move (a
        // rename replaces what is there; it was checked for just before)
        $lock = Store::lockFile(Config::dir('tmp/upload-' . $u['id'] . '.lock'));
        flock($lock, LOCK_EX);
        $to  = $q('to');
        $err = Files::move($u['id'], $p, $to);
        if ($err !== null) {
            Http::fail($err, $err === 'not_found' ? 404 : 400);
        }
        Audit::log('file_move', ['path' => $p, 'to' => Files::clean($to)], null, true);
        Http::json(['ok' => true]);

    case 'mkdirs':    // body: JSON list of folders under ?p= (an uploaded folder), parents included; existing ones kept
        $dirs = $list();
        if (!is_array($dirs) || !array_is_list($dirs) || count($dirs) > 1000) {
            Http::fail('invalid_input');
        }
        $err = Files::mkdirs($u['id'], $p, $dirs);
        if ($err !== null) {
            Http::fail($err, $err === 'not_found' ? 404 : 400);
        }
        Audit::log('file_mkdir', ['path' => $p, 'dirs' => count($dirs)], null, true);
        Http::json(['ok' => true]);

    case 'mkdir':
        $name = Files::clean($q('n'));
        if (!is_dir($path)) {
            Http::fail('not_found', 404);
        }
        if ($name === null || $name === '' || str_contains($name, '/') || file_exists($path . '/' . $name)) {
            Http::fail('invalid_name');
        }
        $err = Files::mkdir($u['id'], $path . '/' . $name, $path);   // (counted in the quota: Files::ENTRY)
        if ($err !== null) {
            Http::fail($err === 'quota' ? 'quota' : 'invalid_name');
        }
        Audit::log('file_mkdir', ['path' => rtrim($p, '/') . '/' . $name], null, true);
        Http::json(['ok' => true]);

    case 'delete':    // a folder goes with everything in it (the page asks first)
        $lock = Store::lockFile(Config::dir('tmp/upload-' . $u['id'] . '.lock'));   // after a chunk still being written (a cancelled upload)
        flock($lock, LOCK_EX);
        if ($path === Files::root($u['id'])) {
            Http::fail('invalid_path');
        }
        $dropPart($path);                 // its replacement being uploaded goes too (an upload cancelled: what arrived of it)
        if (!file_exists($path)) {
            Http::fail('not_found', 404);
        }
        $dir = is_dir($path);
        ignore_user_abort(true);          // (a folder with many files takes a while)
        @set_time_limit(0);
        Files::delete($u['id'], $path);
        Audit::log('file_delete', ['path' => $p, 'dir' => $dir], null, true);
        Http::json(['ok' => true]);

    case 'upload': // raw body, chunked: ?p=dir/name&o=offset
        $offset = (int)($_GET['o'] ?? 0);
        $last   = !empty($_GET['last']);
        if ($path === Files::root($u['id']) || is_dir($path)) {
            Http::fail('invalid_path');
        }
        if (!is_dir(dirname($path))) {
            Http::fail('not_found', 404);
        }
        $lock = Store::lockFile(Config::dir('tmp/upload-' . $u['id'] . '.lock'));   // one upload of the user at a time
        flock($lock, LOCK_EX);
        $in   = fopen('php://input', 'rb');
        $size = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);          // none with a chunked body: the copy below stops anyway
        // a file replaced stays until the new one is whole (see $partOf). Deleted first, as before, one a program of the
        // remote session had open (Windows) was only marked for deletion: the new one could not be made (invalid_path), and
        // the old one's data went once the program closed it
        if ($offset === 0) {
            $dropPart($path);                                     // (one left halfway: the browser closed, say)
        }
        $over = $offset === 0 ? is_file($path) : is_file($partOf($path));
        $dest = $over ? $partOf($path) : $path;
        if ($over && $offset === 0 && !$last) {
            Files::notePart($u['id'], substr($path, strlen(Files::root($u['id'])) + 1));
        }
        if ($offset !== 0 && (!is_file($dest) || filesize($dest) !== $offset)) {
            Http::fail('offset');
        }
        $counts = static fn(): int => is_file($path) ? Files::cost((int)filesize($path)) : 0;   // what the file there counts
        $old  = $over ? $counts() : 0;                            // the file replaced: the quota may be passed by it (see $partOf)
        $had  = $offset === 0 ? 0 : Files::cost($offset);         // (what came of this one before, counted already)
        $left = Files::quotaLeft($u['id'], $old);
        $room = $left === PHP_INT_MAX ? $left : $left + $had - $offset;   // bytes that fit: the first 4 KB are counted at once
        if ($left < Files::ENTRY - $had || $size > $room) {
            Http::fail('quota');
        }
        if ($offset === 0 && !$last) {                            // recorded from the first chunk, whatever the client sends later
            Audit::log('file_upload_start', ['path' => $p, 'size' => $size], null, true);
        }
        $out = @fopen($dest, 'ab');
        if ($out === false) {                                     // a name the file system refuses
            Http::fail('invalid_path');
        }
        $n = stream_copy_to_stream($in, $out, $room === PHP_INT_MAX ? null : $room + 1);
        fclose($out);
        clearstatcache(true, $dest);
        // the connection cut before its whole body came: none of it is kept, so the same piece can be sent again. Before, it was
        // taken as whole: a cut last piece put a file cut short in the place of the old one
        if ($n !== false && $n < $size) {
            Files::cutBack($dest, $offset);
            Http::fail('offset');
        }
        // charged once written (a session may have taken the room meanwhile); over the quota what this request wrote is dropped
        // (of a replacement, all of it: the old file stays, counted again)
        if ($n === false || $n > $room || !Files::charge($u['id'], Files::cost($offset + $n) - $had, $old)) {
            Files::cutBack($dest, $offset);
            $offset > 0 && $over && $dropPart($path);
            Http::fail('quota');
        }
        if ($last && $over) {
            // in its place; a file another process has open (Windows) cannot be replaced: tried again for half a second (a
            // thumbnail read), then the old one stays as it was (said as a file that could not be moved: open remotely)
            clearstatcache(true, $path);
            // the quota was let be passed by the old file's size because that room comes back now: what is really replaced
            // must give it back. Before, an old file moved away (or emptied) before the last chunk gave less, or nothing, and
            // the new one took its place all the same: the quota passed for good, by up to its size (twice the quota kept)
            if (!Files::fits($u['id'], $counts())) {
                $dropPart($path);
                Http::fail('quota');
            }
            for ($i = 0, $ok = false; !$ok; $i++) {
                // the old file's room given back as it goes (Files::freed: a session may be emptying it at this moment)
                Files::freed($u['id'], static function () use ($path, $dest, $counts, &$ok): int {
                    clearstatcache(true, $path);
                    $was  = $counts();
                    // (elsewhere a stream still open on the old file kept its bytes on the disk once replaced, its room given
                    // back: emptied through a handle of its own, as Files::remove does. Not on Windows: there a file open
                    // cannot be replaced)
                    $keep = $was > 0 && PHP_OS_FAMILY !== 'Windows' ? (@fopen($path, 'r+b') ?: null) : null;
                    $ok   = @rename($dest, $path);
                    if ($keep) {
                        $ok && ftruncate($keep, 0);
                        fclose($keep);
                    }
                    return $ok ? $was : 0;
                });
                if (!$ok && $i >= 50) {
                    $dropPart($path);
                    Http::fail('move_failed');
                }
                $ok || usleep(10000);
            }
            $dest = $path;
            clearstatcache(true, $path);
        }
        if ($last) {
            Audit::log('file_upload', ['path' => $p, 'size' => filesize($path)], null, true);
        }
        Http::json(['ok' => true, 'size' => filesize($dest)]);

    default:
        Http::fail('unknown_action', 404);
}
