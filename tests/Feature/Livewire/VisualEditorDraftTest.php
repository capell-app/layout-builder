<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\PublishDuePageDraftsAction;
use Capell\Admin\Actions\Pages\PublishPageDraftAction;
use Capell\Admin\Actions\Pages\SchedulePageAction;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\ContentSections\Models\Section;
use Capell\Core\Actions\PageDrafts\SavePageDraftAction;
use Capell\Core\Enums\LayoutEnum;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Creator\LayoutCreator;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Data\ThemePresetData;
use Capell\Core\ThemeStudio\Settings\ThemeStudioSettings;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Capell\LayoutBuilder\Actions\EditorDrafts\PublishEditorDraftAction;
use Capell\LayoutBuilder\Actions\EditorDrafts\SaveEditorDraftAction;
use Capell\LayoutBuilder\Actions\EditorDrafts\SetPageDatesAction;
use Capell\LayoutBuilder\Exceptions\LayoutNeedsPublishRightException;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Livewire\Filament\Support\LayoutBuilderActionFactory;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\CapellLayoutManager;
use Capell\LayoutBuilder\Support\Creator\WidgetCreator;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftPart;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftRows;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Capell\LayoutBuilder\Tests\Fixtures\PersonOnSite;
use Capell\LayoutBuilder\Tests\Support\PutsEditorDraftLive;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Filament\Http\Middleware\Authenticate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\get;
use function Pest\Laravel\withoutMiddleware;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class, TestingFrontend::class);

/*
 * Save keeps a draft and Publish puts it live. Whatever somebody changes in the visual editor, visitors go on seeing the page
 * as it was, and then see all of it at once.
 */

beforeEach(function (): void {
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
    Storage::fake('public');
    test()->actingAsAdmin();
});

afterEach(fn () => CapellLayoutManager::clearContainerWidgets());

/**
 * A live page with a banner that has a picture, a list with a section in it, and the page's text.
 *
 * @return array{page: Page, layout: Layout, banner: Widget, list: Widget, section: Section}
 */
function draftedPage(): array
{
    $language = Language::factory()->english()->create();
    $site = Site::factory()->language($language)->withTranslations([$language], siteDomainData: ['domain' => 'localhost', 'path' => null])->create();
    $widgets = resolve(WidgetCreator::class);
    $widgets->pageContentWidget();

    $banner = $widgets->defaultWidget();
    $list = $widgets->apCtaSectionWidget();
    $banner->update(['name' => 'Welcome']);
    $list->update(['name' => 'Reviews']);

    foreach (['Come and see us' => $banner, 'What people say' => $list] as $title => $widget) {
        $widget->translations()->delete();
        Translation::factory()->translatable($widget)->language($language)->create(['title' => $title, 'content' => '<p>Every day from nine.</p>', 'meta' => []]);
    }

    $banner->addMedia(UploadedFile::fake()->image('harbour.jpg', 40, 40))->toMediaCollection('image', 'public');
    $layout = resolve(LayoutCreator::class)->create(LayoutEnum::Default);
    $layout->forceFill(['name' => 'Home', 'site_id' => $site->getKey(), 'default' => false, 'containers' => [
        'main' => ['widgets' => [
            ['widget_key' => $banner->key, 'occurrence' => 1],
            ['widget_key' => $list->key, 'occurrence' => 1],
            ['widget_key' => 'page-content', 'occurrence' => 1],
        ]],
        'aside' => ['widgets' => []],
    ]])->save();
    $page = draftedPageOn($layout, $language, 'First page', 'first');
    $section = Section::factory()->site($site)->create(['name' => 'Opening hours']);
    Translation::factory()->translatable($section)->language($language)->create(['title' => 'Open from nine', 'content' => '<p>Until five.</p>']);
    draftedItem($page, $list, $section);

    return ['page' => $page, 'layout' => $layout->refresh(), 'banner' => $banner->refresh(), 'list' => $list->refresh(), 'section' => $section];
}

function draftedPageOn(Layout $layout, Language $language, string $title, string $slug): Page
{
    return Page::factory()->site(Site::query()->findOrFail($layout->site_id))->layout($layout)->withTranslations(
        [$language],
        data: ['title' => $title, 'content' => '<p>Words of ' . $title . '</p>', 'meta' => ['hero_title' => 'Hello']],
        slug: $slug,
    )->create(['name' => $title, 'visible_from' => now()->subDay(), 'visible_until' => null])->refresh();
}

function draftedItem(Page $page, Widget $list, Section $section): WidgetAsset
{
    return WidgetAsset::factory()->create([
        'widget_id' => $list->getKey(), 'pageable_type' => $page->getMorphClass(), 'pageable_id' => $page->getKey(),
        'container' => 'main', 'occurrence' => 1, 'asset_type' => $section->getMorphClass(), 'asset_id' => $section->getKey(), 'workspace_id' => 0,
    ]);
}

function draftedEditor(Page $page, bool $fullScreen = true): Testable
{
    CapellLayoutManager::clearContainerWidgets();

    return Livewire::test(LayoutBuilder::class, [
        'siteId' => $page->site_id, 'layoutId' => $page->refresh()->layout_id, 'pageId' => $page->getKey(), 'pageClass' => Page::class, 'fullScreen' => $fullScreen,
    ]);
}

/**
 * Somebody who may arrange pages of this site. An Author may not publish them.
 *
 * @param  list<string>  $layouts  what they may do with layouts
 */
function draftedAuthor(Site $site, RoleTemplate $role = RoleTemplate::Author, array $layouts = ['create', 'update']): User
{
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate(CapellPermission::PublishPage->name());

    return PersonOnSite::signIn(test()->createUser(), $site, $role, [
        ...array_map(static fn (string $ability): array => [$ability, 'Layout'], $layouts), ['view', 'Widget'], ['update', 'Widget'], ['view', 'Section'], ['update', 'Section'],
    ]);
}

/** Everything stored, except the draft with its pictures and who holds the page. */
function draftedLiveRows(string ...$besides): string
{
    $rows = [];

    foreach (array_diff(Schema::getTableListing(schemaQualified: false), ['page_drafts', 'content_locks', 'cache', 'cache_locks', 'sessions', 'site_domain_claim_locks', ...$besides]) as $table) {
        $rows[$table] = DB::table($table)
            ->when($table === 'media', static fn (Builder $media): Builder => $media->where('model_type', '!=', (new PageDraft)->getMorphClass()))
            ->get()->map(static fn (object $row): string => (string) json_encode($row))->sort()->values()->all();
    }

    return (string) json_encode(array_filter($rows), JSON_PRETTY_PRINT);
}

function draftedVisit(Page $page): string
{
    app()->forgetScopedInstances();
    Facade::clearResolvedInstances();
    CapellLayoutManager::clearContainerWidgets();
    $url = PageUrl::query()->where('pageable_id', $page->getKey())->where('pageable_type', $page->getMorphClass())->firstOrFail();
    $html = (string) get($url->fullUrl() . '?without_html_cache=1')->assertOk()->getContent();
    preg_match('/<body\b.*<\/body>/s', $html, $body);

    return (string) preg_replace(['/\bnonce="[^"]*"/', '/name="_token" value="[^"]*"/', '/<script\b.*?<\/script>/s'], '', $body[0] ?? '');
}

/** The draft of a page that has one. */
function draftedIn(Page $page): PageDraft
{
    return PageDraft::of($page) ?? throw new RuntimeException('The page has no draft.');
}

/** @return array<array-key, mixed> what the draft has from the editor, or from the page form */
function draftedPart(Page $page, string $key = EditorDraftPart::KEY): array
{
    return PageDraft::of($page)?->part($key) ?? [];
}

/** @return array<array-key, mixed> the widgets in an area, in their order */
function draftedOrder(mixed $containers, string $area = 'main'): array
{
    return Arr::pluck((array) data_get($containers, $area . '.widgets'), 'widget_key');
}

function draftedTitle(Page|Section|Widget $owner): mixed
{
    return Translation::query()->whereMorphedTo('translatable', $owner)->sole()->title;
}

/**
 * The heading, a new picture, the words of a section and the order of the page, each saved the way the editor saves it.
 *
 * @param  array{page: Page, layout: Layout, banner: Widget, list: Widget, section: Section}  $fixture
 */
