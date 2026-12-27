<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

/*
 * RDP gateway endpoints.
 *  POST ?a=stream  JSON {c, sid, w, h, tz, password?, user?}  -> long binary response: [u8 type][u32 length][payload]...
 *  POST ?a=send&sid=...  binary message for the running session (input, resize, clipboard...), header X-MuDesk-Token
 *                        (a guest given control: its keyboard, mouse and touch, header X-MuDesk-Share)
 *  POST ?a=watch  JSON {link}  -> a guest's view of a shared session, the same frames (see Sessions::GUEST_FRAMES)
 *  POST ?a=replay JSON {sid}   -> a session's recording, for an administrator or an auditor, or for its user one they started (see Recording)
 */

use MuDesk\{Access, Audit, Auth, Config, Connections, Files, Http, Recording, Secret, Sessions, Settings, Store, Users, WakeOnLan, WebSocket};
use MuDesk\Rdp\{Bulk, Client, Cliprdr, Counted, Drdynvc, Gateway, ProtocolException, Rail, Rdpdr, Rdpsnd, Redirection, Trace, Transport};

require_once __DIR__ . '/../src/bootstrap.php';   // PHP's messages to the log only: a warning printed into the binary stream broke it
                                                   // (once: tools/ws-session.php loads it first for the WebSocket service)

/** A long binary response: nothing buffered or compressed on the way, and the request goes on to its end. */
function stream_start(): void
{
    @ini_set('zlib.output_compression', '0');
    @ini_set('output_buffering', '0');
    if (function_exists('apache_setenv')) {
        @apache_setenv('no-gzip', '1');
    }
    while (ob_get_level() > Http::$serviceBuffers) {   // (not the WebSocket service's own: on Windows the frames go through it)
        ob_end_clean();
    }
    set_time_limit(0);
    ignore_user_abort(true);
    header('Content-Type: application/octet-stream');
    header('Cache-Control: no-store, no-transform');
    header('X-Accel-Buffering: no');
}

Http::guard();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Http::fail('method', 405);
}
$a = (is_string($_GET['a'] ?? null) ? $_GET['a'] : '');

if ($a === 'send') { // hot path for input: no PHP session, authorised by the per-session token (a header: URLs are logged)
    $sid   = (is_string($_GET['sid'] ?? null) ? $_GET['sid'] : '');
    $guest = (string)($_SERVER['HTTP_X_MUDESK_SHARE'] ?? '');
    // the body read only once the request is the session's (its token, or a guest's link), and never past its largest:
    // post_max_size does not limit php://input, and a body read whole before the token was checked, from anyone, took the
    // memory up to memory_limit (a fatal error)
    // (as long as the request says: PHP 8.1 and 8.2 take the memory of the most asked for at once, 4 MB for each key)
    $read = static function (int $max): string {
        $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
        $b   = $len > $max ? '' : (string)@file_get_contents('php://input', false, null, 0, $len > 0 ? $len : $max + 1);
        return strlen($b) > $max ? '' : $b;
    };
    if ($guest !== '') {   // a guest given control: its keyboard, mouse and touch only, on a lane of its own (see Sessions::read)
        $share = Sessions::findShare($sid . '.' . $guest);
        $body  = $share !== null && $share[2] === 'control' ? $read(4096) : '';   // (a few keys or a short text)
        if (strlen($body) < 5 || !in_array(ord($body[4]), Sessions::GUEST_TYPES, true)) {
            http_response_code(404);
            exit;
        }
        http_response_code(Sessions::send($sid, pack('V', Sessions::GUEST_INPUT) . $share[1] . substr($body, 4)) ? 204 : 410);   // (whose: its share)
        exit;
    }
    // the body read only with the session's input token (see Sessions::tokenOk), and taken as Sessions::fromBrowser says
    // (the WebSocket service takes its messages the same way)
    $body = Sessions::tokenOk($sid, (string)($_SERVER['HTTP_X_MUDESK_TOKEN'] ?? '')) ? $read(4 * 1048576) : '';
    http_response_code($body === '' ? 404 : Sessions::fromBrowser($sid, $body));
    exit;
}

if ($a === 'watch') { // a guest's view of a shared session: no account, the secret of the link (in the body: URLs are logged)
    $in    = Http::input();
    $share = is_string($in['link'] ?? null) ? Sessions::findShare($in['link']) : null;
    $share = ($share[3]['via'] ?? '') === 'rdg' ? null : $share;   // (a native client's session: never shared, see api.php)
    // a guest holds a PHP process as a session does: within the limit of all users (before, not counted)
    $total = Settings::get('max_sessions_total');
    if ($share !== null && $total > 0 && Sessions::inUse() >= $total) {
        // (within the limits of someone not signed in, its link's own: before, a line at each try, without one)
        Audit::refused('share_join', ['sid' => $share[0], 'conn' => $share[3]['conn'] ?? '', 'owner' => $share[3]['user'] ?? '', 'share' => $share[1], 'reason' => 'busy'], null, $share[1]);
        Http::$auditFailures = false;
        Http::fail('busy', 503);
    }
    $c     = $share === null ? null : Sessions::watch($share[0], $share[1]);
    if ($c === null) {
        Http::fail('share_ended', 404);
    }
    [$sid, $id, $mode, $info] = $share;
    $log = ['sid' => $sid, 'conn' => $info['conn'] ?? '', 'owner' => $info['user'] ?? '', 'share' => $id, 'mode' => $mode];
    Audit::log('share_join', $log, null, true);
    stream_start();
    $st = json_encode(['watch' => $mode, 'owner' => $info['user'] ?? '', 'conn' => $info['conn'] ?? '', 'sid' => $sid, 'recording' => !empty($info['record'])]);
    echo pack('CV', 0, 2048), str_repeat("\0", 2048), pack('CV', Client::F_STATUS, strlen($st)), $st;   // (padding, as the owner's)
    flush();
    // the session's frames as they come, from its next connection (its arrival brings one); a keep-alive every 2 s
    // comes with them, so a guest that left is noticed. It ends with the session, or when the link is revoked.
    $started = time();
    stream_set_blocking($c, false);
    while (connection_aborted() === 0) {
        $r = [$c];
        $w = $e = null;
        if (@stream_select($r, $w, $e, 30) === false) {
            break;
        }
        $d = (string)fread($c, 1 << 17);
        if ($d === '' && feof($c)) {
            break;
        }
        echo $d;
        flush();
    }
    fclose($c);
    Audit::log('share_leave', $log + ['seconds' => time() - $started], null, true);
    exit;
}

if (!Auth::hasCookie()) {             // signed out: no session file is made for the request
    Http::fail('auth', 401);
}
Auth::start();
Auth::checkCsrf();
$user = Auth::require();

// clipboard files and print jobs of a session: kept until it ends and counted in the user's shared folder quota
$clipBytes = static fn(string $sid): int => Sessions::quotaBytes($sid);

if ($a === 'clipfile') { // chunked upload of clipboard files/images: ?sid=&n=<index|image.dib>&o=<offset>
    Auth::release();
    $sid  = (is_string($_GET['sid'] ?? null) ? $_GET['sid'] : '');
    $info = Sessions::info($sid);
    $name = (is_string($_GET['n'] ?? null) ? $_GET['n'] : '');
    $off  = (int)($_GET['o'] ?? 0);
    if ($info === null || $info['uid'] !== $user['id'] || !preg_match('/^(\\d{1,4}|image\\.dib)$/D', $name)) {
        Http::fail('session', 404);
    }
    $dir = Cliprdr::tmpDir($sid);
    is_dir($dir) || @mkdir($dir, 0700, true);   // (made meanwhile by another of its uploads: no warning; one not made, said below)
    $path = $dir . '/' . $name;
    // one at a time with the user's uploads: copied at once, each wrote up to the room left (then given back), and two
    // with the same file wrote into it together
    $lock = Files::uploads($user['id']);
    if ($off === 0) {
        if (is_file($path)) {                 // copied again: the old file gives its quota back
            Files::charge($user['id'], -(int)filesize($path));
            @unlink($path);
        }
    } elseif (!is_file($path) || filesize($path) !== $off) {
        Http::fail('offset');
    }
    $drop = static function () use ($user, $path, $off): void {   // the file goes, and what its pieces before counted
        Files::charge($user['id'], -$off);
        @unlink($path);
    };
    $ended = static function () use ($user, $sid, $dir, $clipBytes): void {   // the session ended meanwhile: what its end did not see goes now
        if (Sessions::info($sid) === null) {
            Files::charge($user['id'], -$clipBytes($sid));
            Files::remove($dir);
            Http::fail('session', 404);
        }
    };
    $left = Files::quotaLeft($user['id']);
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $left) {   // too big: refused before a byte is written
        $drop();
        Http::fail('quota');
    }
    // the whole piece come before any of it is written: one cut by the network leaves those before it as they were, and can
    // be sent again (as in files.php)
    [$in, $n] = Http::upload($left);
    if ($n > $left) {
        $drop();
        Http::fail('quota');
    }
    if ($n < (int)($_SERVER['CONTENT_LENGTH'] ?? 0)) {
        Http::fail('offset');
    }
    $out  = @Store::open($path, 'ab');
    if ($out === false) {                     // (before, a TypeError: an error 500 with a warning in the log)
        $ended();                             // (its folder gone with the session)
        $drop();                              // its folder cannot be written: what came of the file before goes
        Http::fail('data_dir', 500);
    }
    $whole = stream_copy_to_stream($in, $out, $n) === $n;   // (not: the host's disk full)
    fclose($out);
    if (!$whole || !Files::charge($user['id'], $n)) {   // charged once written: a session may have taken the room meanwhile
        $drop();
        Http::fail($whole ? 'quota' : 'offset');
    }
    $ended();
    Http::json(['ok' => true]);
}

if ($a === 'print') { // a document printed on the MuDeskPDF virtual printer
    Auth::release();
    $sid  = (is_string($_GET['sid'] ?? null) ? $_GET['sid'] : '');
    $info = Sessions::info($sid);
    $file = Cliprdr::tmpDir($sid) . '/print-' . (int)($_GET['job'] ?? 0);
    if ($info === null || $info['uid'] !== $user['id'] || !is_file($file)) {
        Http::fail('not_found', 404);
    }
    $pdf = (string)file_get_contents($file, false, null, 0, 4) === '%PDF';
    header('Content-Type: ' . ($pdf ? 'application/pdf' : 'application/octet-stream'));
    // made by the remote computer: never shown as a page of this site, even opened directly (the page fetches it)
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Content-Disposition: attachment');
    header('Content-Length: ' . filesize($file));
    header('Cache-Control: no-store');
    readfile($file);
    Audit::log('print_download', ['sid' => $sid, 'conn' => $info['conn'] ?? '', 'job' => (int)($_GET['job'] ?? 0), 'size' => filesize($file), 'pdf' => $pdf], null, true);
    exit;
}

if ($a === 'replay') { // a recorded session, for an administrator or an auditor (or its user, one they started): its frames with their times
    $ru   = Auth::require();
    Auth::release();
    $rsid = is_string(Http::input()['sid'] ?? null) ? Http::input()['sid'] : '';
    $info = Recording::toPlay($rsid, $ru);
    Audit::log('recording_view', ['sid' => $rsid, 'conn' => $info['conn'] ?? '', 'owner' => $info['user'] ?? ''], null, true);
    stream_start();
    $whole = Recording::read($rsid, static function (string $p): bool {
        echo $p;
        flush();
        return connection_aborted() === 0;
    });
    if ($whole) {                               // read to its end: a padding frame "end" says so
        echo pack('VCV', 0, 0, 3), 'end';
    }
    exit;
}

if ($a !== 'stream') {
    Http::fail('unknown_action', 404);
}

