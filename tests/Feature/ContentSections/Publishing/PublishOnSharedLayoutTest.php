<?php

declare(strict_types=1);

use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\HtmlCache\Support\ModelServing\ModelEventRegistrar;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\CapellLayoutManager;
use Capell\LayoutBuilder\Support\Creator\WidgetCreator;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\Support\WorkspaceForkRevisions;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\get;

require_once dirname(__DIR__, 6) . '/tests/Packages/Support/ThemeLayoutNativeSupport.php';

/*
 * A shared layout moves the items of its pages when a widget moves, and keeps them aside while the widget is gone. A publish
 * or rollback moves the same rows from one copy of a page to another. Two pages here share a layout with two alike widgets:
 * the first shows Alpha, which is published twice, and the second shows Bravo, which nobody touches.
 */

beforeEach(function (): void {
    config()->set([
        'capell-html-cache.enabled' => true,
        'capell-html-cache.write_enabled' => true,
        'capell-html-cache.cache_ttl' => '3600',
        'capell-html-cache.filesystem_ttl_seconds' => 3600,
        'capell-html-cache.model_event_registration_mode' => 'sync',
    ]);
    Storage::fake('page_cache');
    resolve(ModelEventRegistrar::class)->registerModels();
});

afterEach(fn () => CapellLayoutManager::clearContainerWidgets());

/** @return array{page: Page, other: Page, layout: Layout, widget: Widget, alpha: Section} */
function publishedSharedLayoutFixture(): array
{
    layoutNativeThemeCreatePage('default', 'Shared layout');
    $page = Page::query()->where('meta->theme_demo->surface', 'homepage')->firstOrFail();
    $layout = Layout::query()->findOrFail($page->layout_id);
    $site = Site::query()->findOrFail($page->site_id);
    $language = Language::query()->findOrFail($site->language_id);
    $other = Page::factory()->site($site)->layout($layout)
        ->withTranslations($language, ['title' => 'Other', 'slug' => 'the-other-page'])
        ->create(['name' => 'Other', 'visible_from' => now()->subDay(), 'visible_until' => null]);
    $widget = resolve(WidgetCreator::class)->assetsWidget();
    publishedSharedLayoutBecomes($layout, $widget, ['main' => [1, 2], 'aside' => []]);
    $sections = [];

    foreach (['Alpha' => 1, 'Bravo' => 2] as $name => $occurrence) {
        $sections[$name] = Section::factory()->create(['name' => $name, 'site_id' => null, 'visible_until' => null]);
        $sections[$name]->translations()->delete();
        $sections[$name]->translations()->create(['language_id' => $language->getKey(), 'title' => $name . ' v1', 'content' => '<p>Words</p>']);

        foreach ([$page, $other] as $shown) {
            publishedSharedLayoutItem($shown, $widget, $sections[$name], $occurrence);
        }
    }

    return ['page' => $page->refresh()->load('pageUrl'), 'other' => $other->refresh()->load('pageUrl'), 'layout' => $layout, 'widget' => $widget, 'alpha' => $sections['Alpha']->refresh()];
}

function publishedSharedLayoutItem(Page $page, Widget $widget, Section $section, int $occurrence): void
{
    WidgetAsset::factory()->widget($widget)->page($page, 'main', $occurrence)
        ->create(['asset_type' => $section->getMorphClass(), 'asset_id' => $section->getKey()]);
}

/** @param  array<string, list<int>>  $areas  the numbers of the alike widgets in each area */
function publishedSharedLayoutBecomes(Layout $layout, Widget $widget, array $areas): void
{
    $layout->refresh()->update(['containers' => array_map(
        static fn (array $numbers): array => ['widgets' => array_map(static fn (int $number): array => ['widget_key' => $widget->key, 'occurrence' => $number], $numbers)],
        $areas,
    )]);
}

/**
 * @template TModel of Model
 *
 * @param  TModel  $record
 * @return TModel
 */
function publishedSharedLayoutLiveCopy(Model $record): Model
{
    return $record->newQueryWithoutScopes()->where('uuid', $record->getAttribute('uuid'))->where('workspace_id', 0)->whereNull('deleted_at')->sole();
}

/**
 * Drafts new words for Alpha, and the page.
 *
 * @param  array{page: Page, other: Page, layout: Layout, widget: Widget, alpha: Section}  $fixture
 * @return list<Workspace>
 */
function publishedSharedLayoutDrafts(array $fixture, string $version): array
{
    $actor = User::factory()->create();
    $section = SaveRecordDraftAction::run(publishedSharedLayoutLiveCopy($fixture['alpha']), ['name' => 'Alpha'], $actor, null, static function (Section $draft) use ($version): void {
        $draft->translations()->withoutGlobalScopes()->get()->each(static fn (Translation $translation): bool => $translation->update(['title' => 'Alpha ' . $version]));
    });
    $page = SaveRecordDraftAction::run(publishedSharedLayoutLiveCopy($fixture['page']), ['name' => 'Page ' . $version], $actor);

    return [$section->workspace, $page->workspace];
}

