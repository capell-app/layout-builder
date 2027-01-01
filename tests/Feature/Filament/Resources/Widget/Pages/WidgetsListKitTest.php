<?php

declare(strict_types=1);

use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\LayoutContentSnapshot;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Enums\LayoutBulkChangeRunStatus;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\ListWidgets;
use Capell\LayoutBuilder\Filament\Resources\Widgets\WidgetResource;
use Capell\LayoutBuilder\Models\LayoutBulkChangeResult;
use Capell\LayoutBuilder\Models\LayoutBulkChangeRun;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)
    ->group('widget');

afterEach(function (): void {
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    config(['permission.teams' => false]);
});

beforeEach(function (): void {
    resolve(LayoutBuilderAdminRegistrar::class)->register();
    test()->actingAsAdmin();
    Cache::flush();
});

/**
 * @return array{used: Widget, unused: Widget}
 */
function widgetsListKitFixtures(): array
{
    $used = Widget::factory()->create(['key' => 'used-hero', 'name' => 'Used hero']);
    $unused = Widget::factory()->create(['key' => 'spare-banner', 'name' => 'Spare banner']);
    Layout::factory()->create(['containers' => ['main' => ['widgets' => [['widget_key' => $used->key, 'occurrence' => 1]]]]]);

    return ['used' => $used, 'unused' => $unused];
}

it('keeps New widget as the one header button and puts Delete unused under More actions', function (): void {
    widgetsListKitFixtures();

    $page = Livewire::test(ListWidgets::class)->assertSuccessful()
        ->assertSee(__('capell-admin::list_kit.more_actions'))
        ->instance();
    throw_unless($page instanceof ListWidgets, RuntimeException::class, 'Expected the widgets list.');

    $topLevel = [];
    $grouped = [];
    foreach ($page->getCachedHeaderActions() as $action) {
        if ($action instanceof ActionGroup) {
            array_push($grouped, ...array_keys($action->getFlatActions()));
        } elseif ($action instanceof Action) {
            $topLevel[] = $action->getName();
        }
    }

    expect($topLevel)->toBe(['create'])
        ->and($grouped)->toContain('bulkChangeLayouts')
        ->toContain('deleteUnused');
});

it('deletes only the widgets no layout uses, after a confirmation, and keeps them restorable', function (): void {
    ['used' => $used, 'unused' => $unused] = widgetsListKitFixtures();

    Livewire::test(ListWidgets::class)
        ->assertActionVisible('deleteUnused')
        ->mountAction('deleteUnused')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $deleted = Widget::withTrashed()->whereKey($unused->getKey())->first();

    expect($deleted?->trashed())->toBeTrue()
        ->and(Widget::query()->whereKey($used->getKey())->exists())->toBeTrue();

    $deleted?->restore();

    expect(Widget::query()->whereKey($unused->getKey())->exists())->toBeTrue();
});

it('keeps a widget that a layout preset or a layout history snapshot still names, and one on a deleted layout', function (): void {
    widgetsListKitFixtures();
    $inPreset = Widget::factory()->create(['key' => 'preset-only', 'name' => 'Preset only']);
    $inHistory = Widget::factory()->create(['key' => 'history-only', 'name' => 'History only']);
    $onDeletedLayout = Widget::factory()->create(['key' => 'deleted-layout-only', 'name' => 'Deleted layout only']);
    $containers = static fn (string $key): array => ['main' => ['widgets' => [['widget_key' => $key, 'occurrence' => 1]]]];

    LayoutPreset::factory()->create(['snapshot' => ['containers' => $containers($inPreset->key)]]);
    $historyLayout = Layout::factory()->create(['containers' => ['main' => ['widgets' => []]]]);
    LayoutContentSnapshot::query()->create([
        'layout_id' => $historyLayout->getKey(),
        'taken_at' => now(),
        'reason' => 'test',
        'containers_before' => json_encode($containers($inHistory->key), JSON_THROW_ON_ERROR),
    ]);
    Layout::factory()->create(['containers' => $containers($onDeletedLayout->key)])->delete();

    Livewire::test(ListWidgets::class)->callAction('deleteUnused');

    expect(Widget::query()->whereKey([$inPreset->getKey(), $inHistory->getKey(), $onDeletedLayout->getKey()])->count())->toBe(3)
        ->and(Widget::query()->where('key', 'spare-banner')->exists())->toBeFalse();
});

