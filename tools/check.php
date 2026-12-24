<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);
/*
 * MuDeskClient - hosting diagnostics.
 * 1) Copy it into public/ and change TOKEN in the copy (16 characters or more, without accents).  2) Open it in the
 * browser.  3) DELETE the file when done.
 * No PHP 8 syntax: an old PHP opens it too and says its version is too old. Its texts in Spanish or English, the first of
 * the two in the browser's languages, as the application picks them (src/I18n.php accept()).
 */
const TOKEN = 'CHANGE-ME';
const MIN_MEMORY = 128 << 20;   // lowest memory_limit: exporting the audit log (up to 20,000 rows) and searching many days
const LIFETIME = 86400;         // seconds since it was uploaded or changed: after that it does nothing (in case it is not deleted)
const TOKEN_MIN = 16;           // least characters of the token: whoever copies the file picks it, and tries are not limited

// every text a person sees, in both languages; the script's ones (js_*) go to the page in its language
const TEXTS = [
    'token_unset'         => ['en' => 'Change TOKEN in this file to one of {min} characters or more (letters, digits and signs, without accents, nor a space at either end) to use it, and delete it when done.',
                              'es' => 'Cambia TOKEN en este fichero por uno de {min} caracteres o más (letras, números y signos, sin tildes ni eñes, ni un espacio al principio o al final) para usarlo, y bórralo al terminar.'],
    'expired'             => ['en' => 'This diagnostics file was uploaded more than a day ago, or its date is ahead of this server\'s clock, and it no longer works: delete it from the server (upload it again if you need it).',
                              'es' => 'Este diagnóstico se subió hace más de un día, o su fecha va por delante del reloj de este servidor, y ya no funciona: bórralo del servidor (súbelo de nuevo si lo necesitas).'],
    'own_name'            => ['en' => 'Open this file by its own address, with nothing after its name.', 'es' => 'Abre este fichero por su propia dirección, sin nada detrás de su nombre.'],
    'bad_token'           => ['en' => 'Invalid or unchanged token', 'es' => 'Token no válido o sin cambiar'],
    'warn_php'            => ['en' => 'PHP {version}: MuDeskClient needs PHP 8.1, 8.2, 8.3, 8.4, 8.5 or 8.6 (tested with all of them). Change the version in the hosting control panel.',
                              'es' => 'PHP {version}: MuDeskClient necesita PHP 8.1, 8.2, 8.3, 8.4, 8.5 u 8.6 (probado con todas ellas). Cambia la versión en el panel del hosting.'],
    'warn_display_errors' => ['en' => 'display_errors is on: a PHP error would show anyone paths and internal data of the server. Turn it off (display_errors = Off) in the hosting control panel, php.ini or .user.ini.',
                              'es' => 'display_errors está activo: un error de PHP mostraría a cualquiera rutas y datos internos del servidor. Desactívalo (display_errors = Off) en el panel del hosting, php.ini o .user.ini.'],
    'warn_memory'         => ['en' => 'memory_limit = {value}: exporting the audit log (up to 20,000 rows) and searching many days may run out of memory. Set it to 128M at least.',
                              'es' => 'memory_limit = {value}: la exportación de la auditoría (hasta 20 000 filas) y las búsquedas en muchos días pueden quedarse sin memoria. Ponlo al menos en 128M.'],
    'data_missing'        => ['en' => 'The data folder is not found (data_dir in config.php, or data/ next to public/): upload the application first and open it once',
                              'es' => 'No se encuentra la carpeta de datos (data_dir de config.php, o data/ junto a public/): sube antes la aplicación y ábrela una vez'],
    'data_unwritable'     => ['en' => 'PHP cannot write in the data folder', 'es' => 'PHP no puede escribir en la carpeta de datos'],
    'rdp_bad_target'      => ['en' => 'Invalid host or port', 'es' => 'Host o puerto no válido'],
    'rdp_no_address'      => ['en' => 'No address found for that name (DNS)', 'es' => 'No se encuentra la dirección de ese nombre (DNS)'],
    'rdp_denied'          => ['en' => 'Address not allowed: {addresses} (this server itself, link-local or cloud metadata; the application does not connect to it either)',
                              'es' => 'Dirección no permitida: {addresses} (este mismo servidor, enlace local o metadatos de la nube; la aplicación tampoco se conecta a ella)'],
    'rdp_tcp_hint'        => ['en' => 'Check that the computer is on, the address and the port (the one that computer uses: 3389 unless it was changed), and that no firewall blocks it: the Windows one on the remote computer, the one of the router or the company network, and the hosting one, which sometimes does not let connections out to other ports (ask the provider).',
                              'es' => 'Comprueba que el equipo está encendido, la dirección y el puerto (el que use ese equipo: 3389 si no se cambió), y que ningún cortafuegos lo bloquea: el de Windows en el equipo remoto, el del router o la red de la empresa, y el del hosting, que a veces no deja salir a otros puertos (pregunta al proveedor).'],
    'rdp_not_rdp'         => ['en' => 'The answer is not RDP', 'es' => 'La respuesta no es RDP'],
    'rdp_classic_only'    => ['en' => 'No negotiation: classic RDP security only', 'es' => 'Sin negociación: solo seguridad RDP clásica'],
    'rdp_refused'         => ['en' => 'Negotiation refused: {reason}', 'es' => 'Negociación rechazada: {reason}'],
    'neg_tls_required'    => ['en' => 'TLS required', 'es' => 'TLS obligatorio'],
    'neg_tls_not_allowed' => ['en' => 'TLS not allowed', 'es' => 'TLS no permitido'],
    'neg_no_certificate'  => ['en' => 'no certificate', 'es' => 'sin certificado'],
    'neg_nla_required'    => ['en' => 'NLA required', 'es' => 'NLA obligatorio'],
    'neg_tls_user_auth'   => ['en' => 'TLS with user authentication', 'es' => 'TLS con autenticación de usuario'],
    'proto_classic'       => ['en' => 'classic RDP', 'es' => 'RDP clásico'],
    'proto_nla_extended'  => ['en' => 'extended NLA', 'es' => 'NLA extendido'],
    'tls_failed'          => ['en' => 'TLS failed: {message}', 'es' => 'Fallo TLS: {message}'],
    'cert_unreadable'     => ['en' => 'its certificate could not be read', 'es' => 'no se pudo leer su certificado'],
    'rdp_slow'            => ['en' => 'The remote computer did not give its whole answer within 10 s', 'es' => 'El equipo remoto no dio su respuesta entera en 10 s'],
    'rdp_closed'          => ['en' => 'The connection was closed before the whole answer came', 'es' => 'La conexión se cerró antes de llegar la respuesta entera'],
    'title'               => ['en' => 'MuDeskClient · diagnostics', 'es' => 'MuDeskClient · diagnóstico'],
    'heading'             => ['en' => 'MuDeskClient · hosting diagnostics', 'es' => 'MuDeskClient · diagnóstico del hosting'],
    'token_placeholder'   => ['en' => 'TOKEN in the file', 'es' => 'TOKEN del fichero'],
    'env_legend'          => ['en' => 'PHP environment', 'es' => 'Entorno PHP'],
    'rdp_legend'          => ['en' => 'Outgoing RDP connection', 'es' => 'Conexión RDP saliente'],
    'rdp_host'            => ['en' => 'IP or domain of the computer', 'es' => 'IP o dominio del equipo'],
    'stream_legend'       => ['en' => 'Long request (streaming)', 'es' => 'Petición larga (streaming)'],
    'seconds'             => ['en' => 'seconds', 'es' => 'segundos'],
    'ping_legend'         => ['en' => 'Round-trip latency', 'es' => 'Latencia ida y vuelta'],
    'ping_measure'        => ['en' => 'Measure (20 requests)', 'es' => 'Medir (20 peticiones)'],
    'data_legend'         => ['en' => 'Data folder reachable from the web', 'es' => 'Carpeta de datos accesible desde la web'],
    'processes_legend'    => ['en' => 'PHP processes at once', 'es' => 'Procesos PHP a la vez'],
    'processes_requests'  => ['en' => 'requests of 1 s at once', 'es' => 'peticiones de 1 s a la vez'],
    'check'               => ['en' => 'Check', 'es' => 'Comprobar'],
    'test'                => ['en' => 'Test', 'es' => 'Probar'],
    'start'               => ['en' => 'Start', 'es' => 'Iniciar'],
    'stop'                => ['en' => 'Stop', 'es' => 'Parar'],
    'measure'             => ['en' => 'Measure', 'es' => 'Medir'],
    'js_no_answer'        => ['en' => 'no answer', 'es' => 'sin respuesta'],
    'js_data_open'        => ['en' => 'The data folder can be downloaded from the web ({urls}): anyone could read users, connections and the audit log. The server does not apply its .htaccess / web.config: move it out of the web root (data_dir in config.php) or deny access with the rules in docs/HOSTING.md.',
                              'es' => 'La carpeta de datos se puede descargar desde la web ({urls}): cualquiera podría leer usuarios, conexiones y la auditoría. El servidor no aplica sus .htaccess / web.config: sácala de la raíz web (data_dir en config.php) o niega el acceso con las reglas de docs/es/HOSTING.md.'],
    'js_data_folder'      => ['en' => 'Data folder: {folder}', 'es' => 'Carpeta de datos: {folder}'],
    'js_data_inside'      => ['en' => 'It is inside the web root: only its .htaccess / web.config protect it', 'es' => 'Está dentro de la raíz web: solo la protegen sus .htaccess / web.config'],
    'js_data_outside'     => ['en' => 'Its real path is outside the web root (it is tried beside this page all the same: a link may bring it in)', 'es' => 'Su ruta real está fuera de la raíz web (se prueba igualmente junto a esta página: un enlace podría meterla)'],
    'js_downloaded'       => ['en' => 'DOWNLOADED', 'es' => 'DESCARGADO'],
    'js_protected'        => ['en' => 'protected', 'es' => 'protegido'],
    'js_data_bad'         => ['en' => 'BAD: the test file was downloaded', 'es' => 'MAL: el fichero de prueba se descargó'],
    'js_data_ok'          => ['en' => 'OK: the test file could not be downloaded', 'es' => 'OK: el fichero de prueba no se pudo descargar'],
    'js_sending'          => ['en' => 'Sending {n} requests of 1 s at once…', 'es' => 'Lanzando {n} peticiones de 1 s a la vez…'],
    'js_refused_none'     => ['en' => 'The server refuses PHP requests (HTTP {codes}) past {max} at once: not enough even for one RDP session, which needs up to 5 at once (its own and those of the keyboard and mouse). Ask the hosting for more entry processes.',
                              'es' => 'El servidor rechaza peticiones PHP (HTTP {codes}) al pasar de {max} a la vez: no alcanza ni para una sesión RDP, que necesita hasta 5 a la vez (la suya y las del teclado y el ratón). Pide al hosting más procesos de entrada (entry processes).'],
    'js_refused_keep'     => ['en' => 'The server refuses PHP requests (HTTP {codes}) past {max} at once: set “RDP sessions at once” (max_sessions_total, in Administration → Settings) to {keep} at most. Each RDP session needs up to 5 requests at once (its own and those of the keyboard and mouse), and those the server refuses wait to be sent again.',
                              'es' => 'El servidor rechaza peticiones PHP (HTTP {codes}) al pasar de {max} a la vez: pon «Sesiones RDP a la vez» (max_sessions_total, en Administración → Ajustes) como mucho en {keep}. Cada sesión RDP necesita hasta 5 peticiones a la vez (la suya y las del teclado y el ratón), y las que el servidor rechaza esperan a reintentarse.'],
    'js_refused_result'   => ['en' => 'Requests at once: {max} of {n}; refused without running: {refused} (HTTP {codes})',
                              'es' => 'Peticiones a la vez: {max} de {n}; rechazadas sin ejecutarse: {refused} (HTTP {codes})'],
    'js_not_enough'       => ['en' => 'Not enough for MuDeskClient.', 'es' => 'No alcanza para MuDeskClient.'],
    'js_keep_at_most'     => ['en' => 'max_sessions_total: {keep} at most.', 'es' => 'max_sessions_total: como mucho {keep}.'],
    'js_request'          => ['en' => 'request', 'es' => 'petición'],
    'js_requests'         => ['en' => 'requests', 'es' => 'peticiones'],
    'js_served_none'      => ['en' => 'The server only serves {max} PHP {requests} at once: not enough even for one RDP session, which takes a PHP process while it lasts, because the keyboard, the mouse and the web need others free. Ask the hosting for more PHP processes (for example pm.max_children in PHP-FPM).',
                              'es' => 'El servidor solo atiende {max} {requests} PHP a la vez: no alcanza ni para una sesión RDP, que ocupa un proceso PHP mientras dura, porque el teclado, el ratón y la web necesitan otros libres. Pide al hosting más procesos PHP (por ejemplo pm.max_children de PHP-FPM).'],
    'js_served_keep'      => ['en' => 'The server serves {max} PHP requests at once: set “RDP sessions at once” (max_sessions_total, in Administration → Settings) below that, to {keep} at most. Each RDP session takes a PHP process while it lasts, and the keyboard, the mouse and the web need some free.',
                              'es' => 'El servidor atiende {max} peticiones PHP a la vez: pon «Sesiones RDP a la vez» (max_sessions_total, en Administración → Ajustes) por debajo, como mucho en {keep}. Cada sesión RDP ocupa un proceso PHP mientras dura, y el teclado, el ratón y la web necesitan alguno libre.'],
    'js_served_result'    => ['en' => 'Requests at once: {max} of {n} (distinct processes: {pids}, {protocol})',
                              'es' => 'Peticiones a la vez: {max} de {n} (procesos distintos: {pids}, {protocol})'],
    'js_or_more'          => ['en' => '{max} or more', 'es' => '{max} o más'],
    'js_all_at_once'      => ['en' => 'All at once: repeat with more requests to find the limit.', 'es' => 'Todas a la vez: repite con más peticiones para encontrar el límite.'],
    'js_http1_limit'      => ['en' => 'Over HTTP/1.1 the browser opens no more than 6 connections to the server: more cannot be measured from here.',
                              'es' => 'Con HTTP/1.1 el navegador no abre más de 6 conexiones al servidor: desde aquí no se puede medir más.'],
    'js_stay_below'       => ['en' => 'max_sessions_total must stay below the number of PHP processes the server takes.',
                              'es' => 'max_sessions_total debe quedar por debajo del número de procesos PHP que admita el servidor.'],
    'js_ping_result'      => ['en' => 'Average: {avg} ms · Max: {max} ms', 'es' => 'Media: {avg} ms · Máx: {max} ms'],
    'js_connecting'       => ['en' => 'Connecting…', 'es' => 'Conectando…'],
    'js_stream_running'   => ['en' => 'Running: {s} s of {target} s', 'es' => 'En curso: {s} s de {target} s'],
    'js_stream_lag'       => ['en' => 'Max. buffering delay: {lag} ms', 'es' => 'Retraso máx. por búfer: {lag} ms'],
    'js_stream_ok'        => ['en' => 'OK: it lasted {s} s of {target} s', 'es' => 'OK: aguantó {s} s de {target} s'],
    'js_stream_cut'       => ['en' => 'CUT after {s} s of {target} s', 'es' => 'CORTADA a los {s} s de {target} s'],
    'js_stream_stopped'   => ['en' => 'Stopped after {s} s', 'es' => 'Parada a los {s} s'],
    'js_stream_error'     => ['en' => 'Error: {message} (after {s} s)', 'es' => 'Error: {message} (a los {s} s)'],
];