$in   = Http::input();
foreach (['sid', 'c', 'password', 'password_sealed', 'user', 'w', 'h', 'tz', 'trust', 'lang', 'replaces', 'rtoken'] as $k) {
    if (is_array($in[$k] ?? null)) {          // a text or a number: a list was the password "Array", with a PHP warning
        Http::fail('invalid_input');
    }
}
$dek  = Auth::dek();
$wid0 = Auth::wid();                          // (this sign-in: still there once the session is registered? see below)
$endsAt = time() + Auth::maxLeft();            // its 12 hours: no remote session outlives them (looked at in the loop below)
Auth::release();
$sid  = (string)($in['sid'] ?? '');
$conn = Connections::get($user['id'], (string)($in['c'] ?? ''));
if ($conn !== null && !empty($conn['occasional']) && !Auth::createsConns($user)) {
    $conn = null;                             // an occasional connection: only while the user may make connections
}
$occasional = !empty($conn['occasional']) ? ['occasional' => true] : [];   // (said in its audit lines)
// a balancing group (its computer and the others listed with it): the session goes to the one its user had last (within 8
// hours, where Windows keeps their session), else to the one with the fewest sessions (Connections::poolOrder), past one
// that does not answer (found once the session is admitted: see $poolOrder below); from here on that computer is the
// connection's: its sessions counted, recorded and limited, its certificate pinned apart from the connection's own
// computer's ($verify), its Wake-on-LAN only for that own computer
$poolMain = $poolWhy = $poolOf = null;
$poolOrder = [];
$poolAt    = static function (array $c, array $saved, string $host, int $port): array {   // ($poolMain, and $c at that computer)
    $own = strcasecmp($host, (string)$saved['host']) === 0 && $port === (int)$saved['port'];
    [$c['host'], $c['port'], $c['wol']] = [$host, $port, $own ? (string)($saved['wol'] ?? '') : ''];
    return [$own ? null : (string)$saved['host'], $c];
};
if ($conn !== null && ($conn['pool'] ?? []) !== []) {
    // (no name looked up and no computer probed before the admission: before, up to 21 of each, 1.5 s each, before any
    // limit was checked, also for a user at their limit or a gateway full)
    $poolOf    = $conn;
    $poolOrder = Connections::poolOrder($user['id'], $conn);
    [$pHost, $pPort, $poolWhy] = $poolOrder[0];
    [$poolMain, $conn] = $poolAt($conn, $poolOf, $pHost, $pPort);
}
// the administrator's rules for the computer of connection $c: its sessions recorded when it is recorded through another of
// the user's connections; which way its clipboard and files may go, the strictest of the user's connections to it (one of
// their own would be a way around an administrator's; neither way: none at all, see below). [$c with them, the ways]
$rulesOf = static function (array $c) use ($user): array {
    if (empty($c['record']) && Connections::recordedTarget($user['id'], $c)) {
        $c['record'] = true;
    }
    $w   = Connections::targetWays($user['id'], $c);
    $way = static fn(bool $in, bool $out): string => $in && $out ? 'both' : ($in ? 'to_remote' : ($out ? 'from_remote' : 'none'));
    [$c['clip_dir'], $c['files_dir']] = [$way($w[0], $w[1]), $way($w[2], $w[3])];
    return [$c, $w];
};
if ($conn !== null) {
    [$conn, [$clipIn, $clipOut, $filesIn, $filesOut]] = $rulesOf($conn);
}
if (!Users::withinHours($user)) {             // outside the user's sign-in hours: no new session (open ones go on)
    Audit::log('rdp_denied', ['conn' => $conn['name'] ?? '', 'reason' => 'outside_hours'] + $occasional, null, false);
    Http::$auditFailures = false;
    Http::fail('outside_hours', 403);
}

// admission before any output (a full gateway answers 503 at once, before opening a socket): the limits are checked and the
// session registered under one lock
$limit = $user['max_sessions'] ?: Settings::get('max_sessions_per_user');
$total = Settings::get('max_sessions_total');
$token = bin2hex(random_bytes(16));
$sess  = !Sessions::validSid($sid) || Sessions::info($sid) !== null || $conn === null ? 'invalid_request'
       : Sessions::register($sid, ['uid' => $user['id'], 'user' => $user['username'], 'conn' => $conn['name'], 'host' => $conn['host'], 'target' => Connections::targetKey($conn),
                                   'ip' => Http::clientIp(), 'token' => hash('sha256', $token), 'wid' => Auth::wid(), 'app' => ($conn['app'] ?? '') !== '', 'record' => !empty($conn['record']),
                                   'record_by' => empty($conn['record']) ? null : 'policy', 'mem_limit' => (string)ini_get('memory_limit')], $limit, $total,
                                   // (the session this browser had before it was cut off: its place given back, see Sessions::register)
                                   isset($in['replaces']) ? ['sid' => (string)$in['replaces'], 'token' => (string)($in['rtoken'] ?? '')] : null,
                                   // (the sessions with its computer at once, of all users: the administrator's, see Connections::targetLimit)
                                   $conn === null ? 0 : ($perTarget = Connections::targetLimit($conn)));
// the session cut off before ended without saying so (its process gone): said in the audit now (one still running says it)
if ($sess instanceof Sessions && $sess->replaced !== null && !$sess->replaced['running']) {
    Audit::log('rdp_end', ['conn' => (string)($sess->replaced['conn'] ?? ''), 'host' => (string)($sess->replaced['host'] ?? ''), 'reason' => 'lost',
        'sid' => (string)($sess->replaced['sid'] ?? '')] + $sess->replaced['missed'], null, false);
}
if ($sess === 'busy' || $sess === 'register_failed') {   // (the limit of all users reached; its registration not written)
    Audit::log('rdp_denied', ['conn' => $conn['name'], 'reason' => $sess] + ($sess === 'busy' ? ['limit' => $total] : []) + $occasional, null, false);
    Http::$auditFailures = false;             // logged just above
    Http::fail($sess, 503);
}

// signed out meanwhile (a sign-out, a password changed or reset, the account disabled, between release() and the
// registration): the sessions it ended were listed before this one was among them, so it ends here (Auth::stillSignedIn)
if ($sess instanceof Sessions && !Auth::stillSignedIn($wid0)) {
    $sess->close();
    Http::fail('auth', 401);
}

// ---------------------------------------------------------------- streaming response
stream_start();

// a shared session: what guests may see is copied for them while any watches ($outV), and sent with the owner's
$out     = $outV = '';
$outs    = [];                              // (over HTTP) the pieces before $out: see Http::send
$watched = false;
$rec     = null;                            // the session's recording, when the administrator records the connection
$recBy   = null;                            // ... who started it: 'policy' (the connection's), 'admin' or 'owner' (in the session)
$emit    = static function (int $type, string $payload) use (&$out, &$outs, &$outV, &$watched, &$rec): void {
    $h    = pack('CV', $type, $n = strlen($payload));
    $out .= $h;                               // (two appends: header . payload copied a large message once more)
    if ($n > 65536 - strlen($out) && Http::$serviceIn === null) {
        $outs[] = $out;
        $out    = $payload;
        if ($n > 65536) {
            $outs[] = $payload;
            $out    = '';
        }
    } else {
        $out .= $payload;
    }
    if ($watched && isset(Sessions::GUEST_FRAMES[$type])) {
        $outV .= $h;
        $outV .= $payload;
    }
    $rec?->frame($type, $payload);
};
$flush   = static function () use (&$out, &$outs, &$outV, &$watched, $sess): bool {
    if ($out !== '' || $outs !== []) {
        Http::send($out, $outs);
        $out  = '';
        $outs = [];
    }
    flush();
    if ($watched) {
        $sess->toViewers($outV);
        $outV = '';
    }
    return !Http::aborted();                  // (the browser left, or the session ended while it waited for it: Http::$ended)
};
$status = static function (array $s) use ($emit, $flush): void {
    $emit(Client::F_STATUS, json_encode($s));
    $flush();
};
$emit(0, str_repeat("\0", 2048)); // padding: makes some proxies start forwarding
$flush();

