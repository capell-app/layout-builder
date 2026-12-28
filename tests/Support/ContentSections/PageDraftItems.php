<?php

declare(strict_types=1);

use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\CapellLayoutManager;
use Capell\LayoutBuilder\Support\Creator\TypeCreator;
use Capell\LayoutBuilder\Support\Creator\WidgetCreator;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\Facade;

use function Pest\Laravel\get;

require_once dirname(__DIR__, 5) . '/tests/Packages/Support/ThemeLayoutNativeSupport.php';

/*
 * A page on a shared layout. Its "main" area has a section widget with Alpha and Bravo and a page widget with Charlie, its
 * "aside" area has the same section widget with Delta. A second page on the layout shows Other. Visitors read the titles in order.
 */

/** @return array{page: Page, other: Page, layout: Layout, sections: Widget, pages: Widget, language: Language} */
function pageDraftItemsFixture(): array
{
    layoutNativeThemeCreatePage('default', 'Shared layout');
    $page = Page::query()->where('meta->theme_demo->surface', 'homepage')->firstOrFail();
    $language = Language::query()->findOrFail(Site::query()->findOrFail($page->site_id)->language_id);
    $fixture = [
        'page' => $page->load('pageUrl'),
        'other' => pageDraftItemsPage($page, $language, 'Other page'),
        'layout' => Layout::query()->findOrFail($page->layout_id),
        'sections' => resolve(WidgetCreator::class)->assetsWidget(),
        'pages' => Widget::query()->create(['key' => 'chosen-pages', 'name' => 'Chosen pages', 'blueprint_id' => resolve(TypeCreator::class)->pagesWidgetType()->id, 'meta' => ['component' => WidgetComponentEnum::Assets, 'responsive_layout_pattern' => 'grid']]),
        'language' => $language,
    ];
    pageDraftItemsLayoutBecomes($fixture, ['main' => ['assets.1', 'chosen-pages.1'], 'aside' => ['assets.1']]);
    pageDraftItemsPlace($fixture, $page, 'Alpha', 'main', 1);
    pageDraftItemsPlace($fixture, $page, 'Bravo', 'main', 2);
    pageDraftItemsPlace($fixture, $page, 'Charlie', 'main', 1);
    pageDraftItemsPlace($fixture, $page, 'Delta', 'aside', 1);
    pageDraftItemsPlace($fixture, $fixture['other'], 'Other', 'main', 1);

    return $fixture;
}

function pageDraftItemsPage(Page $like, Language $language, string $title, ?Page $parent = null): Page
{
    return Page::factory()->site(Site::query()->findOrFail($like->site_id))->layout(Layout::query()->findOrFail($like->layout_id))
        ->withTranslations($language, ['title' => $title, 'slug' => 'page-' . str($title)->slug()])
        ->create(['name' => $title, 'visible_from' => now()->subDay(), 'visible_until' => null, ...($parent instanceof Page ? ['parent_id' => $parent->id] : [])])->load('pageUrl');
}

/** @param  array{page: Page, other: Page, layout: Layout, sections: Widget, pages: Widget, language: Language}  $fixture */
function pageDraftItemsPlace(array $fixture, Page $page, string $name, string $area, int $order, int $occurrence = 1): WidgetAsset
{
    if ($name === 'Charlie') {
        $item = pageDraftItemsPage($page, $fixture['language'], 'Item Charlie');
    } else {
        $item = Section::factory()->create(['name' => $name, 'site_id' => null, 'visible_until' => null]);
        $item->translations()->delete();
        $item->translations()->create(['language_id' => $fixture['language']->getKey(), 'title' => 'Item ' . $name, 'content' => '<p>Words</p>']);
    }

    return WidgetAsset::factory()->widget($fixture[$name === 'Charlie' ? 'pages' : 'sections'])->page($page, $area, $occurrence)
        ->create(['asset_type' => $item->getMorphClass(), 'asset_id' => $item->getKey(), 'order' => $order]);
}

/** The row that puts an item on a page. */
function pageDraftItemsRow(Page $page, string $name): WidgetAsset
{
    return WidgetAsset::query()->where('pageable_id', $page->id)->where('pageable_type', $page->getMorphClass())->with('asset')->get()
        ->sole(static fn (WidgetAsset $row): bool => $row->asset?->getAttribute('name') === ($name === 'Charlie' ? 'Item Charlie' : $name));
}

/**
 * @param  array{page: Page, other: Page, layout: Layout, sections: Widget, pages: Widget, language: Language}  $fixture
 * @param  array<string, list<string>>  $areas  the widgets of each area, as key and number
 */
function pageDraftItemsLayoutBecomes(array $fixture, array $areas): void
{
    $fixture['layout']->refresh()->update(['containers' => array_map(static fn (array $widgets): array => ['widgets' => array_map(static function (string $widget): array {
        [$key, $number] = explode('.', $widget);

        return ['widget_key' => $key, 'occurrence' => (int) $number];
    }, $widgets)], $areas)]);
}

/**
 * @param  array{page: Page, other: Page, layout: Layout, sections: Widget, pages: Widget, language: Language}  $fixture
 * @param  array<string, list<string>>  $areas
 */
function pageDraftItemsLayoutDraft(array $fixture, array $areas, ?Workspace $workspace = null): Layout
{
    $workspace ??= Workspace::factory()->create();
    WorkspaceContext::runWith($workspace, fn () => pageDraftItemsLayoutBecomes($fixture, $areas));

    return Layout::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->sole();
}

function pageDraftItemsLive(Page $page): Page
{
    return Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->sole();
}

function pageDraftItemsDraft(Page $page, string $name): Page
{
    $draft = SaveRecordDraftAction::run(pageDraftItemsLive($page), ['name' => $name], User::factory()->create())->record;
    assert($draft instanceof Page);

    return $draft;
}

function pageDraftItemsWorkspace(Page|Layout $draft): Workspace
{
    return Workspace::query()->whereKey($draft->getAttribute('workspace_id'))->sole();
}

function pageDraftItemsPublish(Page|Layout $draft): Version
{
    $workspace = pageDraftItemsWorkspace($draft);
    $workspace->update(['status' => WorkspaceStatusEnum::Approved]);

    return resolve(Publisher::class)->publish($workspace->refresh(), bypassWindow: true, bypassChecks: true);
}

function pageDraftItemsRunIn(Page|Layout $draft, Closure $callback): mixed
{
    return WorkspaceContext::runWith(pageDraftItemsWorkspace($draft), $callback);
}

/** @return list<string> the titles a signed-out visitor reads, in order */
function pageDraftItemsSeen(Page $page): array
{
    auth()->logout();
    // Each visit is a request of its own, which starts without what the last one looked up.
    app()->forgetScopedInstances();
    Facade::clearResolvedInstances();
    CapellLayoutManager::clearContainerWidgets();
    $response = get((string) $page->pageUrl?->full_url)->assertOk();
    preg_match_all('/Item (\w+)/', strip_tags((string) $response->getContent()), $found);

    return array_values(array_unique($found[1])) === $found[1] ? $found[1] : ['twice', ...$found[1]];
}
