<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

/*
 * Signing in with OpenID Connect (see Oidc):
 *  GET ?start=1  the browser is sent to the provider
 *  GET ?code=&state=  back from it: the session is opened and the browser goes to the page (or to the page with ?oidc_error=)
 */

use MuDesk\{Audit, Auth, Http, Oidc, Settings, Users};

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
        $url = Oidc::start();
    } catch (\RuntimeException) {
        Audit::anonymous() && Audit::log('login_fail', ['method' => 'oidc', 'reason' => 'oidc_provider'], null, false);
        $back('oidc_provider');
    }
    header('Location: ' . $url, true, 302);
    exit;
}
$who = Oidc::finish($_GET);
if (is_string($who)) {
    Audit::anonymous() && Audit::log('login_fail', ['method' => 'oidc', 'reason' => $who], null, false);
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
    // begun before an administrator's reset linked the account again after it)
    $u     = Users::get($who['link']);
    $other = Users::byOidc($link);
    $moved = $u !== null && (!$u['enabled'] || ($u['sv'] ?? 1) !== $who['sv']);
    if ($u === null || $moved || ($u['source'] ?? null) !== null || $u['role'] === 'admin' || isset($u['oidc']) || ($other !== null && $other['id'] !== $u['id'])) {
        Audit::log('oidc_link', ['target' => $u['username'] ?? '', 'reason' => $moved ? 'account_changed' : ($other !== null ? 'other_account' : 'not_linkable')],
            $u['username'] ?? null, false);
        header('Location: ./?oidc_link=failed#/profile', true, 302);   // (said in the profile, where it was asked)
        exit;
    }
    $linked = false;                          // (looked at again under the users' lock: changed meanwhile, not linked)
    Users::update($u['id'], static function (array &$x) use ($link, $who, &$linked): void {
        if (!isset($x['oidc']) && $x['enabled'] && ($x['sv'] ?? 1) === $who['sv']) {
            [$x['oidc'], $linked] = [$link, true];
        }
    });
    Audit::log('oidc_link', ['target' => $u['username']] + ($linked ? [] : ['reason' => 'account_changed']), $u['username'], $linked);
    header('Location: ./?oidc_link=' . ($linked ? 'ok' : 'failed') . '#/profile', true, 302);
    exit;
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
