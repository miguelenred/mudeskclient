<?php
// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
declare(strict_types=1);

namespace MuDesk;

/**
 * Groups of users, kept in data/groups.json: the administrator gives connections to a group instead of user by user (a
 * connection's users list then has "g:<id>"). A user belongs to a group by hand (its members) or through the single sign-on
 * provider: the groups its ID token said at their last sign-in (Settings' oidc_groups_claim, "groups" as it comes) that
 * the group lists (its provider groups: names or ids, as the provider gives them). Windows (Active Directory) groups: not
 * yet.
 */
final class Groups
{
    public const MAX      = 500;       // groups at most
    public const NAME_MAX = 80;        // characters of a name
    public const EXT_MAX  = 50;        // provider groups of a group
    public const EXT_LEN  = 256;       // characters of each
    public const USER_EXT = 200;       // provider groups kept for a user (Entra ID gives up to 200 in a token)

    /** Every group: id => ['id', 'name', 'members' => [uid, ...], 'oidc' => [provider group, ...], 'created', 'updated']. */
    public static function all(): array
    {
        return Store::read('groups');
    }

    /**
     * The ids of the groups user $u (their record) belongs to: by hand, or by a provider group of their last sign-in ($at: those
     * that counted then, see ext()).
     */
    public static function of(array $u, ?array $all = null, ?int $at = null): array
    {
        $ext = self::ext($u, $at);
        $out = [];
        foreach ($all ?? self::all() as $id => $g) {
            if (self::has($g, (string)($u['id'] ?? ''), $ext)) {
                $out[] = (string)$id;
            }
        }
        return $out;
    }

    /**
     * Whether user $uid, of the provider groups $ext, is in group $g: one of its members, or of a provider group it lists.
     * Nobody is in one that is no list (the store edited by hand): the others count as they are.
     */
    private static function has(mixed $g, string $uid, array $ext): bool
    {
        return is_array($g) && (in_array($uid, (array)($g['members'] ?? []), true) || ($ext !== [] && array_intersect($ext, (array)($g['oidc'] ?? [])) !== []));
    }

    /** The same by the user's id (none for one that does not exist). */
    public static function ofUser(string $uid, ?int $at = null): array
    {
        $u = Users::get($uid);
        return $u === null ? [] : self::of($u, null, $at);
    }

    /** The ids of the users of group $g: its members, and those whose provider groups it lists ($users: every user). */
    public static function users(array $g, array $users): array
    {
        $out = [];
        foreach ($users as $u) {
            if (self::has($g, (string)$u['id'], self::ext($u))) {
                $out[] = (string)$u['id'];
            }
        }
        return $out;
    }

    /**
     * The provider groups of user $u: those of their last sign-in through the provider, while their account is linked to
     * the provider's. Before, also after the link was undone (by an administrator, or a password reset): the user kept the
     * connections of the groups of an account no longer theirs.
     */
    /** How long a user's provider groups count after the provider's sign-in that gave them: 12 hours, a web session's longest. */
    public const EXT_FOR = 43200;

    /**
     * The user's provider groups: those of their last sign-in with the provider, while the account is linked to it, the
     * provider is on and the same, and for EXT_FOR seconds after that sign-in. Before, for good: groups the provider took the
     * user out of long ago (they signed in with their password since), or of a provider no longer used, still gave connections.
     * $at: when a remote session started, for what it goes on with: those EXT_FOR seconds passing does not end it (before, work
     * was cut half way for a user who had signed in again since, with their password); everything else is as of now.
     */
    private static function ext(array $u, ?int $at = null): array
    {
        if (!isset($u['oidc']) || !Oidc::enabled() || (string)($u['oidc']['iss'] ?? '') !== Settings::get('oidc_issuer')
            || (int)($u['oidc_groups_at'] ?? 0) < ($at ?? time()) - self::EXT_FOR) {
            return [];
        }
        return array_map('strval', (array)($u['oidc_groups'] ?? []));
    }