/** @param  list<Workspace>  $workspaces */
function publishedSharedLayoutPublish(array $workspaces): Version
{
    $version = null;

    foreach ($workspaces as $workspace) {
        $workspace->update(['status' => WorkspaceStatusEnum::Approved]);
        $version = resolve(Publisher::class)->publish(Workspace::query()->findOrFail($workspace->id), bypassWindow: true, bypassChecks: true);
    }

    return $version ?? throw new LogicException('Nothing was published.');
}

/**
 * Both pages as a signed-out visitor gets them: made again after the change, then served from storage.
 *
 * @param  array{page: Page, other: Page, layout: Layout, widget: Widget, alpha: Section}  $fixture
 * @param  list<string>  $items
 */
function publishedSharedLayoutShows(array $fixture, array $items, string $when): void
{
    auth()->logout();

    foreach (['page', 'other'] as $name) {
        foreach (['MISS', 'HIT'] as $storage) {
            app()->forgetScopedInstances();
            CapellLayoutManager::clearContainerWidgets();
            $response = get((string) $fixture[$name]->pageUrl?->full_url)->assertOk();
            preg_match_all('/(?:Alpha|Bravo) v\d/', strip_tags((string) $response->getContent()), $found);
            sort($found[0]);

            expect([$response->headers->get('X-Frontend-Cache'), $found[0]])->toBe([$storage, $items], $when . ', ' . $name);
        }
    }
}

it('shows every item once when a page and its section are published and rolled back while their widget moves', function (bool $isOldDraft): void {
    $fixture = publishedSharedLayoutFixture();
    ['layout' => $layout, 'widget' => $widget] = $fixture;
    publishedSharedLayoutShows($fixture, ['Alpha v1', 'Bravo v1'], 'at the start');

    $drafts = publishedSharedLayoutDrafts($fixture, 'v2');

    if ($isOldDraft) {
        $draft = Page::query()->withoutGlobalScopes()->where('workspace_id', $drafts[1]->id)->sole();
        WidgetAsset::query()->where('pageable_id', $draft->id)->delete();
        DB::table(WorkspaceForkRevisions::TABLE)->where('workspace_id', $drafts[1]->id)->where('draftable_type', 'like', 'content:%')->delete();
    }

    publishedSharedLayoutBecomes($layout, $widget, ['main' => [2], 'aside' => []]);
    publishedSharedLayoutShows($fixture, ['Bravo v1'], 'widget removed');
    $second = publishedSharedLayoutPublish($drafts);
    publishedSharedLayoutBecomes($layout, $widget, ['main' => [2, 1], 'aside' => []]);
    publishedSharedLayoutShows($fixture, ['Alpha v2', 'Bravo v1'], 'published while the widget was gone, then added back');

    $drafts = publishedSharedLayoutDrafts($fixture, 'v3');
    publishedSharedLayoutBecomes($layout, $widget, ['main' => [2], 'aside' => [1]]);
    publishedSharedLayoutShows($fixture, ['Alpha v2', 'Bravo v1'], 'widget moved');
    $third = publishedSharedLayoutPublish($drafts);
    publishedSharedLayoutShows($fixture, ['Alpha v3', 'Bravo v1'], 'published after the move');
    resolve(Rollback::class)->rollbackTo($second->refresh());
    publishedSharedLayoutShows($fixture, ['Alpha v2', 'Bravo v1'], 'rolled back past the move');

    publishedSharedLayoutBecomes($layout, $widget, ['main' => [2], 'aside' => []]);
    publishedSharedLayoutShows($fixture, ['Bravo v1'], 'widget removed again');
    resolve(Rollback::class)->rollbackTo($third->refresh());
    publishedSharedLayoutBecomes($layout, $widget, ['main' => [2], 'aside' => [1]]);
    publishedSharedLayoutShows($fixture, ['Alpha v3', 'Bravo v1'], 'rolled forward while the widget was gone, then added back');
})->with(['the draft has the items too' => false, 'the draft was started before drafts had items' => true]);

it('shows an item once when a link to an older copy of its section was kept aside with it', function (): void {
    $fixture = publishedSharedLayoutFixture();
    ['layout' => $layout, 'widget' => $widget, 'alpha' => $alpha] = $fixture;
    publishedSharedLayoutPublish(publishedSharedLayoutDrafts($fixture, 'v2'));
    // Releases before links followed a publish left some behind.
    $page = publishedSharedLayoutLiveCopy($fixture['page']);
    $link = (array) DB::table('widget_assets')->where('pageable_id', $page->id)->where('asset_id', (string) publishedSharedLayoutLiveCopy($alpha)->id)->sole();
    DB::table('widget_assets')->insert(['asset_id' => (string) $alpha->id, ...array_diff_key($link, ['id' => true, 'asset_id' => true])]);
    $drafts = publishedSharedLayoutDrafts($fixture, 'v3');

    publishedSharedLayoutBecomes($layout, $widget, ['main' => [2], 'aside' => []]);
    publishedSharedLayoutPublish($drafts);
    publishedSharedLayoutBecomes($layout, $widget, ['main' => [2, 1], 'aside' => []]);

    publishedSharedLayoutShows($fixture, ['Alpha v3', 'Bravo v1'], 'added back');
});
