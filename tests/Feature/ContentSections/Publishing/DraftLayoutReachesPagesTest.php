<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Support\CapellLayoutManager;
use Capell\PublishingStudio\Actions\DescribeLiveEditConflictsAction;
use Capell\PublishingStudio\CloneWorkspaceAction;
use Capell\PublishingStudio\Exceptions\LiveEditConflictException;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Rebaser;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\Support\WorkspaceForkRevisions;
use Capell\PublishingStudio\WorkspaceContext;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__, 3) . '/Support/ContentSections/PageDraftItems.php';

beforeEach(fn () => config()->set('capell-layout-builder.editor_mode.default', 'layout_first'));

afterEach(fn () => CapellLayoutManager::clearContainerWidgets());

it('shows a published draft layout on every page that uses the layout', function (): void {
    // Bug caught: the draft went live beside the old layout, with the same key, and no page used it.
    $fixture = pageDraftItemsFixture();
    ['page' => $page, 'other' => $other, 'layout' => $layout] = $fixture;
    $draft = pageDraftItemsLayoutDraft($fixture, ['main' => ['assets.1'], 'aside' => ['assets.1', 'chosen-pages.1']]);
    expect(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta']);

    pageDraftItemsPublish($draft);

    expect(Layout::query()->withoutGlobalScopes()->where('key', $layout->key)->pluck('id')->all())->toBe([$layout->id])
        ->and(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Delta', 'Charlie'])
        ->and(pageDraftItemsSeen($other))->toBe(['Other']);
});

it('shows what each release had on the layout when it is rolled back and forward', function (): void {
    // Bug caught: rolling back past the release took nothing back, or took the layout off live with it.
    $fixture = pageDraftItemsFixture();
    ['page' => $page, 'layout' => $layout] = $fixture;
    $before = pageDraftItemsPublish(pageDraftItemsDraft($page, 'before'));
    $first = pageDraftItemsPublish(pageDraftItemsLayoutDraft($fixture, ['main' => ['assets.1'], 'aside' => ['assets.1', 'chosen-pages.1']]));
    $second = pageDraftItemsPublish(pageDraftItemsLayoutDraft($fixture, ['body' => ['chosen-pages.1', 'assets.1'], 'aside' => ['assets.1']]));
    expect(pageDraftItemsSeen($page))->toBe(['Charlie', 'Alpha', 'Bravo', 'Delta']);

    foreach ([
        'back two' => [$before, ['Alpha', 'Bravo', 'Charlie', 'Delta']],
        'forward one' => [$first, ['Alpha', 'Bravo', 'Delta', 'Charlie']],
        'forward two' => [$second, ['Charlie', 'Alpha', 'Bravo', 'Delta']],
        'back one' => [$first, ['Alpha', 'Bravo', 'Delta', 'Charlie']],
    ] as $step => [$version, $seen]) {
        resolve(Rollback::class)->rollbackTo($version->refresh());
        expect(pageDraftItemsSeen($page))->toBe($seen, $step)
            ->and(Layout::query()->withoutGlobalScopes()->where('key', $layout->key)->pluck('id')->all())->toBe([$layout->id]);
    }
});

it('leaves a layout live that was made after the release a site goes back to', function (): void {
    // Bug caught: changing it in a later release made it look as if that release had put it on the site.
    ['page' => $page] = pageDraftItemsFixture();
    $before = pageDraftItemsPublish(pageDraftItemsDraft($page, 'before'));
    // What is made on the live site counts as part of the release that is live then, so this goes back further than that.
    pageDraftItemsPublish(pageDraftItemsDraft($page, 'between'));
    $later = Layout::factory()->create(['key' => 'made-later', 'name' => 'First name']);
    $workspace = Workspace::factory()->create();
    WorkspaceContext::runWith($workspace, fn (): bool => $later->refresh()->update(['name' => 'Second name']));
    pageDraftItemsPublish(Layout::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->sole());

    resolve(Rollback::class)->rollbackTo($before->refresh());

    expect(Layout::query()->withoutGlobalScopes()->where('key', 'made-later')->where('workspace_id', 0)->whereNull('deleted_at')->pluck('id')->all())->toBe([$later->id]);
});

it('publishes a page and its layout from one workspace, whichever of the two the page was saved with', function (bool $pageUsesTheDraft): void {
    $fixture = pageDraftItemsFixture();
    ['page' => $page, 'layout' => $layout] = $fixture;
    $draft = pageDraftItemsDraft($page, 'draft');
    $layoutDraft = pageDraftItemsLayoutDraft($fixture, ['main' => ['assets.1'], 'aside' => ['assets.1', 'chosen-pages.1']], pageDraftItemsWorkspace($draft));

    if ($pageUsesTheDraft) {
        pageDraftItemsRow($draft, 'Charlie')->update(['container' => 'aside']);
        Page::query()->withoutGlobalScopes()->whereKey($draft->id)->update(['layout_id' => $layoutDraft->id]);
    }

    pageDraftItemsPublish($layoutDraft);

    expect(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Delta', 'Charlie'])
        ->and(pageDraftItemsLive($page)->layout_id)->toBe($layout->id);
})->with(['the live layout' => false, 'the draft layout' => true]);

it('asks before a draft layout replaces what changed on the live one', function (): void {
    // Bug caught: the live change was overwritten without a word.
    $fixture = pageDraftItemsFixture();
    ['page' => $page, 'layout' => $layout] = $fixture;
    $draft = pageDraftItemsLayoutDraft($fixture, ['main' => ['assets.1'], 'aside' => ['assets.1', 'chosen-pages.1']]);
    $layout->refresh()->update(['name' => 'Renamed on the live site']);

    $conflicts = rescue(fn () => pageDraftItemsPublish($draft), static fn (Throwable $exception): mixed => $exception instanceof LiveEditConflictException ? $exception->conflicts : $exception, report: false);
    expect($conflicts)->toBe([Layout::class => [(string) $layout->id]])
        ->and(DescribeLiveEditConflictsAction::run([Layout::class => [(string) $layout->id]]))->toBe(['Layout “Renamed on the live site”'])
        ->and(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta']);

    resolve(Rebaser::class)->resolve(pageDraftItemsWorkspace($draft), [Layout::class => [(string) $layout->id => 'keep-mine']]);
    pageDraftItemsPublish($draft);

    expect(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Delta', 'Charlie']);
});

it('drops a draft layout for the live one, and gives a page drafted with it back to the live layout', function (): void {
    $fixture = pageDraftItemsFixture();
    ['page' => $page, 'layout' => $layout] = $fixture;
    $draft = pageDraftItemsDraft($page, 'draft');
    $workspace = pageDraftItemsWorkspace($draft);
    $layoutDraft = pageDraftItemsLayoutDraft($fixture, ['main' => ['assets.1'], 'aside' => ['assets.1', 'chosen-pages.1']], $workspace);
    pageDraftItemsRow($draft, 'Charlie')->update(['container' => 'aside']);
    Page::query()->withoutGlobalScopes()->whereKey($draft->id)->update(['layout_id' => $layoutDraft->id]);

    resolve(Rebaser::class)->resolve($workspace, [Layout::class => [(string) $layout->id => 'take-live']]);

    expect(Layout::query()->withoutGlobalScopes()->where('key', $layout->key)->pluck('id')->all())->toBe([$layout->id])
        ->and($layout->refresh()->getAttribute('shadowed_by_workspace_id'))->toEqual(0);
    pageDraftItemsPublish($draft);
    expect(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta']);
});

it('updates the live layout from a draft made before that was noted, and from a copy of its workspace', function (Closure $change): void {
    $fixture = pageDraftItemsFixture();
    ['page' => $page, 'layout' => $layout] = $fixture;
    $draft = pageDraftItemsLayoutDraft($fixture, ['main' => ['assets.1'], 'aside' => ['assets.1', 'chosen-pages.1']]);

    pageDraftItemsPublish($change($draft));

    expect(Layout::query()->withoutGlobalScopes()->where('key', $layout->key)->where('workspace_id', 0)->pluck('id')->all())->toBe([$layout->id])
        ->and(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Delta', 'Charlie']);
})->with([
    'an older draft' => [static function (Layout $draft): Layout {
        DB::table(WorkspaceForkRevisions::TABLE)->where('draftable_type', Layout::class)->delete();

        return $draft;
    }],
    'a copied workspace' => [static function (Layout $draft): Layout {
        $clone = resolve(CloneWorkspaceAction::class)->clone(pageDraftItemsWorkspace($draft));

        return Layout::query()->withoutGlobalScopes()->where('workspace_id', $clone->id)->sole();
    }],
]);

it('puts a layout that was made in a workspace live as a new one', function (): void {
    $fixture = pageDraftItemsFixture();
    $workspace = Workspace::factory()->create();
    $new = WorkspaceContext::runWith($workspace, static fn (): Layout => Layout::factory()->create(['key' => 'brand-new']));

    pageDraftItemsPublish($new);

    expect($new->newQueryWithoutScopes()->findOrFail($new->id)->getAttribute('workspace_id'))->toEqual(0)
        ->and(pageDraftItemsSeen($fixture['page']))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta']);
});