function draftEverything(array $fixture): void
{
    $editor = draftedEditor($fixture['page']);
    $editor->call('saveCanvasWidgetHeading', 'main', 0, $fixture['banner']->getKey(), 'Open all summer')->assertReturned(true);
    $editor->call('openInspectorWidget', 'main', 0)
        ->set('inspectorWidgetData.image', [])
        ->set('inspectorWidgetData.image.' . Str::uuid(), UploadedFile::fake()->image('beach.jpg', 60, 60))
        ->call('saveInspector', false, true)
        ->assertHasNoErrors();
    $editor->call('openInspectorWidget', 'main', 1);
    $editor->set('inspectorWordsData.asset.translations.record-' . $fixture['section']->translations()->sole()->id . '.title', 'Open from ten')
        ->call('saveInspector', true, false)
        ->assertHasNoErrors();
    $editor->call('moveWidgetDown', 'main', 0)->call('moveWidgetDown', 'main', 1)->call('saveLayout')->assertHasNoErrors();
}

/** The editor as somebody opens it again: the buttons of the bar are the builder's own. */
function draftedBar(Page $page): Testable
{
    app()->forgetScopedInstances();

    return draftedEditor($page);
}

it('leaves the live page alone when somebody saves, and shows the draft to whoever comes back', function (): void {
    $fixture = draftedPage();
    ['page' => $page, 'banner' => $banner, 'section' => $section] = $fixture;
    $seen = draftedVisit($page);
    $rows = draftedLiveRows();

    draftEverything($fixture);

    $draft = draftedIn($page);
    expect(draftedLiveRows())->toBe($rows)
        ->and(draftedVisit($page))->toBe($seen)
        ->and(draftedPart($page))->not->toBe([])
        ->and($draft->media()->count())->toBe(1)
        ->and(resolve(EditorDraftPart::class)->changes(draftedPart($page)))->toEqualCanonicalizing(['Welcome', 'Opening hours', 'Layout'])
        ->and(DB::transactionLevel())->toBe(1);

    $again = draftedEditor($page);
    expect(draftedOrder($again->get('containers')))->toBe([$fixture['list']->key, 'page-content', $banner->key]);
    $again->call('openInspectorWidget', 'main', 2);
    expect(json_encode($again->get('inspectorWidgetData')))->toContain('Open all summer');
    $again->call('openInspectorWidget', 'main', 0);
    expect(json_encode($again->get('inspectorWordsData')))->toContain('Open from ten')
        // Looking is not saving.
        ->and(draftedIn($page)->revision)->toBe($draft->revision)
        ->and(draftedTitle($section))->toBe('Open from nine');
});

it('says at once that changes wait and offers to publish them, without opening the editor again', function (): void {
    ['page' => $page, 'banner' => $banner] = draftedPage();
    $editor = draftedEditor($page)->assertDontSee(__('capell-admin::page_saving.waiting'));

    $editor->call('saveCanvasWidgetHeading', 'main', 0, $banner->getKey(), 'Open all summer')
        ->assertReturned(true)
        ->assertSee(__('capell-admin::page_saving.waiting'));
});

it('gives the site another theme and other colours at once, and keeps the draft of the page a draft', function (): void {
    // Bug caught: a demo's layout was let go of the old theme in the page's draft only, so visitors kept the old look.
    foreach (['drafted-now' => 'Harbour', 'drafted-next' => 'Meadow'] as $key => $name) {
        resolve(ThemeRegistry::class)->register(new ThemeDefinitionData(
            key: $key,
            name: $name,
            description: 'Theme for the draft test.',
            package: 'capell-app/' . $key,
            previewImage: '/theme.webp',
            tags: [],
            bestFit: [],
            presets: [new ThemePresetData('default', 'Default', 'Default.', '/theme.webp', values: ['primaryColor' => '#1c1917'])],
        ));
        Theme::factory()->createOne(['key' => $key, 'name' => $name, 'status' => true]);
    }

    $fixture = draftedPage();
    ['page' => $page, 'layout' => $layout, 'section' => $section] = $fixture;
    Site::query()->findOrFail($page->site_id)->update(['theme_id' => Theme::query()->where('key', 'drafted-now')->sole()->id]);
    $page = $page->refresh()->unsetRelation('site');
    $layout->update([
        'theme_id' => Site::query()->findOrFail($page->site_id)->theme_id,
        'meta' => [...$layout->meta ?? [], 'theme_demo' => ['theme_key' => 'drafted-now']],
    ]);
    draftEverything(['page' => $page] + $fixture);
    $part = draftedPart($page);
    $containers = $layout->refresh()->containers;

    $editor = draftedEditor($page)->callAction('themeSettings');
    $editor->assertSee(__('capell-layout-builder::message.theme_applies_to_every_page'))
        ->set('themeData.primaryColor', '#0b3d2e')
        ->call('saveTheme');
    $settings = resolve(ThemeStudioSettings::class);
    $settings->refresh();
    expect(data_get($settings->themeOverrides, 'drafted-now.primaryColor'))->toBe('#0b3d2e')
        ->and(draftedPart($page))->toEqual($part);

    $editor->callAction('changeSiteTheme', ['theme' => 'drafted-next'])
        ->assertHasNoActionErrors()
        ->assertRedirect(VisualEditorPage::urlFor($page));

    expect(Site::query()->findOrFail($page->site_id)->theme?->key)->toBe('drafted-next')
        ->and(draftedPart($page))->toEqual($part)
        ->and($layout->refresh()->theme_id)->toBeNull()
        ->and($layout->containers)->toBe($containers)
        ->and(draftedTitle($section))->toBe('Open from nine')
        ->and(draftedOrder(draftedEditor($page)->get('containers'))[1])->toBe('page-content');
});

it('hides a widget in the draft only, and from visitors once it is published', function (): void {
    ['page' => $page, 'layout' => $layout] = draftedPage();
    $seen = draftedVisit($page);
    $stored = $layout->containers;
    expect($seen)->toContain('Come and see us');

    draftedEditor($page)->call('toggleWidgetHidden', 'main', 0)->call('saveLayout')->assertHasNoErrors();

    expect(draftedVisit($page))->toBe($seen)
        ->and($layout->refresh()->containers)->toBe($stored);

    draftedBar($page)->assertSet('containers.main.widgets.0.meta.hidden', true)
        ->callAction('publishPage')->assertHasNoErrors();

    expect(draftedVisit($page))->not->toContain('Come and see us')
        ->toContain('What people say')
        ->and(data_get($layout->refresh()->containers, 'main.widgets.0.meta.hidden'))->toBeTrue();
});

it('publishes words, picture and layout together', function (): void {
    $fixture = draftedPage();
    ['page' => $page, 'layout' => $layout, 'banner' => $banner, 'section' => $section, 'list' => $list] = $fixture;
    draftEverything($fixture);
    $picture = PageDraft::of($page)?->media()->sole();

    draftedBar($page)->assertActionVisible('publishPage')->callAction('publishPage')->assertHasNoErrors();

    $seen = draftedVisit($page);
    expect(PageDraft::query()->count())->toBe(0)
        ->and($seen)->toContain('Open all summer')->not->toContain('Come and see us')
        ->and($banner->refresh()->getMedia('image')->sole()->file_name)->toBe($picture?->file_name)
        ->and(draftedTitle($section))->toBe('Open from ten')
        ->and(draftedOrder($layout->refresh()->containers))->toBe([$list->key, 'page-content', $banner->key]);
    Storage::disk('public')->assertExists($banner->getMedia('image')->sole()->getPathRelativeToRoot());
});

it('publishes nothing when one of the changes cannot be written', function (): void {
    $fixture = draftedPage();
    ['page' => $page] = $fixture;
    draftEverything($fixture);
    $rows = draftedLiveRows();
    Translation::updating(static function (Translation $words): void {
        throw_if($words->title === 'Open from ten', RuntimeException::class, 'The disk is full.');
    });

    expect(fn (): Testable => draftedBar($page)->callAction('publishPage'))->toThrow(RuntimeException::class, 'The disk is full.')
        ->and(draftedLiveRows())->toBe($rows)
        ->and(draftedPart($page))->not->toBe([]);
});

