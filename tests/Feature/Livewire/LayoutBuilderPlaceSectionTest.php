<?php

declare(strict_types=1);

use Capell\ContentSections\Models\Section;
use Capell\Core\Enums\LayoutEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Creator\LayoutCreator;
use Capell\LayoutBuilder\Actions\CreateHeroWidgetAction;
use Capell\LayoutBuilder\Filament\Components\Forms\AssetsRepeater;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Assets\PlaceableAssetScope;
use Capell\LayoutBuilder\Support\Creator\TypeCreator;
use Capell\LayoutBuilder\Support\Creator\WidgetCreator;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftPart;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Capell\LayoutBuilder\Tests\Support\PutsEditorDraftLive;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Filament\Forms\Components\TableSelect;
use Filament\Forms\Components\TableSelect\Livewire\TableSelectLivewireComponent;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\get;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class, TestingFrontend::class);

beforeEach(function (): void {
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
    test()->actingAsAdmin();
    // Publishing Studio keeps a new section as a draft of its own; these are the sites without it.
    $core = Mockery::mock(CapellCore::getFacadeRoot());
    $core->shouldReceive('isPackageAvailable')->with('capell-app/publishing-studio')->andReturnFalse();
    $core->shouldReceive('isPackageAvailable')->passthru();
    CapellCore::swap($core);
});

/** @return array{site: Site, language: Language, layout: Layout, page: Page, other: Page} */
function placeSectionFixture(): array
{
    $language = Language::factory()->english()->create();
    $site = Site::factory()->language($language)->withTranslations(
        [$language],
        siteDomainData: ['domain' => 'localhost', 'path' => null],
    )->create();
    resolve(WidgetCreator::class)->assetsWidget();
    $layout = resolve(LayoutCreator::class)->create(LayoutEnum::Default);
    $layout->forceFill(['site_id' => $site->getKey(), 'default' => false, 'containers' => [
        'main' => ['widgets' => [['widget_key' => 'assets', 'occurrence' => 1]]],
        'aside' => ['widgets' => []],
    ]])->save();
    $make = static fn (string $title, string $slug): Page => Page::factory()->site($site)->layout($layout)->withTranslations(
        [$language],
        data: ['title' => $title],
        slug: $slug,
    )->create(['visible_from' => now()->subDay(), 'visible_until' => null]);

    return ['site' => $site, 'language' => $language, 'layout' => $layout->refresh(), 'page' => $make('First page', 'first'), 'other' => $make('Second page', 'second')];
}

function placeSectionEditor(Page $page): Testable
{
    return Livewire::test(LayoutBuilder::class, [
        'siteId' => $page->site_id,
        'layoutId' => $page->layout_id,
        'pageId' => $page->getKey(),
        'pageClass' => Page::class,
        'fullScreen' => true,
    ]);
}

function placeSectionComponent(Testable $editor): LayoutBuilder
{
    $component = $editor->instance();
    assert($component instanceof LayoutBuilder);

    return $component;
}

function placeSectionPublicWords(Page $page): string
{
    auth()->logout();
    $url = PageUrl::query()->where('pageable_id', $page->getKey())->where('pageable_type', $page->getMorphClass())->firstOrFail();

    return (string) get($url->fullUrl() . '?without_html_cache=1')->assertOk()->getContent();
}

function placeSectionCreate(Testable $editor, string $title, string $words): Testable
{
    $editor->mountAction('addAsset', ['containerKey' => 'main', 'widgetIndex' => 0, 'type' => 'section']);
    $translation = array_key_first((array) $editor->get('mountedActions.0.data.asset.translations'));

    return $editor
        ->set('mountedActions.0.data.asset.name', $title)
        ->set('mountedActions.0.data.asset.translations.' . $translation . '.title', $title)
        ->set('mountedActions.0.data.asset.translations.' . $translation . '.content', '<p>' . $words . '</p>')
        ->callMountedAction()
        ->assertHasNoErrors();
}