if ($sess === 'conn_in_use') {
    // its computer has as many sessions as the administrator allows: said with who has the first of them, since when (as its
    // card says: Connections::inUse), for a connection the administrator gives only. A user's own or occasional one is counted
    // here before its computer is checked against the allowed targets: who uses a computer they may not reach is not said
    $first = Connections::firstOn($conn);
    Audit::log('rdp_denied', ['conn' => $conn['name'], 'reason' => $sess, 'limit' => $perTarget] + $occasional, null, false);
    $status(['end' => $sess, 'by' => $first[0], 'since' => $first[1], 'limit' => $perTarget]);
    exit;
}
if (is_string($sess)) {
    Audit::log('rdp_denied', ($sess === 'too_many_sessions' ? ['conn' => $conn['name'], 'reason' => $sess, 'limit' => $limit]
        : ($sess === 'too_many_starts' ? ['conn' => $conn['name'], 'reason' => $sess, 'limit' => (int)Config::get('session_starts_per_minute')]
        : ['reason' => $conn === null ? 'unknown_connection' : 'invalid_session_id'])) + $occasional, null, false);
    $status(['end' => $sess]);
    exit;
}
// registered: every way out removes the session
$started = time();
$reason  = 'closed';
$detail  = $certHost = $certSha1 = null;
$ask     = [];                              // what its user has to choose first, for a computer that sends its data unsigned (see $verify)
$audit   = ['sid' => $sid, 'conn' => $conn['name']] + $occasional;   // context of every event of this RDP session
$drive   = null;
$localDir = null;   // [name, read only]: a folder of this computer shared from the browser (see Rdpdr::addLocal)
$cleaned = false;
$bytesIn = $bytesOut = 0;                  // of the connections before this one (made again for guests)
$recs    = [];                              // the recordings made in the browser whose video is not all here yet (see $startRec)
$cleanup = static function () use (&$cleaned, &$drive, &$rec, &$recs, $sess, $sid, $user, $clipBytes): void {
    if (!$cleaned) {
        $cleaned = true;
        foreach ($recs as $r) {                                // what waits is written, their details completed
            $r['rec']->close($r['end'] ?? []);
        }
        $rec?->close();
        $drive?->closeAll();                                   // the shared folder's files the server left open: closed, audited
        $drive?->removeLocal(false);                           // this computer's folder: its files still open audited
        $drive?->release();                                    // drive quota taken in advance and not used
        Files::charge($user['id'], -$clipBytes($sid));         // the clipboard files and print jobs go with the session
        $sess->close();
        Files::remove(Cliprdr::tmpDir($sid));
        Http::$over = null;                                   // (its end carried out: what its browser had not taken goes to it)
    }
};
// the session's end: written while it is still registered (a restore waits until no session is, Backup::restore: written
// after, the line went into the data the restore had just put in place), then all of it let go. The WebSocket service stopping
// meanwhile waits for it: before (1.5.0 too), one that told it to end between its line and the rest had its end written twice
$ended = static function (array $how, bool $ok = false) use ($cleanup, $audit, $sess): void {
    WebSocket::$ending = true;
    try {
        Audit::log('rdp_end', $audit + $how + Counted::missed($sess->counted->counts()), null, $ok);
    } finally {
        $cleanup();
        WebSocket::$ending = false;
    }
};
// a fatal error (memory, time limit) skips finally: the session files, clipboard files and print jobs stayed on disk
register_shutdown_function(static function () use (&$cleaned, $ended, $started): void {
    if (!$cleaned) {
        ini_set('memory_limit', (string)(memory_get_usage() + (16 << 20)));   // the memory of the failed request is still held
        $ended(['reason' => WebSocket::$stopped ? 'stopped' : 'fatal', 'seconds' => time() - $started]);   // (by the WebSocket service: see WebSocket::endOnStop)
    }
});
// a balancing group's computer that does not answer: the next one in its order, looked for only now that the session is
// admitted, 5 s in all (1.5 s each at most); none answering in time, the first. The one then taken brings its own rules
// and its own limit of sessions, its registration moved to it (Sessions::retarget: a computer at its limit refused)
if (count($poolOrder) > 1 && $conn['gw'] === '') {
    $until = microtime(true) + 5.0;
    foreach ($poolOrder as $n => [$pHost, $pPort]) {
        $left = $until - microtime(true);
        if ($n > 0 && $left <= 0) {
            break;
        }
        $pIp = Access::resolveTarget($pHost);
        if ($pIp === null || !Transport::reachable($pIp, $pPort, max(0.2, min(1.5, $left)))) {
            continue;
        }
        if ($n > 0) {
            [$pMain, $moved] = $poolAt($poolOf, $poolOf, $pHost, $pPort);
            [$moved, $pWays] = $rulesOf($moved);
            $perTarget = Connections::targetLimit($moved);
            $moveSaid  = Sessions::retarget($sid, (string)$moved['host'], Connections::targetKey($moved), $perTarget);
            if ($moveSaid !== 'ok') {
                $first = $moveSaid === 'conn_in_use' ? Connections::firstOn($moved) : ['', ''];
                Audit::log('rdp_denied', $audit + ['host' => $moved['host'], 'port' => $moved['port'], 'reason' => $moveSaid, 'pool' => 'failover']
                    + ($moveSaid === 'conn_in_use' ? ['limit' => $perTarget] : []), null, false);
                $cleanup();
                $status(['end' => $moveSaid] + ($moveSaid === 'conn_in_use' ? ['by' => $first[0], 'since' => $first[1], 'limit' => $perTarget] : []));
                exit;
            }
            !empty($moved['record']) !== !empty($conn['record']) && Sessions::recording($sid, !empty($moved['record']) ? 'policy' : null);
            [$conn, $poolMain, $poolWhy, [$clipIn, $clipOut, $filesIn, $filesOut]] = [$moved, $pMain, 'failover', $pWays];
        }
        break;
    }
}
// through a Remote Desktop Gateway: the gateway must be an allowed target (it reaches the computer, by its own rules)
$gw = $conn['gw'] !== '' ? Connections::gateway($conn['gw']) : null;
if ($conn['gw'] !== '' && $gw === null) {      // (one stored that is not a gateway: never straight to the computer instead)
    $cleanup();
    $status(['end' => 'gateway']);
    exit;
}
$ip = $gw !== null ? Access::resolveTarget($gw[0]) : Access::resolveTarget($conn['host']);
if ($ip === null) {
    Audit::log('rdp_denied', ['conn' => $conn['name'], 'host' => $gw[0] ?? $conn['host'], 'reason' => 'target_not_allowed'] + $occasional, null, false);
    $cleanup();
    $status(['end' => $gw !== null ? 'gateway_not_allowed' : 'target_denied']);
    exit;
}
// options chosen in the connect dialog override the saved ones; the redirections within what the administrator allows
// (Connections::max: before, a user turned on here what an administrator's connection had off)
$opts = (array)($in['opts'] ?? []);
$max  = Connections::max($conn, Auth::createsConns($user));
foreach (['audio', 'mic', 'clipboard', 'drive', 'printer'] as $k) {
    if (isset($opts[$k])) {
        $conn[$k] = (bool)$opts[$k] && ($max[$k] ?? true);
    }
}
// a clipboard or files that may go neither way (see Connections::targetWays): off, whatever was chosen (files through the
// clipboard too: Cliprdr)
$conn['clipboard'] = $conn['clipboard'] && $conn['clip_dir'] !== 'none';
$conn['drive']     = $conn['drive'] && $conn['files_dir'] !== 'none';
// the virtual printer's documents come out of the remote computer: only where files may come from it (before, also with
// files only to it, or neither way: a document printed there was offered to the browser all the same)
$conn['printer']   = $conn['printer'] && in_array($conn['files_dir'], ['both', 'from_remote'], true);
if (isset($opts['gfx'])) {
    $conn['gfx'] = Connections::gfxMode($opts['gfx']); // 'auto' is decided by the client after NLA (with 32 bpp when used)
}
if (in_array(Http::int($opts['bpp'] ?? 0), [15, 16, 24, 32], true)) {
    $conn['bpp'] = Http::int($opts['bpp']);
}
// phone keyboard through the clipboard: 'auto' is decided by the browser (phones and tablets)
$paste    = isset($opts['paste']) ? (bool)$opts['paste'] : Connections::pasteMode($conn['paste'] ?? 'auto') === 'on';
// the password sealed at once (see Secret) and taken out of what the request keeps (Http::takePassword): always, also when a
// saved one is used. Before, it stayed in the clear in the session's process for its whole length (its body, its JSON,
// this variable, the classes that sign in with it)
unset($in['password'], $in['password_sealed'], $in['gw_password'], $in['gw_password_sealed']);
$typed     = Http::takePassword((string)($_SERVER['HTTP_X_CSRF'] ?? ''));
$gwTyped   = Http::takePassword((string)($_SERVER['HTTP_X_CSRF'] ?? ''), 'gw_password');   // (the gateway's own account's)
$saved     = Settings::get('save_passwords') ? Connections::password($conn, $dek) : null;   // none used once the administrator forbids them
$fromSaved = $saved !== null;
$password  = $saved !== null ? Secret::of($saved) : $typed;
[$login, $domain] = Connections::splitUser($conn['user'] !== '' ? $conn['user'] : (string)($in['user'] ?? ''), $conn['domain']);
// the Remote Desktop Gateway's own account, when the connection has one (else the computer's, as before): its saved password
// or the one typed for it
if (($conn['gw_user'] ?? '') !== '') {
    [$gwLogin, $gwDomain] = Connections::splitUser((string)$conn['gw_user'], (string)($conn['gw_domain'] ?? ''));
    $gwSaved    = Settings::get('save_passwords') ? Connections::gwPassword($conn, $dek) : null;
    $gwPassword = $gwSaved !== null ? Secret::of($gwSaved) : $gwTyped;
} else {
    [$gwLogin, $gwDomain, $gwPassword] = [$login, $domain, $password];
}
$p        = $conn['perf'];
$perf     = ($p['wallpaper'] ? 0 : 0x1) | ($p['drag'] ? 0 : 0x2) | ($p['animations'] ? 0 : 0x4) | ($p['themes'] ? 0 : 0x8)
          | 0x20 | ($p['smoothing'] ? 0x80 : 0) | ($p['themes'] ? 0x100 : 0);
// what the connection gives the remote computer, and what of it goes to the computer connected to ($sharing): all, or, to
// one that sends its data unsigned (see $verify), only what its user ticked for that computer (`unsigned`: {its
// fingerprint: [names]}; the last one answered, until the computer says which it is)
$shared  = array_keys(array_filter(['clipboard' => $conn['clipboard'], 'server_folder' => $conn['drive'], 'local_folder' => $conn['drive'],
    'printer' => $conn['printer'], 'mic' => $conn['mic'], 'camera' => $conn['mic'] && !empty($in['cam'])]));
$chosen  = array_map(static fn(array $on): array => array_values(array_intersect($shared, array_filter($on, 'is_string'))),
    array_slice(array_filter((array)($in['unsigned'] ?? []), 'is_array'), -16, null, true));
$sharing = $chosen !== [] ? $chosen[array_key_last($chosen)] : $shared;
// RemoteApp: the program's windows (rail channel); on several screens too (the page's one is the primary monitor). With the
// graphics pipeline as for a desktop (HiDef RemoteApp: each window on a surface of its own, which the page puts where the
// window is: H.264 and the other codecs), its choice 'auto' (Windows 8.1 / 2012 R2 or later); config.php's
// 'remoteapp_graphics' => false keeps the bitmaps and drawing orders of before
$app = (string)($conn['app'] ?? '');
if ($app !== '') {
    $conn['gfx'] = Config::get('remoteapp_graphics') === false ? 'off' : 'auto';
}

// several monitors: [[x, y, w, h, primary], ...] relative to the primary monitor; the desktop is their bounding box
$monitors = Drdynvc::monitors((array)($in['mons'] ?? [])) ?? [];
if ($monitors) {
    [$in['w'], $in['h']] = Drdynvc::bounds($monitors);
}

$trace = !empty($opts['trace']) || Settings::get('trace_all');      // diagnostic mode
if ($trace) {
    Trace::cleanup();
    $trace = Trace::room();
}
try {
$tr = !$trace ? null : new Trace($sid, ['version' => MuDesk\VERSION, 'php' => PHP_VERSION, 'os' => PHP_OS_FAMILY, 'user' => $user['username'], 'conn' => $conn['name'],
    'host' => $conn['host'], 'ip' => $ip, 'port' => $conn['port'], 'gateway' => $gw !== null ? $gw[0] . ':' . $gw[1] : null, 'routing_token' => $conn['lb'] !== '', 'security' => $conn['security'], 'bpp' => $conn['bpp'], 'kbd' => sprintf('0x%x', $conn['kbd']),
    'audio' => $conn['audio'], 'mic' => $conn['mic'], 'clipboard' => $conn['clipboard'], 'paste' => $paste, 'drive' => $conn['drive'], 'printer' => $conn['printer'], 'gfx' => $conn['gfx'],
    'h264' => !empty($in['avc']), 'orders' => (bool)Config::get('drawing_orders'), 'compression' => Bulk::level(Config::get('bulk_compression')),
    'size' => ($in['w'] ?? 0) . 'x' . ($in['h'] ?? 0), 'monitors' => $monitors, 'browser' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200),
        'client' => array_slice((array)($in['diag'] ?? []), 0, 20)]);