it('keeps a widget a layout bulk change removed from every layout, so reverting the change still finds it', function (): void {
    widgetsListKitFixtures();
    $removed = Widget::factory()->create(['key' => 'bulk-removed', 'name' => 'Bulk removed']);
    $layout = Layout::factory()->create(['containers' => ['main' => ['widgets' => []]]]);
    $run = LayoutBulkChangeRun::query()->create([
        'status' => LayoutBulkChangeRunStatus::Applied,
        'criteria' => [],
        'operation' => [],
    ]);
    LayoutBulkChangeResult::query()->create([
        'run_id' => $run->getKey(),
        'layout_id' => $layout->getKey(),
        'status' => 'applied',
        'original_containers' => ['main' => ['widgets' => [['widget_key' => $removed->key, 'occurrence' => 1]]]],
        'proposed_containers' => ['main' => ['widgets' => []]],
    ]);

    Livewire::test(ListWidgets::class)->callAction('deleteUnused');

    expect(Widget::query()->whereKey($removed->getKey())->exists())->toBeTrue()
        ->and(Widget::query()->where('key', 'spare-banner')->exists())->toBeFalse();
});

it('shows no unused count and offers no delete to someone who cannot see every site', function (): void {
    ['unused' => $unused] = widgetsListKitFixtures();
    $site = Site::factory()->create();

    config(['permission.teams' => true]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = true;
    $registrar->setPermissionsTeamId($site);

    $role = Role::findOrCreate('widgets-site-editor', 'web');
    foreach (['ViewAny:Widget', 'View:Widget', 'Delete:Widget', 'DeleteAny:Widget', 'ViewAny:Layout', 'View:Layout'] as $permission) {
        $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    $editor = User::factory()->create();
    $editor->assignRoleForSite($site, $role->name);

    $registrar->forgetCachedPermissions();
    test()->actingAs($editor);

    Livewire::test(ListKitStatsWidget::class, ['resource' => WidgetResource::class])
        ->assertSuccessful()
        ->assertDontSee(__('capell-layout-builder::table.widget_usage_unused'));

    Livewire::test(ListWidgets::class)->assertActionHidden('deleteUnused');

    expect(Widget::query()->whereKey($unused->getKey())->exists())->toBeTrue();
});

it('offers no delete to someone without the widget delete permission', function (): void {
    ['unused' => $unused] = widgetsListKitFixtures();
    $site = Site::factory()->create();

    config(['permission.teams' => true]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = true;
    $registrar->setPermissionsTeamId($site);

    $role = Role::findOrCreate('widgets-viewer', 'web');
    foreach (['ViewAny:Widget', 'View:Widget'] as $permission) {
        $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    $viewer = User::factory()->create();
    $viewer->assignRoleForSite($site, $role->name);

    $registrar->forgetCachedPermissions();
    test()->actingAs($viewer);

    Livewire::test(ListWidgets::class)->assertActionHidden('deleteUnused');

    expect(Widget::query()->whereKey($unused->getKey())->exists())->toBeTrue();
});

it('shows the title, words and component of a widget as text in the list', function (): void {
    Widget::factory()
        ->create(['key' => 'fish', 'name' => 'Fish', 'component' => 'fish<s>-card</s>'])
        ->translations()->create([
            'language_id' => Language::factory()->default()->create()->getKey(),
            'title' => 'Fish <b>& chips</b>',
            'content' => '<p>Fresh <u>every day</u></p><p>Open<br>late</p>',
        ]);

    Livewire::test(ListWidgets::class)
        ->toggleAllTableColumns()
        ->assertSuccessful()
        ->assertSee('Fish <b>& chips</b>')
        ->assertDontSeeHtml('<b>& chips</b>')
        ->assertSee('Fresh every day Open late')
        ->assertDontSeeHtml('<u>every day</u>')
        ->assertSee('fish<s>-card</s>')
        ->assertDontSeeHtml('<s>-card</s>');
});