it('keeps the words of a content blocks section added in the window that adds a section to a widget', function (): void {
    ['page' => $page] = placeSectionFixture();
    (new TypeCreator)->createBuilderContentType();
    $builder = Blueprint::query()->where('type', 'section')->where('key', 'builder')->sole();

    $editor = placeSectionEditor($page);
    $editor->mountAction('addAsset', ['containerKey' => 'main', 'widgetIndex' => 0, 'type' => 'section']);

    $translation = array_key_first((array) $editor->get('mountedActions.0.data.asset.translations'));

    $editor
        ->set('mountedActions.0.data.asset.name', 'Fish')
        ->set('mountedActions.0.data.asset.translations.' . $translation . '.title', 'Fish')
        ->set('mountedActions.0.data.asset.translations.' . $translation . '.content', '<p>Fresh fish</p>')
        ->set('mountedActions.0.data.asset.blueprint_id', $builder->getKey())
        ->assertHasNoErrors()
        ->callMountedAction()
        ->assertHasNoErrors();
    $editor->call('saveLayout', true)->assertHasNoErrors();
    PutsEditorDraftLive::of($page);

    expect(Section::query()->where('name', 'Fish')->sole()->blueprint_id)->toBe($builder->getKey())
        ->and(placeSectionPublicWords($page))->toContain('Fresh fish');
});

it('keeps a new section on the page when the panel opens again before the layout is saved', function (): void {
    // Bug caught: the panel's own request dropped the unsaved section, and the save then reported success without it.
    ['page' => $page] = placeSectionFixture();

    $editor = placeSectionEditor($page)->call('openInspectorWidget', 'main', 0);
    placeSectionCreate($editor, 'Opening hours', 'Open from eight until four.');
    $editor->call('openInspectorWidget', 'main', 0);
    $editor->call('saveLayout', true);
    PutsEditorDraftLive::of($page);

    expect(WidgetAsset::query()->where('asset_type', 'section')->count())->toBe(1)
        ->and(placeSectionPublicWords($page))->toContain('Open from eight until four.');
});

/** @param array<int, int|string> $ids */
function placeSectionPick(Testable $editor, string $type, array $ids): Testable
{
    return $editor
        ->mountAction('selectAsset', ['containerKey' => 'main', 'widgetIndex' => 0, 'type' => $type])
        ->set('mountedActions.0.data.assets', array_map(strval(...), $ids))
        ->callMountedAction();
}

/**
 * The list the person picks from, as the open window builds it.
 *
 * @return Collection<int, Model>
 */
function placeSectionList(Testable $editor, string $type): Collection
{
    $editor->mountAction('selectAsset', ['containerKey' => 'main', 'widgetIndex' => 0, 'type' => $type]);
    $select = collect(placeSectionComponent($editor)->getLayoutBuilderMountedActionSchema()?->getFlatComponents(withHidden: true) ?? [])->first(fn (mixed $component): bool => $component instanceof TableSelect);
    assert($select instanceof TableSelect);

    $list = Livewire::test(TableSelectLivewireComponent::class, [
        'tableConfiguration' => base64_encode($select->getTableConfiguration()),
        'tableArguments' => $select->getTableArguments(),
        'isMultiple' => true,
    ])->instance();
    assert($list instanceof TableSelectLivewireComponent);

    return $list->getTable()->getQuery()?->get() ?? new Collection;
}

function placeSectionRecord(?Site $site, string $title, string $words): Section
{
    $section = Section::factory()->create(['name' => $title, 'site_id' => $site?->id]);
    $section->translations()->delete();
    $section->translations()->create(['language_id' => Language::query()->firstOrFail()->getKey(), 'title' => $title, 'content' => '<p>' . $words . '</p>']);

    return $section;
}

it('keeps an existing section that was picked for the page', function (): void {
    // Bug caught: the picked section went the same way as a new one, lost before the save.
    ['page' => $page, 'other' => $other] = placeSectionFixture();
    placeSectionCreate(placeSectionEditor($other), 'Opening hours', 'Open from eight until four.')->call('saveLayout', true);
    PutsEditorDraftLive::of($other);
    $section = Section::query()->sole();

    $editor = placeSectionPick(placeSectionEditor($page->refresh()), 'section', [$section->id]);
    $editor->call('openInspectorWidget', 'main', 0)->call('saveLayout', true);
    PutsEditorDraftLive::of($page);

    expect(WidgetAsset::query()->where('pageable_id', $page->getKey())->count())->toBe(1)
        ->and(placeSectionPublicWords($page))->toContain('Open from eight until four.')
        ->and(placeSectionPublicWords($other))->toContain('Open from eight until four.');
});