// the client and its channels; made again, for the desktop as it is then, when a guest joins a shared session
// the sharpest picture on a screen that enlarges what it shows (125 %, 150 %...: the page asks for it by itself): the remote
// desktop with every pixel of the screen, Windows told to enlarge its text and icons as much (see Client::scale), so that it
// shows as large and sharp. More pixels: more bandwidth and more work for the remote computer, so only while this server has
// room (Sessions::roomForMore), on one screen and not for RemoteApp; else the size asked for taken back to the page's own pixels, at 100 % (the
// page then tells its user why it looks less sharp)
$askedScale = Http::int($in['scale'] ?? 100);
$scale      = in_array($askedScale, [125, 150, 175, 200], true) && !$monitors && ($conn['app'] ?? '') === '' && Sessions::roomForMore() ? $askedScale : 100;
if ($askedScale > 100 && $scale === 100) {
    [$in['w'], $in['h']] = [intdiv(Http::int($in['w'] ?? 1024) * 100, $askedScale), intdiv(Http::int($in['h'] ?? 768) * 100, $askedScale)];
}
$size  = [Http::int($in['w'] ?? 1024), Http::int($in['h'] ?? 768), $monitors];
$client = $dvc = $rail = $clip = $snd = null;
// the certificate of another computer than the connection's (a broker's redirection target, its gateway): pinned on its first
// use, as the connection's own; one the broker vouched for ($vouched: the target's certificate in its redirection) is the one
// to find there, at once (another is a changed certificate, even on a first use). The broker's word never replaces a
// certificate pinned before: a broker taken over could send the user to an impostor it vouched for (the user decides)
//
// A computer (or gateway) never seen is not trusted by itself: the connection stops before anything of the user is sent, and
// the page shows its fingerprints (SHA-256, and SHA-1 as Windows shows it) for the user to confirm (`trust`, the next time).
// Before, it was trusted at once: a man in the middle of that first connection got the password (or the NLA exchange)
$certEnd = static function (string $key, string $fp, string $sha1, ?string $host = null): never {
    throw new ProtocolException($fp . ' ' . ($sha1 !== '' ? $sha1 : '-') . ($host !== null ? ' ' . $host : ''), $key);
};
// $pinned: the one the user trusts for it, '' for none yet; $host null: the connection's own computer, else the page says which
$decide = static function (string $pinned, string $fp, string $sha1, ?string $vouched, ?string $host = null, bool $gateway = false) use ($conn, $user, $in, $audit, $certEnd): void {
    if ($pinned === $fp && ($vouched === null || hash_equals($vouched, $fp))) {
        return;
    }
    $of = $audit + ($host !== null ? ['host' => $host] : []);
    if (($in['trust'] ?? '') === $fp || ($pinned === '' && ($vouched !== null ? hash_equals($vouched, $fp) : Config::get('confirm_new_certificates') === false))) {
        Connections::trust($user['id'], $conn, $fp, $host, $gateway);
        Audit::log('cert_trusted', $of + ['fingerprint' => $fp, 'first_use' => $pinned === '']
            + ($vouched !== null ? ['vouched_by_broker' => hash_equals($vouched, $fp)] : []), null, true);
    } elseif ($pinned === '' && $vouched === null) {
        $certEnd('cert_new', $fp, $sha1, $host);
    } else {
        Audit::log('cert_mismatch', $of + ['expected' => $vouched ?? $pinned, 'received' => $fp], null, false);
        $certEnd('cert_changed', $fp, $sha1, $host);
    }
};
$pinFor = static function (string $host, string $fp, ?string $vouched = null, bool $gateway = false, string $sha1 = '') use ($conn, $user, $decide): void {
    $decide((string)(Connections::pins($user['id'], $conn)[1][Connections::certKey($host, $gateway)] ?? ''),   // (read again: pinned
        $fp, $sha1, $vouched, $host, $gateway);                                                                // meanwhile, too)
};
// a gateway's consent message (its terms of use): shown on the page, the session going on only if the user accepts it there
// (the page's answer comes as message 17; ten minutes at most, the browser checked meanwhile; leaving is declining). The
// session's other messages that come meanwhile are kept for the main loop ($held: a guest arriving, a link revoked, a
// resize; before, they were lost). The same terms accepted again at once in this session (the session is connected again
// when a guest joins, or a broker sends it elsewhere: the user would have had to accept them again, ten minutes at most)
$held     = [];
$accepted = [];
// why a message 5 (the user closed it) or 9 (ended: by an administrator, a sign-out, the same browser's next connection) ends it
$endOf    = static fn(string $m): string => ord($m[0] ?? "\0") === 5 ? 'user'
    : (in_array(substr($m, 1), ['signed_out', 'replaced'], true) ? substr($m, 1) : 'killed');
// why the session ends without its page asking, or null: looked at every 15 s, and each second while its browser does not
// take what is written to it (Http::held; $took: whether it took any of it since the last look. One that takes nothing gives
// its place back after a minute, as one that left without a word): then, only whether it was told to end; its account and its
// connection, four files read, every 15 s as well (as a tunnel's: RdGateway::serve)
Http::$over = $over = static function (?bool $took = null) use ($sess, $user, $conn, $started, $endsAt, $endOf): ?string {
    static $looked = 0;
    if (!$sess->heartbeat($took ?? true)) {
        // its registration gone: with an end told first, maybe not read yet (its browser's next connection, which takes its
        // place: before, said as stale, a failure); else removed as stale (the worker was held over a minute): ended, the page
        // connects again (no input reached it any more)
        foreach ($sess->ending() === null ? $sess->read() : [] as $m) {
            if (in_array(ord($m[0] ?? "\0"), [5, 9], true)) {
                return $endOf($m);
            }
        }
        return $sess->ending() === null ? 'stale' : $endOf($sess->ending());
    }
    if ($sess->ending() !== null) {
        return $endOf($sess->ending());
    }
    if ($took !== null && time() - $looked < 15) {
        return null;
    }
    $looked = time();
    // the account removed or disabled (also if the message that ends it was lost): the session ends. Not a new password:
    // every change ends the remote sessions that must end (Sessions::killUser), while an own change keeps those of the web
    // session that made it; comparing the session version here ended those too.
    $u = Users::get($user['id']);
    // (and the web session's 12 hours: before, only a request of its browser ended it, and one that asked nothing more kept
    // the session open)
    if ($u === null || !$u['enabled'] || time() >= $endsAt) {
        return 'signed_out';
    }
    // an administrator's connection deleted, or no longer given to this user: its session ends (as its tunnels of native
    // clients do; before, it went on for hours). Never for one only changed
    return Connections::isManaged((string)$conn['id']) && Connections::get($user['id'], (string)$conn['id'], $started) === null ? 'killed' : null;
};
// the session's messages while it connects (Transport::$waiting): its end at once, the others kept for the main loop (8 MB
// of them at most; past that they wait where they are). Before, read only once connected: an administrator's end, a
// disabled account's, waited through a wake-on-LAN (two minutes) and the sign-in, the password still sent to Windows.
// Once an end was read, said each time (and kept for the main loop): a channel's own catch may have taken it as its error
$keep     = static function () use ($sess, &$held, $endOf): void {
    static $ended = null;
    if ($ended !== null) {
        throw new ProtocolException('Ended while connecting', $ended);
    }
    foreach (array_sum(array_map('strlen', $held)) > 8 << 20 ? array_filter([$sess->ending()]) : $sess->read() as $m) {
        $held[] = $m;
        if (in_array(ord($m[0] ?? "\0"), [5, 9], true)) {
            throw new ProtocolException('Ended while connecting', $ended = $endOf($m));
        }
    }
};
$consent  = static function (string $text) use ($status, $sess, $audit, &$held, &$accepted): bool {
    if (isset($accepted[hash('sha256', $text)])) {
        Audit::log('gateway_consent', $audit + ['accepted' => true, 'again' => true], null, true);
        return true;
    }
    $status(['gateway_message' => $text, 'consent' => true]);
    for ($end = microtime(true) + 600, $ok = null, $why = 'timeout'; $ok === null && microtime(true) < $end;) {
        try {
            (Transport::$waiting)();                    // (the session's messages read there: see $keep)
        } catch (ProtocolException $e) {
            // closed, or ended meanwhile: said so, as the session's end (before, as terms not accepted: gateway_consent)
            $e->key === 'browser_closed' || Audit::log('gateway_consent', $audit + ['accepted' => false, 'why' => $e->key === 'user' ? 'closed' : 'ended'], null, false);
            throw $e;
        }
        foreach ($held as $k => $m) {
            if (ord($m[0] ?? "\0") === 17) {            // the page's answer
                $ok  = ($m[1] ?? "\0") === "\x01";
                $why = $ok ? 'accepted' : 'declined';
                unset($held[$k]);
                break;
            }
        }
        $held = array_values($held);
        if ($ok === null) {
            $r = $sess->streams();
            $w = $e = null;
            $r ? @stream_select($r, $w, $e, 0, 500000) : usleep(100000);
        }
    }
    $ok === true && $accepted[hash('sha256', $text)] = true;
    Audit::log('gateway_consent', $audit + ['accepted' => $ok === true] + ($ok === true ? [] : ['why' => $why]), null, $ok === true);
    return $ok === true;
};
// the gateway opened for the computer the client connects to (also one a broker sent it to)
$gwOpen = $gw === null ? null : static function (string $target, int $port) use ($gw, $ip, $gwLogin, $gwDomain, $gwPassword, $pinFor, $consent): Gateway {
    return new Gateway($gw[0], $ip, $gw[1], $gwLogin, $gwDomain, $gwPassword, $target, $port, Client::NAME,
        static fn(string $fp, string $sha1 = '') => $pinFor($gw[0], $fp, null, true, $sha1), $consent);
};
$redirect = null;                             // a connection broker's redirection being followed: [info, host, ip, the others, TLS scope, addresses tried]
$turn  = 0;                                   // the times it was connected again in this same session (see $anew)
$kept  = isset($in['replaces']) && is_array($in['kept'] ?? null) ? $in['kept'] : null;   // (see Client::keptComes)
$build = static function () use (&$turn, &$kept, &$client, &$dvc, &$rail, &$clip, &$snd, &$drive, &$size, &$redirect, &$localDir, &$watched, &$sharing, $sess, $tr, $conn, $ip, $gw, $gwOpen, $login, $domain, $password, $perf, $app, $in, $emit, $sid, $user, $scale): void {
    [$w, $h, $mons] = $size;
    $has      = static fn(string $k): bool => in_array($k, $sharing, true);
    $devices  = $has('server_folder') || $has('local_folder') || $has('printer');
    $channels = [];   // channel data is never compressed (no CHANNEL_OPTION_COMPRESS_RDP): only the gateway would need it
    if ($has('clipboard')) {
        $channels[] = ['cliprdr', 0xC0200000];
    }
    if ($devices) {
        $channels[] = ['rdpdr', 0x80000000];
    }
    if ($devices || $conn['audio'] || $has('mic') || $has('camera')) {   // the server only enables device redirection when rdpsnd exists
        $channels[] = ['rdpsnd', 0xC0000000];
    }
    $channels[] = ['drdynvc', 0xC0000000];
    if ($app !== '') {
        $channels[] = ['rail', 0xC0200000];
    }
    // no bulk compression while guests watch (the connection is made again when one joins) or the connection is recorded:
    // a compressed PDU goes to the page whole, read there, and so to them, the server's Save Session Info too (the Windows
    // account's domain and name, and its automatic reconnection cookie); uncompressed, that one is read here and never sent
    $zip = $watched || !empty($conn['record']) ? 0 : Bulk::level(Config::get('bulk_compression'));
    $co = [
        'host' => $conn['host'], 'ip' => $gw === null ? $ip : '', 'port' => $conn['port'], 'lb' => $conn['lb'], 'gateway' => $gwOpen, 'user' => $login, 'domain' => $domain, 'password' => $password,
        'width' => max(200, min($mons ? 32766 : 8192, $w & ~1)), 'height' => max(200, min($mons ? 32766 : 8192, $h)),
        'monitors' => $mons, 'scale' => $mons ? 100 : $scale,
        'bpp' => $conn['bpp'], 'kbd' => $conn['kbd'], 'audio' => $conn['audio'], 'mic' => $has('mic'), 'orders' => (bool)Config::get('drawing_orders'), 'gfx' => $conn['gfx'], 'compression' => $zip, 'perf' => $perf, 'security' => $conn['security'],
        'tzBias' => max(-840, min(840, Http::int($in['tz'] ?? 0))), 'clientName' => Client::NAME, 'channels' => $channels, 'app' => $app,
        'vm' => $conn['vm'] !== '' ? $conn['vm'] . ($conn['vm_enhanced'] ? ';EnhancedMode=1' : '') : '', 'console' => !empty($conn['console']),
        // how TLS went with a computer behind a gateway: remembered for that gateway only (see Client::connect)
        'tlsScope' => $gw !== null ? '@gw:' . strtolower($gw[0]) . ':' . $gw[1] : '',
    ];
    $o = $redirect === null ? $co : Client::redirected($co, $redirect[0], $redirect[1], $redirect[2]);
    $o['tlsScope'] .= $redirect[4] ?? '';           // (a broker's computer at the address it gave: see $follow)
    $client = new Client($o, $emit);
    $client->trace = $tr;
    // the same page connected again after a cut, to a computer that said when the user was in (the page saw it), with the
    // password (without one, it is typed on Windows' own screen)
    $client->holdInput = isset($in['replaces']) && !$password->isEmpty() ? Client::holdFor($in['logon'] ?? null) : 0.0;
    if ($kept !== null) {                          // (what the page kept while it connected again comes first)
        $client->keptComes($kept, !empty($in['logon']));
    }
    // the camera with the microphone (one option), if the browser has one; its name in Windows in the language of the page;
    // H.264 when the browser encodes it (about a tenth of the bytes of JPEG)
    $dvc = new Drdynvc($client, !empty($in['avc']), $has('mic'), $conn['touch'],
        $has('camera') ? (($in['lang'] ?? '') === 'en' ? 'MuDesk camera' : 'Cámara de MuDesk') : null, !empty($in['cam_h264']));
    $dvc->turn = $turn & 255;                 // (a redirection followed, or a computer that did not answer, after it too)
    $client->addChannel($dvc);
    $rail = $app !== '' ? new Rail($client, $app, (string)($conn['app_args'] ?? ''), !empty($in['again']), !empty($in['resume'])) : null;   // it may be running there
    if ($rail) {
        $client->addChannel($rail);
        if ($mons && ($main = Rail::mainMonitor($mons))) {
            $rail->workArea(...$main);                  // several screens: the work area is the page's monitor (with its taskbar)
        }
    }
    // (which way the clipboard and the files may go: the administrator's, for each connection)
    $clip = $has('clipboard') ? new Cliprdr($client, $sid, $conn['name'], $conn['clip_dir'], $conn['files_dir'], $sess->counted) : null;
    if ($clip) {
        $client->addChannel($clip);
        // pastes text through the remote clipboard (see Client::pasteText), where this computer's may go there; else typed
        // character by character (before, through the clipboard all the same: the phone keyboard's text, a guest's)
        $client->paster = $clip->takesIn() ? $clip->typeText(...) : null;
    }
    $drive = !$devices ? null : new Rdpdr($client, $user['id'], $has('server_folder'), $has('printer'), Cliprdr::tmpDir($sid), $sid, $conn['name'],
        ($in['lang'] ?? '') === 'en' ? 'Shared folder' : 'Carpeta compartida',   // in the language of the page
        $conn['files_dir'], $has('local_folder'), $sess->counted);   // (read only, or write only, for the remote computer)
    if ($drive) {
        $client->addChannel($drive);
        $localDir !== null && $drive->addLocal(...$localDir);   // (this computer's folder, shared before a connection made again)
    }
    $snd = $conn['audio'] ? new Rdpsnd($client) : null;   // (its confirms sent as each block is played: see Rdpsnd::tick)
    $snd && $client->addChannel($snd);
};
$build();
} catch (Throwable $e) {
    error_log('MuDeskClient: ' . $e);
    $ended(['reason' => 'internal']);
    $status(['end' => 'internal']);
    exit;
}
// connected again in this same session: every page decodes anew, told which time this is (see Drdynvc::gfxAck)
$anew = static function () use ($build, $emit, &$turn): void {
    $turn++;
    $build();
    $emit(Client::F_RESET, chr($turn & 255));
};

