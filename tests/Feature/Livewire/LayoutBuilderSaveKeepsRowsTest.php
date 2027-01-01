<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\ContentSections\Actions\BuildSectionUsageSummaryAction;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Filament\Components\Forms\AssetsRepeater;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config(['permission.teams' => true]);
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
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

/**
 * A page whose main area has the same widget twice. The first holds "x", of the given kind; the second holds "b", the page's own.
 *
 * @return array{page: Page, widget: Widget, x: WidgetAsset, extra: Page}
 */
function savedRowsFixture(string $kind): array
{
    $site = Site::factory()->create();
    $widget = Widget::factory()->create(['key' => 'items', 'admin' => ['asset_types' => ['page', 'section']]]);
    $layout = Layout::factory()->site($site)->create(['containers' => [
        'main' => ['widgets' => [['widget_key' => 'items', 'occurrence' => 1], ['widget_key' => 'items', 'occurrence' => 2]]],
        'aside' => ['widgets' => []],
    ]]);
    $make = static fn (string $name): Page => Page::factory()->create(['site_id' => $site->getKey(), 'layout_id' => $layout->getKey(), 'name' => $name]);
    $page = $make('Edited');
    // The editor below may see pages and no sections.
    $x = $kind === 'hidden' ? Section::factory()->create(['name' => 'x', 'site_id' => $site->getKey()]) : $make('x');
    $row = static fn (Page|Section $item, int $occurrence, bool $shared, int $workspace): WidgetAsset => WidgetAsset::factory()->widget($widget)->create([
        'asset_type' => $item->getMorphClass(), 'asset_id' => $item->getKey(), 'workspace_id' => $workspace,
        'occurrence' => $occurrence, 'order' => 1, 'meta' => ['note' => 'Kept as it was'],
        'container' => $shared ? null : 'main',
        'pageable_id' => $shared ? null : $page->getKey(), 'pageable_type' => $shared ? null : $page->getMorphClass(),
    ]);
    $xRow = $row($x, 1, $kind === 'shared', $kind === 'another workspace' ? 7 : 0);
    $row($make('b'), 2, false, 0);

    return ['page' => $page, 'widget' => $widget, 'x' => $xRow, 'extra' => $make('n')];
}

/** Opens the editor as someone who may arrange this site's layouts and publish its pages, but not its sections. */
function savedRowsEditor(Page $page, bool $seesSections = false): Testable
{
    $permissions = Utils::getConfig()->permissions;
    $names = array_map(
        static fn (array $grant): string => FilamentShield::defaultPermissionKeyBuilder(affix: $grant[0], separator: $permissions->separator, subject: $grant[1], case: $permissions->case),
        [['view', 'Page'], ['viewAny', 'Page'], ['update', 'Page'], ['publish', 'Page'], ['update', 'Layout'], ...($seesSections ? [['view', 'Section'], ['viewAny', 'Section']] : [])],
    );
    array_map(Permission::findOrCreate(...), $names);
    Role::findOrCreate('saved-rows-editor')->syncPermissions($names);
    $site = Site::query()->findOrFail($page->site_id);
    // Opening it again is the same person, who already holds the page's editing lock.
    $editor = auth()->user() ?? test()->createUser();
    throw_unless($editor instanceof User, RuntimeException::class, 'Expected the fixture user.');
    $editor->assignRoleForSite($site, 'saved-rows-editor');
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);

    test()->actingAs($editor);

    return Livewire::test(LayoutBuilder::class, ['layoutId' => $page->layout_id, 'siteId' => $site->getKey(), 'pageId' => $page->getKey(), 'pageClass' => Page::class]);
}

/** @return array<int, string> every stored row, as its item, its place and whose it is */
function savedRows(): array
{
    return WidgetAsset::query()->with('asset')->get()
        ->map(function (WidgetAsset $row): string {
            $name = $row->asset?->getAttribute('name');

            // An item whose widget is gone is kept at a position no widget can have. Its area then also names the layout.
            $position = $row->occurrence > 1000 ? 'put aside' : (string) $row->occurrence;
            $area = $row->container === null ? 'shared' : Str::afterLast($row->container, '#');

            return sprintf('%s %s/%s%s', is_string($name) ? $name : '?', $area, $position, $row->workspace_id === 0 ? '' : ' in ' . $row->workspace_id);
        })
        ->sort()->values()->all();
}

