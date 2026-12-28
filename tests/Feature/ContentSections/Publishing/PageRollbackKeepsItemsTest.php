<?php

declare(strict_types=1);

use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Actions\FinishCopiedPicturesAction;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\CapellLayoutManager;
use Capell\LayoutBuilder\Support\Rollback\LayoutWidgetsPageStateContributor;
use Capell\PublishingStudio\Actions\DeletePageDraftAction;
use Capell\PublishingStudio\Actions\Review\AnchorStagedPageContentAction;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

require_once dirname(__DIR__, 3) . '/Support/ContentSections/PageDraftItems.php';

uses(CreatesAdminUser::class);

beforeEach(fn () => config()->set('capell-layout-builder.editor_mode.default', 'layout_first'));

afterEach(fn () => CapellLayoutManager::clearContainerWidgets());

/** The page's draft with its words, as the page editor starts one. A draft without words records no version. */
function pageRollbackDraft(Page $page): Page
{
    $live = pageDraftItemsLive($page);
    $draft = SaveRecordDraftAction::run($live, ['name' => 'Draft'], User::factory()->create(), saveRelationships: static function (Page $draft, Workspace $workspace) use ($live): void {
        AnchorStagedPageContentAction::run($live, $draft, $workspace);
    })->record;
    assert($draft instanceof Page);

    return $draft;
}

/** Saves a page or its draft as it is stored now, and returns the version that holds it. */
function pageRollbackVersionOf(Page $page): int
{
    $save = static fn (): bool => Page::query()->withoutGlobalScopes()->findOrFail($page->id)->load(['translations', 'pageUrls'])->save();
    $page->getAttribute('workspace_id') > 0 ? pageDraftItemsRunIn($page, $save) : $save();

    return resolve(RollbackService::class)->currentVersion((string) $page->uuid);
}

/** @return array<int, mixed> the names of the items a page or its draft has, by row */
function pageRollbackItemsOf(Page $page): array
{
    return WidgetAsset::query()->withoutGlobalScopes()->where('pageable_type', $page->getMorphClass())->where('pageable_id', $page->id)
        ->with('asset')->orderBy('container')->orderBy('widget_id')->orderBy('order')->get()
        ->mapWithKeys(static fn (WidgetAsset $row): array => [$row->id => $row->asset?->getAttribute('name')])->all();
}

/** An item that came back on the live page while the file store is down: neither of its two pictures has a file. */
function pageRollbackItemWithoutFiles(): WidgetAsset
{
    Storage::fake('public');
    test()->actingAsAdmin();
    ['page' => $page] = pageDraftItemsFixture();
    $item = pageDraftItemsRow($page, 'Alpha');

    foreach ([MediaCollectionEnum::Image->value => 'own.jpg', 'hero_image_desktop' => 'wide.jpg'] as $collection => $file) {
        $item->addMedia(UploadedFile::fake()->image($file))->toMediaCollection($collection, 'public');
    }

    $version = pageRollbackVersionOf($page);
    pageDraftItemsPublish(pageRollbackDraft($page));
    $live = pageDraftItemsLive($page);
    Exceptions::fake();
    Queue::fake();
    app()->bind(Filesystem::class, static fn () => throw new RuntimeException('The store is down.'));
    ApplyRollbackAction::run($live, $version);

    return pageDraftItemsRow($live, 'Alpha');
}

/** @return Collection<int, Media> */
function pageRollbackPicturesOf(WidgetAsset $item): Collection
{
    return Media::query()->withoutGlobalScopes()->where('model_type', $item->getMorphClass())->where('model_id', $item->id)->orderBy('id')->get();
}

/** @return array<string, bool> whether the file of each picture of an item is stored */
function pageRollbackFilesOf(WidgetAsset $item): array
{
    return pageRollbackPicturesOf($item)
        ->mapWithKeys(static fn (Media $picture): array => [$picture->file_name => Storage::disk('public')->exists($picture->getPathRelativeToRoot())])->all();
}

it('keeps the items of a page rolled back to before its widget moved', function (array $areas, array $seen): void {
    // Bug caught: the items went back to an area or a number the layout no longer has, where no page shows them.
    $fixture = pageDraftItemsFixture();
    ['page' => $page] = $fixture;
    $page->refresh()->save();
    $version = resolve(RollbackService::class)->currentVersion((string) $page->uuid);
    pageDraftItemsLayoutBecomes($fixture, $areas);
    $page->refresh()->update(['name' => 'Later']);
    expect(pageDraftItemsSeen($page))->toBe($seen);

    ApplyRollbackAction::run($page->refresh(), $version);

    expect(pageDraftItemsSeen($page))->toBe($seen);
})->with([
    'moved to another area' => [['main' => ['assets.1'], 'aside' => ['assets.1', 'chosen-pages.1']], ['Alpha', 'Bravo', 'Delta', 'Charlie']],
    'area renamed' => [['body' => ['assets.1', 'chosen-pages.1'], 'aside' => ['assets.1']], ['Alpha', 'Bravo', 'Charlie', 'Delta']],
]);

