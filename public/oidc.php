<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

/*
 * Signing in with OpenID Connect (see Oidc):
 *  GET ?start=1  the browser is sent to the provider (&at= the page's origin, as its button says it: Oidc::start)
 *  GET ?code=&state=  back from it: the session is opened and the browser goes to the page (or to the page with ?oidc_error=)
 *  GET ?link=1  a user linking their account, back from it: asked again by the browser, with their session this time
 */

use MuDesk\{Audit, Auth, Http, I18n, Oidc, Settings, Users};

// (no session is opened, and failures are logged only within the anonymous limit, until the provider has vouched for someone;
// the session only when someone signs in: the provider's redirect back brings no Strict session cookie, so one opened before
// replaced the signed-in one of a user linking their account, who came back signed out)

require __DIR__ . '/../src/bootstrap.php';

Http::guard();
header('Cache-Control: no-store');
$back = static function (string $error = ''): never {
    header('Location: ./' . ($error === '' ? '' : '?oidc_error=' . rawurlencode($error)), true, 302);
    exit;
};
if (!Oidc::enabled() || $_SERVER['REQUEST_METHOD'] !== 'GET') {
    $back('oidc_off');
}
if (isset($_GET['start'])) {
    // only from this site's page (its button), or typed or bookmarked: another site's page sent here is sent to the page, which
    // offers the button. Before, any site's page signed in here a browser signed in with the provider, without its user
    // knowing (and put another flow in place of one under way, as a user's linking their account)
    $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null;
    if ($site !== null && !in_array($site, ['same-origin', 'none'], true)) {
        $back();
    }
    try {
        $url = Oidc::start(null, is_string($_GET['at'] ?? null) ? $_GET['at'] : null);
    } catch (\RuntimeException) {
        Audit::refused('login_fail', ['method' => 'oidc', 'reason' => 'oidc_provider']);
        $back('oidc_provider');
    }
    header('Location: ' . $url, true, 302);
    exit;
}
$linked = static function (bool $ok): never {
    header('Location: ./?oidc_link=' . ($ok ? 'ok' : 'failed') . '#/profile', true, 302);   // (said in the profile, where it was asked)
    exit;
};
$who = isset($_GET['link']) ? (Oidc::held() ?? $linked(false)) : Oidc::finish($_GET);
if (is_string($who)) {
    Audit::refused('login_fail', ['method' => 'oidc', 'reason' => $who]);
    $back($who);
}
$fail = static function (string $reason, string $name) use ($back): never {
    Audit::log('login_fail', ['method' => 'oidc', 'reason' => $reason], $name, false);
    $back($reason === 'not_linked' ? 'oidc_not_linked' : 'oidc_unknown_user');
};
$link = ['iss' => $who['iss'], 'sub' => $who['sub']];
if ($who['link'] !== null) {
    // a user linking their own account, from their profile (the flow was started by api.php's oidc.link, signed in with their
    // password and second step): the provider's account bound to it, if it is no one else's and the account is as it was when
    // the flow began (a password changed or reset, a link undone or the account disabled meanwhile refuse it: before, a flow
    // begun before an administrator's reset linked the account again after it), and only for the sign-in that asked for it,
    // still open: this browser asks again, from this page, which brings the session's Strict cookie as the provider's
    // redirect does not. Before, signed out or not: see Oidc::start
    if (!isset($_GET['link'])) {
        Oidc::hold($who);
        // (a browser set not to go on by itself: a link to, seen after 3 s; in any other the page is gone by then)
        $lang = I18n::accept((string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''));
        $css  = 'a{animation:a 1ms 3s both}@keyframes a{from{visibility:hidden}to{visibility:visible}}';
        header("Content-Security-Policy: default-src 'none'; style-src 'sha256-" . base64_encode(hash('sha256', $css, true)) . "'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
        echo '<!doctype html><html lang="' . $lang . '"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="color-scheme" content="light dark"><title>MuDeskClient</title><meta http-equiv="refresh" content="0;url=./oidc.php?link=1">'
            . "<style>$css</style>" . '<a href="./oidc.php?link=1">' . ['en' => 'Continue', 'es' => 'Continuar'][$lang] . '</a>';
        exit;
    }
    Auth::hasCookie() && Auth::start();
    $u     = Users::get($who['link']);
    $other = Users::byOidc($link);
    $same  = static fn(array $x): bool => $x['enabled'] && ($x['sv'] ?? 1) === $who['sv'];   // (the account as it was when the flow began)
    $moved = $u !== null && !$same($u);
    $mine  = Auth::wid() !== '' && hash_equals(Auth::wid(), $who['wid']) && (Auth::user()['id'] ?? null) === $who['link'];
    if ($u === null || $moved || !$mine || !Oidc::linkable($u) || ($other !== null && $other['id'] !== $u['id'])) {
        Audit::log('oidc_link', ['target' => $u['username'] ?? '', 'reason' => $moved ? 'account_changed' : (!$mine ? 'other_session' : ($other !== null ? 'other_account' : 'not_linkable'))],
            $u['username'] ?? null, false);
        $linked(false);
    }
    $done = false;                            // (looked at again under the users' lock: changed meanwhile, not linked)
    Users::update($u['id'], static function (array &$x) use ($link, $same, &$done): void {
        if (!isset($x['oidc']) && $same($x)) {
            [$x['oidc'], $done] = [$link, true];
        }
    });
    Audit::log('oidc_link', ['target' => $u['username']] + ($done ? [] : ['reason' => 'account_changed']), $u['username'], $done);
    $linked($done);
}
// the account linked to the provider's one first, whatever its name now; else by the name the provider gives
$u = Users::byOidc($link) ?? Users::byName($who['name']);
if ($u === null) {
    if (!Settings::get('oidc_create')) {
        $fail('no_user', $who['name']);
    }
    $u = Users::createExternal($who['name'], 'oidc', null, ['oidc' => $link]);
    if ($u === null) {
        $fail(Users::validName($who['name']) ? 'no_user' : 'invalid_name', $who['name']);   // (made meanwhile: signed in next time)
    }
    Audit::log('user_create', ['target' => $who['name'], 'role' => 'user', 'source' => 'oidc'], $who['name'], true);
} elseif ($u['role'] === 'admin' && ($u['source'] ?? '') !== 'oidc') {
    // an administrator keeps his own sign-in and second step, also one linked as a user and made administrator later (before,
    // refused only when first linked: such an account went on signing in through the provider, without its password or
    // second step). Only one the provider made has no other sign-in. (An auditor links and signs in as a user does.)
    $fail('not_linkable', $who['name']);
} elseif (isset($u['oidc'])) {
    // bound to the provider's account it was first used with: a name or e-mail given later to another account is not it
    if (!is_array($u['oidc']) || !hash_equals((string)($u['oidc']['iss'] ?? ''), $link['iss']) || !hash_equals((string)($u['oidc']['sub'] ?? ''), $link['sub'])) {
        $fail('other_account', $who['name']);
    }
} elseif (isset($u['source'])) {
    // a Windows account is the domain's
    $fail('not_linkable', $who['name']);
} else {
    // a local account of the same name, not linked: never taken by its name alone (before, linked and signed in at once,
    // without its password or second step: whoever the provider let use that name was that user). Its user links it from
    // their profile, signed in
    $fail('not_linked', $who['name']);
}
// the groups the provider says the user is in now (MuDeskClient's groups that list them give their connections: see Groups),
// with this sign-in's time (they count Groups::EXT_FOR seconds after it); said in the audit when they changed
$changed = ($u['oidc_groups'] ?? []) !== $who['groups'];
Users::update($u['id'], static function (array &$x) use ($who): void {
    [$x['oidc_groups'], $x['oidc_groups_at']] = [$who['groups'], time()];
});
if ($changed) {
    Audit::log('oidc_groups', ['target' => $u['username'], 'groups' => array_slice($who['groups'], 0, 50), 'count' => count($who['groups'])], $u['username'], true);
}
[$u['oidc_groups'], $u['oidc_groups_at']] = [$who['groups'], time()];
Auth::start();
$r = Auth::loginExternal($u, 'oidc');
$back($r === 'ok' ? '' : ($r === 'outside_hours' ? 'outside_hours' : 'oidc_unknown_user'));