/** @param array<string, mixed> $draft */
function savedRowsRestoreDraft(Testable $editor, Page $page, array $draft): void
{
    Cache::put(sprintf('capell-layout-builder:unsaved-layout:%s:%s:%s', auth()->id(), $page->layout_id, $page->id), [
        'base' => $editor->get('expectedLayoutUpdatedAt'),
        'containers' => $editor->get('containers'),
        'assets' => $editor->get('assets'),
        'originalAssets' => [],
        'restoreOnOpen' => false,
        ...$draft,
    ]);
    $editor->call('restoreUnsavedLayoutDraft');
}

dataset('layout operations', function (): array {
    $operations = [
        'nothing but a save' => [
            [['layoutUpdated']],
            ['own' => ['b main/2', 'x main/1'], 'shared' => ['b main/2', 'x shared/1'], 'hidden' => ['b main/2', 'x main/1'], 'another workspace' => ['b main/2', 'x main/1 in 7']],
        ],
        'add an item' => [
            [['addAssetsToWidget', ['containerKey' => 'main', 'widgetIndex' => 0, 'hasPageAssets' => 'unless shared'], 'page', 'extra']],
            ['own' => ['b main/2', 'n main/1', 'x main/1'], 'shared' => ['b main/2', 'n shared/1', 'x shared/1'], 'hidden' => ['b main/2', 'n main/1', 'x main/1'], 'another workspace' => ['b main/2', 'n main/1', 'x main/1 in 7']],
        ],
        'move the widget to another area' => [
            [['moveWidgetToContainer', 'main', 0, 'aside']],
            ['own' => ['b main/2', 'x aside/1'], 'shared' => ['b main/2', 'x shared/1'], 'hidden' => ['b main/2', 'x aside/1'], 'another workspace' => ['b main/2', 'x aside/1 in 7']],
        ],
        'duplicate the widget' => [
            [['duplicateWidget', 'main', 0]],
            ['own' => ['b main/2', 'x main/1', 'x main/3'], 'shared' => ['b main/2', 'x main/3', 'x shared/1'], 'hidden' => ['b main/2', 'x main/1', 'x main/3'], 'another workspace' => ['b main/2', 'x main/1 in 7']],
        ],
        'duplicate the area' => [
            [['duplicateContainer', 'main']],
            ['own' => ['b main/2', 'b section-3/2', 'x main/1', 'x section-3/1'], 'shared' => ['b main/2', 'b section-3/2', 'x shared/1'], 'hidden' => ['b main/2', 'b section-3/2', 'x main/1', 'x section-3/1'], 'another workspace' => ['b main/2', 'b section-3/2', 'x main/1 in 7']],
        ],
        'duplicate the area, then remove the copy' => [
            [['duplicateContainer', 'main'], ['saveLayout'], ['removeContainer', 'section-3']],
            // What the removed widgets held stays stored, for when they come back.
            ['own' => ['b main/2', 'b section-3/put aside', 'x main/1', 'x section-3/put aside'], 'shared' => ['b main/2', 'b section-3/put aside', 'x shared/1'], 'hidden' => ['b main/2', 'b section-3/put aside', 'x main/1', 'x section-3/put aside'], 'another workspace' => ['b main/2', 'b section-3/put aside', 'x main/1 in 7']],
        ],
        'remove the item' => [
            [['removeSelectedAssets', 'main', 0]],
            ['own' => ['b main/2'], 'shared' => ['b main/2'], 'hidden' => ['b main/2', 'x main/1'], 'another workspace' => ['b main/2', 'x main/1 in 7']],
        ],
        'remove the widget' => [
            [['removeWidget', 'main', 0]],
            ['own' => ['b main/2', 'x main/put aside'], 'shared' => ['b main/2', 'x shared/1'], 'hidden' => ['b main/2', 'x main/put aside'], 'another workspace' => ['b main/2', 'x main/put aside in 7']],
        ],
        'remove the widget and undo' => [
            [['removeWidget', 'main', 0], ['undoLayoutMutation']],
            ['own' => ['b main/2', 'x main/1'], 'shared' => ['b main/2', 'x shared/1'], 'hidden' => ['b main/2', 'x main/1'], 'another workspace' => ['b main/2', 'x main/1 in 7']],
        ],
        'remove the widget, undo and redo' => [
            [['removeWidget', 'main', 0], ['undoLayoutMutation'], ['redoLayoutMutation']],
            ['own' => ['b main/2', 'x main/put aside'], 'shared' => ['b main/2', 'x shared/1'], 'hidden' => ['b main/2', 'x main/put aside'], 'another workspace' => ['b main/2', 'x main/put aside in 7']],
        ],
        'move the widget down' => [
            [['moveWidgetDown', 'main', 0]],
            ['own' => ['b main/2', 'x main/1'], 'shared' => ['b main/2', 'x shared/1'], 'hidden' => ['b main/2', 'x main/1'], 'another workspace' => ['b main/2', 'x main/1 in 7']],
        ],
        'move the area down' => [
            [['moveContainerDown', 'main']],
            ['own' => ['b main/2', 'x main/1'], 'shared' => ['b main/2', 'x shared/1'], 'hidden' => ['b main/2', 'x main/1'], 'another workspace' => ['b main/2', 'x main/1 in 7']],
        ],
        'rename the area' => [
            [['saveContainer', ['key' => 'top', 'meta' => []], 'main']],
            ['own' => ['b top/2', 'x top/1'], 'shared' => ['b top/2', 'x shared/1'], 'hidden' => ['b top/2', 'x top/1'], 'another workspace' => ['b top/2', 'x top/1 in 7']],
        ],
    ];
    $cases = [];

    foreach ($operations as $operation => [$calls, $expected]) {
        foreach ($expected as $kind => $rows) {
            $cases[$operation . ', ' . $kind . ' item'] = [$kind, $calls, $rows];
        }
    }

    return $cases;
});

