<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions;

use Capell\Core\Enums\Install\InstallMode;
use Capell\LayoutBuilder\Manifest\LayoutBuilderPermissionsContribution;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

final class GrantLayoutBuilderDefaultRolePermissionsAction
{
    use AsFake;
    use AsObject;

    public function handle(): void
    {
        // Inside an application's own panel the role tables are the application's, and Capell never writes to them.
        if (InstallMode::isEmbedded()) {
            return;
        }

        $configuredGuard = config('auth.defaults.guard', 'web');
        $guard = is_string($configuredGuard) ? $configuredGuard : 'web';
        $permissionsCreated = false;

        // Keys in `capell.roles`, so a renamed built-in role is honoured. A missing role is skipped.
        foreach (['editor', 'author'] as $roleKey) {
            $roleName = config('capell.roles.' . $roleKey, $roleKey);
            if (! is_string($roleName) || $roleName === '') {
                continue;
            }

            $role = Role::query()->where('name', $roleName)->where('guard_name', $guard)->first();
            if (! $role instanceof Role) {
                continue;
            }

            if (! $permissionsCreated) {
                foreach (LayoutBuilderPermissionsContribution::permissionKeys() as $permission) {
                    Permission::findOrCreate($permission, $guard);
                }

                $permissionsCreated = true;
            }

            $role->givePermissionTo(LayoutBuilderPermissionsContribution::defaultsForRole($roleKey));
        }

        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
