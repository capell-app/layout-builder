<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\ContentSections\Models\Section;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\LayoutBuilder\Actions\BulkChanges\ApplyLayoutBulkChangeRunAction;
use Capell\LayoutBuilder\Actions\BulkChanges\PreviewLayoutBulkChangeAction;
use Capell\LayoutBuilder\Data\LayoutBulkChangeCriteriaData;
use Capell\LayoutBuilder\Data\LayoutBulkWidgetOperationData;
use Capell\LayoutBuilder\Enums\LayoutBulkWidgetOperationType;
use Capell\LayoutBuilder\Exceptions\LayoutNeedsPublishRightException;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\LayoutPresetSyncRun;
use Capell\LayoutBuilder\Models\LayoutPresetUsage;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\LayoutReviewGuard;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderItemForm as ItemForm;
use Capell\LayoutBuilder\Tests\Fixtures\PersonOnSite;
use Capell\LayoutBuilder\Tests\Support\PutsEditorDraftLive;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

/** What a site gives a person who arranges pages on top of the Author role. It does not include publishing. */
const ARRANGES_LAYOUTS = [['create', 'Layout'], ['update', 'Layout'], ['view', 'Widget'], ['update', 'Widget'], ['view', 'Section'], ['update', 'Section']];

beforeEach(function (): void {
    config(['permission.teams' => true]);
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate(CapellPermission::PublishPage->name());
});

