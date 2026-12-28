<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\EditWidget;
use Capell\LayoutBuilder\Filament\Resources\Widgets\RelationManagers\WidgetAssetsRelationManager;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Tables\WidgetAssetsTable;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Illuminate\Validation\ValidationException;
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

/** @return array{page: Page, widget: Widget, row: WidgetAsset} a page with one Assets widget that holds "Kept" for every page */
function widgetFormItemsFixture(): array
{
    $site = Site::factory()->create();
    $blueprint = Blueprint::factory()->create(['type' => 'widget', 'admin' => ['configurator' => 'Assets', 'asset_types' => ['page', 'section']]]);
    $widget = Widget::factory()->create(['key' => 'items', 'blueprint_id' => $blueprint->getKey()]);
    Translation::factory()->translatable($widget)->create(['title' => 'Items', 'language_id' => $site->language_id]);
    $layout = Layout::factory()->site($site)->create(['containers' => ['main' => ['widgets' => [['widget_key' => 'items', 'occurrence' => 1]]]]]);
    $page = Page::factory()->create(['site_id' => $site->getKey(), 'layout_id' => $layout->getKey()]);
    $kept = Page::factory()->create(['site_id' => $site->getKey(), 'layout_id' => $layout->getKey(), 'name' => 'Kept']);
    $row = WidgetAsset::factory()->widget($widget)->create([
        'asset_type' => $kept->getMorphClass(), 'asset_id' => $kept->getKey(), 'workspace_id' => 0, 'occurrence' => 1, 'order' => 1,
        'container' => null, 'pageable_id' => null, 'pageable_type' => null,
    ]);

    return ['page' => $page, 'widget' => $widget, 'row' => $row];
}

function widgetFormItemsSignIn(Page $page, bool $seesSections): void
{
    if ($seesSections) {
        test()->actingAsAdmin();

        return;
    }

    $permissions = Utils::getConfig()->permissions;
    $names = array_map(
        static fn (array $grant): string => FilamentShield::defaultPermissionKeyBuilder(affix: $grant[0], separator: $permissions->separator, subject: $grant[1], case: $permissions->case),
        [['view', 'Page'], ['viewAny', 'Page'], ['update', 'Page'], ['publish', 'Page'], ['update', 'Layout'], ['view', 'Widget'], ['viewAny', 'Widget'], ['update', 'Widget']],
    );
    array_map(Permission::findOrCreate(...), $names);
    Role::findOrCreate('widget-form-items-editor')->syncPermissions($names);
    $site = Site::query()->findOrFail($page->site_id);
    $editor = test()->createUser();
    throw_unless($editor instanceof User, RuntimeException::class, 'Expected the fixture user.');
    $editor->assignRoleForSite($site, 'widget-form-items-editor');
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);
    test()->actingAs($editor);
}

/** Sends the item in the widget's form, the way the named screen would. */
function widgetFormItemsSend(string $screen, Page $page, Widget $widget, string $rowKey, Section $section): Testable
{
    $item = ['asset_type' => $section->getMorphClass(), 'asset_id' => $section->getKey()];

    if ($screen === 'widget screen') {
        return Livewire::test(EditWidget::class, ['record' => $widget->getRouteKey()])
            ->set('data.widgetAssets.' . $rowKey, $item)
            ->call('save');
    }

    $builder = Livewire::test(LayoutBuilder::class, ['layoutId' => $page->layout_id, 'siteId' => $page->site_id, 'pageId' => $page->getKey(), 'pageClass' => Page::class]);

    return $screen === 'panel'
        ? $builder->call('openInspectorWidget', 'main', 0)
            ->set('inspectorWidgetData.widgetAssets.' . $rowKey, $item)
            ->call('saveInspectorWidget')
        : $builder->mountAction('editWidget', ['containerKey' => 'main', 'widgetIndex' => 0])
            ->set('mountedActions.0.data.widgetAssets.' . $rowKey, $item)
            ->callMountedAction();
}

/** @return array<int, string> */
function widgetFormItemsStored(): array
{
    return WidgetAsset::query()->orderBy('order')->orderBy('id')->with('asset')->get()
        ->map(static fn (WidgetAsset $row): string => is_string($name = $row->asset?->getAttribute('name')) ? $name : '?')->values()->all();
}

