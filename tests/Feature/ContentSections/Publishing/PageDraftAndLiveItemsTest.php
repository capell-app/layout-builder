<?php

declare(strict_types=1);

use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\CapellLayoutManager;
use Capell\PublishingStudio\Actions\DeletePageDraftAction;
use Capell\PublishingStudio\CloneWorkspaceAction;
use Capell\PublishingStudio\Exceptions\LiveEditConflictException;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rebaser;
use Capell\PublishingStudio\Support\WorkspaceForkRevisions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

require_once dirname(__DIR__, 3) . '/Support/ContentSections/PageDraftItems.php';

beforeEach(fn () => config()->set('capell-layout-builder.editor_mode.default', 'layout_first'));

afterEach(fn () => CapellLayoutManager::clearContainerWidgets());

it('puts an item that was added to the live page meanwhile beside the ones of the draft', function (): void {
    $fixture = pageDraftItemsFixture();
    ['page' => $page] = $fixture;
    $draft = pageDraftItemsDraft($page, 'draft');
    pageDraftItemsRow($draft, 'Bravo')->delete();
    pageDraftItemsPlace($fixture, $page, 'Echo', 'main', 3);

    pageDraftItemsPublish($draft);

    expect(pageDraftItemsSeen($page))->toBe(['Alpha', 'Echo', 'Charlie', 'Delta']);
});

