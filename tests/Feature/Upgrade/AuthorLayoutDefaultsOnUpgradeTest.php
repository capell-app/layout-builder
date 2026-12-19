<?php

declare(strict_types=1);

use Capell\Admin\Actions\GrantDeclaredPermissionRolesAction;
use Capell\Core\Support\TableName;
use Capell\LayoutBuilder\Manifest\LayoutBuilderPermissionsContribution;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

it('gives an Author the upgrade creates the Layout Builder writing defaults, and nothing structural', function (): void {
    // Catches: an upgraded install where Layout Builder's defaults were granted before Author existed.
    $set = (new LayoutBuilderPermissionsContribution)->permissions();
    $editor = Role::findOrCreate('editor', 'web');
    $editor->forceFill(['created_at' => now()->subDays(2)])->save();

    foreach ($set->permissions as $permission) {
        Permission::findOrCreate($permission->key, 'web');
        DB::table(TableName::resolve('admin_permission_default_grants'))->insert([
            'package' => 'capell-app/layout-builder',
            'permission' => $permission->key,
            'guard_name' => 'web',
            'granted_at' => now()->subDay(),
        ]);
    }

    $author = Role::findOrCreate('author', 'web');

    GrantDeclaredPermissionRolesAction::run(['capell-app/layout-builder' => $set], 'web');

    $author = $author->fresh();
    expect($author?->hasPermissionTo('EditContent:Layout', 'web'))->toBeTrue()
        ->and($author?->hasPermissionTo('ViewAny:Layout', 'web'))->toBeTrue()
        ->and($author?->hasPermissionTo('EditLayout:Layout', 'web'))->toBeFalse()
        ->and($author?->hasPermissionTo('Delete:Layout', 'web'))->toBeFalse()
        // Editor had these at the first grant; what an owner took away is not handed back.
        ->and($editor->fresh()?->hasPermissionTo('EditContent:Layout', 'web'))->toBeFalse();
});