it('lists sections when a section is picked and pages when a page is', function (): void {
    // Bug caught: every type listed pages, and the number of the chosen page was then used as a section.
    ['page' => $page, 'other' => $other, 'site' => $site] = placeSectionFixture();
    $here = placeSectionRecord($site, 'Here', 'Here.');
    $everywhere = placeSectionRecord(null, 'Everywhere', 'Everywhere.');
    $elsewhere = placeSectionRecord(Site::factory()->create(), 'Elsewhere', 'Elsewhere.');

    $sections = placeSectionList(placeSectionEditor($page), 'section');
    $pages = placeSectionList(placeSectionEditor($page), 'page');

    expect($sections->every(fn (mixed $record): bool => $record instanceof Section))->toBeTrue()
        ->and($sections->modelKeys())->toEqualCanonicalizing([$here->getKey(), $everywhere->id])
        ->and($sections->modelKeys())->not->toContain($elsewhere->getKey())
        ->and($pages->every(fn (mixed $record): bool => $record instanceof Page))->toBeTrue()
        ->and($pages->modelKeys())->toBe([$other->id]);
});

it("offers and accepts only sections of the page's own workspace or the live ones", function (): void {
    ['page' => $page, 'site' => $site] = placeSectionFixture();
    $live = placeSectionRecord($site, 'Live', 'Live.');
    $draft = placeSectionRecord($site, 'Draft', 'Draft.');
    $draft->forceFill(['workspace_id' => 7])->saveQuietly();

    expect(placeSectionList(placeSectionEditor($page), 'section')->modelKeys())->toBe([$live->getKey()])
        ->and(placeSectionPick(placeSectionEditor($page), 'section', [$draft->id])->get('assets.main.0'))->toBe([])
        ->and(PlaceableAssetScope::apply(Section::query(), $site->id, 7)->pluck('id')->all())->toEqualCanonicalizing([$live->id, $draft->id])
        ->and(PlaceableAssetScope::apply(Section::query(), $site->id, 8)->pluck('id')->all())->toBe([$live->id]);
});

it('never places a section because a page has the same number', function (): void {
    ['page' => $page, 'other' => $other] = placeSectionFixture();
    $sameNumber = Section::factory()->create(['id' => $other->getKey(), 'site_id' => Site::factory()->create()->id]);

    $editor = placeSectionPick(placeSectionEditor($page), 'section', [$other->id]);

    expect($sameNumber->getKey())->toBe($other->getKey())
        ->and($editor->get('assets.main.0'))->toBe([])
        ->and($editor->get('layoutModified'))->toBeFalse();
    $editor->assertNotified(trans_choice('capell-layout-builder::message.assets_not_added', 1));
});

/**
 * A person who may edit and publish pages of one site, with these permissions besides.
 *
 * @param  array<array-key, mixed>  $permissions
 */
function placeSectionActAsSiteEditor(Site $site, array $permissions): void
{
    $permissions = [...$permissions, ...collect(['ViewAny', 'View', 'Update', 'Publish', 'EditContent', 'EditLayout'])
        ->crossJoin(['Page', 'Layout'])->map(fn (array $pair): string => implode(':', $pair))->all()];
    $permissions = array_filter($permissions, is_string(...));
    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission);
    }

    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    Role::findOrCreate('place-section-editor', 'web')->syncPermissions($permissions);
    $editor = User::factory()->create();
    $editor->assignRoleForSite($site, 'place-section-editor');

    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site);
    test()->actingAs($editor);
}

it('offers and accepts only the sections the person may see', function (array $permissions, bool $allowed): void {
    ['page' => $page, 'site' => $site] = placeSectionFixture();
    $section = placeSectionRecord($site, 'Here', 'Here.');
    placeSectionActAsSiteEditor($site, $permissions);

    expect(placeSectionList(placeSectionEditor($page), 'section')->modelKeys())->toBe($allowed ? [$section->id] : [])
        ->and(placeSectionPick(placeSectionEditor($page), 'section', [$section->id])->get('assets.main.0'))->toHaveCount($allowed ? 1 : 0);
})->with([
    'may see sections' => [['ViewAny:Section', 'View:Section'], true],
    'may not see sections' => [[], false],
]);