// expired (uploaded or changed more than a day ago), or with the token unchanged or a short one (before, any: with no
// limit of tries, a short one could be guessed): no test and no form
// (when it was uploaded: the later of its two dates, changed and created, for an FTP client that keeps the first; one ahead
// of the clock does not count, or it would never expire. Both ahead, the server's clock put right since: its day starts now)
$now   = time();
$dates = static function () use ($now): array {
    clearstatcache();
    return array_filter([(int)@filemtime(__FILE__), (int)@filectime(__FILE__)], static function (int $t) use ($now): bool {
        return $t <= $now + 300;
    });
};
$uploaded = $dates() ?: (@touch(__FILE__, $now) ? $dates() : []);
// (what a browser cannot send in a header as it is here never worked, and nothing said why: a space at either end, or letters
// with accents, which it sends in Latin-1. A file saved in Latin-1 has them that way)
$bad = TOKEN === 'CHANGE-ME' || strlen(TOKEN) < TOKEN_MIN || !preg_match('/^[^\x00-\x20\x7f-\x9f]([^\x00-\x08\x0a-\x1f\x7f-\x9f]*[^\x00-\x20\x7f-\x9f])?$/D', TOKEN)
    || (preg_match('/[\x80-\xff]/', TOKEN) && preg_match('//u', TOKEN));