it('asks before it replaces what somebody changed on the live page since', function (): void {
    $fixture = draftedPage();
    ['page' => $page, 'section' => $section] = $fixture;
    draftEverything($fixture);
    $section->translations()->sole()->update(['title' => 'Closed on Monday']);

    $bar = draftedBar($page)->callAction('publishPage')->assertActionMounted('answerSaveQuestion')->assertMountedActionModalSee('Opening hours');
    expect(draftedTitle($section))->toBe('Closed on Monday');

    // A change after the question asks again: this person has not seen it.
    $section->translations()->sole()->update(['title' => 'Closed on Tuesday']);
    $bar->callMountedAction()->assertActionMounted('answerSaveQuestion');
    expect(draftedTitle($section))->toBe('Closed on Tuesday');

    $bar->callMountedAction();
    expect(draftedTitle($section))->toBe('Open from ten');
});

it('keeps one draft for the page form and the editor, and publishes the heading typed here', function (): void {
    ['page' => $page, 'banner' => $banner] = draftedPage();
    $banner->forceFill(['meta' => [...($banner->meta ?? []), 'component' => 'hero']])->save();
    $words = $page->translations()->sole();
    $form = ['name' => 'First page', 'translations' => ['record-' . $words->id => ['meta' => ['hero_title' => 'Hello']]]];
    $draft = SavePageDraftAction::run($page, auth()->user(), ['form' => $form], null);

    draftedEditor($page)->call('saveCanvasWidgetHeading', 'main', 0, $banner->getKey(), 'Open all summer')->assertReturned(true);

    expect(PageDraft::query()->count())->toBe(1)
        ->and(draftedIn($page)->parts)->toHaveKeys(['form', 'editor'])
        ->and(draftedIn($page)->revision)->not->toBe($draft?->revision)
        ->and(draftedPart($page, 'form'))->toBe($form);
});

it('publishes the heading of a Hero, and does not take the way the page form keeps it for a change on the live page', function (): void {
    // Bug caught: after the page form had saved the draft, publishing asked about changes that nobody had made.
    ['page' => $page, 'layout' => $layout, 'banner' => $banner] = draftedPage();
    $banner->translations()->delete();
    DB::table('widgets')->where('id', $banner->id)->update(['key' => 'hero', 'name' => 'Hero']);
    $layout->update(['containers' => ['main' => ['widgets' => [['widget_key' => 'hero', 'occurrence' => 1], ['widget_key' => 'page-content', 'occurrence' => 1]]]]]);
    $words = $page->translations()->sole();
    $words->update(['meta' => ['slug' => 'first', 'hero' => '<p>Hello</p>']]);
    draftedEditor($page)->call('openInspectorWidget', 'main', 0)
        ->assertSet('inspectorWidgetData.page_headline', 'Hello')->set('inspectorWidgetData.page_headline', 'Open all summer')
        ->call('saveInspector', false, true)->assertHasNoErrors();
    expect(data_get($words->refresh()->meta, 'hero'))->toBe('<p>Hello</p>');
    ContentLock::query()->delete();
    Livewire::test(EditPage::class, ['record' => $page->getKey()])->set('data.translations.record-' . $words->id . '.title', 'Winter hours')->callAction('saveDraft');
    ContentLock::query()->delete();

    expect(data_get(draftedPart($page, 'form'), 'translations.record-' . $words->id . '.meta.hero'))->toBeArray()
        ->and(draftedPart($page)['headline'] ?? [])->not->toBe([]);
    draftedBar($page)->callAction('publishPage')->assertHasNoErrors()->assertActionNotMounted('answerSaveQuestion');

    expect(draftedTitle($page))->toBe('Winter hours')
        ->and(data_get($words->refresh()->meta, 'hero'))->toContain('Open all summer');
});

it('says what a colleague typed in the page form before somebody publishes it from the editor', function (): void {
    ['page' => $page, 'banner' => $banner] = draftedPage();
    $colleague = User::factory()->create(['name' => 'Cleo Colleague']);
    $words = $page->translations()->sole();
    SavePageDraftAction::run($page, auth()->user(), ['form' => ['name' => 'First page', 'translations' => ['record-' . $words->id => ['title' => 'Winter hours', 'content' => '<p>Words of First page</p>']]]], null);
    PageDraft::of($page)?->forceFill(['saved_by' => $colleague->id])->save();
    draftedEditor($page)->call('saveCanvasWidgetHeading', 'main', 0, $banner->getKey(), 'Open all summer')->assertReturned(true);

    $line = 'This draft also has changes from the page form, which you do not see here: title “Winter hours”. Publish puts them live too.';
    app()->forgetScopedInstances();
    Livewire::test(VisualEditorPage::class, ['record' => $page->getKey()])->assertSee($line)->assertSeeHtml('data-layout-builder-surface="page-form-changes"');
});

it('says in the page form that changes wait, and puts those of the editor live with it', function (): void {
    ['page' => $page, 'banner' => $banner] = draftedPage();
    draftedEditor($page)->call('saveCanvasWidgetHeading', 'main', 0, $banner->getKey(), 'Open all summer')->assertReturned(true);
    // Somebody else opens the form after the first person left.
    ContentLock::query()->delete();
    app()->forgetScopedInstances();
    test()->actingAsAdmin();

    Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->assertSee(__('capell-admin::page_saving.waiting'))
        ->call('save')
        ->assertHasNoErrors();

    expect(draftedTitle($banner))->toBe('Open all summer')
        ->and(PageDraft::query()->count())->toBe(0);
});

it('keeps a section that was made and not placed yet, and one that was taken off the page', function (): void {
    ['page' => $page, 'list' => $list] = draftedPage();
    // The type of a first section is made for the whole site.
    $rows = draftedLiveRows('blueprints');
    $editor = draftedEditor($page)->mountAction('addAsset', ['containerKey' => 'main', 'widgetIndex' => 1, 'type' => 'section']);
    $words = 'mountedActions.0.data.asset.translations.' . array_key_first((array) $editor->get('mountedActions.0.data.asset.translations'));
    $editor->set('mountedActions.0.data.asset.name', 'Parking')->set($words . '.title', 'Park behind the shop')->callMountedAction()->assertHasNoErrors();
    expect(draftedLiveRows('blueprints'))->toBe($rows);

    // The panel asks again before the layout is saved.
    $editor->call('openInspectorWidget', 'main', 1)->call('saveLayout')->assertHasNoErrors();
    expect(draftedLiveRows('blueprints'))->toBe($rows)
        ->and(resolve(EditorDraftPart::class)->changes(draftedPart($page)))->toContain('Parking');

    draftedEditor($page)->call('removeWidget', 'main', 1)->call('saveLayout')->assertHasNoErrors();
    expect(resolve(EditorDraftPart::class)->changes(draftedPart($page)))->toContain('Parking');

    draftedBar($page)->callAction('publishPage')->assertHasNoErrors();
    expect(draftedTitle(Section::query()->where('name', 'Parking')->sole()))->toBe('Park behind the shop')
        ->and(WidgetAsset::query()->where('widget_id', $list->id)->where('container', 'main')->count())->toBe(0);
});

it('puts a new item after the last one when items were taken away before it', function (): void {
    ['page' => $page] = draftedPage();
    WidgetAsset::query()->update(['order' => 7]);
    $editor = draftedEditor($page)->mountAction('addAsset', ['containerKey' => 'main', 'widgetIndex' => 1, 'type' => 'section']);
    $words = 'mountedActions.0.data.asset.translations.' . array_key_first((array) $editor->get('mountedActions.0.data.asset.translations'));
    $editor->set('mountedActions.0.data.asset.name', 'Parking')->set($words . '.title', 'Park behind the shop')->callMountedAction()->assertHasNoErrors();
    $itemsInOrder = static fn (): array => array_column((array) $editor->get('assets.main.1'), 'asset_id');
    $asAdded = $itemsInOrder();

    // The panel loads the items again, by their order.
    $editor->call('openInspectorWidget', 'main', 1);

    expect($asAdded)->toHaveCount(2)
        ->and($itemsInOrder())->toBe($asAdded)
        ->and(array_column((array) $editor->get('assets.main.1'), 'order'))->toBe([7, 8]);
});

