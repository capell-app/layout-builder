<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\CapellPermission;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
});

afterEach(function (): void {
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

function layoutBuilderReviewPermission(string $affix, string $subject): string
{
    $permissions = Utils::getConfig()->permissions;

    return FilamentShield::defaultPermissionKeyBuilder(affix: $affix, separator: $permissions->separator, subject: $subject, case: $permissions->case);
}

it('stops the layout builder changing the layout of a page visitors see for an editor whose changes to it go to review', function (): void {
    // An installed handler that stages page edits for review, such as Publishing Studio's.
    app()->instance(PageReviewGuard::HANDLER, new class
    {
        public function stageForReview(): bool
        {
            return true;
        }
    });

    $site = Site::factory()->create();
    $layout = Layout::factory()->site($site)->create(['containers' => ['main' => ['widgets' => []]]]);
    $page = Page::factory()->create([
        'site_id' => $site->getKey(),
        'layout_id' => $layout->getKey(),
        'visible_from' => now()->subDay(),
        'visible_until' => null,
    ]);
    $widget = Widget::factory()->create();
    $stored = $widget->refresh()->getAttributes();

    Permission::findOrCreate(CapellPermission::PublishPage->name());
    $permissions = [
        layoutBuilderReviewPermission('view', 'Page'),
        layoutBuilderReviewPermission('update', 'Page'),
        layoutBuilderReviewPermission('update', 'Layout'),
    ];

    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission);
    }

    $role = Role::findOrCreate('layout-review-contributor');
    $role->syncPermissions($permissions);

    /** @var User $editor */
    $editor = test()->createUser();
    $editor->assignRoleForSite($site, $role->name);
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->getKey());
    test()->actingAs($editor);

    Livewire::test(LayoutBuilder::class, [
        'layoutId' => $layout->getKey(),
        'siteId' => $site->getKey(),
        'pageId' => $page->getKey(),
        'pageClass' => Page::class,
    ])
        ->assertSuccessful()
        ->call('addWidgetsToContainer', 'main', [$widget->getKey()])
        ->assertNotified(__('capell-layout-builder::message.changes_need_review'))
        ->assertSet('containers.main.widgets', []);

    // The inspector panel saves widget fields without a slide-over action in front of it, so it checks for itself.
    foreach ([['openInspectorWidget', ['main', 0]], ['saveInspectorWidget', []], ['saveCanvasWidgetHeading', ['main', 0, 1, 'Unreviewed heading']]] as [$method, $arguments]) {
        Livewire::test(LayoutBuilder::class, [
            'layoutId' => $layout->getKey(),
            'siteId' => $site->getKey(),
            'pageId' => $page->getKey(),
            'pageClass' => Page::class,
        ])
            ->call($method, ...$arguments)
            ->assertNotified(__('capell-layout-builder::message.changes_need_review'));
    }

    expect(data_get($layout->refresh()->containers, 'main.widgets'))->toBe([])
        ->and($widget->refresh()->getAttributes())->toBe($stored);
});
