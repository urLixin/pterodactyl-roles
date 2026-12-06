<?php

namespace Pterodactyl\Roles;

use Pterodactyl\Models\User;

/*
 * What a user may do as staff. Root admins rank above every role and have every permission.
 */
final class Staff
{
    public static function role(User $user): ?Role
    {
        return $user->staff_role_id ? $user->getRelationValue('staffRole') : null;
    }

    public static function isStaff(User $user): bool
    {
        return $user->root_admin || $user->staff_role_id !== null;
    }

    /** Root admins rank above every role; users without a role rank 0. */
    public static function rank(User $user): int
    {
        return $user->root_admin ? PHP_INT_MAX : (self::role($user)->rank ?? 0);
    }

    /** True when the user has at least one of the given permissions. */
    public static function can(User $user, string ...$permissions): bool
    {
        if ($user->root_admin) {
            return true;
        }

        return array_intersect($permissions, self::role($user)->permissions ?? []) !== [];
    }

    /**
     * Subuser permissions staff get on customer servers they neither own nor are a subuser of,
     * or null when their role gives no access.
     *
     * @return string[]|null
     */
    public static function serverPermissions(User $user): ?array
    {
        if ($user->root_admin || self::can($user, 'client.servers.control')) {
            return ['*'];
        }

        return self::can($user, 'client.servers.view') ? Permissions::CLIENT_READ : null;
    }

    /**
     * Whether $actor may edit or delete $target: root admins manage everyone, everyone manages
     * their own account, and staff manage users ranked below them.
     */
    public static function canManage(User $actor, User $target): bool
    {
        return $actor->root_admin || $actor->is($target) || self::rank($target) < self::rank($actor);
    }
}