it('keeps what a package makes from a saved section out of the tables that visitors are answered from', function (): void {
    $fixture = draftedPage();
    Schema::create('drafted_index_lines', static function (Blueprint $table): void {
        $table->id();
        $table->string('words');
        $table->timestamps();
    });
    $line = new class extends Model
    {
        /** @use HasFactory<Factory<static>> */
        use HasFactory;

        protected $table = 'drafted_index_lines';

        protected $guarded = [];
    };
    Translation::saved(static fn (Translation $words) => $line->newInstance(['words' => (string) $words->title])->save());

    draftEverything($fixture);

    expect(DB::table('drafted_index_lines')->count())->toBe(0);
});

it('does not save over a draft that a colleague saved in the meantime', function (): void {
    ['page' => $page, 'banner' => $banner] = draftedPage();
    $mine = draftedEditor($page);
    $theirs = draftedEditor($page);
    $theirs->call('saveCanvasWidgetHeading', 'main', 0, $banner->getKey(), 'Their heading')->assertReturned(true);
    $before = draftedIn($page)->toArray();

    $mine->call('saveCanvasWidgetHeading', 'main', 0, $banner->getKey(), 'My heading')->assertHasErrors('pageDraft')->assertNotified();

    expect(draftedIn($page)->toArray())->toBe($before)
        ->and(draftedTitle($banner))->toBe('Come and see us');
});

it('takes the items of every page on a shared layout along, and names those pages first', function (): void {
    ['page' => $page, 'layout' => $layout, 'list' => $list] = draftedPage();
    $other = draftedPageOn($layout, Language::query()->sole(), 'Second page', 'second');
    $theirs = Section::factory()->site($page->site)->create(['name' => 'Theirs']);
    $item = draftedItem($other, $list, $theirs);

    draftedEditor($page)->call('moveWidgetToContainer', 'main', 1, 'aside')->call('saveLayout')->assertHasNoErrors();
    expect($item->refresh()->container)->toBe('main');

    $bar = draftedBar($page)->callAction('publishPage')->assertActionMounted('answerSaveQuestion')->assertMountedActionModalSee('Second page');
    expect($item->refresh()->container)->toBe('main');

    $bar->callMountedAction()->assertActionNotMounted('answerSaveQuestion');
    expect($item->refresh()->container)->toBe('aside')
        ->and(draftedOrder($layout->refresh()->containers, 'aside'))->toBe([$list->key]);
});

it('leaves the items of every page where they are when the page has another layout now', function (bool $isOpenedAgain): void {
    // Bug caught: the old layout stayed as it was, and the items on it went to an area without their widget.
    ['page' => $page, 'layout' => $layout, 'banner' => $banner, 'list' => $list] = draftedPage();
    $other = draftedPageOn($layout, Language::query()->sole(), 'Second page', 'second');
    $item = draftedItem($other, $list, Section::factory()->site($page->site)->create(['name' => 'Theirs']));
    draftedEditor($page)->call('moveWidgetToContainer', 'main', 1, 'aside')->call('saveLayout')->assertHasNoErrors();
    $own = Layout::factory()->site(Site::query()->sole())->create(['containers' => $layout->refresh()->containers]);
    DB::table($page->getTable())->where('id', $page->id)->update(['layout_id' => $own->id]);

    if ($isOpenedAgain) {
        draftedEditor($page)->call('saveCanvasWidgetHeading', 'main', 0, $banner->getKey(), 'Open all summer')->assertReturned(true);
    }

    // First the other pages, then what changed on the live page since.
    draftedBar($page)->callAction('publishPage')->assertActionMounted('answerSaveQuestion')
        ->callMountedAction()->assertActionMounted('answerSaveQuestion')->assertMountedActionModalSee(__('capell-admin::page_drafts.live_changed_replace'))
        ->callMountedAction()->assertActionNotMounted('answerSaveQuestion');

    expect(draftedPart($page))->toBe([])
        ->and($item->refresh()->container)->toBe('main')
        ->and(WidgetAsset::query()->where('pageable_id', $page->id)->sole()->container)->toBe('main')
        ->and(draftedOrder($layout->refresh()->containers, 'aside'))->toBe([]);
})->with(['published as it was' => false, 'saved again on the new layout' => true]);

it('keeps an area in its place when it gets another name', function (): void {
    // Bug caught: the area went to the end of the page, for visitors too.
    ['page' => $page, 'layout' => $layout, 'banner' => $banner, 'list' => $list] = draftedPage();

    draftedEditor($page)->call('saveContainer', ['key' => 'top', 'meta' => []], 'main')
        ->call('saveLayout')->assertHasNoErrors();
    expect(array_keys($layout->refresh()->containers ?? []))->toBe(['main', 'aside']);

    draftedBar($page)->callAction('publishPage')->assertHasNoErrors();
    expect(array_keys($layout->refresh()->containers ?? []))->toBe(['top', 'aside'])
        ->and(draftedOrder($layout->containers, 'top'))->toBe([$banner->key, $list->key, 'page-content'])
        ->and(WidgetAsset::query()->where('pageable_id', $page->id)->sole()->container)->toBe('top');
});

it('deletes the draft with the pictures only it had', function (): void {
    $fixture = draftedPage();
    ['page' => $page] = $fixture;
    $rows = draftedLiveRows();
    draftEverything($fixture);
    $picture = PageDraft::of($page)?->media()->sole();

    draftedBar($page)->callAction('discardPageDraft');

    expect(PageDraft::query()->count())->toBe(0)
        ->and(draftedLiveRows())->toBe($rows)
        ->and(Media::query()->find($picture?->id))->toBeNull();
});

it('lets somebody without the publish right save a page nobody sees yet, and not publish it', function (): void {
    ['page' => $page, 'layout' => $layout] = draftedPage();
    $page->forceFill(['visible_from' => PublishSentinel::draftValue()])->save();
    $person = draftedAuthor(Site::query()->sole());

    $before = $layout->refresh()->containers;
    $editor = draftedEditor($page)->call('moveWidgetDown', 'main', 0)->call('saveLayout')->assertOk()->assertHasNoErrors();

    expect(draftedIn($page)->saved_by)->toEqual($person->id)
        ->and(draftedPart($page)['rows'] ?? [])->not->toBe([])
        ->and($layout->refresh()->containers)->toBe($before);
    draftedBar($page)->assertActionHidden('publishPage');

    // Bug caught: the answer to a save said that visitors still see the live page, and there is none.
    $builder = $editor->instance();
    throw_unless($builder instanceof LayoutBuilder);
    expect($builder->savedText('capell-layout-builder::message.layout_saved'))->toBe(__('capell-admin::page_saving.draft_saved'));
});

it('keeps in the draft what somebody without the publish right types while the page goes live', function (): void {
    ['page' => $page, 'section' => $section] = draftedPage();
    $page->forceFill(['visible_from' => PublishSentinel::draftValue()])->save();
    draftedAuthor(Site::query()->sole());
    $field = 'inspectorWordsData.asset.translations.record-' . $section->translations()->sole()->id . '.title';
    $editor = draftedEditor($page)->call('openInspectorWidget', 'main', 1)->set($field, 'Open from ten');

    // Somebody else publishes the page while they type.
    DB::table('pages')->where('id', $page->id)->update(['visible_from' => now()->subDay()]);
    $rows = draftedLiveRows();
    $editor->callAction('savePageDraft')->assertHasNoErrors()->assertSet($field, 'Open from ten');

    expect(draftedLiveRows())->toBe($rows)
        ->and(json_encode(draftedPart($page)))->toContain('Open from ten');
});

it('shows somebody who may not change a live page that page, and does not call it empty', function (): void {
    // Bug caught: "No editable content has been attached to this layout yet", on a page that visitors read.
    ['page' => $page, 'layout' => $layout] = draftedPage();
    $layout->update(['containers' => ['main' => ['widgets' => [['widget_key' => 'page-content', 'occurrence' => 1]]]]]);
    DB::table('site_domains')->update(['default' => true]);
    draftedAuthor(Site::query()->sole());
    // Their changes wait in a copy of the page, which the visual editor does not open.
    app()->instance(PageReviewGuard::HANDLER, new class
    {
        public function stageForReview(): bool
        {
            return true;
        }
    });
    $isEmpty = __('capell-layout-builder::message.content_inventory_empty');
    $editor = draftedEditor($page)->assertDontSee($isEmpty);

    expect(preg_match('/<iframe\s+src="([^"]+)"[^>]*\sinert\s[^>]*data-layout-builder-surface="page-as-it-is"/', $editor->html(), $found))->toBe(1);
    // The test's person cannot sign in to the panel. What the page itself asks of them still counts.
    withoutMiddleware(Authenticate::class);
    get(html_entity_decode($found[1] ?? ''))->assertOk()->assertSee('First page');

    draftedEditor($page, fullScreen: false)
        ->assertSee(__('capell-layout-builder::message.widgets_not_yours_to_change'))
        ->assertDontSee($isEmpty);
});