afterEach(function (): void {
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

/**
 * One layout with a banner, a quote and an empty area. A published page and somebody's own draft page both use it.
 *
 * @return array{site: Site, layout: Layout, live: Page, draft: Page, banner: Widget, item: WidgetAsset}
 */
function sharedWithLivePage(bool $otherPageIsLive = true): array
{
    $site = Site::factory()->language(Language::factory()->english()->create())->create();

    // The last four are the ones a ready-made arrangement places.
    foreach (['banner' => 'Our banner', 'quote' => 'A quote', 'hero' => 'Hero', 'proof' => 'Proof', 'features' => 'Features', 'cta' => 'Call'] as $key => $title) {
        $widget = Widget::factory()->create(['key' => $key, 'name' => $title]);
        Translation::factory()->translatable($widget)->create(['title' => $title]);
    }

    $layout = Layout::factory()->site($site)->create(['containers' => [
        'main' => ['widgets' => [['widget_key' => 'banner', 'occurrence' => 1], ['widget_key' => 'quote', 'occurrence' => 1]]],
        'aside' => ['widgets' => []],
    ]]);
    $page = static fn (string $name, bool $isLive): Page => Page::factory()->site($site)->layout($layout)->withTranslations()->create([
        'name' => $name,
        'visible_from' => $isLive ? now()->subDay() : PublishSentinel::draftValue(),
        'visible_until' => null,
    ]);
    $banner = Widget::query()->where('key', 'banner')->firstOrFail();
    $item = WidgetAsset::factory()->widget($banner)->create([
        'asset_type' => (new Section)->getMorphClass(),
        'asset_id' => ItemForm::section($site, ['visible_until' => null])->getKey(),
        'occurrence' => 1,
        'container' => null,
        'pageable_id' => null,
        'pageable_type' => null,
        'meta' => ['note' => 'As it was'],
    ]);

    return ['site' => $site, 'layout' => $layout->refresh(), 'live' => $page('Live page', $otherPageIsLive), 'draft' => $page('My draft', false), 'banner' => $banner, 'item' => $item];
}

/** @param  list<array{string, string}>  $extra */
function signInWithRole(Site $site, RoleTemplate $template, array $extra = []): User
{
    return PersonOnSite::signIn(test()->createUser(), $site, $template, $extra);
}

function builderOn(Page $page, bool $fullScreen = true): Testable
{
    return Livewire::test(LayoutBuilder::class, [
        'layoutId' => $page->layout_id,
        'siteId' => $page->site_id,
        'pageId' => $page->getKey(),
        'pageClass' => Page::class,
        'fullScreen' => $fullScreen,
    ]);
}

/**
 * Everything stored that a visitor of the live page is shown by its layout.
 *
 * @return array<string, mixed>
 */
function whatTheLivePageShows(Layout $layout): array
{
    $layout = Layout::query()->whereKey($layout->getKey())->firstOrFail();
    $widgets = Widget::query()->whereIn('key', ['banner', 'quote'])->orderBy('id')->get();

    return [
        'areas' => $layout->containers,
        'meta' => $layout->meta,
        'widgets' => $widgets->map(static fn (Widget $widget): array => [$widget->key, $widget->name, $widget->meta, $widget->status, $widget->translations()->pluck('title')->all()])->all(),
        'items' => WidgetAsset::query()->whereIn('widget_id', $widgets->modelKeys())->whereNull(['pageable_type', 'pageable_id'])->orderBy('id')->get(['id', 'widget_id', 'asset_id', 'order', 'meta'])->toArray(),
        'words of the items' => Section::query()->orderBy('id')->get()->map(ItemForm::title(...))->all(),
    ];
}

/** Runs a change the way the browser would, and lets a refusal pass: what is stored afterwards is what counts. */
function attempt(Closure $change): void
{
    try {
        $change();
    } catch (Throwable $throwable) {
        // A refusal that is not one of these is a fault in the test. An item the person may not see counts as missing.
        expect($throwable::class . ' ' . $throwable->getMessage())->toMatch('/Authorization|LayoutNeedsPublishRight|Forbidden|403|Livewire\\\\|ExpectationFailed|MissingWidgetAsset|not visible|mountedActions|hidden/i');
    }
}

$layoutWays = [
    'adding a widget' => [static fn (Testable $builder): Testable => $builder->call('addWidgetsToContainer', 'aside', [Widget::query()->where('key', 'quote')->firstOrFail()->getKey()])->call('saveLayout')],
    'moving a widget down' => [static fn (Testable $builder): Testable => $builder->call('moveWidgetDown', 'main', 0)->call('saveLayout')],
    'dragging a widget to another area' => [static fn (Testable $builder): Testable => $builder->call('reorderWidgets', 'aside', 'main.0', 0)->call('saveLayout')],
    'copying a widget' => [static fn (Testable $builder): Testable => $builder->call('duplicateWidget', 'main', 1)->call('saveLayout')],
    'putting a separate copy in its place' => [static fn (Testable $builder): Testable => $builder->call('makeIndependentWidgetCopy', 'main', 1)->call('saveLayout')],
    'pasting a widget' => [static fn (Testable $builder): Testable => $builder->call('copyLayoutWidget', 'main', 1)->call('pasteLayoutFragment', 'aside')->call('saveLayout')],
    'removing a widget' => [static fn (Testable $builder): Testable => $builder->call('removeWidget', 'main', 0)->call('saveLayout')],
    'removing an area' => [static fn (Testable $builder): Testable => $builder->call('removeContainer', 'main')->call('saveLayout')],
    'changing how a widget sits' => [static fn (Testable $builder): Testable => $builder->call('editLayoutWidget', 'main', 0, ['width' => 'full'])->call('saveLayout')],
    'hiding a widget' => [static fn (Testable $builder): Testable => $builder->call('toggleWidgetHidden', 'main', 0)->call('saveLayout')],
    'adding a section' => [static fn (Testable $builder): Testable => $builder->call('insertContainerAtPosition', 0)->call('saveLayout')],
    'a ready-made arrangement' => [static fn (Testable $builder): Testable => $builder->call('applyStarterLayoutPreset', 'landing')->call('saveLayout')],
    'saving along with the page' => [static fn (Testable $builder): Testable => $builder->call('removeWidget', 'main', 0)->dispatch('save-layout')],
];

$widgetWays = [
    'its settings in the panel' => [static fn (Testable $builder): Testable => $builder->call('openInspectorWidget', 'main', 0)->set('inspectorWidgetData', [...(array) $builder->get('inspectorWidgetData'), 'name' => 'Changed', 'translations' => array_map(static fn (mixed $words): array => [...(array) $words, 'title' => 'Changed'], (array) data_get($builder->get('inspectorWidgetData'), 'translations'))])->call('saveInspectorWidget')],
    'its words on the canvas' => [static fn (Testable $builder): Testable => $builder->call('saveCanvasWidgetHeading', 'main', 0, Widget::query()->where('key', 'banner')->firstOrFail()->getKey(), 'Changed')],
    'its form' => [static fn (Testable $builder): Testable => $builder->mountAction('editWidget', ['containerKey' => 'main', 'widgetIndex' => 0])->set('mountedActions.0.data.name', 'Changed')->callMountedAction()],
    'the words of an item all pages share' => [static function (Testable $builder): void {
        $builder->mountAction('editWidgetAsset', ['containerKey' => 'main', 'widgetIndex' => 0, 'index' => 0, 'type' => (new Section)->getMorphClass()]);
        $builder->set(ItemForm::words($builder) . '.title', 'Changed')->callMountedAction();
    }],
    'removing an item all pages share' => [static fn (Testable $builder): Testable => $builder->call('selectAllAssets', 'main', 0)->call('removeSelectedAssets', 'main', 0)->call('saveLayout')],
];

dataset('ways to change the layout in the builder', $layoutWays);
dataset('ways to change a widget on it', $widgetWays);
dataset('every way in', [...$layoutWays, ...$widgetWays]);

it('does not let somebody who may not publish change a layout a published page uses, from a draft of their own', function (Closure $change, bool $fullScreen): void {
    ['site' => $site, 'layout' => $layout, 'draft' => $draft] = sharedWithLivePage();
    signInWithRole($site, RoleTemplate::Author, ARRANGES_LAYOUTS);
    $before = whatTheLivePageShows($layout);

    attempt(static fn (): mixed => $change(builderOn($draft, $fullScreen)));
    attempt(static fn () => PutsEditorDraftLive::of($draft));

    expect(whatTheLivePageShows($layout))->toBe($before);
})->with('ways to change the layout in the builder')->with(['visual editor' => [true], 'on the page itself' => [false]]);

it('does not let them change a widget on it', function (Closure $change): void {
    ['site' => $site, 'layout' => $layout, 'draft' => $draft] = sharedWithLivePage();
    signInWithRole($site, RoleTemplate::Author, ARRANGES_LAYOUTS);
    $before = whatTheLivePageShows($layout);

    attempt(static fn (): mixed => $change(builderOn($draft)));
    attempt(static fn () => PutsEditorDraftLive::of($draft));

    expect(whatTheLivePageShows($layout))->toBe($before);
})->with('ways to change a widget on it');

it('does not let the Author role as it comes change the layout', function (Closure $change): void {
    ['site' => $site, 'layout' => $layout, 'draft' => $draft] = sharedWithLivePage();
    signInWithRole($site, RoleTemplate::Author);
    $before = whatTheLivePageShows($layout);

    attempt(static fn (): mixed => $change(builderOn($draft)));
    attempt(static fn () => PutsEditorDraftLive::of($draft));

    expect(whatTheLivePageShows($layout))->toBe($before);
})->with('ways to change the layout in the builder');

it('does not let the Author role as it comes change a widget on it', function (Closure $change): void {
    ['site' => $site, 'layout' => $layout, 'draft' => $draft] = sharedWithLivePage();
    signInWithRole($site, RoleTemplate::Author);
    $before = whatTheLivePageShows($layout);

    attempt(static fn (): mixed => $change(builderOn($draft)));
    attempt(static fn () => PutsEditorDraftLive::of($draft));

    expect(whatTheLivePageShows($layout))->toBe($before);
})->with('ways to change a widget on it');

it('leaves all of it open to somebody who may publish', function (Closure $change): void {
    ['site' => $site, 'layout' => $layout, 'draft' => $draft] = sharedWithLivePage();
    signInWithRole($site, RoleTemplate::Editor, ARRANGES_LAYOUTS);
    $before = whatTheLivePageShows($layout);

    $builder = builderOn($draft)->assertDontSee(__('capell-layout-builder::message.layout_needs_publish_right'));
    $change($builder);
    expect(whatTheLivePageShows($layout))->toBe($before);
    PutsEditorDraftLive::of($draft);

    expect(whatTheLivePageShows($layout))->not->toBe($before);
})->with('every way in');

it('leaves a layout only drafts use open to somebody who may not publish', function (Closure $change): void {
    ['site' => $site, 'layout' => $layout, 'draft' => $draft] = sharedWithLivePage(otherPageIsLive: false);
    signInWithRole($site, RoleTemplate::Author, ARRANGES_LAYOUTS);
    $before = whatTheLivePageShows($layout);

    $builder = builderOn($draft)->assertDontSee(__('capell-layout-builder::message.layout_needs_publish_right'));
    $change($builder);
    expect(whatTheLivePageShows($layout))->toBe($before);
    PutsEditorDraftLive::of($draft);

    expect(whatTheLivePageShows($layout))->not->toBe($before);
})->with('every way in');

it('says why, and gives their page a layout of its own that they can change', function (): void {
    ['site' => $site, 'layout' => $layout, 'live' => $live, 'draft' => $draft] = sharedWithLivePage();
    signInWithRole($site, RoleTemplate::Author, ARRANGES_LAYOUTS);
    $before = whatTheLivePageShows($layout);
    $sentence = 'Published pages use this layout, so only someone who can publish them can change it.';

    // In the draft they may change it: whoever publishes that draft is asked. The page itself holds nothing back.
    builderOn($draft, fullScreen: false)->assertSee($sentence)->call('removeWidget', 'main', 0)->assertNotified($sentence);
    builderOn($draft)
        ->assertDontSee($sentence)
        ->assertActionVisible('useLayoutOnThisPageOnly')
        ->callAction('useLayoutOnThisPageOnly')
        ->assertHasNoActionErrors();

    $draft->refresh();
    $own = Layout::query()->findOrFail($draft->layout_id);
    expect($own->is($layout))->toBeFalse()->and($live->refresh()->layout_id)->toBe($layout->getKey());

    builderOn($draft)
        ->assertDontSee($sentence)
        ->call('addWidgetsToContainer', 'aside', [Widget::query()->where('key', 'quote')->firstOrFail()->getKey()])
        ->call('duplicateWidget', 'main', 1)
        ->call('moveWidgetDown', 'main', 0)
        ->call('removeWidget', 'main', 0)
        ->call('saveLayout')
        ->assertHasNoErrors();
    PutsEditorDraftLive::of($draft);

    expect(data_get($own->refresh()->containers, 'aside.widgets'))->toHaveCount(1)
        ->and(whatTheLivePageShows($layout))->toBe($before);

    // The widgets are still shared. In the draft their settings can be changed, or a copy made of the one that is open.
    $index = (int) array_search('banner', array_column((array) data_get($own->containers, 'main.widgets'), 'widget_key'), true);
    builderOn($draft)
        ->call('openInspectorWidget', 'main', $index)
        ->assertDontSee('Published pages show this widget too, so its settings are not shown.')
        ->call('makeIndependentWidgetCopy', 'main', $index)
        ->call('saveLayout')
        ->assertHasNoErrors();

    expect(whatTheLivePageShows($layout))->toBe($before);
});

it('says why in the builder on the page itself too, with the way to the visual editor', function (): void {
    ['site' => $site, 'draft' => $draft] = sharedWithLivePage();
    signInWithRole($site, RoleTemplate::Author, ARRANGES_LAYOUTS);

    builderOn($draft, fullScreen: false)
        ->assertSee(__('capell-layout-builder::message.layout_needs_publish_right'))
        ->assertSeeHtml(e(VisualEditorPage::urlFor($draft)));
});

it('says on an empty page only what this person can do about it', function (bool $mayAddLayouts, string $says): void {
    // Bug caught: "Open layout builder to add widgets or attach content" under the line that the layout is not theirs to change.
    ['site' => $site, 'layout' => $layout, 'draft' => $draft] = sharedWithLivePage();
    $layout->update(['containers' => []]);
    signInWithRole($site, RoleTemplate::Author, $mayAddLayouts ? ARRANGES_LAYOUTS : [['update', 'Layout']]);

    builderOn($draft, fullScreen: false)
        ->assertSee(__('capell-layout-builder::message.layout_needs_publish_right'))
        ->assertSee(__('capell-layout-builder::message.content_inventory_empty'))
        ->assertSee($says)
        ->assertDontSee('Open layout builder');
})->with([
    'a copy, made in the visual editor' => [true, 'To add content to this page only, open the visual editor, or ask someone who can publish these pages.'],
    'nothing but asking' => [false, 'Ask someone who can publish these pages to add content here.'],
]);

it('asks the same on the Layouts screen, where no page is open', function (): void {
    ['site' => $site, 'layout' => $layout] = sharedWithLivePage();
    signInWithRole($site, RoleTemplate::Author, ARRANGES_LAYOUTS);
    $before = whatTheLivePageShows($layout);

    Livewire::test(LayoutBuilder::class, ['layoutId' => $layout->getKey(), 'siteId' => $site->getKey()])
        ->assertSee(__('capell-layout-builder::message.layout_needs_publish_right'))
        ->call('removeWidget', 'main', 0)
        ->call('saveLayout')
        ->assertNotified(__('capell-layout-builder::message.layout_needs_publish_right'));

    expect(whatTheLivePageShows($layout))->toBe($before);
});

it('refuses the change wherever it is stored from', function (Closure $write): void {
    ['site' => $site, 'layout' => $layout, 'banner' => $banner, 'item' => $item] = sharedWithLivePage();
    $write = static fn (): mixed => $write($layout->fresh(), $banner->fresh(), $item->fresh());
    signInWithRole($site, RoleTemplate::Author, [...ARRANGES_LAYOUTS, ['delete', 'Layout'], ['delete', 'Widget']]);
    $before = whatTheLivePageShows($layout);

    expect($write)->toThrow(LayoutNeedsPublishRightException::class)
        ->and(whatTheLivePageShows($layout))->toBe($before);

    signInWithRole($site, RoleTemplate::Editor, ARRANGES_LAYOUTS);
    $write();
})->with([
    'the areas of the layout' => [static fn (Layout $layout): bool => $layout->update(['containers' => []])],
    'the layout switched off' => [static fn (Layout $layout): bool => $layout->update(['status' => false])],
    'the layout deleted' => [static fn (Layout $layout): ?bool => $layout->delete()],
    'the widget' => [static fn (Layout $layout, Widget $widget): bool => $widget->update(['meta' => ['style' => 'dark']])],
    'the widget deleted' => [static fn (Layout $layout, Widget $widget): ?bool => $widget->delete()],
    'the words of the widget' => [static fn (Layout $layout, Widget $widget): bool => $widget->translations()->firstOrFail()->update(['title' => 'Changed'])],
    'the words of the widget deleted' => [static fn (Layout $layout, Widget $widget): ?bool => $widget->translations()->firstOrFail()->delete()],
    'a shared item' => [static fn (Layout $layout, Widget $widget, WidgetAsset $item): bool => $item->update(['meta' => ['note' => 'Changed']])],
    'a shared item added' => [static fn (Layout $layout, Widget $widget, WidgetAsset $item): bool => $item->replicate()->forceFill(['order' => 9, 'occurrence' => 2])->save()],
    'a shared item removed' => [static fn (Layout $layout, Widget $widget, WidgetAsset $item): ?bool => $item->delete()],
    "a shared item made one page's own" => [static fn (Layout $layout, Widget $widget, WidgetAsset $item): bool => $item->update(['pageable_type' => (new Page)->getMorphClass(), 'pageable_id' => $item->asset_id])],
]);

it('does not let them add a widget under a key that a live layout still names', function (): void {
    ['site' => $site, 'layout' => $layout] = sharedWithLivePage();
    Widget::query()->where('key', 'quote')->firstOrFail()->forceDelete();
    signInWithRole($site, RoleTemplate::Author, ARRANGES_LAYOUTS);

    expect(static fn (): Widget => Widget::factory()->create(['key' => 'quote']))->toThrow(LayoutNeedsPublishRightException::class)
        ->and(Widget::query()->where('key', 'quote')->exists())->toBeFalse()
        ->and(Widget::factory()->create(['key' => 'quote-of-my-own'])->exists)->toBeTrue();

    signInWithRole($site, RoleTemplate::Editor, ARRANGES_LAYOUTS);

    expect(Widget::factory()->create(['key' => 'quote'])->exists)->toBeTrue()
        ->and(data_get($layout->refresh()->containers, 'main.widgets.1.widget_key'))->toBe('quote');
});

it('lets them choose another layout for their own page, which leaves the shared one alone', function (): void {
    ['site' => $site, 'layout' => $layout, 'draft' => $draft] = sharedWithLivePage();
    $other = Layout::factory()->site($site)->create();
    signInWithRole($site, RoleTemplate::Author, ARRANGES_LAYOUTS);
    $before = whatTheLivePageShows($layout);

    builderOn($draft, fullScreen: false)
        ->callAction('changeLayout', ['layout_id' => $other->getKey()])
        ->assertHasNoActionErrors()
        ->assertDispatched('page-layout-changed', id: $other->getKey());

    expect(whatTheLivePageShows($layout))->toBe($before);
});

it('lets them rename the layout, and leaves writes with nobody signed in alone', function (): void {
    ['site' => $site, 'layout' => $layout] = sharedWithLivePage();
    signInWithRole($site, RoleTemplate::Author, ARRANGES_LAYOUTS);

    expect($layout->update(['name' => 'Another name']))->toBeTrue();

    auth()->logout();

    expect($layout->update(['containers' => []]))->toBeTrue();
});

it('closes the widget screens for a widget published pages show, and no others', function (): void {
    ['site' => $site, 'banner' => $banner] = sharedWithLivePage();
    $unused = Widget::factory()->create(['key' => 'unused']);
    $person = signInWithRole($site, RoleTemplate::Author, [...ARRANGES_LAYOUTS, ['delete', 'Widget']]);

    foreach (['update', 'delete'] as $ability) {
        expect(Gate::forUser($person)->allows($ability, $banner))->toBeFalse()
            ->and(Gate::forUser($person)->allows($ability, $unused))->toBeTrue();
    }
});

it('counts every page visitors see or will see, and no other', function (Closure $page, bool $closed): void {
    ['site' => $site, 'layout' => $layout, 'live' => $live] = sharedWithLivePage();
    $live->forceFill($page())->saveQuietly();
    $person = signInWithRole($site, RoleTemplate::Author, ARRANGES_LAYOUTS);

    expect(LayoutReviewGuard::requiresReview($person, $layout))->toBe($closed);
})->with([
    'published' => [static fn (): array => [], true],
    'published with no date' => [static fn (): array => ['visible_from' => null], true],
    'scheduled' => [static fn (): array => ['visible_from' => now()->addWeek()], true],
    'a draft' => [static fn (): array => ['visible_from' => PublishSentinel::draftValue()], false],
    'taken off the site' => [static fn (): array => ['visible_until' => now()->subHour()], false],
    'deleted' => [static fn (): array => ['deleted_at' => now()], false],
]);

it('counts published pages of another site for an author, and leaves an editor to the rules between sites', function (RoleTemplate $role, bool $closed): void {
    ['site' => $site, 'layout' => $layout] = sharedWithLivePage(otherPageIsLive: false);
    Page::factory()->site(Site::factory()->create())->layout($layout)->create(['visible_from' => now()->subDay(), 'visible_until' => null]);
    $person = signInWithRole($site, $role, ARRANGES_LAYOUTS);

    expect(LayoutReviewGuard::requiresReview($person, $layout))->toBe($closed);
})->with(['author' => [RoleTemplate::Author, true], 'editor' => [RoleTemplate::Editor, false]]);

it('still closes it to an editor of one site who is an author on the site that shows it', function (bool $atTheOtherSite): void {
    ['site' => $site, 'layout' => $layout, 'banner' => $banner] = sharedWithLivePage();
    $elsewhere = Site::factory()->create();
    signInWithRole($elsewhere, RoleTemplate::Editor, ARRANGES_LAYOUTS);
    $person = signInWithRole($site, RoleTemplate::Author, ARRANGES_LAYOUTS);
    $person->assignRoleForSite($elsewhere, PersonOnSite::roleName(RoleTemplate::Editor));

    resolve(PermissionRegistrar::class)->setPermissionsTeamId($atTheOtherSite ? $elsewhere->id : $site->id);
    $person = User::query()->whereKey($person->id)->firstOrFail();

    expect(LayoutReviewGuard::requiresReview($person, $layout))->toBeTrue()
        ->and(LayoutReviewGuard::widgetRequiresReview($person, $banner))->toBeTrue();
})->with(['with that site open' => [false], 'with their own site open' => [true]]);

it('leaves the layout out of a bulk change they start, also when the queue runs it', function (): void {
    ['site' => $site, 'layout' => $layout] = sharedWithLivePage();
    $before = whatTheLivePageShows($layout);
    $criteria = LayoutBulkChangeCriteriaData::fromPayload(['layout_keys' => [$layout->key]]);
    $operation = LayoutBulkWidgetOperationData::fromPayload(['type' => LayoutBulkWidgetOperationType::MoveWidget->value, 'source_widget_key' => 'quote', 'target_widget_key' => 'banner', 'placement' => 'before']);
    $previewed = PreviewLayoutBulkChangeAction::run($criteria, $operation);
    $author = signInWithRole($site, RoleTemplate::Author, ARRANGES_LAYOUTS);
    $editor = signInWithRole($site, RoleTemplate::Editor, ARRANGES_LAYOUTS);
    auth()->logout();

    expect(PreviewLayoutBulkChangeAction::run($criteria, $operation, $author->id)->results()->count())->toBe(0);
    ApplyLayoutBulkChangeRunAction::run($previewed, $author->id);
    expect(whatTheLivePageShows($layout))->toBe($before);

    ApplyLayoutBulkChangeRunAction::run(PreviewLayoutBulkChangeAction::run($criteria, $operation, $editor->id), $editor->id);
    expect(whatTheLivePageShows($layout))->not->toBe($before);
});

it('does not let them change a live layout through a linked preset in their own', function (RoleTemplate $role, bool $changes): void {
    ['site' => $site, 'layout' => $layout] = sharedWithLivePage();
    $own = Layout::factory()->site($site)->create(['containers' => ['main' => ['meta' => ['colspan' => 12], 'widgets' => []]]]);
    test()->actingAsAdmin();
    Livewire::test(LayoutBuilder::class, ['layout' => $own, 'site' => $site])->call('saveLinkedLayoutPreset', ['main'], 'Shared area')->call('saveLayout');
    $usage = LayoutPresetUsage::query()->where('layout_id', $own->getKey())->firstOrFail();
    $usage->replicate()->forceFill(['layout_id' => $layout->getKey()])->save();
    $draft = Page::factory()->site($site)->layout($own)->withTranslations()->create(['visible_from' => PublishSentinel::draftValue(), 'visible_until' => null]);
    signInWithRole($site, $role, [...ARRANGES_LAYOUTS, ['view', 'LayoutPreset'], ['update', 'LayoutPreset']]);

    $builder = builderOn($draft)->call('saveLinkedContainer', ['key' => 'main', 'meta' => ['colspan' => 4, 'preset' => data_get($own->refresh()->containers, 'main.meta.preset')]], 'main');

    expect(LayoutPresetSyncRun::query()->count())->toBe(0);
    PutsEditorDraftLive::of($draft);

    expect(LayoutPresetSyncRun::query()->count())->toBe($changes ? 1 : 0)
        ->and(data_get($own->refresh()->containers, 'main.meta.colspan'))->toBe($changes ? 4 : 12);

    if (! $changes) {
        $builder->assertNotified(__('capell-layout-builder::message.layout_needs_publish_right'));
    }
})->with(['may not publish' => [RoleTemplate::Author, false], 'may publish' => [RoleTemplate::Editor, true]]);