header('Vary: Accept-Language');                  // (each answer in the browser's language)
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Type: text/plain; charset=utf-8');   // (the page and the JSON answers say their own)
if ($bad || $uploaded === [] || $now - max($uploaded) > LIFETIME) {
    http_response_code($bad ? 403 : 410);
    exit(t($bad ? 'token_unset' : 'expired', ['min' => TOKEN_MIN]) . "\n");
}
// opened by its own address only: the page's relative addresses start from it as the browser reads it, and one the server
// takes for this file all the same leads them elsewhere: the data folder's test asked for other files than the folder's and
// said OK while the folder could be downloaded. So its name once and last (not check.php/x, nor check.php/x/check.php), and
// no doubled or encoded slash or backslash (public//check.php; public/x/..%2Fcheck.php, which Nginx opens; public/x%5C../check.php,
// which Windows does). And no more of the address after the file by the server's own account: Apache's MultiViews opens
// check/x/check.php. (A PATH_INFO that is the whole address, or one it was rewritten to, is no such thing.) A request that
// gives its whole address (http://...) is as good as its path
$self = preg_quote(basename(__FILE__), '~');
$uri  = (string)($_SERVER['REQUEST_URI'] ?? '');
$path = rawurldecode((string)preg_replace(['~^https?://[^/?]*~i', '~\?.*~s', '~%2f|%5c|\\\\~i'], ['', '', '//'], $uri));
$more = (string)($_SERVER['PATH_INFO'] ?? '');
if (($uri !== '' && !preg_match("~^(?:/(?!$self(?:/|$))[^/]+)*+/$self$~Di", $path)) || ($more !== '' && $more !== $path && substr($path, -strlen($more)) === $more)) {
    http_response_code(404);
    exit(t('own_name') . "\n");
}

