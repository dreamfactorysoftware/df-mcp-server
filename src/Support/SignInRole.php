<?php

declare(strict_types=1);

namespace DreamFactory\Core\McpServer\Support;

use DreamFactory\Core\McpServer\Enums\McpServiceTypes;
use DreamFactory\Core\McpServer\Models\McpOAuthAccessToken;
use DreamFactory\Core\McpServer\Utility\RoleAccessGate;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Models\UserAppRole;

/**
 * Signing in to an MCP server with a role instead of as oneself.
 *
 * An administrator who connects an AI client gives it everything they may do
 * themselves. With `sign_in_role_choice` on, the sign-in asks them, and a role
 * chosen there is kept with the sign-in. Every call then runs on the key that
 * carries the role, exactly as a client with that key would, and without the
 * administrator's session, so nothing of what they may do themselves applies.
 *
 * Offered to administrators without a role of their own only: any role is
 * then a part of what they already have.
 */
final class SignInRole
{
    public const CONFIG_KEY = 'sign_in_role_choice';

    /** The choice to connect as the administrator. */
    public const ONESELF = 'administrator';

    public static function offered(?array $config, ?string $serviceType): bool
    {
        return $serviceType === McpServiceTypes::DATA
            && filter_var($config[self::CONFIG_KEY] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /** An active administrator whose rights no role limits. */
    public static function mayChoose(int $userId): bool
    {
        try {
            return (bool) User::getCachedInfo($userId, 'is_sys_admin')
                && !UserAppRole::whereUserId($userId)->exists();
        } catch (\Throwable $e) {
            return false; // gone or not active
        }
    }

    /**
     * The active keys whose role may connect to this MCP server.
     *
     * @return array<int, array{app_id: int, key: string, role_id: int, role: string}> by app id
     */
    public static function choices(int $serviceId): array
    {
        $roles = Role::whereIn('id', RoleAccessGate::grantedRoleIds($serviceId))->where('is_active', 1)->pluck('name', 'id');
        $choices = [];
        foreach (App::whereIn('role_id', $roles->keys()->all())->where('is_active', 1)->get(['id', 'name', 'role_id']) as $app) {
            $choices[(int) $app->id] = [
                'app_id'  => (int) $app->id,
                'key'     => (string) $app->name,
                'role_id' => (int) $app->role_id,
                'role'    => (string) $roles[$app->role_id],
            ];
        }
        uasort($choices, static fn (array $a, array $b) => strnatcasecmp($a['role'] . "\n" . $a['key'], $b['role'] . "\n" . $b['key']));

        return $choices;
    }

    /**
     * The key a sign-in with a role runs on, or null when the sign-in no
     * longer holds: the person is no longer such an administrator, the key or
     * the role was stopped or deleted, or the key has another role by now.
     */
    public static function apiKeyFor(McpOAuthAccessToken $token): ?string
    {
        if (!$token->role_id || !$token->app_id || !self::mayChoose((int) $token->user_id)) {
            return null;
        }
        $app = App::find($token->app_id);
        if (!$app || !$app->is_active || (int) $app->role_id !== (int) $token->role_id) {
            return null;
        }
        if (!Role::whereKey($token->role_id)->where('is_active', 1)->exists()) {
            return null;
        }

        return App::getApiKeyByAppId($app->id) ?: null;
    }
}