it('asks before a draft undoes what changed about the items of the live page', function (Closure $change, array $seen): void {
    // Bug caught: an item removed from the live page came back, or its new order was lost, without a word.
    ['page' => $page] = pageDraftItemsFixture();
    $draft = pageDraftItemsDraft($page, 'draft');
    $change(static fn (string $name): WidgetAsset => pageDraftItemsRow($page, $name));

    expect(fn (): Version => pageDraftItemsPublish($draft))->toThrow(LiveEditConflictException::class, 'Page “draft” (items on the page)')
        ->and(pageDraftItemsSeen($page))->toBe($seen);

    $workspace = pageDraftItemsWorkspace($draft);
    $rebaser = resolve(Rebaser::class);
    resolve(Publisher::class)->publish($workspace, bypassWindow: true, bypassChecks: true, replaceLiveState: $rebaser->liveState($rebaser->analyse($workspace)));

    expect(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta']);
})->with([
    'removed' => [static fn (Closure $row): ?bool => $row('Bravo')->delete(), ['Alpha', 'Charlie', 'Delta']],
    'put in another order' => [static fn (Closure $row): bool => $row('Alpha')->update(['order' => 9]), ['Bravo', 'Alpha', 'Charlie', 'Delta']],
]);

it('says what differs about a page', function (Closure $change, string $differs): void {
    $fixture = pageDraftItemsFixture();
    $draft = pageDraftItemsDraft($fixture['page'], 'draft');
    $change($fixture);

    expect(fn (): Version => pageDraftItemsPublish($draft))->toThrow(LiveEditConflictException::class, 'Page “draft” (' . $differs . '). ');
})->with([
    'its layout' => [static fn (array $fixture) => $fixture['page']->refresh()->update(['layout_id' => Layout::factory()->create()->id]), 'layout'],
    'its settings and an item' => [static function (array $fixture): void {
        $fixture['page']->refresh()->update(['name' => 'Renamed']);
        pageDraftItemsRow($fixture['page'], 'Bravo')->delete();
    }, 'page settings, items on the page'],
]);

it('does not ask when nothing of the live page would be lost', function (Closure $change): void {
    // Bug caught: every draft on a shared layout was stopped as soon as someone moved a widget.
    $fixture = pageDraftItemsFixture();
    ['page' => $page, 'other' => $other] = $fixture;
    pageDraftItemsRow($page, 'Bravo')->update(['meta' => ['link' => ['pageable_type' => $other->getMorphClass(), 'pageable_id' => $other->id]]]);
    $draft = pageDraftItemsDraft($page, 'draft');
    $change($fixture, $draft);

    pageDraftItemsPublish($draft);

    expect(pageDraftItemsSeen($page))->toContain('Bravo', 'Charlie', 'Delta');
})->with([
    // @phpstan-ignore-next-line argument.type (the fixture's shape is lost in a dataset)
    'a widget moved' => [static fn (array $fixture, Page $draft) => pageDraftItemsLayoutBecomes($fixture, ['main' => ['assets.1'], 'aside' => ['assets.1', 'chosen-pages.1']])],
    'the same item was removed on both' => [static function (array $fixture, Page $draft): void {
        pageDraftItemsRow($fixture['page'], 'Alpha')->delete();
        pageDraftItemsRow($draft, 'Alpha')->delete();
    }],
    "a page named in an item's settings was published" => [static function (array $fixture, Page $draft): void {
        // Its new live copy has another id, which the settings of the item follow. That is nobody's edit.
        pageDraftItemsRow($draft, 'Bravo')->update(['order' => 9]);
        pageDraftItemsPublish(pageDraftItemsDraft($fixture['other'], 'other'));
    }],
]);

it('keeps an item the draft removed off the page when another draft was published first', function (): void {
    // Bug caught: the first release had its own copy of the item, which came back with the second.
    ['page' => $page] = pageDraftItemsFixture();
    $workspace = Workspace::factory()->create();
    $first = pageDraftItemsDraft($page, 'first');
    $clone = resolve(CloneWorkspaceAction::class)->clone(pageDraftItemsWorkspace($first));
    $second = Page::query()->withoutGlobalScopes()->where('workspace_id', $clone->id)->sole();
    pageDraftItemsRow($second, 'Bravo')->delete();
    expect(WidgetAsset::query()->where('pageable_id', $second->id)->count())->toBe(3);

    pageDraftItemsPublish($first);
    resolve(Rebaser::class)->resolve($clone, [Page::class => [(string) $page->uuid => 'keep-mine']]);
    pageDraftItemsPublish($second);

    expect(pageDraftItemsSeen($page))->toBe(['Alpha', 'Charlie', 'Delta']);
});

it('gives the item of a draft its own picture, and removes it with the draft', function (): void {
    // Bug caught: the published page lost the pictures given to its items, or discarding a draft took them off the live page.
    Storage::fake('public');
    ['page' => $page] = pageDraftItemsFixture();
    $live = pageDraftItemsRow($page, 'Alpha');
    $picture = $live->addMedia(UploadedFile::fake()->image('own.jpg'))->toMediaCollection(MediaCollectionEnum::Image->value, 'public');
    $live->update(['meta' => ['image' => $picture->uuid]]);

    $draft = pageDraftItemsDraft($page, 'draft');
    $copy = pageDraftItemsRow($draft, 'Alpha');
    $copied = $copy->getMedia(MediaCollectionEnum::Image->value)->sole();
    expect($copied->id)->not->toBe($picture->id)
        ->and($copy->meta)->toBe(['image' => $copied->uuid]);
    Storage::disk('public')->assertExists($copied->getPathRelativeToRoot());

    DeletePageDraftAction::run($draft);

    Storage::disk('public')->assertMissing($copied->getPathRelativeToRoot());
    Storage::disk('public')->assertExists($picture->getPathRelativeToRoot());
    expect(WidgetAsset::query()->where('pageable_id', $draft->id)->exists())->toBeFalse()
        ->and($live->refresh()->getMedia(MediaCollectionEnum::Image->value)->sole()->id)->toBe($picture->id);

    $again = pageDraftItemsDraft($page, 'again');
    // The editor works inside the workspace, where a live picture is copied before it is changed.
    pageDraftItemsRunIn($again, fn (): Media => pageDraftItemsRow($again, 'Alpha')->addMedia(UploadedFile::fake()->image('new.jpg'))->toMediaCollection(MediaCollectionEnum::Image->value, 'public'));
    pageDraftItemsPublish($again);

    expect(pageDraftItemsRow(pageDraftItemsLive($page), 'Alpha')->getMedia(MediaCollectionEnum::Image->value)->pluck('file_name')->all())->toBe(['new.jpg'])
        ->and($live->refresh()->getMedia(MediaCollectionEnum::Image->value)->pluck('file_name')->all())->toBe(['own.jpg']);
});

it('copies an item whose picture file is missing, and says so', function (): void {
    // Bug caught: one lost file on the disk meant the page could not be drafted at all.
    Storage::fake('public');
    Exceptions::fake();
    ['page' => $page] = pageDraftItemsFixture();
    $picture = pageDraftItemsRow($page, 'Alpha')->addMedia(UploadedFile::fake()->image('lost.jpg'))->toMediaCollection(MediaCollectionEnum::Image->value, 'public');
    Storage::disk('public')->delete($picture->getPathRelativeToRoot());

    $draft = pageDraftItemsDraft($page, 'draft');

    expect(pageDraftItemsRow($draft, 'Alpha')->getMedia(MediaCollectionEnum::Image->value)->all())->toBe([]);
    Exceptions::assertReported(static fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), 'picture #' . $picture->id . ' on page item'));
});

it('drops the items of a draft when the live page is taken instead', function (): void {
    ['page' => $page] = pageDraftItemsFixture();
    $draft = pageDraftItemsDraft($page, 'draft');

    resolve(Rebaser::class)->resolve(pageDraftItemsWorkspace($draft), [Page::class => [(string) $page->uuid => 'take-live']]);

    expect(WidgetAsset::query()->where('pageable_id', $draft->id)->exists())->toBeFalse()
        ->and(DB::table(WorkspaceForkRevisions::TABLE)->where('workspace_id', $draft->workspace_id)->exists())->toBeFalse()
        ->and(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta']);
});