it('offers the unsaved changes somebody left before the update, and saves them in the draft', function (): void {
    ['page' => $page, 'layout' => $layout, 'list' => $list, 'banner' => $banner] = draftedPage();
    $rows = draftedLiveRows();
    // They were kept for the person and the layout, as they are where nothing goes in a draft.
    draftedEditor($page, fullScreen: false)->call('moveWidgetDown', 'main', 0);

    draftedEditor($page)->assertSet('unsavedLayoutDraftAvailable', true)
        ->call('restoreUnsavedLayoutDraft')->call('saveLayout')->assertHasNoErrors();

    expect(draftedLiveRows())->toBe($rows)
        ->and(draftedPart($page))->not->toBe([]);
    draftedEditor($page)->assertSet('unsavedLayoutDraftAvailable', false);

    draftedBar($page)->callAction('publishPage')->assertHasNoErrors();
    expect(draftedOrder($layout->refresh()->containers))->toBe([$list->key, $banner->key, 'page-content']);
});

it('asks to write before it reads, so that SQLite lets it wait for somebody else who saves', function (): void {
    // Bug caught: the canvas and a save at the same moment ended in "database is locked", and the change was refused.
    ['page' => $page, 'layout' => $layout] = draftedPage();
    $world = resolve(EditorDraftWorld::class);
    DB::enableQueryLog();
    $world->enter($page, $layout->id, null);
    $first = DB::getQueryLog()[0]['query'];
    $world->abandon();

    expect($first)->toStartWith('update');
})->skip(fn (): bool => DB::connection()->getDriverName() !== 'sqlite', 'The other databases lock rows.');

it('does not let somebody with one of two sites publish words that the other site shows too', function (): void {
    // Bug caught: only a changed widget was asked about. Its words and pictures, and those of a section, went live unasked.
    ['page' => $page, 'banner' => $banner] = draftedPage();
    Layout::factory()->site(Site::factory()->create())->create(['containers' => ['main' => ['widgets' => [['widget_key' => $banner->key, 'occurrence' => 1]]]]]);
    draftedEditor($page)->call('saveCanvasWidgetHeading', 'main', 0, $banner->getKey(), 'Open all summer')->assertReturned(true);
    // The administrator has left the page.
    ContentLock::query()->delete();
    draftedAuthor(Site::query()->findOrFail($page->site_id), RoleTemplate::Editor);

    expect(static function () use ($page): void {
        PutsEditorDraftLive::of($page);
    })->toThrow(AuthorizationException::class, 'Welcome')
        ->and(draftedTitle($banner))->toBe('Come and see us')
        ->and(draftedPart($page))->not->toBe([]);
});

it('does not let somebody with one of two sites publish words of a section that a widget shows on the other site too', function (): void {
    // Bug caught: only pages that have the section themselves were asked about, and not the widget that shows it on every page.
    ['page' => $page, 'list' => $list, 'section' => $section] = draftedPage();
    WidgetAsset::factory()->widget($list)->asset($section)->create(['workspace_id' => 0]);
    Layout::factory()->site(Site::factory()->create())->create(['containers' => ['main' => ['widgets' => [['widget_key' => $list->key, 'occurrence' => 1]]]]]);
    $change = ['was' => ['title' => 'Open from nine'], 'now' => ['title' => 'Open from ten']];
    SavePageDraftAction::run($page, auth()->user(), [EditorDraftPart::KEY => ['layout' => $page->layout_id, 'rows' => [Translation::class => [$section->translations()->sole()->id => $change]], 'headline' => []]], null);
    draftedAuthor(Site::query()->findOrFail($page->site_id), RoleTemplate::Editor);

    expect(static function () use ($page): void {
        PutsEditorDraftLive::of($page);
    })->toThrow(AuthorizationException::class, 'Opening hours')
        ->and(draftedTitle($section))->toBe('Open from nine');
});

it('lets somebody with one of two sites publish the picture of an item that only their page has', function (): void {
    // Bug caught: the picture counted as a change of the widget, which the other site shows too, so Publish was refused.
    ['page' => $page, 'list' => $list] = draftedPage();
    Layout::factory()->site(Site::factory()->create())->create(['containers' => ['main' => ['widgets' => [['widget_key' => $list->key, 'occurrence' => 1]]]]]);
    $picture = WidgetAsset::query()->where('pageable_id', $page->id)->sole()->addMedia(UploadedFile::fake()->image('pier.jpg', 40, 40))->toMediaCollection('image', 'public');
    $change = ['was' => ['name' => $picture->name], 'now' => ['name' => 'Pier at night']];
    SavePageDraftAction::run($page, auth()->user(), [EditorDraftPart::KEY => ['layout' => $page->layout_id, 'rows' => [Media::class => [$picture->id => $change]], 'headline' => []]], null);
    draftedAuthor(Site::query()->findOrFail($page->site_id), RoleTemplate::Editor);

    PutsEditorDraftLive::of($page);

    expect($picture->refresh()->name)->toBe('Pier at night');
});

it('counts the days of a removed picture in the bin from when the draft goes live', function (): void {
    // Bug caught: a draft older than thirty days went live, and the clean-up of that night deleted the file for good.
    ['page' => $page, 'section' => $section] = draftedPage();
    $picture = $section->addMedia(UploadedFile::fake()->image('pier.jpg', 40, 40))->toMediaCollection('image', 'public');
    $change = ['was' => ['deleted_at' => null], 'now' => ['deleted_at' => now()->subDays(40)->toDateTimeString()]];
    SavePageDraftAction::run($page, auth()->user(), [EditorDraftPart::KEY => ['layout' => $page->layout_id, 'rows' => [Media::class => [$picture->id => $change]], 'headline' => []]], null);

    PutsEditorDraftLive::of($page);

    expect(Media::onlyTrashed()->whereKey($picture->id)->where('deleted_at', '>', now()->subDay())->exists())->toBeTrue();
});

it('asks before the draft replaces the same item that a colleague put in the same place with other settings', function (): void {
    // Bug caught: the settings in the draft were dropped, by the next save as well as by Publish, and nobody was told.
    ['page' => $page, 'layout' => $layout, 'banner' => $banner] = draftedPage();
    $item = WidgetAsset::query()->where('pageable_id', $page->id)->sole();
    $row = [...(array) DB::table($item->getTable())->find($item->id), 'id' => $item->id + 1000, 'meta' => '{"tone":"warm"}'];
    $part = ['layout' => $layout->id, 'rows' => [WidgetAsset::class => [$row['id'] => ['was' => null, 'now' => $row]]], 'headline' => []];
    SavePageDraftAction::run($page, auth()->user(), [EditorDraftPart::KEY => $part], null);
    $item->update(['meta' => ['tone' => 'cold']]);

    // Somebody goes on with the draft. It shows the item as the draft has it, and says nothing about the other one yet.
    draftedEditor($page)->call('saveCanvasWidgetHeading', 'main', 0, $banner->getKey(), 'Open all summer')->assertReturned(true);
    expect(array_keys(EditorDraftWorld::rowsIn(draftedPart($page))[WidgetAsset::class] ?? []))->toBe([$row['id']]);

    $bar = draftedBar($page)->callAction('publishPage')->assertActionMounted('answerSaveQuestion')->assertMountedActionModalSee('Reviews');
    expect($item->refresh()->meta)->toBe(['tone' => 'cold']);

    // The colleague changed it again while this was asked.
    $item->update(['meta' => ['tone' => 'colder']]);
    $bar->callMountedAction()->assertActionMounted('answerSaveQuestion');
    expect($item->refresh()->meta)->toBe(['tone' => 'colder']);

    $bar->callMountedAction();
    expect(WidgetAsset::query()->where('pageable_id', $page->id)->sole()->meta)->toBe(['tone' => 'warm']);
});