it('offers and accepts only the pages the person may see', function (bool $restricted): void {
    ['page' => $page, 'other' => $other, 'site' => $site] = placeSectionFixture();
    $type = Blueprint::factory()->create(['type' => 'page', 'name' => 'Staff page']);
    $other->forceFill(['blueprint_id' => $type->id])->save();
    Widget::query()->where('key', 'assets')->sole()->update(['admin' => ['asset_types' => ['section', 'page']]]);
    if ($restricted) {
        $type->syncRoleRestrictions([Role::findOrCreate('someone-else', 'web')->id]);
    }

    placeSectionActAsSiteEditor($site, []);

    expect(placeSectionList(placeSectionEditor($page), 'page')->modelKeys())->toBe($restricted ? [] : [$other->id])
        ->and(placeSectionPick(placeSectionEditor($page), 'page', [$other->id])->get('assets.main.0'))->toHaveCount($restricted ? 0 : 1);
})->with(['a page type for everyone' => false, 'a page type kept to another role' => true]);

it('keeps an unsaved section with its widget', function (string $method, array $arguments, int $placements): void {
    ['page' => $page] = placeSectionFixture();
    $editor = placeSectionCreate(placeSectionEditor($page), 'Opening hours', 'Open from eight until four.');

    $editor->call($method, ...$arguments)->call('ensureLoaded')->call('saveLayout', true);
    PutsEditorDraftLive::of($page);

    expect(WidgetAsset::query()->count())->toBe($placements)
        ->and(substr_count(placeSectionPublicWords($page), 'Open from eight until four.'))->toBe($placements);
})->with([
    'moved to another area' => ['moveWidgetToContainer', ['main', 0, 'aside'], 1],
    'repeated' => ['duplicateWidget', ['main', 0], 2],
    'copied on its own' => ['makeIndependentWidgetCopy', ['main', 0], 1],
    'its area repeated' => ['duplicateContainer', ['main'], 2],
]);

it('keeps a saved section when its widget moves to another area', function (): void {
    ['page' => $page] = placeSectionFixture();
    placeSectionCreate(placeSectionEditor($page), 'Opening hours', 'Open from eight until four.')->call('saveLayout', true);
    PutsEditorDraftLive::of($page);

    placeSectionEditor($page->refresh())->call('moveWidgetToContainer', 'main', 0, 'aside')->call('ensureLoaded')->call('saveLayout', true);
    PutsEditorDraftLive::of($page);

    expect(WidgetAsset::query()->sole()->container)->toBe('aside')
        ->and(placeSectionPublicWords($page))->toContain('Open from eight until four.');
});

it('does not bring back a section that was removed', function (bool $saved): void {
    ['page' => $page] = placeSectionFixture();
    $editor = placeSectionCreate(placeSectionEditor($page), 'Opening hours', 'Open from eight until four.');

    if ($saved) {
        $editor->call('saveLayout', true);
        PutsEditorDraftLive::of($page);
        $editor = placeSectionEditor($page->refresh());
    }

    // Before it is published the section is in the draft alone.
    $sectionId = Section::query()->first()->id ?? array_key_first(EditorDraftWorld::rowsIn(PageDraft::of($page)?->part(EditorDraftPart::KEY))[Section::class] ?? []);
    $editor->set('selectedRecords.main.0', ['section.' . $sectionId])
        ->call('removeSelectedAssets', 'main', 0)
        ->call('openInspectorWidget', 'main', 0);

    expect($editor->get('assets.main.0'))->toBe([]);

    $editor->call('saveLayout', true);
    PutsEditorDraftLive::of($page);

    expect(WidgetAsset::query()->count())->toBe(0)
        ->and(placeSectionPublicWords($page))->not->toContain('Open from eight until four.');
})->with(['before saving' => false, 'after saving' => true]);

it('places a section once however often it is added or saved', function (): void {
    ['page' => $page, 'site' => $site] = placeSectionFixture();
    $section = placeSectionRecord($site, 'Opening hours', 'Open from eight until four.');

    $editor = placeSectionPick(placeSectionEditor($page), 'section', [$section->id]);
    $editor->call('addAssetsToWidget', ['containerKey' => 'main', 'widgetIndex' => 0, 'hasPageAssets' => true], 'section', [$section->id]);

    expect($editor->get('assets.main.0'))->toHaveCount(1);

    $editor->call('saveLayout', true);
    PutsEditorDraftLive::of($page);
    $saved = WidgetAsset::query()->sole();
    expect($editor->get('assets.main.0.0.id'))->toBe($saved->getKey());

    $editor->call('layoutUpdated')->call('openInspectorWidget', 'main', 0)->call('saveLayout', true);
    PutsEditorDraftLive::of($page);
    expect(WidgetAsset::query()->sole()->is($saved))->toBeTrue();
});