it('gives a draft its own items back, which visitors see once it is published', function (): void {
    // Bug caught: the versions of a draft held no items, so what was removed or added since stayed that way.
    test()->actingAsAdmin();
    $fixture = pageDraftItemsFixture();
    ['page' => $page] = $fixture;
    $draft = pageRollbackDraft($page);
    $version = pageRollbackVersionOf($draft);
    [$live, $items] = [pageRollbackItemsOf($page), pageRollbackItemsOf($draft)];
    pageDraftItemsRow($draft, 'Bravo')->delete();
    pageDraftItemsPlace($fixture, $draft, 'Echo', 'main', 3);
    pageRollbackVersionOf($draft);
    $changed = pageRollbackItemsOf($draft);

    ApplyRollbackAction::run($draft->refresh(), $version);

    expect($changed)->toContain('Echo')->not->toContain('Bravo')
        ->and(pageRollbackItemsOf($draft))->toBe($items)
        ->and(pageRollbackItemsOf($page))->toBe($live);

    pageDraftItemsPublish($draft->refresh());
    expect(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta']);
});

it('leaves the live page the picture of an item that its draft got back too, when the draft is thrown away', function (): void {
    // Bug caught: the item came back in the draft under its old number, so its picture was removed with the draft for good.
    Storage::fake('public');
    test()->actingAsAdmin();
    $fixture = pageDraftItemsFixture();
    ['page' => $page] = $fixture;
    $without = pageRollbackVersionOf($page);
    $picture = pageDraftItemsPlace($fixture, $page, 'Echo', 'main', 3)->addMedia(UploadedFile::fake()->image('own.jpg'))->toMediaCollection(MediaCollectionEnum::Image->value, 'public');
    $with = pageRollbackVersionOf($page);
    ApplyRollbackAction::run($page->refresh(), $without);
    $draft = pageRollbackDraft($page);

    ApplyRollbackAction::run($draft->refresh(), $with, acceptPartial: true);
    $copied = pageDraftItemsRow($draft, 'Echo')->getMedia(MediaCollectionEnum::Image->value)->sole();
    $isStored = static fn (Media $media): bool => Storage::disk('public')->exists($media->getPathRelativeToRoot());
    expect($isStored($copied))->toBeTrue();
    DeletePageDraftAction::run($draft->refresh());

    ApplyRollbackAction::run($page->refresh(), $with);

    expect(pageDraftItemsRow($page, 'Echo')->getMedia(MediaCollectionEnum::Image->value)->sole()->uuid)->toBe($picture->uuid)
        ->and($isStored($picture))->toBeTrue()
        ->and($isStored($copied))->toBeFalse();
});

it('brings an item back with its picture from before a publish', function (): void {
    // Bug caught: that item is still with the copy of the page that was live then, and the new one had no picture.
    Storage::fake('public');
    test()->actingAsAdmin();
    ['page' => $page] = pageDraftItemsFixture();
    $alpha = pageDraftItemsRow($page, 'Alpha');
    $picture = $alpha->addMedia(UploadedFile::fake()->image('own.jpg'))->toMediaCollection(MediaCollectionEnum::Image->value, 'public');
    $alpha->forceFill(['meta' => ['cover' => $picture->uuid]])->save();
    $version = pageRollbackVersionOf($page);
    pageDraftItemsPublish(pageRollbackDraft($page));
    $live = pageDraftItemsLive($page);
    $published = pageRollbackVersionOf($live);
    $items = pageRollbackItemsOf($live);

    ApplyRollbackAction::run($live, $version);

    $restored = pageDraftItemsRow($live, 'Alpha');
    $own = $restored->getMedia(MediaCollectionEnum::Image->value)->sole();
    expect($own->uuid)->not->toBe($picture->uuid)
        ->and($restored->meta)->toBe(['cover' => $own->uuid])
        ->and(Storage::disk('public')->exists($own->getPathRelativeToRoot()))->toBeTrue()
        ->and(pageDraftItemsRow($page, 'Alpha')->getMedia(MediaCollectionEnum::Image->value)->sole()->uuid)->toBe($picture->uuid);

    ApplyRollbackAction::run($live->refresh(), $published);
    expect(pageRollbackItemsOf($live))->toBe($items)
        ->and(pageDraftItemsRow($live, 'Alpha')->media()->count())->toBe(1);
});

it('shows visitors an item with its picture once the draft that got it back is published', function (): void {
    Storage::fake('public');
    test()->actingAsAdmin();
    $fixture = pageDraftItemsFixture();
    ['page' => $page] = $fixture;
    $without = pageRollbackVersionOf($page);
    pageDraftItemsPlace($fixture, $page, 'Echo', 'main', 3)->addMedia(UploadedFile::fake()->image('own.jpg'))->toMediaCollection(MediaCollectionEnum::Image->value, 'public');
    $with = pageRollbackVersionOf($page);
    ApplyRollbackAction::run($page->refresh(), $without);
    $draft = pageRollbackDraft($page);
    ApplyRollbackAction::run($draft->refresh(), $with, acceptPartial: true);
    expect(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta']);

    pageDraftItemsPublish($draft->refresh());

    $picture = pageDraftItemsRow(pageDraftItemsLive($page), 'Echo')->getMedia(MediaCollectionEnum::Image->value)->sole();
    expect(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Echo', 'Charlie', 'Delta'])
        ->and($picture->file_name)->toBe('own.jpg')
        ->and(Storage::disk('public')->exists($picture->getPathRelativeToRoot()))->toBeTrue();
});

it('leaves a draft its items when a version holds only those an earlier release kept in the workspace', function (): void {
    // Bug caught: such a version says nothing of the ordinary items, and they were removed for the ones it holds.
    ['page' => $page] = pageDraftItemsFixture();
    $draft = pageRollbackDraft($page);
    $items = pageRollbackItemsOf($draft);
    $row = (array) DB::table('widget_assets')->where('pageable_type', $draft->getMorphClass())->where('pageable_id', $draft->id)->first();

    resolve(LayoutWidgetsPageStateContributor::class)->restore($draft, [[...$row, 'workspace_id' => $draft->getAttribute('workspace_id')]]);

    expect($items)->toHaveCount(4)
        ->and(pageRollbackItemsOf($draft))->toBe($items);
});

it('brings an item back in a draft with a picture that was added in its workspace', function (): void {
    // Bug caught: only pictures of the page are copied, so the item came back under a new number and without this one.
    Storage::fake('public');
    test()->actingAsAdmin();
    $fixture = pageDraftItemsFixture();
    $draft = pageRollbackDraft($fixture['page']);
    $without = pageRollbackVersionOf($draft);
    $item = pageDraftItemsPlace($fixture, $draft, 'Echo', 'main', 3);
    pageDraftItemsRunIn($draft, static fn (): Media => $item->addMedia(UploadedFile::fake()->image('own.jpg'))->toMediaCollection(MediaCollectionEnum::Image->value, 'public'));
    $picture = Media::query()->withoutGlobalScopes()->where('model_type', $item->getMorphClass())->where('model_id', $item->id)->sole();
    $with = pageRollbackVersionOf($draft);
    ApplyRollbackAction::run($draft->refresh(), $without, acceptPartial: true);
    expect($picture->getAttribute('workspace_id'))->toBe($draft->getAttribute('workspace_id'))
        ->and(pageRollbackItemsOf($draft))->not->toContain('Echo');

    ApplyRollbackAction::run($draft->refresh(), $with, acceptPartial: true);

    $restored = pageDraftItemsRow($draft, 'Echo');
    $shown = pageDraftItemsRunIn($draft, static fn (): array => $restored->getMedia(MediaCollectionEnum::Image->value)->pluck('uuid')->all());
    expect($restored->id)->toBe($item->id)
        ->and($shown)->toBe([$picture->uuid]);
});

it('copies the pictures of an item restored on the live page later when the store is down', function (): void {
    // Bug caught: only publishing a draft tried again, so the live page kept an item with a picture that has no file.
    $item = pageRollbackItemWithoutFiles();
    expect(pageRollbackFilesOf($item))->toBe(['own.jpg' => false, 'wide.jpg' => false]);

    // One job for the item: two that start together copy the same files, each while the other makes their sizes.
    FinishCopiedPicturesAction::assertPushed(1);
    FinishCopiedPicturesAction::assertPushedWith([[(int) $item->id]]);
    $again = FinishCopiedPicturesAction::makeJob([(int) $item->id]);
    // As long as the store is down the queue has to know, or it would not try once more.
    expect(fn (): mixed => $again->handle())->toThrow(RuntimeException::class, 'The store is down.');
    app()->offsetUnset(Filesystem::class);
    $again->handle();

    expect(pageRollbackFilesOf($item))->toBe(['own.jpg' => true, 'wide.jpg' => true])
        ->and(pageRollbackPicturesOf($item)->filter(static fn (Media $picture): bool => $picture->hasCustomProperty(FinishCopiedPicturesAction::COPIED_FROM)))->toBeEmpty();
});

it('copies the other picture of an item when the original of one is gone', function (string $gone, array $files): void {
    // Bug caught: every try ended at the picture that can never be copied, so the ones after it never got a file.
    $item = pageRollbackItemWithoutFiles();
    $copy = pageRollbackPicturesOf($item)->sole('file_name', $gone);
    Media::query()->withoutGlobalScopes()->whereKey($copy->getCustomProperty(FinishCopiedPicturesAction::COPIED_FROM))->delete();
    app()->offsetUnset(Filesystem::class);

    expect(fn (): mixed => FinishCopiedPicturesAction::makeJob([(int) $item->id])->handle())->toThrow(RuntimeException::class, 'is gone')
        ->and(pageRollbackFilesOf($item))->toBe($files);
})->with([
    'the first one' => ['own.jpg', ['own.jpg' => false, 'wide.jpg' => true]],
    'the second one' => ['wide.jpg', ['own.jpg' => true, 'wide.jpg' => false]],
]);
