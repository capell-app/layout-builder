<?php

declare(strict_types=1);

use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Actions\PersistLayoutBuilderStateAction;
use Capell\LayoutBuilder\Exceptions\PageItemsNotSavedException;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\CapellLayoutManager;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Exceptions\LiveEditConflictException;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\Rollback\EntityRollbackAction;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__, 2) . '/Support/ContentSections/PageDraftItems.php';

/*
 * Somebody saves the items of a page while a draft of it is started or published, or a release is rolled back. That takes a
 * second connection and row locks: DB_CONNECTION=mysql DB_HOST=... --configuration=phpunit.mariadb.xml.
 *
 * Whatever the moment, the person's item is on the live page afterwards, or they were told that it was not saved.
 */
uses(UsesIsolatedMigrationDatabase::class);

beforeEach(function (): void {
    if (DB::getDriverName() === 'sqlite') {
        test()->markTestSkipped('Two connections with row locks need MySQL.');
    }

    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
});

afterEach(function (): void {
    CapellLayoutManager::clearContainerWidgets();
    DB::purge('someone_else');
});

/**
 * Runs a save as somebody else, through a connection of their own that waits a second for a lock.
 *
 * @return string "saved", "waits" or "refused"
 */
function pageItemsSaveAsSomeoneElse(Closure $save): string
{
    $default = DB::getDefaultConnection();
    config()->set('database.connections.someone_else', DB::connection($default)->getConfig());
    DB::connection('someone_else')->statement(DB::getDriverName() === 'pgsql' ? "SET lock_timeout = '1s'" : 'SET SESSION innodb_lock_wait_timeout = 1');
    DB::setDefaultConnection('someone_else');

    try {
        $save();

        return 'saved';
    } catch (PageItemsNotSavedException $pageItemsNotSavedException) {
        return $pageItemsNotSavedException->getPrevious() instanceof PDOException ? 'waits' : 'refused';
    } finally {
        DB::setDefaultConnection($default);
    }
}

/**
 * Saves as somebody else right after the first query that matches.
 *
 * @return Closure(): string what became of the save
 */
function pageItemsSavedAfter(string $moment, Closure $save): Closure
{
    $outcome = 'never tried';
    $isTried = false;

    DB::listen(static function (QueryExecuted $query) use (&$outcome, &$isTried, $moment, $save): void {
        if (! $isTried && $query->connectionName !== 'someone_else' && preg_match($moment, $query->sql) === 1) {
            $isTried = true;
            $outcome = pageItemsSaveAsSomeoneElse($save);
        }
    });

    return static function () use (&$outcome): string {
        return $outcome;
    };
}

/**
 * @param  array{page: Page, other: Page, layout: Layout, sections: Widget, pages: Widget, language: Language}  $fixture
 * @return Closure(): void adds the section Echo to the page through the same save as every screen
 */
function pageItemsAddsEcho(array $fixture, Page $page): Closure
{
    $echo = Section::factory()->create(['name' => 'Echo', 'site_id' => null, 'visible_until' => null]);
    $echo->translations()->delete();
    $echo->translations()->create(['language_id' => $fixture['language']->getKey(), 'title' => 'Item Echo', 'content' => '<p>Words</p>']);
    $values = ['widget_id' => $fixture['sections']->id, 'pageable_type' => $page->getMorphClass(), 'pageable_id' => $page->id, 'container' => 'main', 'occurrence' => 1, 'asset_type' => $echo->getMorphClass(), 'asset_id' => $echo->id, 'order' => 7];

    return static function () use ($values): void {
        (new WidgetAsset)->forceFill($values)->save();
    };
}