it('still has the section after a save that failed', function (): void {
    // Bug this guards: the number of a rolled-back row stayed behind, so the next request dropped the section.
    ['page' => $page] = placeSectionFixture();
    $editor = placeSectionCreate(placeSectionEditor($page), 'Opening hours', 'Open from eight until four.');

    placeSectionCreate($editor, 'Parking', 'Park behind the shop.');

    // The first row is written and then rolled back with the second.
    $save = (object) ['fails' => true];
    WidgetAsset::created(function () use ($save): void {
        throw_if($save->fails === true && WidgetAsset::query()->count() === 2, LogicException::class, 'Somebody else saved first.');
    });
    $editor->call('saveLayout', true)->assertHasErrors('layoutConflict');
    $save->fails = false;
    $editor->call('openInspectorWidget', 'main', 0)->call('saveLayout', true);
    PutsEditorDraftLive::of($page);

    expect(WidgetAsset::query()->count())->toBe(2)
        ->and(placeSectionPublicWords($page))->toContain('Open from eight until four.', 'Park behind the shop.');
});

it("leaves adding items to the panel's own buttons", function (): void {
    ['page' => $page] = placeSectionFixture();
    $editor = placeSectionEditor($page)->call('openInspectorWidget', 'main', 0);
    $repeater = collect(placeSectionComponent($editor)->getSchema('inspectorWidgetForm')?->getFlatComponents(withHidden: true) ?? [])
        ->first(fn (mixed $component): bool => $component instanceof AssetsRepeater);
    assert($repeater instanceof AssetsRepeater);

    expect($repeater->isAddable())->toBeFalse()
        ->and($repeater->getItems())->toBe([]);
});

it('offers hero uploads for an item only where they are shown', function (Closure $creator, bool $shown): void {
    ['page' => $page, 'layout' => $layout] = placeSectionFixture();
    $widget = $creator();
    $layout->forceFill(['containers' => ['main' => ['widgets' => [['widget_key' => $widget->key, 'occurrence' => 1]]], 'aside' => ['widgets' => []]]])->save();

    $editor = placeSectionEditor($page->refresh())->mountAction('addAsset', ['containerKey' => 'main', 'widgetIndex' => 0, 'type' => 'section']);

    $fields = array_keys(placeSectionComponent($editor)->getLayoutBuilderMountedActionSchema()?->getFlatComponents() ?? []);

    expect($fields)->toContain('asset.meta.hero_media.mode')
        ->and(in_array('asset.hero_image_desktop', $fields, true))->toBe($shown);
})->with([
    'an Assets widget' => [fn (): Widget => resolve(WidgetCreator::class)->assetsWidget(), false],
    'a Hero' => [fn (): Widget => CreateHeroWidgetAction::run(), true],
]);

it('never shows a visitor, in another widget, a section whose widget was removed', function (string $case): void {
    // Bug caught: someone who may not see sections removed the first of two widgets. The second took its position, and
    // visitors saw the first one's section in it. Restoring a deleted section did the same.
    ['page' => $page, 'site' => $site, 'layout' => $layout] = placeSectionFixture();
    $layout->forceFill(['containers' => ['main' => ['widgets' => [
        ['widget_key' => 'assets', 'occurrence' => 1],
        ['widget_key' => 'assets', 'occurrence' => 2],
    ]]]])->save();
    $section = placeSectionRecord($site, 'Staff rota', 'Only for the first widget.');
    $section->forceFill(['visible_until' => null])->save();
    WidgetAsset::factory()->widget(Widget::query()->where('key', 'assets')->sole())->create([
        'asset_type' => $section->getMorphClass(), 'asset_id' => $section->id, 'container' => 'main', 'occurrence' => 1, 'order' => 1,
        'pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass(),
    ]);
    expect(placeSectionPublicWords($page))->toContain('Only for the first widget.');

    if ($case === 'deleted, then restored') {
        $section->delete();
    }

    placeSectionActAsSiteEditor($site, []);
    placeSectionEditor($page->refresh())->call('removeWidget', 'main', 0)->call('saveLayout', true)->assertHasNoErrors();
    PutsEditorDraftLive::of($page);

    if ($case === 'deleted, then restored') {
        $section->restore();
    }

    expect(placeSectionPublicWords($page))->not->toContain('Only for the first widget.')
        ->and(WidgetAsset::query()->where('asset_id', $section->id)->where('asset_type', 'section')->count())->toBe(1);
})->with(['hidden from the editor', 'deleted, then restored']);