if (isset($_GET['a'])) {
    if ($bad || !hash_equals(TOKEN, (string)($_SERVER['HTTP_X_TOKEN'] ?? ''))) {
        http_response_code(403);
        exit(t('bad_token'));
    }
    switch (arg('a')) {
        case 'env':      env();      break;
        case 'rdp':      rdp();      break;
        case 'stream':   stream();   break;
        case 'ping':     echo 'ok';  break;
        case 'data':     data();     break;
        case 'data_end': dataEnd();  break;
        case 'wait':     wait();     break;
        default:         http_response_code(400);
    }
    exit;
}

/**
 * The page's language: the first of 'es' and 'en' in the browser's Accept-Language, else 'en', as the application picks it
 * (src/I18n.php accept(): this file goes alone, without it). The header only picks one of the two and is never shown.
 */
function lang(): string
{
    static $lang = null;
    if ($lang === null) {
        $lang = 'en';
        foreach (explode(',', (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) as $l) {
            $l = strtolower(substr(trim($l), 0, 2));
            if ($l === 'es' || $l === 'en') {
                $lang = $l;
                break;
            }
        }
    }
    return $lang;
}

/** A text in the page's language, its {placeholders} filled in. */
function t(string $key, array $vars = []): string
{
    $pairs = [];
    foreach ($vars as $k => $v) {
        $pairs['{' . $k . '}'] = (string)$v;
    }
    return strtr(TEXTS[$key][lang()], $pairs);
}

/** A text for the HTML page, escaped. */
function h(string $key): string
{
    return htmlspecialchars(t($key), ENT_QUOTES, 'UTF-8');
}

/** The script's texts (js_*, without that prefix) in the page's language, as JSON with nothing that could end its script block. */
function scriptTexts(): string
{
    $js = [];
    foreach (TEXTS as $key => $text) {
        if (strncmp($key, 'js_', 3) === 0) {
            $js[substr($key, 3)] = $text[lang()];
        }
    }
    return (string)json_encode($js, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/** $d as the answer (a text that is not UTF-8 replaced: before, it gave an empty answer) */
function json(array $d): void
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | (defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0));
}

/** A request's parameter as text, '' when there is none or it is not text (a list, h[]=: before, PHP's warning with this file's path) */
function arg(string $k): string
{
    return isset($_GET[$k]) && is_string($_GET[$k]) ? $_GET[$k] : '';
}

/** A php.ini size ('128M', '1G', '-1'...) in bytes; -1 for no limit (as src/Setup.php bytes()). */
function bytes(string $v): int
{
    $v = trim($v);
    if ($v === '' || $v === '-1') {
        return -1;
    }
    $n = (int)$v;
    $u = strtolower(substr($v, -1));
    return $u === 'g' ? $n << 30 : ($u === 'm' ? $n << 20 : ($u === 'k' ? $n << 10 : $n));
}

/** A path with forward slashes and a trailing one (lower case on Windows), to compare folders. */
function normDir(string $p): string
{
    $p = rtrim(str_replace('\\', '/', $p), '/') . '/';
    return DIRECTORY_SEPARATOR === '\\' ? strtolower($p) : $p;
}

/** Warnings about the environment: PHP version, display_errors, memory_limit. */
function warnings(): array
{
    $w = [];
    if (PHP_VERSION_ID < 80100 || PHP_VERSION_ID >= 80700) {
        $w[] = t('warn_php', ['version' => PHP_VERSION]);
    }
    if (!in_array(strtolower(trim((string)ini_get('display_errors'))), ['', '0', 'off', 'false', 'no', 'none'], true)) {
        $w[] = t('warn_display_errors');
    }
    $mem = bytes((string)ini_get('memory_limit'));
    if ($mem !== -1 && $mem < MIN_MEMORY) {
        $w[] = t('warn_memory', ['value' => ini_get('memory_limit')]);
    }
    return $w;
}

function env(): void
{
    $need = ['stream_socket_client', 'stream_socket_enable_crypto', 'stream_socket_server', 'stream_select',
             'set_time_limit', 'ignore_user_abort', 'flock', 'random_bytes', 'hash_hmac', 'openssl_encrypt', 'password_hash'];
    $fn = [];
    foreach ($need as $f) {
        $fn[$f] = function_exists($f);
    }
    $ssl  = extension_loaded('openssl');
    $sock = sys_get_temp_dir() . '/mdc_' . bin2hex(random_bytes(4)) . '.sock';
    $srv  = @stream_socket_server('unix://' . $sock);
    $unix = $srv !== false;
    if ($unix) {
        fclose($srv);
        @unlink($sock);
    }
    json([
        'warnings'            => warnings(),
        'php'                 => PHP_VERSION,
        'php_8_1_or_later'    => PHP_VERSION_ID >= 80100,
        'sapi'                => PHP_SAPI,
        'server'              => $_SERVER['SERVER_SOFTWARE'] ?? '',
        'os'                  => PHP_OS_FAMILY,
        'openssl'             => $ssl ? OPENSSL_VERSION_TEXT : false,
        'aes_256_gcm'         => $ssl && in_array('aes-256-gcm', openssl_get_cipher_methods(), true),
        'functions'           => $fn,
        'max_execution_time'  => ini_get('max_execution_time'),
        'set_time_limit_ok'   => $fn['set_time_limit'] && set_time_limit(0),
        'output_buffering'    => ini_get('output_buffering'),
        'zlib_compression'    => ini_get('zlib.output_compression'),
        'memory_limit'        => ini_get('memory_limit'),
        'display_errors'      => ini_get('display_errors'),
        'post_max_size'       => ini_get('post_max_size'),
        'upload_max_filesize' => ini_get('upload_max_filesize'),
        'tmp_writable'        => is_writable(sys_get_temp_dir()),
        'dir_writable'        => is_writable(__DIR__),
        'unix_socket'         => $unix,
    ]);
}

/** The application's data folder: config.php's data_dir, or data/ next to public/; null while it does not exist. */
function dataDir(): ?string
{
    $root = dirname(__DIR__);
    $cfg  = is_file("$root/config.php") ? (array)(include "$root/config.php") : [];
    $dir  = (string)($cfg['data_dir'] ?? "$root/data");
    return is_dir($dir) ? (realpath($dir) ?: $dir) : null;
}

/** Leaves a test file with random content in the data folder: the browser tries to download it. */
function data(): void
{
    $dir = dataDir();
    if ($dir === null) {
        json(['error' => t('data_missing')]);
        return;
    }
    foreach (glob($dir . '/mudesk-check-*.txt') ?: [] as $f) {      // left by a test that did not finish
        @unlink($f);
    }
    $name  = 'mudesk-check-' . bin2hex(random_bytes(8)) . '.txt';
    $token = bin2hex(random_bytes(16));
    if (@file_put_contents("$dir/$name", $token) === false) {
        json(['folder' => $dir, 'error' => t('data_unwritable')]);
        return;
    }
    $doc    = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: '';
    $inside = $doc !== '' && strpos(normDir($dir), normDir($doc)) === 0;
    json(['folder' => $dir, 'inside_web_root' => $inside, 'file' => $name, 'content' => $token,
          'url' => $inside ? substr(normDir($dir), strlen(normDir($doc)) - 1) . $name : null]);
}

function dataEnd(): void
{
    $name = arg('f');
    $dir  = dataDir();
    if ($dir !== null && preg_match('/^mudesk-check-[0-9a-f]{16}\.txt$/D', $name)) {
        @unlink("$dir/$name");
    }
    echo 'ok';
}

/** A request that waits: the browser sends several at once and counts how many the server serves at the same time. */
function wait(): void
{
    $ms = max(100, min(5000, (int)($_GET['ms'] ?? 1000)));
    $t  = microtime(true);
    usleep($ms * 1000);
    json(['start' => $t, 'end' => microtime(true), 'pid' => function_exists('getmypid') ? getmypid() : 0, 'protocol' => $_SERVER['SERVER_PROTOCOL'] ?? '']);
}

/**
 * The first packet a computer answers with on $s (its first 19 bytes), whole by the length it says itself (TPKT, RFC 1006:
 * 11 bytes without negotiation, 19 with it); else the key of the text that says why there is none: what it sent is no such
 * packet (rdp_not_rdp), the connection was closed before the end of it (rdp_closed), or $until (microtime) came first
 * (rdp_slow). Only the clock says that: PHP's waits may end some milliseconds early. Before (1.5.0), 5 s without data ended
 * the reading: a silent computer was taken for one that is not RDP, half an answer for a whole one; and a byte every few
 * seconds held the test until PHP's max_execution_time ended it with a fatal error
 */
function answer($s, float $until): string
{
    $b = '';
    while (strlen($b) < ($need = strlen($b) < 4 ? 4 : min(19, unpack('n', $b, 2)[1]))) {
        if (($left = $until - microtime(true)) <= 0) {
            return 'rdp_slow';
        }
        stream_set_timeout($s, (int)$left, (int)(($left - (int)$left) * 1000000));
        $c = (string)@fread($s, $need - strlen($b));
        if ($c === '' && !stream_get_meta_data($s)['timed_out']) {
            return 'rdp_closed';
        }
        $b .= $c;
        if ($b !== '' && $b[0] !== "\x03") {
            return 'rdp_not_rdp';
        }
    }
    return strlen($b) < 11 || $b[5] !== "\xd0" ? 'rdp_not_rdp' : $b;
}

/**
 * When a certificate ends, by its own text ($t, openssl_x509_parse()'s validTo: YYMMDDhhmmssZ of the years 1950 to 2049, or
 * YYYYMMDDhhmmssZ; RFC 5280, 4.1.2.5); null when that is no date. Not PHP's reading of it (validTo_time_t), which makes a
 * date of anything (a month 13, letters) and, on Windows, 1970 of the year 9999, a certificate's way to say it has no end
 */
function certificateEnd(string $t): ?int
{
    $t = (strlen($t) === 13 ? ($t[0] < '5' ? '20' : '19') : '') . $t;
    if (!preg_match('/^(\d{4})(\d\d)(\d\d)(\d\d)(\d\d)(\d\d)Z$/D', $t, $m)) {
        return null;
    }
    $end = gmmktime((int)$m[4], (int)$m[5], (int)$m[6], (int)$m[2], (int)$m[3], (int)$m[1]);
    return gmdate('YmdHis\Z', (int)$end) === $t ? $end : null;
}

/** The IPv4 and IPv6 addresses of a name ([] when it has none or is not a name), as src/Access.php resolve(). */
function addresses(string $name): array
{
    if (!preg_match('~^[a-z0-9.-]+$~D', $name)) {
        return [];
    }
    $ips = gethostbynamel($name) ?: [];
    if ($ips === []) {
        foreach (@dns_get_record($name, DNS_AAAA) ?: [] as $rec) {
            $ips[] = $rec['ipv6'];
        }
    }
    return $ips;
}

/**
 * Whether it is an address the application does not connect to with every computer allowed (Access::unsafe and Access::own):
 * this server itself (loopback, 0.0.0.0/8, :: and its own addresses), link-local (169.254.0.0/16 with the cloud metadata, fe80::/10) and
 * other clouds' metadata (100.100.100.200, fd00:ec2::254), also as IPv4 inside IPv6.
 */
function unsafe(string $ip): bool
{
    $b = strpbrk($ip, "\0%") === false ? (string)@inet_pton($ip) : '';   // (as Access::pton)
    $p = substr($b, 0, 12);
    if (strlen($b) === 16 && ($p === "\0\0\0\0\0\0\0\0\0\0\xff\xff" || $p === "\0\x64\xff\x9b\0\0\0\0\0\0\0\0" || $p === str_repeat("\0", 12))) {
        $b = substr($b, 12);
    }
    if ($b === inet_pton('fd00:ec2::254')) {
        return true;
    }
    if (in_array($b, own(), true)) {              // this server's addresses (Access::own): they stay in it, as 127.0.0.1 does
        return true;
    }
    if (strlen($b) === 4) {
        return $b[0] === "\0" || $b[0] === "\x7f" || substr($b, 0, 2) === "\xa9\xfe" || $b === "\x64\x64\x64\xc8";
    }
    return strlen($b) !== 16 || ltrim($b, "\0") === '' || ltrim($b, "\0") === "\1" || ($b[0] === "\xfe" && (ord($b[1]) & 0xc0) === 0x80);
}

/** This server's addresses (its network interfaces' and the request's), in binary, IPv4 inside IPv6 as IPv4. */
function own(): array
{
    static $own = null;
    if ($own === null) {
        $own = array();
        $all = array((string)(isset($_SERVER['SERVER_ADDR']) ? $_SERVER['SERVER_ADDR'] : ''));
        foreach (function_exists('net_get_interfaces') ? (@net_get_interfaces() ?: array()) : array() as $if) {
            foreach (isset($if['unicast']) ? (array)$if['unicast'] : array() as $u) {
                $all[] = (string)(isset($u['address']) ? $u['address'] : '');
            }
        }
        foreach ($all as $a) {
            $b = strpbrk($a, "\0%") === false ? @inet_pton($a) : false;
            if ($b === false) {
                continue;
            }
            $p = substr($b, 0, 12);
            if (strlen($b) === 16 && ($p === "\0\0\0\0\0\0\0\0\0\0\xff\xff" || $p === "\0\x64\xff\x9b\0\0\0\0\0\0\0\0" || $p === str_repeat("\0", 12))) {
                $b = substr($b, 12);
            }
            $own[] = $b;
        }
    }
    return $own;
}

function rdp(): void
{
    $host = trim(arg('h'));
    $port = isset($_GET['p']) ? (int)arg('p') : 3389;
    $r    = ['host' => $host, 'port' => $port];
    // (a name or an address, nothing else: before, any text went to PHP's error log as it came, and whoever had the token
    // could write lines of their own in it with a new line in the host)
    if (!preg_match('/^\[?[A-Za-z0-9._:-]{1,253}\]?$/D', $host) || $port < 1 || $port > 65535) {   // (no zone: link-local is refused)
        json($r + ['error' => t('rdp_bad_target')]);
        return;
    }
    // the address checked as the application checks it with every computer allowed (the default), and the same one used
    // (a DNS that changed between checking and connecting does not lead to another). Before, any target: whoever had the
    // token could probe this very server and the cloud metadata from the hosting. Each test is written in PHP's error log,
    // with who asked for it
    $name = strtolower(trim($host, ' []'));
    $ips  = @inet_pton($name) !== false ? [$name] : addresses($name);
    $deny = array_values(array_filter($ips, 'unsafe'));
    error_log("MuDeskClient check.php: outgoing RDP test to $host:$port asked from " . ($_SERVER['REMOTE_ADDR'] ?? '?')
        . ($ips === [] ? ' (name not found)' : ($deny !== [] ? ' (refused: ' . implode(', ', $deny) . ')' : '')));
    if ($ips === []) {
        json($r + ['error' => t('rdp_no_address')]);
        return;
    }
    if ($deny !== []) {
        json($r + ['error' => t('rdp_denied', ['addresses' => implode(', ', $deny)])]);
        return;
    }
    $ssl = ['verify_peer' => false, 'verify_peer_name' => false, 'capture_peer_cert' => true];
    $ctx = stream_context_create(['ssl' => $ssl + ($ips[0] === $name ? [] : ['peer_name' => $name])]);
    $t   = microtime(true);
    $s   = @stream_socket_client('tcp://' . (strpos($ips[0], ':') !== false ? "[$ips[0]]" : $ips[0]) . ":$port", $en, $es, 5, STREAM_CLIENT_CONNECT, $ctx);
    if (!$s) {
        json($r + ['error' => "TCP: $es ($en)", 'hint' => t('rdp_tcp_hint')]);
        return;
    }
    $r['tcp_ms'] = round((microtime(true) - $t) * 1000, 1);

    // X.224 Connection Request + RDP_NEG_REQ (TLS | NLA)
    // (a computer that closed it already: said below, without PHP's notice)
    @fwrite($s, "\x03\x00\x00\x13\x0e\xe0\x00\x00\x00\x00\x00\x01\x00\x08\x00\x03\x00\x00\x00");
    $resp = answer($s, microtime(true) + 10);
    if (isset(TEXTS[$resp])) {
        fclose($s);
        json($r + ['error' => t($resp)]);
        return;
    }
    if (strlen($resp) < 19) {
        fclose($s);
        json($r + ['error' => t('rdp_classic_only')]);
        return;
    }
    $type = ord($resp[11]);
    $val  = unpack('V', $resp, 15)[1];
    if ($type === 3) {
        $fail = [1 => t('neg_tls_required'), 2 => t('neg_tls_not_allowed'), 3 => t('neg_no_certificate'), 5 => t('neg_nla_required'), 6 => t('neg_tls_user_auth')];
        fclose($s);
        json($r + ['error' => t('rdp_refused', ['reason' => $fail[$val] ?? $val])]);
        return;
    }
    $r['protocol'] = [0 => t('proto_classic'), 1 => 'TLS', 2 => 'NLA (CredSSP)', 8 => t('proto_nla_extended')][$val] ?? $val;

    if ($val !== 0) {
        $m = STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT
           | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : 0);
        $t = microtime(true);
        if (@stream_socket_enable_crypto($s, true, $m)) {
            $r['tls_ms'] = round((microtime(true) - $t) * 1000, 1);
            $c           = stream_get_meta_data($s)['crypto'] ?? [];
            $r['tls']    = trim(($c['protocol'] ?? '') . ' ' . ($c['cipher_name'] ?? ''));
            $cert        = stream_context_get_params($s)['options']['ssl']['peer_certificate'] ?? null;
            $x           = $cert ? @openssl_x509_parse($cert) : false;   // (a malformed date in it: PHP's warning)
            $end         = certificateEnd((string)($x['validTo'] ?? ''));
            if ($end !== null) {
                $r['certificate_cn']      = implode(', ', (array)($x['subject']['CN'] ?? ''));   // (a list when it has several)
                $r['certificate_expires'] = date('Y-m-d', $end);
            } elseif ($cert) {                        // (before, PHP's warning, and a date that is not the certificate's)
                $r['certificate'] = t('cert_unreadable');
            }
        } else {                                      // (PHP says nothing when the other end just closed)
            $r['error'] = t('tls_failed', ['message' => error_get_last()['message'] ?? t('rdp_closed')]);
        }
    }
    fclose($s);
    json($r);
}