it('never loses an item added to the live page while its draft is published', function (string $moment, string $expected, bool $hadItems): void {
    $fixture = pageDraftItemsFixture();
    ['page' => $page] = $fixture;

    if (! $hadItems) {
        WidgetAsset::query()->where('pageable_id', $page->id)->get()->each->delete();
    }

    $draft = pageDraftItemsDraft($page, 'draft');
    $workspace = pageDraftItemsWorkspace($draft);
    $workspace->update(['status' => WorkspaceStatusEnum::Approved]);

    $save = pageItemsAddsEcho($fixture, $page);
    $outcome = pageItemsSavedAfter($moment, $save);

    resolve(Publisher::class)->publish($workspace->refresh(), bypassWindow: true, bypassChecks: true);

    expect($outcome())->toBe($expected)
        // Trying again when the wait is over says that the page was replaced, instead of saving where nobody looks.
        ->and($expected === 'waits' ? pageItemsSaveAsSomeoneElse($save) : 'refused')->toBe('refused')
        ->and(pageDraftItemsSeen($page))->toBe([...($hadItems ? ['Alpha', 'Bravo'] : []), ...($expected === 'saved' ? ['Echo'] : []), ...($hadItems ? ['Charlie', 'Delta'] : [])]);
})->with([
    'before the publish has its locks' => ['~^select .id. from .layouts. where .*shadowed_by_workspace_id~', 'saved'],
    'before the items are compared' => ['~^select .* from .pages. where .uuid. in .* for update~', 'waits'],
    'after the items were compared' => ['~^update .workspaces. set .*status~', 'waits'],
    'after the items were read' => ['~^select \\* from .widget_assets. where .* for update~', 'waits'],
    'after the page was replaced' => ['~^update .pages. set .*deleted_at~', 'waits'],
])->with(['on a page with items' => true, 'on a page with none' => false]);

it('asks first when an item was moved just before the draft is compared', function (): void {
    ['page' => $page] = pageDraftItemsFixture();
    $workspace = pageDraftItemsWorkspace(pageDraftItemsDraft($page, 'draft'));
    $workspace->update(['status' => WorkspaceStatusEnum::Approved]);

    $alpha = pageDraftItemsRow($page, 'Alpha')->id;
    $outcome = pageItemsSavedAfter('~^select .id. from .layouts. where .*shadowed_by_workspace_id~', static fn () => WidgetAsset::query()->findOrFail($alpha)->update(['order' => 9]));

    expect(fn () => resolve(Publisher::class)->publish($workspace->refresh(), bypassWindow: true, bypassChecks: true))->toThrow(LiveEditConflictException::class, 'items on the page')
        ->and($outcome())->toBe('saved')
        ->and(pageDraftItemsSeen($page))->toBe(['Bravo', 'Alpha', 'Charlie', 'Delta']);
});