it('asks before the draft replaces the picture a colleague gave the same item', function (): void {
    ['page' => $page, 'layout' => $layout] = draftedPage();
    $item = WidgetAsset::query()->where('pageable_id', $page->id)->sole();
    $row = [...(array) DB::table($item->getTable())->find($item->id), 'id' => $item->id + 1000];
    $part = ['layout' => $layout->id, 'rows' => [WidgetAsset::class => [$row['id'] => ['was' => null, 'now' => $row]]], 'headline' => []];
    SavePageDraftAction::run($page, auth()->user(), [EditorDraftPart::KEY => $part], null);
    $item->addMedia(UploadedFile::fake()->image('pier.jpg', 40, 40))->toMediaCollection('image', 'public');

    draftedBar($page)->callAction('publishPage')->assertActionMounted('answerSaveQuestion')->assertMountedActionModalSee('Reviews');
    expect($item->fresh())->not->toBeNull();
});

/**
 * Every kind of record a draft can change, and whether somebody with one site may publish that change when the record is
 *  - only on their site,
 *  - on another site too: the layout has no site, the preset is the other site's, whose layout has the widget and whose page
 *    has the section,
 *  - on every page of both sites, through a widget,
 *  - only on their site, while they may not arrange layouts.
 *
 * @return array<string, array{class-string<Model>|null, string, list<bool>}>
 */
function draftedRights(): array
{
    $isOfThisPage = [true, true, true, true];
    $isOfTheLayout = [true, true, true, false];
    $isOfTheWidget = [true, false, false, false];
    // The right to edit content is enough for what a widget says and shows.
    $isContentOfTheWidget = [true, false, false, true];
    $isOfTheSection = [true, false, false, true];

    return [
        'the heading of the page' => [null, 'page', $isOfThisPage],
        'the layout' => [Layout::class, 'layout', $isOfTheLayout],
        'a section preset in it' => [LayoutPreset::class, 'preset', [true, false, true, false]],
        'a widget' => [Widget::class, 'widget', $isOfTheWidget],
        'the words of a widget' => [Translation::class, 'widget', $isContentOfTheWidget],
        'the picture of a widget' => [Media::class, 'widget', $isContentOfTheWidget],
        "the words of a widget's picture" => [Translation::class, 'widget picture', $isContentOfTheWidget],
        'what is attached to a widget' => [AssetAttachment::class, 'widget', $isOfTheWidget],
        'an item every page shows' => [WidgetAsset::class, 'shared item', $isOfTheWidget],
        'the picture of an item every page shows' => [Media::class, 'shared item', $isOfTheWidget],
        'the words of the picture of an item every page shows' => [Translation::class, 'shared item picture', $isOfTheWidget],
        'a section' => [Section::class, 'section', $isOfTheSection],
        'the words of a section' => [Translation::class, 'section', $isOfTheSection],
        'the picture of a section' => [Media::class, 'section', $isOfTheSection],
        "the words of a section's picture" => [Translation::class, 'section picture', $isOfTheSection],
        'what is attached to a section' => [AssetAttachment::class, 'section', $isOfTheSection],
        'an item of this page alone' => [WidgetAsset::class, 'own item', $isOfThisPage],
        'the picture of an item of this page alone' => [Media::class, 'own item', $isOfThisPage],
        'the words of the picture of such an item' => [Translation::class, 'own item picture', $isOfThisPage],
    ];
}

/** @return Generator<string, array{class-string<Model>|null, string, int, bool}> */
function draftedRightsByPlace(): Generator
{
    foreach (draftedRights() as $record => [$class, $owner, $answers]) {
        foreach (['only on their site', 'on another site too', 'on every page of both sites', 'where they may not arrange layouts'] as $place => $where) {
            yield $record . ', ' . $where => [$class, $owner, $place, $answers[$place]];
        }
    }
}

/** Whether the visual editor opens the widget's content to whoever is signed in. */
function draftedPanelOpens(Page $page): bool
{
    return draftedEditor($page)->call('openInspectorWidget', 'main', 1)->get('inspectorWidgetData') !== null;
}

/** What the editor's own forms say about it now, asked of the live page by whoever is signed in. */
function draftedFormAllows(string $owner, Page $page, Widget $list): bool
{
    // Outcome: publishing from the visual editor lets nobody change more than the form of that record lets them change.
    $editor = draftedEditor($page, fullScreen: false)->instance();
    assert($editor instanceof LayoutBuilder);
    $item = WidgetAsset::query()->where('pageable_id', $page->id)->sole();
    $allows = static function (Closure $ask): bool {
        try {
            $ask();
        } catch (AuthorizationException|LayoutNeedsPublishRightException) {
            return false;
        }

        return true;
    };
    $words = static fn (): bool => $allows(static fn () => new LayoutBuilderActionFactory($editor)->assertCanChangeWidgetAssetContent($item, ['containerKey' => 'main', 'widgetIndex' => 1]));
    $arranges = $allows(static fn () => $editor->assertCanUpdateLayout());

    return match (Str::before($owner, ' picture')) {
        'page' => $allows(static fn () => $editor->assertCanEditContent()),
        'layout' => $arranges,
        'preset' => $arranges && $allows(static fn (): mixed => new ReflectionMethod($editor, 'assertCanUpdateLayoutPreset')->invoke($editor, LayoutPreset::query()->sole(), $page->site)),
        'widget', 'shared item' => $arranges && $allows(static fn () => $editor->assertCanChangeSharedWidget($list)),
        'section' => $words(),
        // Its place is changed on the canvas, and the rest in its form. Neither shows on another page.
        default => $arranges || $words(),
    };
}

it("lets somebody publish what the record's own form lets them change, and nothing else", function (?string $class, string $owner, int $place, bool $isAllowed): void {
    // Bug caught: Publish had its own idea of who may change what, and each review found another record it let through.
    ['page' => $page, 'layout' => $layout, 'list' => $list, 'section' => $section] = draftedPage();
    $site = Site::query()->sole();
    $language = Language::query()->sole();
    DB::table($section->getTable())->where('id', $section->id)->update(['site_id' => null]);
    $sharesItem = $place === 2 || Str::startsWith($owner, 'shared item');
    $shared = $sharesItem ? WidgetAsset::factory()->widget($list)->asset($section)->create(['workspace_id' => 0]) : null;
    $presetSiteId = $site->id;

    if ($place === 1 || $place === 2) {
        $theirs = Layout::factory()->site(Site::factory()->create())->create(['containers' => ['main' => ['widgets' => [['widget_key' => $list->key, 'occurrence' => 1]]]]]);
        $theirPage = draftedPageOn($theirs, $language, 'Their page', 'theirs');
        if ($place === 1) {
            draftedItem($theirPage, $list, $section);
        }

        $presetSiteId = $place === 1 ? $theirPage->site_id : $site->id;
    }

    if ($place === 1 && $class === Layout::class) {
        $layout->forceFill(['site_id' => null])->save();
    }

    $holder = match (Str::before($owner, ' picture')) {
        'widget' => $list,
        'section' => $section,
        'shared item' => $shared,
        'own item' => WidgetAsset::query()->where('pageable_id', $page->id)->sole(),
        default => null,
    };
    $picture = $holder !== null && ($class === Media::class || Str::endsWith($owner, 'picture'))
        ? $holder->addMedia(UploadedFile::fake()->image('pier.jpg', 40, 40))->toMediaCollection('image', 'public')
        : null;
    [$record, $column, $now] = match (true) {
        $class === null => [$page->translations()->sole(), 'meta', null],
        $class === Layout::class => [$layout, 'name', 'Changed'],
        $class === LayoutPreset::class => [LayoutPreset::query()->create(['site_id' => $presetSiteId, 'key' => 'intro', 'name' => 'Intro', 'scope' => 'layout_only', 'snapshot' => ['containers' => []]]), 'name', 'Changed'],
        $class === Media::class => [$picture, 'name', 'Changed'],
        $class === Translation::class && $picture !== null => [Translation::factory()->translatable($picture)->language($language)->create(['title' => 'Pier']), 'title', 'Changed'],
        $class === Translation::class => [$holder?->translations()->sole(), 'title', 'Changed'],
        $class === AssetAttachment::class => [AssetAttachment::factory()->related($holder ?? $list)->create(['order' => 1]), 'order', 7],
        $class === WidgetAsset::class => [$holder, 'order', (int) $holder?->getAttribute('order') + 7],
        default => [$holder, 'name', 'Changed'],
    };
    assert($record instanceof Model);
    $key = $record->getKey();
    $id = is_numeric($key) ? (int) $key : 0;
    $read = static fn (): mixed => DB::table($record->getTable())->where('id', $id)->value($column);
    $was = $read();
    SavePageDraftAction::run($page, auth()->user(), [EditorDraftPart::KEY => [
        'layout' => $page->layout_id,
        'rows' => $class === null ? [] : [$class => [$id => ['was' => [$column => $was], 'now' => [$column => $now]]]],
        'headline' => $class === null ? [$id => ['hero_title' => ['was' => 'Hello', 'now' => 'Changed']]] : [],
    ]], null);
    draftedAuthor($site, RoleTemplate::Editor, $place === 3 ? [] : ['create', 'update']);

    $refusal = null;

    try {
        PutsEditorDraftLive::of($page);
    } catch (AuthorizationException $authorizationException) {
        $refusal = $authorizationException->getMessage();
    }

    $isContentOfWidget = Str::startsWith($owner, 'widget') && in_array($class, [Translation::class, Media::class], true);

    expect($isContentOfWidget ? draftedPanelOpens($page) : draftedFormAllows($owner, $page, $list))->toBe($isAllowed, 'the form')
        ->and($refusal === null)->toBe($isAllowed, 'Publish: ' . $refusal)
        ->and($read() !== $was)->toBe($isAllowed, 'the live page');
})->with(draftedRightsByPlace(...));