function stream(): void
{
    $secs = max(10, min(3600, (int)($_GET['s'] ?? 600)));
    if (function_exists('set_time_limit')) {
        set_time_limit(0);
    }
    if (function_exists('ignore_user_abort')) {
        ignore_user_abort(false);
    }
    @ini_set('zlib.output_compression', '0');
    if (function_exists('apache_setenv')) {
        @apache_setenv('no-gzip', '1');
    }
    while (ob_get_level()) {
        ob_end_clean();
    }
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store, no-transform');
    header('X-Accel-Buffering: no');
    echo str_repeat(' ', 4096), "\n";
    flush();
    $t0 = microtime(true);
    do {
        $e = (int)round((microtime(true) - $t0) * 1000);
        echo $e, "\n";
        flush();
        if (connection_aborted()) {
            break;
        }
        usleep(2000000);
    } while ($e < $secs * 1000);
}
// the page: its own script and style only (with this nonce), nothing else loaded, never in a frame
$nonce = base64_encode(random_bytes(16));
header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; style-src 'nonce-$nonce'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Content-Type: text/html; charset=utf-8');
?><!doctype html>
<html lang="<?= lang() ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= h('title') ?></title>
<style nonce="<?= $nonce ?>">
body{font:14px system-ui,sans-serif;max-width:860px;margin:2rem auto;padding:0 1rem;color:#222}
fieldset{border:1px solid #ccc;border-radius:6px;margin:0 0 1rem;padding:.8rem}
input{padding:.35rem;margin:.2rem .4rem .2rem 0}
button{padding:.4rem .8rem;margin:.2rem .4rem .2rem 0;cursor:pointer}
pre{background:#111;color:#cfc;padding:1rem;border-radius:6px;white-space:pre-wrap;min-height:6rem}
#warnings{color:#b00020;font-weight:600;padding-left:1.2rem}
#warnings:empty{display:none}
</style>
</head>
<body>
<h1><?= h('heading') ?></h1>
<fieldset><legend>Token</legend><input id="tok" type="password" placeholder="<?= h('token_placeholder') ?>"></fieldset>
<fieldset><legend>1. <?= h('env_legend') ?></legend><button data-t="env"><?= h('check') ?></button></fieldset>
<fieldset><legend>2. <?= h('rdp_legend') ?></legend>
<input id="h" placeholder="<?= h('rdp_host') ?>"><input id="p" value="3389" size="6">
<button data-t="rdp"><?= h('test') ?></button></fieldset>
<fieldset><legend>3. <?= h('stream_legend') ?></legend>
<input id="s" value="600" size="6"> <?= h('seconds') ?> <button data-t="stream"><?= h('start') ?></button><button data-t="stop"><?= h('stop') ?></button></fieldset>
<fieldset><legend>4. <?= h('ping_legend') ?></legend><button data-t="ping"><?= h('ping_measure') ?></button></fieldset>
<fieldset><legend>5. <?= h('data_legend') ?></legend><button data-t="data"><?= h('check') ?></button></fieldset>
<fieldset><legend>6. <?= h('processes_legend') ?></legend>
<input id="n" value="20" size="4"> <?= h('processes_requests') ?> <button data-t="processes"><?= h('measure') ?></button></fieldset>
<ul id="warnings"></ul>
<pre id="out"></pre>
<script type="application/json" id="texts"><?= scriptTexts() ?></script>
<script nonce="<?= $nonce ?>">
'use strict';
const $ = id => document.getElementById(id), out = $('out');
const T = JSON.parse($('texts').textContent);   // the texts in the language the server picked
const txt = (key, v = {}) => T[key].replace(/\{(\w+)\}/g, (m, k) => v[k]);
let ctrl = null;
const req = (a, q = '', sig) => fetch(`?a=${a}${q}`, {headers: {'X-Token': $('tok').value}, cache: 'no-store', signal: sig});
const show = t => { out.textContent = t; };
const get = async (a, q) => { const r = await req(a, q); if (!r.ok) throw new Error(`HTTP ${r.status}: ${await r.text()}`); return r.json(); };
const warnings = {};
const warn = (test, list) => {                  // each test's warnings replace those of its previous run
  warnings[test] = list;
  $('warnings').replaceChildren(...Object.values(warnings).flat().map(t => Object.assign(document.createElement('li'), {textContent: t})));
};

const tests = {
  async env() {
    const t = await (await req('env')).text();
    try { warn('env', JSON.parse(t).warnings); } catch {}
    show(t);
  },
  async data() {
    const d = await get('data');
    if (d.error) { warn('data', []); return show(`${d.folder ? d.folder + '\n' : ''}${d.error}`); }
    const urls = [...new Set(['../data/' + d.file, 'data/' + d.file, d.url].filter(Boolean).map(u => new URL(u, location.href).href))];
    const res = await Promise.all(urls.map(u => fetch(u, {cache: 'no-store', credentials: 'omit'})
      .then(async r => [u, r.status, r.ok && (await r.text()) === d.content], () => [u, txt('no_answer'), false])));
    await req('data_end', `&f=${d.file}`);
    const open = res.filter(r => r[2]).map(r => r[0]);
    warn('data', open.length ? [txt('data_open', {urls: open.join(', ')})] : []);
    show(`${txt('data_folder', {folder: d.folder})}\n${txt(d.inside_web_root ? 'data_inside' : 'data_outside')}\n\n`
      + res.map(([u, s, ok]) => `${txt(ok ? 'downloaded' : 'protected').padEnd(10)} ${s}  ${u}`).join('\n')
      + `\n\n${txt(open.length ? 'data_bad' : 'data_ok')}`);
  },
  async processes() {
    const n = Math.max(2, Math.min(64, +$('n').value || 20));
    show(txt('sending', {n}));
    // those the server refuses without running them (508: CloudLinux's limit of entry processes; 503, 429), which do not
    // wait their turn: the limit is that of the ones it served at once (before, the test ended in an error, with no figure)
    const all = await Promise.all(Array.from({length: n}, async () => {
      const x = await req('wait', '&ms=1000');
      if ([429, 503, 508].includes(x.status)) return {refused: x.status};
      if (!x.ok) throw new Error(`HTTP ${x.status}: ${await x.text()}`);
      return x.json();
    }));
    const r = all.filter(x => !x.refused), codes = [...new Set(all.filter(x => x.refused).map(x => x.refused))].join(', ');
    let cur = 0, max = 0;                           // those the server served at once (by its clock)
    for (const [, d] of r.flatMap(x => [[x.start, 1], [x.end, -1]]).sort((a, b) => a[0] - b[0] || a[1] - b[1])) max = Math.max(max, cur += d);
    if (codes) {
      // each RDP session needs up to 5 at once: its own and up to 4 of the keyboard and mouse (docs/HOSTING.md, Capacity)
      const keep = Math.floor(max / 5);
      warn('processes', [txt(keep < 1 ? 'refused_none' : 'refused_keep', {codes, max, keep})]);
      show(`${txt('refused_result', {max, n, refused: all.length - r.length, codes})}\n${keep < 1 ? txt('not_enough') : txt('keep_at_most', {keep})}`);
      return;
    }
    const h1 = r.some(x => /^HTTP\/1/.test(x.protocol)), limited = max >= n || (h1 && max >= 6);
    const keep = max - 2;                           // each session takes a process; the keyboard, the mouse and the web need some free
    warn('processes', limited ? [] : [keep < 1 ? txt('served_none', {max, requests: txt(max === 1 ? 'request' : 'requests')}) : txt('served_keep', {max, keep})]);
    show(`${txt('served_result', {max: limited ? txt('or_more', {max}) : max, n, pids: new Set(r.map(x => x.pid)).size, protocol: r[0].protocol})}\n`
      + (limited ? `${txt(max >= n ? 'all_at_once' : 'http1_limit')}\n${txt('stay_below')}` : keep < 1 ? txt('not_enough') : txt('keep_at_most', {keep})));
  },
  async rdp() { show(await (await req('rdp', `&h=${encodeURIComponent($('h').value)}&p=${+$('p').value}`)).text()); },
  async ping() {
    const t = [];
    for (let i = 0; i < 20; i++) { const a = performance.now(); await (await req('ping')).text(); t.push(performance.now() - a); }
    show(txt('ping_result', {avg: (t.reduce((x, y) => x + y) / t.length).toFixed(1), max: Math.max(...t).toFixed(1)}));
  },
  async stop() { ctrl?.abort(); },
  async stream() {
    ctrl?.abort();
    ctrl = new AbortController();
    const target = +$('s').value, dec = new TextDecoder();
    let buf = '', srv0 = null, cli0 = 0, last = 0, maxLag = 0;
    show(txt('connecting'));
    try {
      const r = await req('stream', `&s=${target}`, ctrl.signal);
      if (!r.ok) return show(`HTTP ${r.status}: ${await r.text()}`);
      const rd = r.body.getReader();
      for (;;) {
        const {value, done} = await rd.read();
        if (done) break;
        buf += dec.decode(value, {stream: true});
        const lines = buf.split('\n'); buf = lines.pop();
        for (const l of lines) {
          if (!l.trim()) continue;
          const srv = +l, now = performance.now();
          if (srv0 === null) { srv0 = srv; cli0 = now; }
          last = srv;
          maxLag = Math.max(maxLag, (now - cli0) - (srv - srv0));
          show(`${txt('stream_running', {s: (srv / 1000).toFixed(0), target})}\n${txt('stream_lag', {lag: maxLag.toFixed(0)})}`);
        }
      }
      const ok = last >= target * 1000;
      show(`${txt(ok ? 'stream_ok' : 'stream_cut', {s: (last / 1000).toFixed(0), target})}\n${txt('stream_lag', {lag: maxLag.toFixed(0)})}`);
    } catch (e) {
      show(e.name === 'AbortError' ? txt('stream_stopped', {s: (last / 1000).toFixed(0)}) : txt('stream_error', {message: e.message, s: (last / 1000).toFixed(0)}));
    }
  }
};
document.querySelectorAll('button[data-t]').forEach(b => b.onclick = () => tests[b.dataset.t]().catch(e => show(`Error: ${e.message}`)));
</script>
</body>
</html>