it('stores exactly the rows a layout change is meant to leave', function (string $kind, array $calls, array $expected): void {
    ['page' => $page, 'x' => $x, 'extra' => $extra] = savedRowsFixture($kind);
    $others = WidgetAsset::factory()->widget(Widget::query()->sole())->page($extra, 'main', 1)->create(['asset_type' => 'page', 'asset_id' => $page->getKey()]);
    $editor = savedRowsEditor($page);

    if ($kind === 'hidden') {
        expect($editor->get('assets.main.0'))->toBe([]);
    }

    foreach ($calls as $call) {
        assert(is_array($call) && is_string($call[0]));
        $arguments = array_slice($call, 1);

        if ($call[0] === 'addAssetsToWidget') {
            $arguments = [[...(array) $arguments[0], 'hasPageAssets' => $kind !== 'shared'], 'page', [$extra->getKey()]];
        } elseif ($call[0] === 'removeSelectedAssets') {
            $editor->set('selectedRecords.main.0', [$x->asset_key]);
        }

        $editor->call($call[0], ...$arguments);
    }

    $editor->call('saveLayout')->assertHasNoErrors();
    expect(WidgetAsset::query()->whereKey($others->getKey())->exists())->toBeTrue();
    $others->delete();

    expect(savedRows())->toBe($expected)
        ->and(WidgetAsset::query()->with('asset')->get()->filter(fn (WidgetAsset $row): bool => $row->asset?->getAttribute('name') === 'x')->every(fn (WidgetAsset $row): bool => $row->meta === ['note' => 'Kept as it was']))->toBeTrue()
        ->and(json_encode($page->layout()->firstOrFail()->containers))->not->toContain('hidden_assets')->not->toContain('old_container');

    // Opening it again and saving changes nothing more.
    savedRowsEditor($page->refresh())->call('layoutUpdated')->call('saveLayout')->assertHasNoErrors();
    expect(savedRows())->toBe($expected);
})->with('layout operations');