it('lets somebody publish the layout they saved when arranging layouts is all they may do with them', function (): void {
    // Bug caught: the editor let them save, and Publish asked for the right to edit the layout's own screen.
    ['page' => $page, 'layout' => $layout, 'banner' => $banner, 'list' => $list] = draftedPage();
    draftedAuthor(Site::query()->sole(), RoleTemplate::Editor, ['edit_layout']);

    draftedEditor($page)->call('moveWidgetDown', 'main', 0)->call('saveLayout')->assertHasNoErrors();
    PutsEditorDraftLive::of($page);

    expect(draftedOrder($layout->refresh()->containers))->toBe([$list->key, $banner->key, 'page-content']);
});

it('asks about the rights to every kind of record a draft can have', function (): void {
    // A new kind of row in a draft needs a line in the table above, and a row on this page.
    ['page' => $page, 'layout' => $layout, 'banner' => $banner] = draftedPage();
    $preset = LayoutPreset::query()->create(['site_id' => $page->site_id, 'key' => 'intro', 'name' => 'Intro', 'scope' => 'layout_only', 'snapshot' => ['containers' => []]]);
    $layout->update(['containers' => array_replace_recursive((array) $layout->containers, ['main' => ['meta' => ['preset' => ['preset_id' => $preset->id]]]])]);
    AssetAttachment::factory()->related($banner)->create();

    $kinds = EditorDraftRows::everyKindOf($page, $layout->id);

    expect(array_keys($kinds, [], true))->toBe([])
        ->and(array_keys($kinds))->toEqualCanonicalizing(array_values(array_unique(array_filter(Arr::pluck(draftedRights(), 0)))));
});

it('names no page of a site that somebody has no right to among the other pages that change', function (): void {
    // Bug caught: the question before publishing told somebody of one site what the pages of another site are called.
    ['page' => $page, 'layout' => $layout, 'banner' => $banner] = draftedPage();
    $language = Language::query()->sole();
    draftedPageOn($layout, $language, 'Second page', 'second');
    $theirs = Layout::factory()->site(Site::factory()->create())->create(['containers' => ['main' => ['widgets' => [['widget_key' => $banner->key, 'occurrence' => 1]]]]]);
    draftedPageOn($theirs, $language, 'Moving to Bristol', 'moving');
    draftedEditor($page)->call('saveCanvasWidgetHeading', 'main', 0, $banner->getKey(), 'Open all summer')->assertReturned(true);
    draftedBar($page)->callAction('publishPage')->assertMountedActionModalSee(['Second page', 'Moving to Bristol']);
    ContentLock::query()->delete();
    draftedAuthor(Site::query()->findOrFail($page->site_id), RoleTemplate::Editor);

    draftedBar($page)->callAction('publishPage')
        ->assertMountedActionModalSee(['Second page', '1 page of another site'])
        ->assertMountedActionModalDontSee('Moving to Bristol');
});

it('opens and publishes a draft when the same item was put in the same place on the live page', function (): void {
    // Bug caught: the unique index refused the second one, so neither the editor nor Publish worked any more.
    ['page' => $page, 'layout' => $layout, 'list' => $list, 'section' => $section] = draftedPage();
    $item = WidgetAsset::query()->where('pageable_id', $page->id)->sole();
    $world = resolve(EditorDraftWorld::class);
    $row = [...(array) DB::table($item->getTable())->find($item->id), 'id' => $item->id + 1000];
    $part = ['layout' => $layout->id, 'rows' => [WidgetAsset::class => [$row['id'] => ['was' => null, 'now' => $row]]], 'headline' => []];

    $world->enter($page, $layout->id, $part);
    expect(WidgetAsset::query()->where('widget_id', $list->id)->where('asset_id', $section->id)->count())->toBe(1);
    $world->abandon();
    SavePageDraftAction::run($page, auth()->user(), [EditorDraftPart::KEY => $part], null);
    // It has the same settings, so there is nothing to ask about.
    PutsEditorDraftLive::of($page);

    expect(WidgetAsset::query()->where('pageable_id', $page->id)->sole()->asset_id)->toEqual($section->id);
});

it('gives the number of a section in a draft to no other section, on a site that had none', function (): void {
    // Bug caught: SQLite had no count for the table yet, so the next section took the number, and the draft wrote over it.
    ['page' => $page] = draftedPage();
    DB::table('sqlite_sequence')->where('name', (new Section)->getTable())->delete();
    $editor = draftedEditor($page)->mountAction('addAsset', ['containerKey' => 'main', 'widgetIndex' => 1, 'type' => 'section']);
    $words = 'mountedActions.0.data.asset.translations.' . array_key_first((array) $editor->get('mountedActions.0.data.asset.translations'));
    $editor->set('mountedActions.0.data.asset.name', 'Parking')->set($words . '.title', 'Park behind the shop')->callMountedAction()->assertHasNoErrors();
    $drafted = array_keys(EditorDraftWorld::rowsIn(draftedPart($page))[Section::class] ?? []);

    expect($drafted)->toHaveCount(1)
        ->and(Section::factory()->create()->getKey())->toBeGreaterThan($drafted[0] ?? PHP_INT_MAX);
})->skip(fn (): bool => DB::connection()->getDriverName() !== 'sqlite', 'The other databases never give a number out twice.');

it('keeps Publish when a colleague saved the draft since, and says then that it is another one', function (): void {
    // Bug caught: Publish and the line about the draft disappeared, as if everything on the screen were live.
    ['page' => $page, 'banner' => $banner] = draftedPage();
    draftedEditor($page)->call('saveCanvasWidgetHeading', 'main', 0, $banner->getKey(), 'Open all summer')->assertReturned(true);
    $bar = draftedBar($page);
    SavePageDraftAction::run($page, auth()->user(), ['form' => ['name' => 'Another name']], draftedIn($page)->revision);

    $bar->assertActionVisible('publishPage')->callAction('publishPage')->assertNotified();
    expect(draftedTitle($banner))->toBe('Come and see us');
});

it('opens the one draft for somebody who may edit the page and not publish it', function (): void {
    ['page' => $page, 'banner' => $banner] = draftedPage();
    draftedEditor($page)->call('saveCanvasWidgetHeading', 'main', 0, $banner->getKey(), 'Open all summer')->assertReturned(true);
    ContentLock::query()->delete();
    draftedAuthor(Site::query()->sole());

    $editor = draftedBar($page)->assertSeeHtml('data-layout-builder-surface="bar-draft"')
        ->assertActionVisible('savePageDraft')->assertActionHidden('publishPage')->assertActionHidden('savePage')->assertActionHidden('schedulePage')->assertActionHidden('unpublishPage')
        ->call('openInspectorWidget', 'main', 0);

    expect(json_encode($editor->get('inspectorWidgetData')))->toContain('Open all summer');
});