$status(['token' => $token, 'trace' => $trace] + ($sharing !== $shared ? ['sharing' => $sharing] : []));
// recorded connection: the page is told (and says so) before anything is shown; no recording, no session
if (!empty($conn['record'])) {
    Recording::cleanup();
    $rec = Recording::start($sid, ['uid' => $user['id'], 'user' => $user['username'], 'conn' => $conn['name'], 'host' => $conn['host'], 'started_as' => 'policy']);
    if ($rec === null) {
        Audit::log('rdp_denied', ['conn' => $conn['name'], 'reason' => 'record_failed'] + $occasional, null, false);
        $cleanup();
        $status(['end' => 'record_failed']);
        exit;
    }
    $status(['recording' => true, 'record_by' => 'policy']);
    $recBy = 'policy';
}
Audit::log('rdp_connect', $audit + ['host' => $conn['host'], 'target_ip' => $ip, 'port' => $conn['port'], 'rdp_user' => ($domain !== '' ? "$domain\\" : '') . $login,
    'password' => $fromSaved ? 'saved' : 'typed', 'security' => $conn['security'], 'gateway' => $gw[0] ?? null, 'routing_token' => $conn['lb'] !== '',
    'gateway_account' => $gw === null ? null : (($conn['gw_user'] ?? '') !== '' ? 'own' : 'same'),
    'size' => ($in['w'] ?? 0) . 'x' . ($in['h'] ?? 0), 'monitors' => max(1, count($monitors)), 'bpp' => $conn['bpp'],
    'audio' => $conn['audio'], 'mic' => $conn['mic'], 'clipboard' => $conn['clipboard'], 'paste' => $paste, 'drive' => $conn['drive'], 'printer' => $conn['printer'],
    'clip_dir' => $conn['clip_dir'], 'files_dir' => $conn['files_dir'],
    'gfx' => $conn['gfx'], 'h264' => !empty($in['avc']), 'compression' => !empty($conn['record']) ? 0 : Bulk::level(Config::get('bulk_compression')), 'orders' => (bool)Config::get('drawing_orders'), 'trace' => $trace]
    + ($rec !== null ? ['recording' => true] : []));