it('gives every copy its items when an area is duplicated twice before saving', function (string $kind): void {
    ['page' => $page] = savedRowsFixture($kind);
    savedRowsEditor($page)->call('duplicateContainer', 'main')->call('duplicateContainer', 'main')->call('saveLayout');

    expect(array_values(array_filter(savedRows(), fn (string $row): bool => str_starts_with($row, 'x'))))
        ->toBe($kind === 'shared' ? ['x shared/1'] : ['x main/1', 'x section-3/1', 'x section-4/1']);
})->with(['own', 'shared', 'hidden']);

it('lets two widgets that hold the same item swap places', function (): void {
    ['page' => $page, 'x' => $x] = savedRowsFixture('own');
    WidgetAsset::query()->whereKeyNot($x->getKey())->update(['asset_id' => $x->asset_id]);

    savedRowsEditor($page)->call('moveWidgetDown', 'main', 0)->call('saveLayout')->assertHasNoErrors();

    expect(savedRows())->toBe(['x main/1', 'x main/2'])->and($x->refresh()->occurrence)->toBe(1)
        ->and(data_get($page->layout()->firstOrFail()->containers, 'main.widgets.*.occurrence'))->toBe([2, 1]);
});

it('never shows the content of an item the person may not see', function (): void {
    ['page' => $page] = savedRowsFixture('hidden');
    Section::query()->sole()->update(['name' => 'Kept from this person']);

    $editor = savedRowsEditor($page);
    $editor->assertDontSee('Kept from this person');
    $editor->call('duplicateWidget', 'main', 0)->assertDontSee('Kept from this person');
    $editor->call('undoLayoutMutation')->call('makeIndependentWidgetCopy', 'main', 0)->assertDontSee('Kept from this person');
    expect($editor->get('assets.main.0'))->toBe([]);
});

it("leaves an item the person may not see out of the widget's own form, and keeps it on save", function (): void {
    // Bug caught: the list of shared items named every section to someone without section access.
    ['page' => $page, 'x' => $x, 'extra' => $extra, 'widget' => $widget] = savedRowsFixture('hidden');
    $widget->update(['blueprint_id' => Blueprint::factory()->create(['type' => 'widget', 'admin' => ['configurator' => 'Assets']])->getKey()]);
    $x->forceFill(['container' => null, 'pageable_id' => null, 'pageable_type' => null])->save();
    $shown = WidgetAsset::factory()->widget($widget)->create(['asset_type' => $extra->getMorphClass(), 'asset_id' => $extra->getKey(), 'occurrence' => 1]);
    Section::query()->sole()->update(['name' => 'Kept from this person']);

    $editor = savedRowsEditor($page)->call('openInspectorWidget', 'main', 0);

    expect(array_keys((array) $editor->get('inspectorWidgetData.widgetAssets')))->toBe(['record-' . $shown->id]);
    $editor->assertDontSee('Kept from this person')->call('saveInspectorWidget')->assertHasNoErrors();
    expect($x->fresh())->not->toBeNull()->and($shown->fresh())->not->toBeNull();
});

it('keeps an item that went out of sight while the editor was open', function (): void {
    ['page' => $page, 'x' => $x] = savedRowsFixture('own');
    $editor = savedRowsEditor($page);
    $item = $x->asset;
    assert($item instanceof Page);
    $item->forceFill(['site_id' => Site::factory()->create()->id])->saveQuietly();

    $editor->call('moveWidgetToContainer', 'main', 0, 'aside')->call('saveLayout')->assertHasNoErrors();

    expect(savedRows())->toBe(['b main/2', 'x aside/1']);
});

it('leaves a shared item where every other page shows it', function (): void {
    // The target area already shows the widget, so the moved one takes a new position there.
    ['page' => $page, 'x' => $x] = savedRowsFixture('shared');
    $layout = $page->layout()->firstOrFail();
    $layout->update(['containers' => ['main' => ['widgets' => [['widget_key' => 'items', 'occurrence' => 1]]], 'aside' => ['widgets' => [['widget_key' => 'items', 'occurrence' => 1]]]]]);
    WidgetAsset::query()->whereKeyNot($x->getKey())->delete();

    savedRowsEditor($page)->call('moveWidgetToContainer', 'main', 0, 'aside')->call('saveLayout')->assertHasNoErrors();

    expect(savedRows())->toBe(['x aside/2', 'x shared/1']);
});