    /**
     * A group made or changed ($in: id for a change, name, members (user ids: others left out), oidc (provider groups, a list
     * or one per line)). Returns it with 'before' (the group as it was, or null), or an error key: invalid_input,
     * group_name (empty or too long), group_name_taken, too_many_groups, not_found.
     */
    public static function save(array $in): array|string
    {
        foreach (['id', 'name'] as $k) {
            if (isset($in[$k]) && !is_string($in[$k])) {
                return 'invalid_input';
            }
        }
        $oidc = $in['oidc'] ?? [];
        $oidc = is_string($oidc) ? preg_split('/\R/', $oidc) : $oidc;
        if (!is_array($in['members'] ?? []) || !is_array($oidc)) {
            return 'invalid_input';
        }
        $name = trim((string)preg_replace('~[\x00-\x1f\x7f]~', '', (string)($in['name'] ?? '')));
        if ($name === '' || strlen($name) > self::NAME_MAX * 4 || Text::cut($name, self::NAME_MAX) !== $name) {
            return 'group_name';
        }
        $ext = [];
        foreach ($oidc as $v) {
            $v = is_scalar($v) ? trim((string)preg_replace('~[\x00-\x1f\x7f]~', '', (string)$v)) : '';
            if ($v !== '' && strlen($v) <= self::EXT_LEN) {
                $ext[] = $v;
            }
        }
        $ext   = array_slice(array_values(array_unique($ext)), 0, self::EXT_MAX);
        $known = array_column(Users::all(), 'id');
        $mem   = array_values(array_unique(array_filter($in['members'] ?? [], static fn($u): bool => is_string($u) && in_array($u, $known, true))));
        $id    = (string)($in['id'] ?? '');
        return Store::update('groups', static function (array &$d) use ($id, $name, $mem, $ext): array|string {
            if ($id !== '' && !isset($d[$id])) {
                return 'not_found';
            }
            if ($id === '' && count($d) >= self::MAX) {
                return 'too_many_groups';
            }
            foreach ($d as $gid => $g) {
                if ((string)$gid !== $id && strcasecmp((string)($g['name'] ?? ''), $name) === 0) {
                    return 'group_name_taken';
                }
            }
            $before = $id === '' ? null : $d[$id];
            $id     = $id !== '' ? $id : 'g' . Store::newId();
            $d[$id] = ['id' => $id, 'name' => $name, 'members' => $mem, 'oidc' => $ext, 'created' => $before['created'] ?? date('c'), 'updated' => date('c')];
            return $d[$id] + ['before' => $before];
        });
    }

    /** A group deleted: returns it (null: no such group). The connections given to it are no longer (see Connections). */
    public static function delete(string $id): ?array
    {
        return Store::update('groups', static function (array &$d) use ($id): ?array {
            $g = $d[$id] ?? null;
            unset($d[$id]);
            return $g;
        });
    }

    /** A user deleted: out of every group's members. */
    public static function forgetUser(string $uid): void
    {
        Store::update('groups', static function (array &$d) use ($uid): void {
            foreach ($d as &$g) {
                $g['members'] = array_values(array_filter((array)($g['members'] ?? []), static fn($u): bool => $u !== $uid));
            }
        });
    }

    /**
     * The provider groups of an ID token's claims ($claim: the claim's name): a list of texts (or one text), each kept as it
     * is up to EXT_LEN characters, USER_EXT at most; anything else none.
     */
    public static function fromClaims(array $claims, string $claim): array
    {
        $v = $claim === '' ? null : ($claims[$claim] ?? null);
        $v = is_string($v) ? [$v] : (is_array($v) && array_is_list($v) ? $v : []);
        $out = [];
        foreach ($v as $x) {
            if ((is_string($x) || is_int($x)) && ($x = trim((string)$x)) !== '' && strlen($x) <= self::EXT_LEN) {
                $out[] = $x;
            }
        }
        return array_slice(array_values(array_unique($out)), 0, self::USER_EXT);
    }
}
