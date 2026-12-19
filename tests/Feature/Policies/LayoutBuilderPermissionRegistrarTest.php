<?php

declare(strict_types=1);

use Capell\LayoutBuilder\Actions\InstallPackageAction;
use Capell\LayoutBuilder\Support\LayoutBuilderPermissionRegistrar;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

it('contributes content and layout permissions for default roles', function (): void {
    expect(LayoutBuilderPermissionRegistrar::permissionsForRole('editor'))->toBe([
        'ViewAny:Layout',
        'View:Layout',
        'EditContent:Layout',
    ])
        ->and(LayoutBuilderPermissionRegistrar::permissionsForRole('author'))->toBe([
            'ViewAny:Layout',
            'View:Layout',
            'EditContent:Layout',
        ])
        ->and(LayoutBuilderPermissionRegistrar::permissionsForRole('administrator'))->toContain(
            'EditContent:Layout',
            'EditLayout:Layout',
            'Update:Layout',
            'Delete:Layout',
            'BulkMutate:Layout',
        )
        ->and(LayoutBuilderPermissionRegistrar::permissionsForRole('unknown'))->toBe([]);
});

it('filters role permissions to permissions that exist for the guard', function (): void {
    Permission::findOrCreate('EditContent:Layout');
    Permission::findOrCreate('EditLayout:Layout');

    expect(LayoutBuilderPermissionRegistrar::existingPermissionsForRole('administrator', 'web'))->toBe([
        'EditContent:Layout',
        'EditLayout:Layout',
    ]);
});

it('keeps manifest permissions traceable to the registrar', function (): void {
    $manifestContents = file_get_contents(dirname(__DIR__, 3) . '/capell.json');
    $manifest = json_decode(
        $manifestContents !== false ? $manifestContents : '[]',
        true,
    );

    // Section permissions come from the section resource; the registrar owns the rest.
    $registrarOwned = array_values(array_filter(
        (array) ($manifest['permissions'] ?? []),
        static fn (mixed $permission): bool => ! is_string($permission) || ! str_ends_with($permission, ':Section'),
    ));

    expect($registrarOwned)->toEqualCanonicalizing(
        LayoutBuilderPermissionRegistrar::permissionsForRole('administrator'),
    );
});

it('grants manifest editor and author defaults during setup without destructive or structural permissions', function (): void {
    foreach (LayoutBuilderPermissionRegistrar::permissionsForRole('administrator') as $permission) {
        Permission::findOrCreate($permission, 'web');
    }
    $editor = Role::findOrCreate('editor', 'web');
    $author = Role::findOrCreate('author', 'web');
    InstallPackageAction::run();

    foreach ([$editor, $author] as $role) {
        expect($role->refresh()->hasPermissionTo('ViewAny:Layout', 'web'))->toBeTrue()
            ->and($role->hasPermissionTo('View:Layout', 'web'))->toBeTrue()
            ->and($role->hasPermissionTo('EditContent:Layout', 'web'))->toBeTrue()
            ->and($role->hasPermissionTo('EditLayout:Layout', 'web'))->toBeFalse()
            ->and($role->hasPermissionTo('Update:Layout', 'web'))->toBeFalse()
            ->and($role->hasPermissionTo('Delete:Layout', 'web'))->toBeFalse()
            ->and($role->hasPermissionTo('BulkMutate:Layout', 'web'))->toBeFalse();
    }
});

it('applies editor defaults through the upgrade migration and honours a renamed editor role', function (): void {
    config(['capell.roles.editor' => 'content-editor']);
    $editor = Role::findOrCreate('content-editor', 'web');
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_11_14_000001_grant_layout_builder_editor_permissions.php';
    $migration->up();
    expect($editor->refresh()->hasPermissionTo('EditContent:Layout', 'web'))->toBeTrue()
        ->and($editor->hasPermissionTo('EditLayout:Layout', 'web'))->toBeFalse();
    $editor->revokePermissionTo('EditContent:Layout');
    $migration->down();
    expect($editor->refresh()->hasPermissionTo('EditContent:Layout', 'web'))->toBeFalse();
});
