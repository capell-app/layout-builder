<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Tests\Fixtures;

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Manifest\LayoutBuilderPermissionsContribution;
use Capell\Tests\Fixtures\Models\User;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** People with one of the default roles on a site, and what the site gives them on top. */
final class PersonOnSite
{
    public static function roleName(RoleTemplate $template): string
    {
        return 'shared-layout-' . $template->value;
    }

    /** @param  list<array{string, string}>  $extra */
    public static function signIn(mixed $person, Site $site, RoleTemplate $template, array $extra = []): User
    {
        throw_unless($person instanceof User, RuntimeException::class, 'Expected the fixture user.');

        $shield = Utils::getConfig()->permissions;
        $names = array_values(array_unique([
            ...resolve(RoleTemplatePermissions::class)->permissionsFor($template),
            ...LayoutBuilderPermissionsContribution::defaultsForRole($template->value),
            ...array_map(static fn (array $grant): string => FilamentShield::defaultPermissionKeyBuilder(affix: $grant[0], separator: $shield->separator, subject: $grant[1], case: $shield->case), $extra),
        ]));

        foreach ($names as $name) {
            Permission::findOrCreate($name);
        }

        // A role made while a site is open belongs to that site alone.
        resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
        $role = Role::findOrCreate(self::roleName($template));
        $role->syncPermissions($names);
        $person->assignRoleForSite($site, $role->name);
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
        resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);
        test()->actingAs($person);

        return $person;
    }
}
