<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\Model;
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

/** @param list<array{widget_key: string, occurrence: int}> $widgets */
function widgetSiteAccessPage(Site $site, array $widgets): Page
{
    $layout = Layout::factory()->site($site)->create(['containers' => ['main' => ['widgets' => $widgets]]]);

    return Page::factory()->create(['site_id' => $site->getKey(), 'layout_id' => $layout->getKey()]);
}

function widgetSiteAccessWidget(string $key): Widget
{
    $widget = Widget::factory()->create(['key' => $key, 'name' => 'Original name']);
    Translation::factory()->translatable($widget)->create(['title' => 'Original title']);

    return $widget;
}

/** Signs in an editor of one site who may publish its pages, and opens the builder on that site's page, or on the page's layout by itself. */
function widgetSiteAccessBuilder(Page $page, bool $onPage = true): Testable
{
    $permissions = Utils::getConfig()->permissions;
    $names = array_map(
        static fn (array $grant): string => FilamentShield::defaultPermissionKeyBuilder(affix: $grant[0], separator: $permissions->separator, subject: $grant[1], case: $permissions->case),
        [['view', 'Page'], ['update', 'Page'], ['publish', 'Page'], ['update', 'Layout']],
    );

    foreach ($names as $name) {
        Permission::findOrCreate($name);
    }

    $site = Site::query()->findOrFail($page->site_id);
    $role = Role::findOrCreate('widget-site-access-editor');
    $role->syncPermissions($names);

    $editor = test()->createUser();
    throw_unless($editor instanceof User, RuntimeException::class, 'Expected the fixture user.');
    $editor->assignRoleForSite($site, $role->name);
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);

    test()->actingAs($editor);

    return Livewire::test(LayoutBuilder::class, [
        'layoutId' => $page->layout_id,
        'siteId' => $site->getKey(),
        ...($onPage ? ['pageId' => $page->getKey(), 'pageClass' => Page::class] : []),
    ]);
}

it('lets a site editor change a widget that only their own site uses', function (): void {
    // Bug caught: the guard for other sites' widgets also locks editors out of their own.
    $widget = widgetSiteAccessWidget('own-banner');
    $page = widgetSiteAccessPage(Site::factory()->create(), [['widget_key' => 'own-banner', 'occurrence' => 1]]);

    widgetSiteAccessBuilder($page)
        ->mountAction('editWidget', ['containerKey' => 'main', 'widgetIndex' => 0])
        ->set('mountedActions.0.data.name', 'New name')
        ->callMountedAction()
        ->assertHasNoErrors();

    expect($widget->refresh()->name)->toBe('New name');
});

it('does not let a site editor change a widget another site uses', function (string $route): void {
    // Bug caught: widgets are shared rows, so layout access on one site rewrote what another site's visitors see.
    $widget = widgetSiteAccessWidget('other-banner');
    widgetSiteAccessPage(Site::factory()->create(), [['widget_key' => 'other-banner', 'occurrence' => 1]]);
    $page = widgetSiteAccessPage(Site::factory()->create(), $route === 'picker' ? [] : [['widget_key' => 'other-banner', 'occurrence' => 1]]);

    $builder = widgetSiteAccessBuilder($page);

    if ($route === 'picker') {
        $builder->call('addWidgetsToContainer', 'main', [$widget->getKey()]);
    }

    try {
        $builder->mountAction('editWidget', ['containerKey' => 'main', 'widgetIndex' => 0]);
        $translation = array_key_first((array) $builder->get('mountedActions.0.data.translations'));
        expect($translation)->not->toBeNull();

        $builder
            ->set('mountedActions.0.data.name', 'Changed from another site')
            ->set('mountedActions.0.data.translations.' . $translation . '.title', 'Changed title')
            ->callMountedAction();
    } finally {
        expect(data_get($widget->refresh(), 'meta.actions'))->toBeEmpty()
            ->and($widget->translations()->value('title'))->toBe('Original title');
    }
})->with(['already placed', 'picker']);