// while the host is slow to answer, a browser that left gives the worker back at once (PHP only sees it when writing: an
// empty keep-alive frame each second of waiting); the session also stays fresh in the registry meanwhile
Transport::$waiting = static function () use ($emit, $flush, $sess, $keep): void {
    $sess->heartbeat();
    $emit(6, '');
    if (!$flush()) {
        throw new ProtocolException('Browser closed during the connection', Http::$ended ?? 'browser_closed');
    }
    $keep();                                  // (an end asked for meanwhile: now, not once connected)
};
try {
    // Wake-on-LAN: a computer with a MAC address that does not answer is sent the packet and waited for (up to two minutes,
    // the packet again every 30 s); the browser is told, and a browser that leaves frees the worker as during a connection.
    // The packet goes only to the whole network or to an address the targets allow.
    $wake = $conn['wol'] !== '' && $gw === null ? WakeOnLan::target($conn['wol_ip']) : null;   // (behind a gateway: not this network)
    if ($wake !== null && ($wake[0] === WakeOnLan::ALL || Access::resolveTarget($wake[0]) !== null) && !Transport::reachable($ip, $conn['port'], 2.0)) {
        $sent = WakeOnLan::send($conn['wol'], ...$wake);
        Audit::log('wol_sent', $audit + ['mac' => $conn['wol'], 'to' => implode(':', $wake)], null, $sent);
        $status(['waking' => true]);
        $until = microtime(true) + WakeOnLan::WAIT;
        $again = microtime(true) + WakeOnLan::RETRY;
        while (microtime(true) < $until) {
            $t = microtime(true);
            if (Transport::reachable($ip, $conn['port'], 1.0)) {
                break;
            }
            (Transport::$waiting)();
            if (microtime(true) >= $again) {
                WakeOnLan::send($conn['wol'], ...$wake);
                $again = microtime(true) + WakeOnLan::RETRY;
            }
            usleep((int)max(0, 1e6 - (microtime(true) - $t) * 1e6));   // one try a second (a refused connection answers at once)
        }
    }
    // a connection broker's redirection: to the computer it names, or, with a routing token and no address, back to the one
    // that sent it (MS-RDPBCGR 1.3.8), with its token, session and cookie. Without a gateway, the first of the computers it
    // names that are allowed targets (by address first, as Windows' own client), each tried in turn while one cannot be
    // reached (a broker names every address of its computer, some of them out of this server's reach); through one, by name
    // first (the gateway's policies name the computers, and decide)
    // a computer the administrator keeps stricter than this connection's (recorded, the clipboard or the files one way only,
    // a limit of sessions at once: see the admission above) is never gone to by a redirection: those rules were checked for
    // the connection's own computer only (before, a broker, or a computer of the user's that sent one, took the session to
    // a recorded computer unrecorded, its clipboard both ways, out of its limit)
    $clipUsed  = $conn['clipboard'];
    $filesUsed = $conn['clipboard'] || $conn['drive'] || $conn['printer'];
    $stricter  = static function (string $host) use ($user, $conn, $clipIn, $clipOut, $filesIn, $filesOut, $clipUsed, $filesUsed): bool {
        $peer = ['host' => $host, 'port' => $conn['port'], 'clip_dir' => 'both', 'files_dir' => 'both', 'vm' => $conn['vm']];
        if (empty($conn['record']) && Connections::recordedTarget($user['id'], $peer)) {
            return true;
        }
        $w    = Connections::targetWays($user['id'], $peer);
        $have = [$clipUsed && $clipIn, $clipUsed && $clipOut, $filesUsed && $filesIn, $filesUsed && $filesOut];
        if ([$have[0] && $w[0], $have[1] && $w[1], $have[2] && $w[2], $have[3] && $w[3]] !== $have) {
            return true;
        }
        return Connections::targetKey($peer) !== Connections::targetKey($conn) && Connections::targetLimit($peer) > 0;
    };
    // the next of the computers a broker names ($left, taken out of it) that is an allowed target and not a stricter one:
    // [its name, the address connected to, how its TLS is told apart], null when none is left; $why: what the last refused
    // was. Each name looked up only here, once those before it did not answer (before, all of them before the first was tried:
    // with its addresses there, a session waited a minute or more for a DNS that does not answer the computer's name); the
    // name its addresses are given is, before the first, only to compare it with a rule on that port ($stricter)
    $nextOf = static function (array $info, array &$left, array $tried, string &$why = '') use ($gw, $stricter): ?array {
        $fqdn = (string)($info['fqdn'] ?? '');
        $fqdn = strlen($fqdn) <= 253 && preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?$/D', $fqdn) ? $fqdn : '';
        while (($t = array_shift($left)) !== null) {
            Transport::tick();               // (a name looked up may take seconds: see $connectTo)
            $a = $gw !== null ? '' : Access::resolveTarget($t);
            if ($a === null || ($a !== '' && in_array($a, array_map('strtolower', $tried), true))) {
                continue;
            }
            // its addresses named by the computer's name the broker gave too (TargetFQDN): that name for Kerberos, TLS and the
            // certificate's pin, the address checked connected to (before, Kerberos found no realm for an address: NTLM,
            // which a domain that turns NTLM off refuses). How TLS went there is remembered for that name at that address
            // only (third: see Client::connect; before, any server could name itself so, and what it did was remembered for
            // the computer of that name, for every user)
            $to = $a !== '' && $fqdn !== '' && filter_var($t, FILTER_VALIDATE_IP) !== false ? [$fqdn, $t, '@' . strtolower($t)] : [$t, $a, ''];
            // (by its name, and by the address connected to)
            if (!$stricter($to[0]) && ($a === '' || !$stricter($to[1]))) {
                return $to;
            }
            $why = 'redirect_stricter';
        }
        return null;
    };
    $follow = static function (Redirection $r, bool $late = false) use (&$redirect, $conn, $gw, $ip, $login, $audit, $nextOf): void {
        $late && Access::forget();            // (maybe hours after the session started: its names looked up again)
        $left = $targets = Client::redirectTargets($r->info, $gw !== null);
        $why  = 'target_not_allowed';
        $to   = $targets === [] ? [$redirect[1] ?? $conn['host'], $redirect[2] ?? ($gw !== null ? '' : $ip), $redirect[4] ?? '']   // (the same computer)
            : $nextOf($r->info, $left, [], $why);
        if ($to === null) {
            Audit::log('rdp_denied', $audit + ['host' => $targets[0], 'reason' => $why, 'redirected' => true]
                + ($late && $why === 'redirect_stricter' ? ['late' => true] : []), null, false);
            throw new ProtocolException($targets[0], 'target_denied');
        }
        Audit::log('rdp_redirect', $audit + ['to' => $to[0], 'target_ip' => $to[1] !== '' ? $to[1] : null, 'session' => $r->info['session'],
            'routing_token' => $targets === [] && $r->info['lb'] !== null, 'user_changed' => ($r->info['user'] ?? '') !== '' && strcasecmp($r->info['user'], $login) !== 0]
            + ($late ? ['late' => true] : []), null, true);
        $redirect = [$r->info, $to[0], $to[1], $left, $to[2], [$to[1]]];
    };
    // the bytes of a connection that ends, added once (then zeroed: the end adds what the last one has; before, a redirection
    // refused added its connection's twice)
    $tally = static function () use (&$client, &$bytesIn, &$bytesOut): void {
        if (isset($client->t)) {
            $bytesIn  += $client->t->bytesIn;
            $bytesOut += $client->t->bytesOut;
            $client->t->bytesIn = $client->t->bytesOut = 0;
        }
    };
    // connected, following a broker's redirections (at most 3 in a row), and once more with a computer that gets less, or
    // more, than what was offered to it (see $verify); the bytes of each connection counted
    $connectTo = static function (callable $verify) use (&$client, &$redirect, &$drive, $build, $follow, $nextOf, $audit, $tally): void {
        // what a computer opened of the shared folder before it sent the client on: closed and audited, as once connected
        $left = static function () use (&$drive): void {
            $drive?->closeAll();
            $drive?->removeLocal(false);
            $drive?->release();
        };
        for ($hop = $again = 0; ; ) {
            // between a computer that does not answer and the next one it named (up to 32, 8 s each): the session kept alive,
            // its page closed or its end seen. Before, after a minute it no longer counted for its user's limit, and nothing
            // ended it before the last one
            Transport::tick();
            try {
                $client->connect($verify);
                return;
            } catch (Redirection $r) {
                $tally();
                $client->disconnect();
                $left();
                if ($hop++ >= 3) {
                    throw new ProtocolException('Too many redirections', 'redirect');
                }
                $follow($r);
                $build();
            } catch (ProtocolException $e) {
                // a broker's computer that cannot be reached (or that the gateway does not reach): the next one it named
                $next = $e->key !== 'sharing';
                $to   = in_array($e->key, ['unreachable', 'gateway_denied'], true) && $redirect !== null ? $nextOf($redirect[0], $redirect[3], $redirect[5]) : null;
                if ($next ? $to === null : $again++ > 3) {
                    throw $next ? $e : new ProtocolException('Another computer answers each time', 'protocol');   // (one each hop)
                }
                if (isset($client->t)) {
                    $tally();
                    $client->disconnect();
                }
                $left();
                if ($next) {
                    Audit::log('rdp_redirect', $audit + ['to' => $to[0], 'target_ip' => $to[1] !== '' ? $to[1] : null, 'instead_of' => $redirect[1], 'reason' => $e->key], null, true);
                    $redirect = [$redirect[0], $to[0], $to[1], $redirect[3], $to[2], [...$redirect[5], $to[1]]];
                }
                $build();
            }
        }
    };
    // whether a broker sent the client to another computer than the connection's (or than the one chosen of its group)
    $sent = static function () use (&$redirect, $conn): bool { return $redirect !== null && strcasecmp($redirect[1], $conn['host']) !== 0; };
    // each computer's certificate checked against the one pinned for it, read again each time (a guest's join, a broker's
    // redirection back to a computer already seen)
    $certify = static function (string $fp, string $sha1 = '') use ($conn, $user, $in, $audit, $sess, &$redirect, $sent, $pinFor, $decide, $certEnd, $ip, $gw, $poolMain): void {
        $sess->heartbeat();                   // mid-connection: the loop's first one comes 15 s after it
        if ($poolMain !== null && !$sent()) {   // (not one it sent the client to: below)
            // another computer of its balancing group: the certificate an administrator fixed for it only, else its own,
            // pinned for the user apart from the connection's own computer's (as a broker's computers)
            $fixed = Connections::fixedCert((string)$conn['host'], (int)$conn['port'], $gw === null ? (string)$ip : '');
            if ($fixed === null) {
                $pinFor($conn['host'] . ':' . $conn['port'], $fp, null, false, $sha1);
            } elseif (!hash_equals($fixed, strlen($fixed) === 40 ? $sha1 : $fp)) {
                Audit::log('cert_mismatch', $audit + ['host' => $conn['host'], 'expected' => $fixed, 'received' => $fp, 'fixed_by_admin' => true], null, false);
                $certEnd('cert_unexpected', $fp, $sha1, (string)$conn['host']);
            }
            return;
        }
        $vouched = $redirect[0]['cert'] ?? null;   // the certificate the broker gave for the computer it sent the client to
        if ($sent()) {
            // another computer of the broker's: the certificate an administrator fixed for it only (before, the user was asked,
            // and could take another), else its own, pinned for the user
            $fixed = Connections::fixedCert((string)$redirect[1], (int)$conn['port'], $gw === null ? (string)$redirect[2] : '');
            if ($fixed === null) {
                $pinFor($redirect[1], $fp, $vouched, false, $sha1);
            } elseif (!hash_equals($fixed, strlen($fixed) === 40 ? $sha1 : $fp)) {
                Audit::log('cert_mismatch', $audit + ['host' => $redirect[1], 'expected' => $fixed, 'received' => $fp, 'fixed_by_admin' => true], null, false);
                $certEnd('cert_unexpected', $fp, $sha1, $redirect[1]);
            }
            return;
        }
        $pinned = Connections::pins($user['id'], $conn)[0];   // (an occasional connection's: the user's for its computer)
        // the certificate an administrator fixed for this computer (by its name or its address, in any connection to it): that
        // one only, whatever was pinned or the user would trust; never asked
        $fixed   = Connections::fixedCert((string)$conn['host'], (int)$conn['port'], $gw === null ? (string)$ip : '');   // (through a
        $isFixed = $fixed !== null && hash_equals($fixed, strlen($fixed) === 40 ? $sha1 : $fp);   // gateway, $ip is the gateway's)
        // an administrator who trusts it for every user (the page's box): fixed for any connection to this computer, also in
        // place of one fixed before (a certificate renewed); once (the page sends it again when it connects again)
        if (!$isFixed && ($user['role'] ?? '') === 'admin' && !empty($in['trust_all']) && ($in['trust'] ?? '') === $fp) {
            Connections::fixCert((string)$conn['host'], (int)$conn['port'], $fp, (string)$user['username'], $gw === null ? [(string)$ip] : []);
            Audit::log('cert_fixed', $audit + ['host' => $conn['host'], 'port' => (int)$conn['port'], 'fingerprint' => $fp], null, true);
            [$fixed, $isFixed] = [$fp, true];
        }
        if ($fixed !== null) {
            if ($isFixed) {
                $pinned !== $fp && Connections::trust($user['id'], $conn, $fp);
                $gw === null && Connections::seenAt((string)$conn['host'], (int)$conn['port'], (string)$ip);   // (its address now)
                return;
            }
            Audit::log('cert_mismatch', $audit + ['expected' => $fixed, 'received' => $fp, 'fixed_by_admin' => true], null, false);
            $certEnd('cert_unexpected', $fp, $sha1);
        }
        $decide($pinned, $fp, $sha1, $vouched);
    };
    // ... and what goes to it. A computer that sends its data unsigned (Standard RDP Security's level "Low": someone in the
    // network can pass for it once connected) gets what the connection gives only as its user chose for that computer: not
    // asked yet, the connection stops before anything of the user is sent and the page asks (in the certificate's dialog
    // when there is one). What was offered to it not being that, connected again with that only. Before, it had it all: who
    // was in between used the clipboard, the shared folders, the printer, the microphone and the camera
    $told   = null;                           // (the computer whose choice was audited last: once, not at each guest's join)
    $verify = static function (string $fp, string $sha1 = '', bool $unsigned = false) use (&$client, &$redirect, &$sharing, &$ask, &$told, $sent, $certify, $certEnd, $shared, $chosen, $conn, $poolMain, $audit, $status): void {
        // (what the gateway's policy forbids is not asked about)
        $of   = ['clipboard' => 'clipboard', 'server_folder' => 'drive', 'local_folder' => 'drive', 'printer' => 'printer', 'mic' => '', 'camera' => 'pnp'];
        $risk = $unsigned ? array_values(array_filter($shared, static fn(string $k): bool => !in_array($of[$k], $client->denied, true))) : [];
        $ask  = isset($chosen[$fp]) ? [] : $risk;
        $certify($fp, $sha1);
        $at = $sent() ? $redirect[1] : ($poolMain !== null ? (string)$conn['host'] : null);
        if ($ask !== []) {
            $certEnd('rdp_unsigned', $fp, $sha1, $at);
        }
        $gets = $risk !== [] ? $chosen[$fp] : $shared;
        if ($risk !== [] && $told !== $fp) {
            $told = $fp;
            Audit::log('unsigned_consent', $audit + ['host' => $at ?? $conn['host'], 'fingerprint' => $fp, 'shared' => array_values(array_intersect($risk, $gets)), 'refused' => array_values(array_diff($risk, $gets))], null, true);
        }
        if ($gets !== $sharing) {
            $sharing = $gets;
            $status(['sharing' => $sharing]);
            throw new ProtocolException('Connected again with what this computer gets', 'sharing');
        }
    };
    $connectTo($verify);
    $sess->heartbeat();                       // a connection over 45 s was taken for stale and its files removed
    if ($poolWhy !== null) {                  // (its user's next session goes back to this computer of the group)
        Connections::poolRemember($user['id'], (string)$conn['id'], (string)$conn['host'], (int)$conn['port']);
    }
    Audit::log('rdp_start', $audit + ['host' => $conn['host'], 'fingerprint' => $client->certFingerprint, 'gfx_used' => $client->gfx,
        'server' => $client->serverVersion ? implode('.', $client->serverVersion) : null] + ($rec !== null ? ['recording' => true] : [])
        + ($redirect !== null ? ['redirected_to' => $redirect[1]] : []) + ($client->denied !== [] ? ['gateway_denied' => $client->denied] : [])
        + ($poolWhy !== null ? ['pool' => $poolWhy, 'pool_of' => $poolMain ?? $conn['host']] : [])   // (a balancing group's: why this one)
        + ($client->kerberos ? ['nla' => 'kerberos'] : []) + ($client->rdpSecurity !== null ? ['rdp_security' => $client->rdpSecurity] : [])
        + ($client->scale() > 100 ? ['scale' => $client->scale()] : [])   // (the sharpest picture: more pixels sent)
        + (($g = $client->t->gw) !== null ? ['gateway_transport' => $g->transport, 'gateway_sign_in' => $g->auth] : []), null, true);
    // reconnecting before the hosting's cut (rdp_renew): the seconds left before this process reaches the time the hosting
    // let the last ones last (Sessions::cutLimit), for the page to connect again quietly before then
    // (not through the WebSocket service: the hosting does not end its sessions so)
    $cutAt = Settings::get('rdp_renew') && Http::$serviceIn === null ? Sessions::cutLimit() : null;
    // the desktop asked for, in its pixels (with the sharpest picture, the screen's): said with the statuses that reach the
    // guests watching and the recordings, whose pages measure the graphics surfaces against it (as the owner's page does
    // with its own: see stream-worker.js); the largest said counts
    $area = static function () use (&$size, &$client): int {
        $k = max(1, ($client?->scale() ?? 100) / 100);
        return (int)ceil($size[0] * $size[1] * $k * $k);
    };
    $kept = null;                              // (once: not in the connections made again in this session)
    $status(['connected' => true, 'cert' => $client->certFingerprint, 'name' => $client->nameMark(), 'scale' => $client->scale(), 'area' => $area()]
        + ($cutAt !== null ? ['renew_in' => max(0, (int)round($cutAt - (microtime(true) - (float)($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)))))] : []));

    // a recording started in the session (an administrator from the active sessions, or its user when allowed: see
    // api.php): made at once in the user's browser, of what its page shows and plays (no new connection: the stream's
    // frames cannot start halfway), the page told by its number ($recGen) and sending its video in numbered pieces on its
    // out-of-order lane (message 22); stopped, the page sends what it has left, then it is closed, also while the next one
    // is made (before, that one closed it as it was, and what it had left was lost). One the connection's or an
    // administrator's is stopped only by an administrator.
    // $recs, by their number: ['rec' => it, 'next' => the piece of its video expected next, 'end' => how it was stopped
    // (null: being made, it is $rec)]
    $recGen   = 0;                           // the page's recordings in this session, the last one's number
    $closeRec = static function (int $gen, bool $failed) use (&$recs): void {
        $recs[$gen]['rec']->close(($recs[$gen]['end'] ?? []) + ($failed ? ['failed' => true] : []));
        unset($recs[$gen]);
    };
    $startRec = static function (array $w) use (&$rec, &$recBy, &$recGen, &$recs, $closeRec, $sid, $user, $conn, $audit, $status, $area): void {
        if (count($recs) >= 16) {            // (a page that never sends the rest: 16 stopped wait for it, the oldest closed as it is)
            $closeRec(array_key_first($recs), true);
        }
        Recording::cleanup();
        $id  = Recording::newId();
        $rec = Recording::start($id, ['sid' => $sid, 'uid' => $user['id'], 'user' => $user['username'], 'conn' => $conn['name'], 'host' => $conn['host'],
            'by' => $w['by'], 'started_as' => $w['as'], 'kind' => 'video']);
        if ($rec === null) {
            Audit::log('recording_start', $audit + ['by' => $w['by'], 'as' => $w['as'], 'reason' => 'record_failed'], null, false);
            $status(['recording' => false, 'record_error' => 'record_failed']);
            return;
        }
        [$recBy, $recGen] = [$w['as'], $recGen % 65535 + 1];
        $recs[$recGen] = ['rec' => $rec, 'next' => 0, 'end' => null];
        Audit::log('recording_start', $audit + ['rec' => $id, 'by' => $w['by'], 'as' => $w['as'], 'recording' => true], null, true);
        Sessions::recording($sid, $recBy);                 // (after its audit line: whoever sees it recorded finds that line)
        $status(['recording' => true, 'record_by' => $recBy, 'record_video' => $recGen, 'area' => $area()]);
    };
    $stopRec = static function (string $by, bool $asAdmin, ?string $failed = null) use (&$rec, &$recBy, &$recGen, &$recs, $closeRec, $sid, $audit, $status): void {
        if ($rec === null || ($recBy !== 'owner' && !$asAdmin && $failed === null)) {
            return;
        }
        Audit::log('recording_stop', $audit + ['rec' => $rec->sid, 'by' => $by, 'recording' => true] + ($failed !== null ? ['reason' => $failed] : []),
            null, $failed === null);
        Sessions::recording($sid, null);
        $status(['recording' => false] + ($failed !== null ? ['record_error' => $failed] : []));
        if (!$rec->video) {
            $rec->close(['stopped_by' => $by] + ($failed !== null ? ['failed' => true] : []));   // (the stream's frames: all of it is here already)
        } else {
            $recs[$recGen]['end'] = ['stopped_by' => $by];
            $failed !== null && $closeRec($recGen, true);
        }
        $rec = $recBy = null;
    };
    $idle     = Settings::get('rdp_idle_minutes') * 60;
    $lastIn   = $lastBeat = time();
    $lastPing = microtime(true);
    $lastMem  = 0;                           // (its memory noted at the first heartbeat, then once a minute)
    $controlAt = [];                         // the shares with control: when their guests last used it (or came)
    $visible  = true;                        // the owner's page is seen (else the server stops drawing, unless guests watch)
    $watchers = 0;
    $io       = false;                       // something printed, or files through the shared folder (see Rdpdr::busy)
    $joinWanted = $guestUsed = false;          // a guest waiting to be shown the session; a guest's input taken
    $lateHops   = 0;                           // a broker's redirections once the session was up
    $lastJoin   = 0.0;
    while (true) {
        $r = [...$client->t->streams(), ...$sess->streams()];   // (through a gateway, its socket too)
        $e = null;
        $due = $client->sendInput();             // typed text goes out one character at a time
        $client->t->pump();                      // what the client wrote, into the gateway's tunnel
        $w = $client->t->writeStreams() ?: null; // (and the gateway's socket while frames wait for it)
        $played = $snd?->tick();                 // the sound's confirms, as each block is played
        @stream_select($r, $w, $e, 0, (int)(min($sess->polling() ? 0.02 : 1.0, $due ?? 1.0, $played ?? 1.0) * 1e6));
        $client->t->pump();                      // what came out of the tunnel, to the client (once it ended: what came before
                                                 // the end, then the end, which poll() sees as a remote computer that closed)
        if (($g = $client->t->gw) !== null && $g->messages !== []) {   // the gateway's service messages: shown on the page
            foreach ($g->messages as $text) {
                $status(['gateway_message' => $text]);
            }
            $g->messages = [];
        }
        try {
            $polled = $client->poll();
        } catch (Redirection $late) {            // a broker's redirection once the session is up (signed in on its logon
            if (++$lateHops > 3) {               // screen, without NLA): followed, as when connecting; every page decodes anew
                throw new ProtocolException('Too many redirections', 'redirect');
            }
            $flush();
            $outV      = '';
            $tally();
            $client->disconnect();
            $drive?->closeAll();                 // (the shared folder's files the server left open: closed, audited)
            $drive?->removeLocal(false);         // (its files still open audited; the folder shared again on the new one)
            $drive?->release();
            $dvc->stopCapture();                 // (the browser lets go of its microphone and camera until asked again)
            $follow($late, true);
            $anew();
            $connectTo($verify);
            $sess->heartbeat();
            continue;
        }
        if (!$polled) {
            $reason = $client->errorInfo ? 'error_info' : 'disconnected';
            break;
        }
        if (!$flush()) {                         // the frames go out first: the history catches up after the input
            $reason = Http::$ended ?? 'browser_closed';
            break;
        }
        $pointer = null;
        foreach ([...array_splice($held, 0), ...$sess->read($r)] as $m) {   // (those kept during a consent first)
            $type = ord($m[0] ?? "\0");
            $client->guestIn = $type === 0x22;
            if ($type >= 0x20) {                    // not from the owner's page (see Sessions::read)
                if ($type === 0x22 && in_array(ord($m[17] ?? "\0"), Sessions::GUEST_TYPES, true)) {
                    $controlAt[substr($m, 1, 16)] = time();   // (its control used now)
                    $m    = substr($m, 17);          // a guest given control: its keyboard, mouse and touch, as the owner's
                    $type = ord($m[0]);
                    $guestUsed = true;
                    if (($type === 7 || $type === 8) && !$client->takesGuestText($m, $paste)) {
                        continue;                    // a guest cannot queue minutes of typed text (see takesGuestText)
                    }
                } else {
                    if ($type === 0x21) {            // a guest came: shown the session once connected again (below)
                        $id = substr($m, 1);
                        $sh = (Sessions::info($sid)['shares'] ?? [])[$id] ?? null;
                        if ($rail === null && $sh !== null) {
                            $joinWanted = true;
                            ($sh['mode'] ?? '') === 'control' && $controlAt[$id] ??= time();   // (unused from now on: its control lost
                                                                                                // after the administrator's minutes)
                        } else {                     // (revoked meanwhile; RemoteApp is not shared)
                            $sess->dropViewers($id);
                        }
                    } elseif ($type === 0x20) {      // a link revoked: its guests let go
                        $sess->dropViewers(substr($m, 1));
                        $guestUsed && $client->releaseModifiers();   // (a key it held stays pressed otherwise)
                    } elseif ($type === 0x23) {      // the recording started or stopped (api.php: who, and as what)
                        $rw = json_decode(substr($m, 1), true);
                        if (!is_array($rw)) {
                            continue;
                        }
                        $as = ($rw['as'] ?? '') === 'admin' ? 'admin' : 'owner';
                        if (empty($rw['on'])) {
                            $stopRec((string)($rw['by'] ?? ''), $as === 'admin');
                        } elseif (($rec === null || ($recBy === 'owner' && $as === 'admin')) && $rail === null) {   // (RemoteApp: its windows are no one picture)
                            // (an administrator's while the user records: the user's ends, theirs starts, which only an
                            // administrator stops. Before, it was answered as started, and nothing was)
                            $recBy === 'owner' && $stopRec((string)($rw['by'] ?? ''), true);
                            $startRec(['by' => (string)($rw['by'] ?? ''), 'as' => $as]);
                        }
                    }
                    continue;
                }
            }
            if ($type === 1 && strlen($m) >= 2) {
                $lastIn = time();
                $client->input(substr($m, 2), ord($m[1]));
                ($watched || $rec) && ($pointer = Client::mouseAt(substr($m, 2)) ?? $pointer);   // shown to the guests, recorded
            } elseif ($type === 7) {                // typed text: characters as [pause ms, event count, length, events]
                $lastIn = time();
                for ($o = 1; $o + 3 <= strlen($m); $o += 3 + ord($m[$o + 2])) {
                    $client->input(substr($m, $o + 3, ord($m[$o + 2])), ord($m[$o + 1]), ord($m[$o]));
                }
            } elseif ($type === 8 && strlen($m) <= 1048577) {   // several characters at once from an on-screen keyboard (UTF-8)
                $lastIn = time();
                $client->pasteText(substr($m, 1), $paste);   // pasted with the option "phone keyboard through the clipboard", else typed
            } elseif ($type === 12 && $clip?->takesIn() && strlen($m) <= 1048577) {   // a text of the clipboard history (UTF-8): always pasted
                $lastIn = time();
                $client->pasteText(substr($m, 1));
            } elseif ($type === 2 && strlen($m) >= 5) {
                $wh          = unpack('vw/vh', $m, 1);
                if ($dvc->resize($wh['w'], $wh['h'])) {
                    $client->resized($wh['w'], $wh['h']);
                    $size = [$wh['w'], $wh['h'], []];
                    $rail?->workArea($wh['w'], $wh['h']);    // maximized windows fill the new size
                    // (only when made, as with several monitors: before, a size refused, or a computer without the display
                    // control channel, was said resized too)
                    Audit::log('rdp_resize', $audit + ['size' => $wh['w'] . 'x' . $wh['h']]);
                    $status(['area' => $area()]);
                }
            } elseif ($type === 13 && strlen($m) <= 4096) {   // several monitors, each the size of its window: JSON [[x, y, w, h, primary], ...]
                $mons = Drdynvc::monitors((array)json_decode(substr($m, 1), true));
                if ($mons !== null && $dvc->resizeMonitors($mons)) {
                    [$bw, $bh] = Drdynvc::bounds($mons);
                    $client->resized($bw, $bh);
                    $size = [$bw, $bh, $mons];
                    if ($rail && ($main = Rail::mainMonitor($mons))) {
                        $rail->workArea(...$main);          // RemoteApp: the page's monitor, its taskbar left out
                    }
                    Audit::log('rdp_resize', $audit + ['size' => "{$bw}x{$bh}", 'monitors' => count($mons)]);
                    $status(['area' => $area()]);
                }
            } elseif ($type === 14 && $rail && strlen($m) <= 1024) {   // RemoteApp: the desktop synced; a window brought to the front, minimized...
                $rail->command(substr($m, 1));
            } elseif ($type === 3) {
                $visible = ($m[1] ?? "\1") !== "\0";
                $client->suppressOutput($visible || $watched);
            } elseif ($type === 4 && $clip) {
                $clip->fromBrowser(substr($m, 1));
            } elseif ($type === 6) {                // a whole picture; 1: H.264's, which needs a key frame: both ways, since
                if (($m[1] ?? '') === "\1") {       // a server may take no notice of the layout it already has
                    $dvc->again($size[2]);
                }
                $client->refresh();
            } elseif ($type === 23) {               // (all that the page kept while it connected again is before this)
                $client->keptAll();
            } elseif ($type === 10 && strlen($m) >= 9) {
                $dvc->gfxAck(substr($m, 1, 9));
            } elseif ($type === 16 && strlen($m) <= 62) {   // multitouch: a frame of the fingers on the screen (Rdpei)
                $lastIn = time();                            // (in use: a session used only with the fingers ended as idle)
                $dvc->touchData(substr($m, 1));
            } elseif ($type === 15) {               // microphone: 16-bit PCM or IMA ADPCM, in the format the browser was told (F_MIC)
                $heard = $dvc->micData(substr($m, 1));
                if ($heard !== '' && $rec !== null) {   // what the remote computer heard, recorded with the session's sound (as PCM)
                    $rec->frame(Recording::MIC, $dvc->micPcm($heard));
                }
            } elseif ($type === 18) {               // camera: u8 its start (F_CAM), an H.264 or JPEG picture at the size it was told; nothing, it could not open it
                $dvc->camData(substr($m, 1));
            } elseif ($type === 22 && strlen($m) >= 8) {   // the page's recordings: u16 which one, u32 the piece's number, u8 flags, the video's next bytes
                ['g' => $g, 'n' => $n, 'f' => $f] = unpack('vg/Vn/Cf', $m, 1);
                if (isset($recs[$g]) && $n >= $recs[$g]['next']) {   // (one sent twice, or of a recording closed: left out)
                    // a piece missing (lost on the way, or left out by a page that gave up): what comes after it cannot be
                    // read, so the recording ends there, whole up to it
                    $of  = $recs[$g]['rec'];
                    $gap = $n > $recs[$g]['next'];
                    if (!$gap) {
                        $o = 8;
                        if ($n === 0 && $f & 1 && strlen($m) >= 10) {   // the first: u16 length + JSON, what the page records
                            $o += 2 + unpack('v', $m, 8)[1];
                            $of->describe((array)json_decode(substr($m, 10, $o - 10), true));
                        }
                        $recs[$g]['next'] = $n + 1;
                        strlen($m) > $o && $of->frame(Recording::VIDEO, substr($m, $o));
                    }
                    // ended: the rest after it was stopped (2); else the page cannot record or gave up (4), a piece missing,
                    // more than a video makes (a page filling the disk), or the page stopped on its own: stopped, said why
                    $failed = $gap || $f & 4 || $of->overRate();
                    if ($failed || $f & 2) {
                        $recs[$g]['end'] !== null ? $closeRec($g, $failed) : $stopRec('', true, 'record_page');
                    }
                }
            } elseif ($type === 19 && strlen($m) >= 2 && strlen($m) <= 300) {   // this computer's folder: 1 shared (u8 read only + name), 0 no longer
                if ($m[1] === "\1" && strlen($m) >= 3) {
                    if ($drive?->addLocal(substr($m, 3), $m[2] !== "\0")) {
                        $localDir = [substr($m, 3), $m[2] !== "\0"];
                    } else {                         // (no shared folder in this session, or the gateway's policy forbids drives)
                        $status(['local_folder' => 'refused']);
                    }
                } elseif ($m[1] === "\0") {
                    $drive?->removeLocal();
                    $localDir = null;
                }
            } elseif ($type === 20) {               // ... its answer to a request (F_DRIVE): u32 the request's number, the answer
                $drive?->localReply(substr($m, 1));
            } elseif ($type === 21) {               // ... the first answer of a listing, with its other names (answered here)
                $drive?->localList(substr($m, 1));
            } elseif ($type === 11) {               // diagnostic note from the browser (decoder errors, statistics)
                $client->trace?->log('browser', (array)json_decode(substr($m, 1, 4000), true));
            } elseif ($type === 5 || $type === 9) {
                $reason = $endOf($m);
                break 2;
            }
        }
        if ($pointer !== null) {
            if ($watched) {
                $outV .= pack('CV', Client::F_POINTER, 4) . $pointer;
            }
            $rec?->frame(Client::F_POINTER, $pointer);
        }
        // a guest came: at most one reconnection each 10 s (a link opened and closed in a loop kept the desktop stopping)
        $joined = $joinWanted && microtime(true) >= $lastJoin + 10;
        if ($joined) {
            $joinWanted = false;
            $lastJoin   = microtime(true);
            $joined     = $sess->joiningCount() > 0;   // (a guest gone meanwhile: nothing to show)
        }
        if ($joined) {
            // a guest came: the connection is made again so that every page starts from the same picture (the graphics
            // pipeline's surfaces, caches and video cannot be joined halfway); Windows keeps the session meanwhile, as after
            // a dropped connection. The owner's page sees the desktop stop for a moment.
            $flush();                            // the old connection's last frames, to whoever saw it
            $outV    = '';                       // (nothing left over for the guests from before)
            $watched = $sess->admitViewers() > 0;
            $tally();
            $client->disconnect();
            $drive?->closeAll();                 // (the shared folder's files the server left open: closed, audited)
            $drive?->removeLocal(false);         // (its files still open audited; the folder shared again on the new one)
            $drive?->release();
            $dvc->stopCapture();                 // (the browser lets go of its microphone and camera until asked again)
            $anew();
            $status(['viewers' => $watchers = $sess->viewerCount(), 'area' => $area()]);
            Sessions::report($sid, ['viewers' => $watchers]);   // (for the administration's status)
            $connectTo($verify);                 // (each computer's pinned certificate: the same as when it started)
            $sess->heartbeat();
        }
        if ($sess->viewerCount() !== $watchers) {   // a guest left: the owner's page says how many watch
            $watchers = $sess->viewerCount();
            $watched  = $watchers > 0;
            $watched || $outV = '';
            $status(['viewers' => $watchers]);
            Sessions::report($sid, ['viewers' => $watchers]);
            $watched || $visible || $client->suppressOutput(false);
            $guestUsed && $client->releaseModifiers();
        }
        $client->catchUp();                      // the history of what was forwarded, now that frames and input went out
        $clip?->tick();
        if ($drive && $drive->busy() !== $io) {      // (the page does not connect again meanwhile)
            $status(['io' => $io = !$io]);
        }
        $rec?->tick();
        foreach ($recs as $r) {
            $r['rec']->tick();
        }
        if ($rec?->failed && $recBy === 'policy') {   // the connection's recording cannot be written: no recording, no session
            $reason = 'record_failed';
            break;
        }
        if ($rec?->failed) {                     // one started in the session: it stops, the session goes on
            $stopRec('', true, 'record_failed');
        }
        $now = time();
        $rail?->tick();                          // RemoteApp: the program asked for if the browser did not report the desktop
        // a keep-alive every 2 s: the page takes a stream with nothing for 4 s as cut off by the network and connects again
        // (before, every 10 s: a network gone without a word left the desktop still until the browser gave up)
        if (microtime(true) - $lastPing >= 2) {
            $emit(6, '');
            $lastPing = microtime(true);
        }
        if ($now - $lastBeat >= 15) {
            if (($why = $over()) !== null) {
                $reason = $why;
                break;
            }
            $lastBeat = $now;
            // a link past its time: its guests let go (as revoked); a guest given control that has not used it for the
            // administrator's minutes: it watches on, told why
            foreach (Sessions::expiredShares($sid) as $id) {
                if (Sessions::unshare($sid, $id)) {
                    unset($controlAt[$id]);
                    Audit::log('share_expire', $audit + ['share' => $id], null, true);
                }
            }
            $ctlIdle = (int)Settings::get('share_control_idle_minutes') * 60;
            $lost    = $sess->endIdleControls($sid, $controlAt, $now, $ctlIdle, static function () use ($sid): string {
                $i  = Sessions::info($sid) ?? [];
                $st = (string)json_encode(['watch' => 'view', 'owner' => $i['user'] ?? '', 'conn' => $i['conn'] ?? '', 'sid' => $sid,
                    'recording' => !empty($i['record']), 'control_ended' => 'idle']);
                return pack('CV', Client::F_STATUS, strlen($st)) . $st;
            });
            foreach ($lost as $id) {
                $guestUsed && $client->releaseModifiers();   // (a key it held stays pressed otherwise)
                Audit::log('share_control_end', $audit + ['share' => $id, 'reason' => 'idle', 'minutes' => intdiv($ctlIdle, 60)], null, true);
            }
            if ($now - $lastMem >= 60) {         // its memory, for the administration's status
                Sessions::report($sid, ['mem' => memory_get_usage(), 'mem_peak' => memory_get_peak_usage()]);
                $lastMem = $now;
            }
        }
        if ($idle > 0 && $now - $lastIn > $idle) {
            $reason = 'idle';
            break;
        }
        if (!$flush()) {
            $reason = Http::$ended ?? 'browser_closed';
            break;
        }
    }
} catch (Redirection) {                         // a broker's redirection once connected: not followed there
    $reason = 'redirect';
} catch (ProtocolException $e) {
    $reason = $e->key;
    $client->trace?->log('error', ['key' => $e->key, 'message' => $e->getMessage()]);
    if (in_array($e->key, ['cert_changed', 'cert_new', 'cert_unexpected', 'rdp_unsigned'], true)) {   // its fingerprints, and which computer when
        [$detail, $certSha1, $certHost] = explode(' ', $e->getMessage(), 3) + [1 => '-', 2 => null];   // it is not the connection's own
    }
} catch (Throwable $e) {
    $reason = 'internal';
    error_log('MuDeskClient: ' . $e);
    $client->trace?->log('internal error', ['message' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine(),
        'stack' => array_map(static fn($f) => basename($f['file'] ?? '?') . ':' . ($f['line'] ?? 0) . ' ' . ($f['function'] ?? ''), array_slice($e->getTrace(), 0, 12))]);
} finally {
    Transport::$waiting = null;               // (ended: nothing more to look at)
    if (isset($client->t)) {
        $client->disconnect();
    }
    $client->trace?->close(['reason' => $reason, 'errorInfo' => sprintf('0x%08x', $client->errorInfo), 'seconds' => time() - $started,
        'bytesIn' => $bytesIn + (isset($client->t) ? $client->t->bytesIn : 0), 'bytesOut' => $bytesOut + (isset($client->t) ? $client->t->bytesOut : 0)]);
    WebSocket::$ending = true;                    // (see $ended; not before: telling the computer goodbye may take a while)
    $drive?->closeAll();                          // (as $cleanup does: before, for their lines left out to be said here too)
    $drive?->removeLocal(false);
    $ended(['reason' => $reason, 'errorInfo' => $client->errorInfo, 'seconds' => time() - $started,
        'in' => $bytesIn + (isset($client->t) ? $client->t->bytesIn : 0), 'out' => $bytesOut + (isset($client->t) ? $client->t->bytesOut : 0)],
        in_array($reason, ['user', 'browser_closed', 'disconnected', 'idle', 'closed', 'replaced'], true));
}
if (WebSocket::$stopped) {                    // (told while it ended: nothing more to its browser, which the service lets go)
    exit;
}
if ($reason !== 'browser_closed') {
    $emit(Client::F_STATUS, json_encode(['end' => $reason, 'detail' => $detail, 'errorInfo' => $client->errorInfo] + ($certHost !== null ? ['host' => $certHost] : [])
        + ($certSha1 !== null && $certSha1 !== '-' ? ['sha1' => $certSha1] : []) + ($ask !== [] ? ['ask' => $ask] : [])));
    $flush();
}