it('stores a shared item added in the second area that shows the widget', function (): void {
    // Bug caught: only the first area was written, and the save still said it had worked.
    ['page' => $page, 'x' => $x, 'extra' => $extra] = savedRowsFixture('shared');
    $layout = $page->layout()->firstOrFail();
    $layout->update(['containers' => ['main' => ['widgets' => [['widget_key' => 'items', 'occurrence' => 1]]], 'aside' => ['widgets' => [['widget_key' => 'items', 'occurrence' => 1]]]]]);
    WidgetAsset::query()->whereKeyNot($x->getKey())->delete();

    savedRowsEditor($page)
        ->call('addAssetsToWidget', ['containerKey' => 'aside', 'widgetIndex' => 0, 'hasPageAssets' => false], 'page', [$extra->getKey()])
        ->call('saveLayout', true)->assertHasNoErrors();

    expect(savedRows())->toBe(['n shared/1', 'x shared/1']);
});

it('stores only items that may be placed on this page, however they got into the editor', function (string $source): void {
    ['page' => $page] = savedRowsFixture('own');
    $before = savedRows();
    $item = Section::factory()->create([
        'name' => 'Not for here',
        'site_id' => $source === 'another site' ? Site::factory()->create()->id : $page->site_id,
        'workspace_id' => $source === 'another workspace' ? 7 : 0,
    ]);

    $editor = savedRowsEditor($page, seesSections: true);
    $assets = (array) $editor->get('assets');
    data_set($assets, 'main.0.1', ['asset_type' => $item->getMorphClass(), 'asset_id' => $item->getKey(), 'meta' => [], 'order' => 2, 'occurrence' => 1, 'pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass(), 'container' => 'main']);
    savedRowsRestoreDraft($editor, $page, ['assets' => $assets]);
    $editor->call('saveLayout', true);

    if ($source === 'here') {
        expect(savedRows())->toBe(['Not for here main/1', ...$before]);

        return;
    }

    $editor->assertNotified(trans_choice('capell-layout-builder::message.assets_not_added', 1));
    expect(savedRows())->toBe($before)->and($editor->get('assets.main.0'))->toHaveCount(1);
})->with(['here', 'another site', 'another workspace']);

it('does not let the browser write the state a save reads', function (string $property): void {
    ['page' => $page] = savedRowsFixture('own');
    $editor = savedRowsEditor($page);

    expect(fn (): Testable => $editor->set($property, []))->toThrow(CannotUpdateLockedPropertyException::class);
})->with(['containers', 'assets', 'originalAssets', 'removedAssetRows', 'layoutUndoSnapshots', 'layoutRedoSnapshots', 'savedBaselineSnapshot', 'layoutStateStoredServerSide']);

it('does not let a settings change swap which item is shown', function (): void {
    ['page' => $page, 'extra' => $extra] = savedRowsFixture('own');
    $before = savedRows();
    $editor = savedRowsEditor($page);

    $editor->call('updateWidgetAssetContentState', 'main', 0, 0, ['id' => null, 'asset_id' => $extra->getKey(), 'meta' => ['note' => 'Changed']])
        ->call('layoutUpdated')->call('saveLayout')->assertHasNoErrors();

    expect(savedRows())->toBe($before);
});

it('keeps notes of what was removed with changes that are restored later', function (): void {
    ['page' => $page, 'x' => $x] = savedRowsFixture('own');
    $editor = savedRowsEditor($page)->set('selectedRecords.main.0', [$x->asset_key])->call('removeSelectedAssets', 'main', 0);

    Livewire::test(LayoutBuilder::class, ['layoutId' => $page->layout_id, 'siteId' => $page->site_id, 'pageId' => $page->getKey(), 'pageClass' => Page::class])
        ->call('restoreUnsavedLayoutDraft')->call('saveLayout')->assertHasNoErrors();

    expect(savedRows())->toBe(['b main/2'])->and($editor->get('removedAssetRows'))->toBe([$x->id => true]);
});

/** @return array<int, string> what the widget at each place shows a visitor */
function savedRowsShownIn(Page $page): array
{
    $widget = Widget::query()->where('key', 'items')->sole();
    $shown = [];

    $layout = Layout::query()->whereKey($page->layout_id)->sole();

    foreach (is_array($layout->containers) ? $layout->containers : [] as $container => $area) {
        foreach (LayoutWidgetData::fromContainer(is_array($area) ? $area : []) as $placement) {
            $occurrence = LayoutWidgetData::occurrence($placement);
            $rows = WidgetAsset::query()->whereBelongsTo($widget)->where('occurrence', $occurrence)->whereHas('asset')->with('asset')->get();
            $own = $rows->where('pageable_id', $page->getKey())->where('container', $container);

            foreach ($own->isNotEmpty() ? $own : $rows->whereNull('pageable_id') as $row) {
                $name = $row->asset?->getAttribute('name');
                $shown[] = sprintf('%s in %s/%d', is_string($name) ? $name : '?', $container, $occurrence);
            }
        }
    }

    return $shown;
}

/** Leaves the second widget with nothing of its own, so it would show whatever is stored at the position it takes. */
function savedRowsEmptySecondWidget(WidgetAsset $x, bool $shared): void
{
    WidgetAsset::query()->whereKeyNot($x->getKey())->delete();

    if ($shared) {
        $x->forceFill(['container' => null, 'pageable_id' => null, 'pageable_type' => null])->save();
    }
}

it('never shows an item left behind in the widget that takes its place', function (bool $shared, array $calls): void {
    // Bug caught: the next widget took the removed one's position and showed its hidden item to every visitor.
    ['page' => $page, 'x' => $x] = savedRowsFixture('hidden');
    savedRowsEmptySecondWidget($x, $shared);
    $editor = savedRowsEditor($page);

    foreach ($calls as $call) {
        assert(is_array($call) && is_string($call[0]));
        $editor->call(...$call);
    }

    $editor->call('saveLayout')->assertHasNoErrors();

    expect(savedRowsShownIn($page))->toBe([])->and($x->fresh())->not->toBeNull();
})->with(['its own item' => false, 'a shared item' => true])->with([
    'widget removed' => [[['removeWidget', 'main', 0]]],
    'widget removed, saved, and the other one moved' => [[['removeWidget', 'main', 0], ['saveLayout'], ['moveWidgetToContainer', 'main', 0, 'aside']]],
]);

it('keeps a hidden item with its widget when an empty one takes its position', function (bool $shared): void {
    ['page' => $page, 'x' => $x] = savedRowsFixture('hidden');
    savedRowsEmptySecondWidget($x, $shared);

    savedRowsEditor($page)->call('moveWidgetDown', 'main', 0)->call('saveLayout')->assertHasNoErrors();

    expect(savedRowsShownIn($page))->toBe(['x in main/1']);
})->with(['its own item' => false, 'a shared item' => true]);

it('does not hand a hidden item left behind to a widget that is added later', function (bool $sameVisit): void {
    ['page' => $page, 'x' => $x, 'widget' => $widget] = savedRowsFixture('hidden');
    $editor = savedRowsEditor($page)->call('removeWidget', 'main', 1)->call('removeWidget', 'main', 0);

    if (! $sameVisit) {
        $editor->call('saveLayout')->assertHasNoErrors();
        $editor = savedRowsEditor($page->refresh());
    }

    $editor->call('addWidgetsToContainer', 'main', [$widget->getKey()])->call('saveLayout')->assertHasNoErrors();

    expect(savedRowsShownIn($page))->toBe([])->and(savedRows())->toBe(['b main/put aside', 'x main/put aside'])->and($x->fresh())->not->toBeNull();
})->with(['before saving' => true, 'after saving' => false]);

it('clears an old leftover off a position before a widget takes it', function (): void {
    // Rows like this are already stored: earlier saves left them where the removed widget was.
    ['page' => $page, 'x' => $x] = savedRowsFixture('hidden');
    $x->forceFill(['occurrence' => 3])->save();

    savedRowsEditor($page)->call('duplicateWidget', 'main', 1)->call('saveLayout')->assertHasNoErrors();

    expect(savedRows())->toBe(['b main/2', 'b main/3', 'x main/put aside']);
});

it('does not bring a restored section back in another widget', function (): void {
    ['page' => $page, 'x' => $x] = savedRowsFixture('hidden');
    $section = Section::query()->sole();
    $section->delete();

    savedRowsEditor($page, seesSections: true)->call('removeWidget', 'main', 0)->call('saveLayout')->assertHasNoErrors();
    $section->restore();

    expect(savedRowsShownIn($page))->toBe(['b in main/2'])->and($x->fresh())->not->toBeNull();
});

it('keeps a shared item in place while another layout shows its widget', function (array $call, array $expected): void {
    // Bug caught: without the look at other layouts, this page's change took the item off all of them.
    ['page' => $page, 'x' => $x] = savedRowsFixture('shared');
    Layout::factory()->create(['site_id' => $page->site_id, 'containers' => ['main' => ['widgets' => [['widget_key' => 'items', 'occurrence' => 1]]]]]);

    savedRowsEditor($page)->call(...$call)->call('saveLayout')->assertHasNoErrors();

    expect(savedRows())->toBe($expected)->and($x->refresh()->occurrence)->toBe(1);
})->with([
    'widget removed' => [['removeWidget', 'main', 0], ['b main/2', 'x shared/1']],
    'widget moved down' => [['moveWidgetDown', 'main', 0], ['b main/2', 'x shared/1']],
]);

it('never lets a shared item slide into another widget', function (string $item, string $method): void {
    // Bug caught: the second widget took the first one's number, and visitors saw the first one's shared item in it.
    ['page' => $page, 'x' => $x] = savedRowsFixture('hidden');
    savedRowsEmptySecondWidget($x, shared: true);
    Layout::factory()->create(['site_id' => $page->site_id, 'containers' => ['main' => ['widgets' => [['widget_key' => 'items', 'occurrence' => 1]]]]]);
    $section = Section::query()->sole();

    if ($item === 'deleted, then restored') {
        $section->delete();
    }

    savedRowsEditor($page, seesSections: $item !== 'hidden')->call($method, 'main', 0)->call('saveLayout')->assertHasNoErrors();
    $section->restore();

    expect(savedRowsShownIn($page->refresh()))->toBe($method === 'removeWidget' ? [] : ['x in main/1'])
        ->and(savedRows())->toBe(['x shared/1']);
})->with(['visible', 'hidden', 'deleted, then restored'])->with(['removeWidget', 'moveWidgetDown']);

it('gives an empty widget an empty place, whether it is added, repeated or moved there', function (string $way, bool $seesSections): void {
    // Bug caught: a move or a repeat was refused because of a layout that did not exist, and adding showed the item.
    ['page' => $page, 'x' => $x, 'widget' => $widget] = savedRowsFixture('hidden');
    WidgetAsset::query()->whereKeyNot($x->getKey())->delete();
    $x->forceFill(['occurrence' => 3, 'container' => null, 'pageable_id' => null, 'pageable_type' => null])->save();
    $page->layout()->firstOrFail()->update(['containers' => [
        'main' => ['widgets' => [['widget_key' => 'items', 'occurrence' => 1], ['widget_key' => 'items', 'occurrence' => 2]]],
        'aside' => ['widgets' => [['widget_key' => 'items', 'occurrence' => 2]]],
    ]]);

    savedRowsEditor($page, $seesSections)->call(...match ($way) {
        'added' => ['addWidgetsToContainer', 'main', [$widget->getKey()]],
        'repeated' => ['duplicateWidget', 'main', 0],
        default => ['moveWidgetToContainer', 'aside', 0, 'main'],
    })->call('saveLayout')->assertHasNoErrors();

    expect(savedRowsShownIn($page->refresh()))->toBe([])->and(savedRows())->toBe(['x shared/3']);
})->with(['added', 'repeated', 'moved'])->with(['sees the item' => true, 'does not see it' => false]);

it('puts the first widget of its kind where it shows nothing the person cannot see', function (): void {
    ['page' => $page, 'x' => $x, 'widget' => $widget] = savedRowsFixture('hidden');
    savedRowsEmptySecondWidget($x, shared: true);
    $page->layout()->firstOrFail()->update(['containers' => ['main' => ['widgets' => []]]]);

    savedRowsEditor($page)->call('addWidgetsToContainer', 'main', [$widget->getKey()])->call('saveLayout')->assertHasNoErrors();
    expect(savedRowsShownIn($page->refresh()))->toBe([]);

    $page->layout()->firstOrFail()->update(['containers' => ['main' => ['widgets' => []]]]);
    savedRowsEditor($page, seesSections: true)->call('addWidgetsToContainer', 'main', [$widget->getKey()])->call('saveLayout')->assertHasNoErrors();
    expect(savedRowsShownIn($page->refresh()))->toBe(['x in main/1']);
});

it('gives an item back to its widget without showing it to someone who may not see it', function (string $kind, bool $sameVisit): void {
    // Visitors get back what they saw; the person editing still does not learn that it is there.
    ['page' => $page, 'x' => $x, 'widget' => $widget] = savedRowsFixture($kind);
    $before = savedRows();
    $editor = savedRowsEditor($page)->call('removeWidget', 'main', 0);

    if (! $sameVisit) {
        $editor->call('saveLayout')->assertHasNoErrors();
        $editor = savedRowsEditor($page->refresh());
    }

    $editor->call('addWidgetsToContainer', 'main', [$widget->getKey()]);
    expect(array_column((array) $editor->get('assets.main.1'), 'id'))->toBe($kind === 'own' ? [$x->id] : []);
    $editor->call('saveLayout')->assertHasNoErrors();

    expect(savedRows())->toBe($before)->and(savedRowsShownIn($page->refresh()))->toBe(['b in main/2', 'x in main/1']);
})->with(['own', 'hidden'])->with(['before saving' => true, 'after saving' => false]);

it('does not count an item kept aside as used', function (): void {
    ['page' => $page] = savedRowsFixture('hidden');
    $section = Section::query()->sole();
    savedRowsEditor($page)->call('removeWidget', 'main', 0)->call('saveLayout')->assertHasNoErrors();
    expect(savedRows())->toContain('x main/put aside');

    savedRowsEditor($page->refresh(), seesSections: true);
    expect(BuildSectionUsageSummaryAction::run($section)->widgetCount)->toBe(0);
});

// Outcome: a page is never offered as an item of itself
it('does not offer a page as an item of itself', function (): void {
    ['page' => $page, 'extra' => $extra] = savedRowsFixture('own');
    $editor = savedRowsEditor($page)->instance();
    assert($editor instanceof LayoutBuilder);
    $get = Mockery::mock(Get::class);
    $get->shouldReceive('__invoke')->with('asset_type')->andReturn('page');

    $offered = new ReflectionMethod(AssetsRepeater::class, 'modifyAssetQuery')->invoke(null, Page::query(), $get, $editor);
    assert($offered instanceof Builder);

    expect($offered->pluck('id')->all())->toContain($extra->getKey())->not->toContain($page->getKey());
});

it('puts a new item after the last one, seen or not, when the places have a gap', function (string $kind): void {
    ['page' => $page, 'x' => $x, 'extra' => $extra] = savedRowsFixture($kind);
    $x->forceFill(['order' => 5])->save();

    savedRowsEditor($page)
        ->call('addAssetsToWidget', ['containerKey' => 'main', 'widgetIndex' => 0, 'hasPageAssets' => true], 'page', [$extra->getKey()])
        ->call('saveLayout')->assertHasNoErrors();

    expect(WidgetAsset::query()->where('asset_type', $extra->getMorphClass())->where('asset_id', $extra->getKey())->sole()->order)->toBe(6)
        ->and($x->refresh()->order)->toBe(5);
})->with(['own', 'hidden']);