/** @return array{WidgetAsset, Page} a shared asset of a widget on another site's page, and the editor's own page using that widget */
function widgetSiteAccessSharedAsset(): array
{
    $widget = widgetSiteAccessWidget('other-banner');
    widgetSiteAccessPage(Site::factory()->create(), [['widget_key' => 'other-banner', 'occurrence' => 1]]);
    $site = Site::factory()->create();
    $asset = WidgetAsset::factory()->widget($widget)->create([
        'asset_id' => Page::factory()->create(['site_id' => $site->getKey()])->getKey(),
        'asset_type' => (new Page)->getMorphClass(),
        'occurrence' => 1,
        'container' => null,
        'pageable_id' => null,
        'pageable_type' => null,
        'meta' => ['note' => 'Original note'],
    ]);

    return [$asset, widgetSiteAccessPage($site, [['widget_key' => 'other-banner', 'occurrence' => 1]])];
}

it('does not let a layout save change the shared assets of a widget another site uses', function (bool $onPage): void {
    // Bug caught: the widget form is guarded but Save layout still writes the widget's shared asset rows.
    [$asset, $page] = widgetSiteAccessSharedAsset();

    $builder = widgetSiteAccessBuilder($page, $onPage);
    expect($builder->get('assets.main.0.0.id'))->toBe($asset->getKey());

    $added = Page::factory()->create(['site_id' => $page->site_id]);

    // The builder re-renders the unsaved row in the same request, which lazy loads its asset.
    Model::preventLazyLoading(false);

    // One request for both calls: every new request rebuilds the unsaved assets from the database.
    $builder->update(calls: [
        ['method' => 'addAssetsToWidget', 'params' => [['containerKey' => 'main', 'widgetIndex' => 0, 'hasPageAssets' => false], (new Page)->getMorphClass(), [$added->getKey()]], 'path' => ''],
        ['method' => 'saveLayout', 'params' => [], 'path' => ''],
    ]);

    expect(WidgetAsset::query()->whereNull(['pageable_type', 'pageable_id'])->pluck('id')->all())
        ->toBe([$asset->getKey()]);
})->with(['from a page' => [true], 'from the layout itself' => [false]]);

it("lets a site editor take another site's widget off their own page without deleting its shared assets", function (): void {
    // Bug caught: saving a page without the widget deletes the asset rows the other site still shows.
    [$asset, $page] = widgetSiteAccessSharedAsset();

    widgetSiteAccessBuilder($page)
        ->call('removeWidget', 'main', 0)
        ->call('saveLayout')
        ->assertHasNoErrors();

    expect(WidgetAsset::query()->whereKey($asset->getKey())->exists())->toBeTrue()
        ->and(data_get($page->layout()->firstOrFail()->containers, 'main.widgets'))->toBe([]);
});

it("lets a site editor save their own page while it shows another site's widget", function (): void {
    // Bug caught: Save writes unchanged shared rows back, so a guard on any shared write would block every save.
    [$asset, $page] = widgetSiteAccessSharedAsset();

    $own = widgetSiteAccessWidget('own-text');
    Model::preventLazyLoading(false);

    widgetSiteAccessBuilder($page)
        ->update(calls: [
            ['method' => 'addWidgetsToContainer', 'params' => ['main', [$own->getKey()]], 'path' => ''],
            ['method' => 'saveLayout', 'params' => [], 'path' => ''],
        ])
        ->assertHasNoErrors();

    expect($asset->refresh()->meta)->toBe(['note' => 'Original note'])
        ->and(array_column((array) data_get($page->layout()->firstOrFail()->containers, 'main.widgets'), 'widget_key'))->toBe(['other-banner', 'own-text']);
});

it('does not delete a row named only by client-held undo state', function (): void {
    // Bug caught: the delete trusted an id from an undo snapshot and authorised a different widget.
    [$asset] = widgetSiteAccessSharedAsset();
    widgetSiteAccessWidget('own-text');
    $page = widgetSiteAccessPage(Site::factory()->create(), [['widget_key' => 'own-text', 'occurrence' => 1]]);
    Model::preventLazyLoading(false);

    $containers = ['main' => ['widgets' => [['widget_key' => 'own-text', 'occurrence' => 1]]]];

    $builder = widgetSiteAccessBuilder($page);

    expect(fn (): Testable => $builder
        ->update(calls: [
            ['method' => 'undoLayoutMutation', 'params' => [], 'path' => ''],
            ['method' => 'saveLayout', 'params' => [], 'path' => ''],
        ], updates: ['layoutUndoSnapshots' => [[
            'containers' => $containers,
            'assets' => ['main' => [[]]],
            'originalAssets' => ['main' => [[[
                'id' => $asset->getKey(),
                'asset_type' => 'page',
                'asset_id' => 999999,
                'occurrence' => 1,
                'original_container_key' => 'main',
                'original_widget_id' => 999999,
                'pageable_id' => null,
                'pageable_type' => null,
            ]]]],
        ]]]))->toThrow(CannotUpdateLockedPropertyException::class);

    expect(WidgetAsset::query()->whereKey($asset->getKey())->exists())->toBeTrue();
});