it('says before a page is scheduled that other pages change at once', function (): void {
    // Bug caught: a change of a shared layout showed on the other pages days before the time somebody chose.
    ['page' => $page, 'layout' => $layout] = draftedPage();
    draftedPageOn($layout, Language::query()->sole(), 'Second page', 'second');
    $page->forceFill(['visible_from' => PublishSentinel::draftValue()])->save();
    draftedEditor($page)->call('moveWidgetDown', 'main', 0)->call('saveLayout')->assertHasNoErrors();

    draftedBar($page)->callAction('schedulePage', ['goes_live_on' => now()->addWeek()->toDateTimeString()])
        ->assertActionMounted('answerSaveQuestion')
        ->assertMountedActionModalSee(__('capell-layout-builder::message.draft_changes_other_pages_now', ['pages' => 'Second page']));
    expect(draftedPart($page))->not->toBe([]);
});

it('calls the button that schedules a page by its German name on a German screen', function (): void {
    // Bug caught: it said "Schedule", because Core has no German file for its buttons.
    ['page' => $page] = draftedPage();
    $page->forceFill(['visible_from' => PublishSentinel::draftValue()])->save();
    app()->setLocale('de');

    draftedBar($page)->mountAction('schedulePage')->assertMountedActionModalSee(__('capell-admin::page_saving.schedule', locale: 'de'))->assertMountedActionModalDontSee('Schedule');
});

it('keeps the page lock, and saves at once where there is no visual editor', function (): void {
    ['page' => $page, 'banner' => $banner] = draftedPage();
    draftedEditor($page);
    expect(ContentLock::query()->count())->toBe(1);

    draftedEditor($page, fullScreen: false)->call('saveCanvasWidgetHeading', 'main', 0, $banner->getKey(), 'Open all summer');
    expect(draftedTitle($banner))->toBe('Open all summer')
        ->and(PageDraft::query()->count())->toBe(0);
});

/** Somebody chooses a picture in the visual editor, where it has a field for it, and saves the draft. */
function draftPicture(Page $page, string $owner, WidgetAsset $item): void
{
    $file = UploadedFile::fake()->image('pier.jpg', 60, 60);

    if ($owner === 'widget') {
        draftedBar($page)->call('openInspectorWidget', 'main', 0)->set('inspectorWidgetData.image', [])->set('inspectorWidgetData.image.' . Str::uuid(), $file)
            ->callAction('savePageDraft')->assertHasNoErrors();

        return;
    }

    if ($owner === 'section') {
        draftedBar($page)->mountAction('editWidgetAsset', ['containerKey' => 'main', 'widgetIndex' => 1, 'index' => 0, 'type' => 'section'])
            ->set('mountedActions.0.data.asset.image.' . Str::uuid(), $file)->callMountedAction()->assertHasNoErrors();

        return;
    }

    // No form has a field for a picture of the item itself. A package that adds one saves it in the same request as the rest.
    $world = resolve(EditorDraftWorld::class);
    $world->enter($page, (int) $page->layout_id, draftedPart($page) ?: null);
    $item->fresh()?->addMedia($file)->toMediaCollection('image', 'public');
    $world->keep(static fn (?array $part): ?PageDraft => SaveEditorDraftAction::run($page, auth()->user() ?? throw new RuntimeException('Nobody is signed in.'), $part, PageDraft::of($page)?->revision));
    $world->abandon();
}

it('puts a picture live only when somebody who may publish does so', function (string $kind): void {
    // Bug this guards against: a draft takes a picture without the right to publish, so every way out of the draft has to ask for it.
    ['page' => $page, 'banner' => $banner, 'section' => $section] = draftedPage();
    $site = Site::query()->findOrFail($page->site_id);
    $item = WidgetAsset::query()->where('pageable_id', $page->id)->sole();
    $owner = match ($kind) {
        'widget' => $banner,
        'section' => $section,
        default => $item,
    };
    $shown = static fn (): array => Media::query()->withoutGlobalScopes()->where('model_type', $owner->getMorphClass())->where('model_id', $owner->getKey())->orderBy('id')->pluck('file_name')->all();
    // The factory gives a section an end, and one that is over is on no page.
    $section->update(['visible_until' => null]);
    $before = $shown();
    $publisher = auth()->user();
    $author = draftedAuthor($site);
    $live = draftedLiveRows();

    draftPicture($page, $kind, $item);
    $draft = draftedIn($page);
    expect(Media::query()->where('model_type', $draft->getMorphClass())->where('model_id', $draft->id)->count())->toBe(1)
        ->and($shown())->toBe($before);

    // The buttons are not there, and calling them by hand does nothing.
    foreach (['savePage', 'publishPage', 'schedulePage', 'unpublishPage'] as $action) {
        $editor = draftedBar($page)->assertActionHidden($action);
        rescue(static fn (): Testable => $editor->call('mountAction', $action)->call('callMountedAction'), report: false);
    }

    $page = $page->fresh() ?? $page;
    $soon = now()->addHour()->toImmutable();
    $byHand = [
        'publish' => static fn () => PublishEditorDraftAction::run($page, $author, $draft->revision),
        'publish without making the page visible' => static fn () => PublishEditorDraftAction::run($page, $author, $draft->revision, makesVisible: false),
        'publish as the page form does' => static function () use ($page, $author, $draft): void {
            PublishPageDraftAction::run($page, $author, $draft->revision);
        },
        'give it a date' => static fn () => SetPageDatesAction::run($page, $author, $draft->revision, $soon, null, static fn (): string => $draft->revision),
        'give it a date as the page form does' => static fn () => SchedulePageAction::run($page, $author, $soon, null, $draft->revision),
        'add it to the live record' => static fn () => $owner->fresh()?->addMedia(UploadedFile::fake()->image('pier.jpg', 40, 40))->toMediaCollection('image', 'public'),
    ];

    $refused = array_map(static function (Closure $attempt): bool {
        try {
            $attempt();
        } catch (AuthorizationException) {
            return true;
        }

        return false;
    }, $byHand);

    expect($refused)->toBe(array_fill_keys(array_keys($byHand), true))
        ->and($shown())->toBe($before)
        ->and(PageDraft::of($page)?->goes_live_at)->toBeNull();
    expect(draftedLiveRows())->toBe($live);

    // A date somebody else chose does not take along what is added after it.
    PageDraft::of($page)?->forceFill(['goes_live_at' => $soon, 'scheduled_by' => $publisher?->getAuthIdentifier()])->save();
    draftPicture($page, $kind, $item);
    $this->travelTo($soon->addMinute());
    PublishDuePageDraftsAction::run();
    expect($shown())->toBe($before)->and(PageDraft::of($page))->not->toBeNull();

    ContentLock::query()->delete();
    draftedAuthor($site, RoleTemplate::Editor);
    draftedBar($page)->callAction('publishPage')->assertHasNoErrors()->assertActionNotMounted();

    expect(PageDraft::of($page))->toBeNull()
        ->and(implode(' ', $shown()))->toContain('jpg')
        ->and($shown())->not->toBe($before);
})->with(['widget', 'section', 'item']);

it('has nothing unsaved left when only the window of an item was saved', function (): void {
    // Bug caught: opened again, the page offered "unsaved changes from last time", and the item was in the draft already.
    ['page' => $page, 'section' => $section] = draftedPage();
    $section->update(['visible_until' => null]);

    draftPicture($page, 'section', WidgetAsset::query()->where('pageable_id', $page->id)->sole());

    expect(draftedPart($page))->not->toBe([]);
    draftedBar($page)->assertSet('unsavedLayoutDraftAvailable', false)->assertSet('layoutModified', false);
});

it('still counts a changed layout as unsaved after the window of an item is saved', function (): void {
    ['page' => $page, 'section' => $section] = draftedPage();
    $section->update(['visible_until' => null]);

    draftedBar($page)->set('layoutModified', true)
        ->mountAction('editWidgetAsset', ['containerKey' => 'main', 'widgetIndex' => 1, 'index' => 0, 'type' => 'section'])
        ->set('mountedActions.0.data.asset.image.' . Str::uuid(), UploadedFile::fake()->image('pier.jpg', 60, 60))
        ->callMountedAction()->assertHasNoErrors()
        ->assertSet('layoutModified', true);
});