it('stores only items this page may show, whichever form names them', function (string $screen, string $source, string $as): void {
    // Bug caught: the form took any id the browser sent, and visitors then saw another site's or a draft section.
    ['page' => $page, 'widget' => $widget, 'row' => $row] = widgetFormItemsFixture();
    $section = Section::factory()->create([
        'name' => 'Sent',
        'site_id' => $source === 'another site' ? Site::factory()->create()->id : $page->site_id,
        'workspace_id' => $source === 'another workspace' ? 7 : 0,
    ]);
    widgetFormItemsSignIn($page, seesSections: $source !== 'not viewable');

    $form = widgetFormItemsSend($screen, $page, $widget, $as === 'a new item' ? 'sent' : 'record-' . $row->id, $section);

    if ($source === 'here') {
        $form->assertHasNoErrors();
        expect(widgetFormItemsStored())->toBe($as === 'a new item' ? ['Kept', 'Sent'] : ['Sent']);

        return;
    }

    expect($form->errors()->all())->toContain(__('capell-layout-builder::message.item_cannot_be_used'))
        ->and(widgetFormItemsStored())->toBe(['Kept']);
})->with(['panel', 'slide-over'])->with(['here', 'another site', 'another workspace', 'not viewable'])->with(['a new item', 'a stored item changed']);

it('stores only live items the person may see from the widget screen', function (string $source): void {
    ['page' => $page, 'widget' => $widget] = widgetFormItemsFixture();
    $section = Section::factory()->create(['name' => 'Sent', 'site_id' => $page->site_id, 'workspace_id' => $source === 'another workspace' ? 7 : 0]);
    widgetFormItemsSignIn($page, seesSections: $source !== 'not viewable');

    $form = widgetFormItemsSend('widget screen', $page, $widget, 'sent', $section);

    expect($form->errors()->all())->toContain(__('capell-layout-builder::message.item_cannot_be_used'))
        ->and(widgetFormItemsStored())->toBe(['Kept']);
})->with(['another workspace', 'not viewable']);

it('does not let the browser claim a stored item the person cannot see', function (): void {
    // A hidden item's row is not in the form, so naming it must not count as "unchanged".
    ['page' => $page, 'widget' => $widget, 'row' => $row] = widgetFormItemsFixture();
    $section = Section::factory()->create(['name' => 'Hidden', 'site_id' => $page->site_id]);
    $row->forceFill(['asset_type' => $section->getMorphClass(), 'asset_id' => $section->getKey()])->saveQuietly();
    widgetFormItemsSignIn($page, seesSections: false);

    $form = widgetFormItemsSend('panel', $page, $widget, 'record-' . $row->id, $section);

    expect($form->errors()->all())->toContain(__('capell-layout-builder::message.item_cannot_be_used'))
        ->and(widgetFormItemsStored())->toBe(['Hidden']);
});

it('still saves a widget whose stored item could no longer be chosen', function (): void {
    ['page' => $page, 'row' => $row] = widgetFormItemsFixture();
    $row->asset?->forceFill(['site_id' => Site::factory()->create()->id])->saveQuietly();
    widgetFormItemsSignIn($page, seesSections: true);

    Livewire::test(LayoutBuilder::class, ['layoutId' => $page->layout_id, 'siteId' => $page->site_id, 'pageId' => $page->getKey(), 'pageClass' => Page::class])
        ->call('openInspectorWidget', 'main', 0)
        ->set('inspectorWidgetData.name', 'Renamed')
        ->call('saveInspectorWidget')
        ->assertHasNoErrors();

    expect(widgetFormItemsStored())->toBe(['Kept'])
        ->and(Widget::query()->where('key', 'items')->value('name'))->toBe('Renamed');
});

it('adds only live items the person may see to the list under a widget', function (string $source): void {
    ['page' => $page, 'widget' => $widget] = widgetFormItemsFixture();
    $section = Section::factory()->create(['name' => 'Sent', 'site_id' => $page->site_id, 'workspace_id' => $source === 'another workspace' ? 7 : 0]);
    widgetFormItemsSignIn($page, seesSections: $source !== 'not viewable');

    $manager = new WidgetAssetsRelationManager;
    $manager->ownerRecord = $widget;
    $create = new ReflectionMethod(WidgetAssetsTable::class, 'createResourcesAction')->invoke(null);
    throw_unless($create instanceof Action, RuntimeException::class, 'Expected the add button.');
    $using = new ReflectionProperty($create, 'using')->getValue($create);
    throw_unless($using instanceof Closure, RuntimeException::class, 'Expected what the add button does.');
    $add = static fn (): mixed => $using(['asset_type' => 'section', 'asset_id' => [$section->getKey()]], $manager);

    if ($source === 'here') {
        $add();
        expect(widgetFormItemsStored())->toContain('Sent');

        return;
    }

    expect($add)->toThrow(ValidationException::class)
        ->and(widgetFormItemsStored())->toBe(['Kept']);
})->with(['here', 'another workspace', 'not viewable']);