it("lets a site editor save when another site's shared asset has no meta", function (): void {
    // Bug caught: null meta written back as an empty array looks like an edit and refuses the whole save.
    [$asset, $page] = widgetSiteAccessSharedAsset();
    WidgetAsset::query()->whereKey($asset->getKey())->update(['meta' => null]);
    $own = widgetSiteAccessWidget('own-text');
    Model::preventLazyLoading(false);

    widgetSiteAccessBuilder($page)
        ->update(calls: [
            ['method' => 'addWidgetsToContainer', 'params' => ['main', [$own->getKey()]], 'path' => ''],
            ['method' => 'saveLayout', 'params' => [], 'path' => ''],
        ])
        ->assertHasNoErrors();

    expect(array_column((array) data_get($page->layout()->firstOrFail()->containers, 'main.widgets'), 'widget_key'))->toBe(['other-banner', 'own-text']);
});

it("does not let a site editor edit the content behind another site's shared asset through a page copy", function (): void {
    // Bug caught: a page copy points at the same content record, so editing the copy rewrote the other site.
    [$asset, $page] = widgetSiteAccessSharedAsset();
    $copy = $asset->replicate();
    $copy->forceFill(['container' => 'main', 'pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass()])->save();
    $content = Page::query()->findOrFail($asset->asset_id);
    Translation::factory()->translatable($content)->create(['title' => 'Original title']);
    $name = $content->name;

    try {
        widgetSiteAccessBuilder($page)
            ->mountAction('editWidgetAsset', ['containerKey' => 'main', 'widgetIndex' => 0, 'index' => 0, 'type' => 'page'])
            ->set('mountedActions.0.data.asset.name', 'Changed from another site')
            ->set('mountedActions.0.data.meta', ['note' => 'Changed from another site'])
            ->callMountedAction();
    } finally {
        expect($content->refresh()->name)->toBe($name)
            ->and($copy->refresh()->meta)->toBe(['note' => 'Original note']);
    }
});

it('does not let a site editor change a widget another site uses from the inspector', function (): void {
    // Bug caught: the inspector reads the form state, which saves translations, before the shared save path.
    $widget = widgetSiteAccessWidget('other-banner');
    $page = widgetSiteAccessPage(Site::factory()->create(), [['widget_key' => 'other-banner', 'occurrence' => 1]]);

    $builder = widgetSiteAccessBuilder($page)->call('openInspectorWidget', 'main', 0);
    $translation = array_key_first((array) $builder->get('inspectorWidgetData.translations'));
    expect($translation)->not->toBeNull();

    // Another site starts to use it while the panel is open. Opened after that, it would not show the settings at all.
    // Somebody else publishes that page: this editor may not.
    $editor = auth()->user();
    throw_unless($editor instanceof User, RuntimeException::class, 'Expected the fixture user.');
    auth()->logout();
    widgetSiteAccessPage(Site::factory()->create(), [['widget_key' => 'other-banner', 'occurrence' => 1]]);
    test()->actingAs($editor);

    try {
        $builder
            ->set('inspectorWidgetData.meta.actions', ['new' => ['label' => 'Book', 'type' => 'link', 'url' => 'https://example.com/book']])
            ->set('inspectorWidgetData.translations.' . $translation . '.title', 'Changed title')
            ->call('saveInspectorWidget');
    } finally {
        expect($widget->refresh()->name)->toBe('Original name')
            ->and($widget->translations()->value('title'))->toBe('Original title');
    }
});

it('does not let a site editor type a heading onto a widget another site uses', function (): void {
    // Bug caught: the canvas heading save writes the widget's translation without passing the widget form.
    $widget = widgetSiteAccessWidget('other-banner');
    widgetSiteAccessPage(Site::factory()->create(), [['widget_key' => 'other-banner', 'occurrence' => 1]]);
    $page = widgetSiteAccessPage(Site::factory()->create(), [['widget_key' => 'other-banner', 'occurrence' => 1]]);

    try {
        widgetSiteAccessBuilder($page)->call('saveCanvasWidgetHeading', 'main', 0, $widget->id, 'Changed title');
    } finally {
        expect($widget->translations()->value('title'))->toBe('Original title');
    }
});