it('never loses an item added while a release is rolled back or forward', function (string $moment, string $expected, bool $forward): void {
    $fixture = pageDraftItemsFixture();
    ['page' => $page] = $fixture;
    $first = pageDraftItemsPublish(pageDraftItemsDraft($page, 'first'));
    $second = pageDraftItemsPublish(pageDraftItemsDraft($page, 'second'));

    if ($forward) {
        resolve(Rollback::class)->rollbackTo($first->refresh());
    }

    $live = pageDraftItemsLive($page);
    $save = pageItemsAddsEcho($fixture, $live);
    $outcome = pageItemsSavedAfter($moment, $save);

    resolve(Rollback::class)->rollbackTo(($forward ? $second : $first)->refresh());

    expect($outcome())->toBe($expected)
        ->and($expected === 'waits' ? pageItemsSaveAsSomeoneElse($save) : 'refused')->toBe('refused')
        ->and(pageDraftItemsLive($page)->id)->not->toBe($live->id)
        ->and(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', ...($expected === 'saved' ? ['Echo'] : []), 'Charlie', 'Delta']);
})->with([
    'before it has its locks' => ['~^select .id. from .pages. where .workspace_id. = ~', 'saved'],
    'while it runs' => ['~^update .pages. set ~', 'waits'],
])->with(['back' => false, 'forward' => true]);

it('never loses an item added while only its page is rolled back', function (): void {
    // That removes the replaced copy for good, so an item saved on it would be on no page at all.
    $fixture = pageDraftItemsFixture();
    ['page' => $page] = $fixture;
    $first = pageDraftItemsPublish(pageDraftItemsDraft($page, 'first'));
    pageDraftItemsPublish(pageDraftItemsDraft($page, 'second'));
    $save = pageItemsAddsEcho($fixture, pageDraftItemsLive($page));
    $outcome = pageItemsSavedAfter('~^update .pages. set ~', $save);

    EntityRollbackAction::run(Page::class, (string) $page->uuid, $first->refresh());

    expect($outcome())->toBe('waits')
        ->and(pageItemsSaveAsSomeoneElse($save))->toBe('refused')
        ->and(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta']);
});

it('keeps an item added while a draft is started', function (string $moment, string $expected): void {
    $fixture = pageDraftItemsFixture();
    ['page' => $page] = $fixture;
    $save = pageItemsAddsEcho($fixture, $page);
    $outcome = pageItemsSavedAfter($moment, $save);
    $draft = pageDraftItemsDraft($page, 'draft');

    expect($outcome())->toBe($expected)->and($expected === 'waits' ? pageItemsSaveAsSomeoneElse($save) : 'saved')->toBe('saved');
    pageDraftItemsPublish($draft);
    expect(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Echo', 'Charlie', 'Delta']);
})->with([
    'before it has its locks' => ['~^select distinct .layout_id. from .pages. ~', 'saved'],
    'while it runs' => ['~^select .* from .pages. where .uuid. in .* for update~', 'waits'],
]);

it('never loses the layout and items saved together while the page is published', function (): void {
    ['page' => $page, 'layout' => $layout] = pageDraftItemsFixture();
    $workspace = pageDraftItemsWorkspace(pageDraftItemsDraft($page, 'draft'));
    $workspace->update(['status' => WorkspaceStatusEnum::Approved]);

    $alpha = pageDraftItemsRow($page, 'Alpha')->id;
    $save = static fn (): mixed => PersistLayoutBuilderStateAction::run(
        layout: Layout::query()->findOrFail($layout->id),
        page: Page::query()->withoutGlobalScopes()->findOrFail($page->id),
        containers: $layout->refresh()->containers ?? [],
        persistWidgetAssets: static fn () => WidgetAsset::query()->findOrFail($alpha)->update(['order' => 9]),
        pageOpenedInWorkspaceId: 0,
    );
    $outcome = pageItemsSavedAfter('~^update .workspaces. set .*status~', $save);

    resolve(Publisher::class)->publish($workspace->refresh(), bypassWindow: true, bypassChecks: true);

    expect($outcome())->toBe('waits')
        ->and(pageItemsSaveAsSomeoneElse($save))->toBe('refused')
        ->and(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta']);
});

it('sees an item that was added after the transaction around the publish began', function (bool $rollsBack): void {
    // Bug caught: MySQL kept showing the publish the page as it was when the outer transaction first read something.
    $fixture = pageDraftItemsFixture();
    ['page' => $page] = $fixture;
    $first = pageDraftItemsPublish(pageDraftItemsDraft($page, 'first'));
    $workspace = pageDraftItemsWorkspace(pageDraftItemsDraft($page, 'draft'));

    if ($rollsBack) {
        pageDraftItemsPublish(Page::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->sole());
    }

    $workspace->refresh()->update(['status' => WorkspaceStatusEnum::Approved]);
    $save = pageItemsAddsEcho($fixture, pageDraftItemsLive($page));

    DB::transaction(static function () use ($workspace, $first, $rollsBack, $save): void {
        DB::table('widget_assets')->count();
        expect(pageItemsSaveAsSomeoneElse($save))->toBe('saved');
        $rollsBack
            ? resolve(Rollback::class)->rollbackTo($first->refresh())
            : resolve(Publisher::class)->publish($workspace->refresh(), bypassWindow: true, bypassChecks: true);
    });

    expect(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Echo', 'Charlie', 'Delta']);
})->with(['a publish' => false, 'a roll back' => true]);
