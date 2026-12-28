<?php

declare(strict_types=1);

use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Exceptions\PageItemsNotSavedException;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\CapellLayoutManager;
use Capell\LayoutBuilder\Support\PageItemsLock;
use Capell\PublishingStudio\Actions\DeletePageDraftAction;
use Capell\PublishingStudio\Console\Commands\PruneAbandonedPublishingStudioCommand;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Exceptions\RecordInUseException;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Livewire\Component;
use Livewire\Livewire;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

require_once dirname(__DIR__, 3) . '/Support/ContentSections/PageDraftItems.php';

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
    Storage::fake('public');
});

afterEach(fn () => CapellLayoutManager::clearContainerWidgets());

function itemPicture(WidgetAsset $item, string $file = 'own.jpg'): Media
{
    return $item->addMedia(UploadedFile::fake()->image($file))->toMediaCollection(MediaCollectionEnum::Image->value, 'public');
}

/** @return list<string> the names of the pictures of an item, as they are stored now */
function itemPictures(WidgetAsset $item): array
{
    return array_values(WidgetAsset::query()->findOrFail($item->id)->getMedia(MediaCollectionEnum::Image->value)->map(static fn (Media $picture): string => $picture->file_name)->all());
}

/** @return list<string> */
function storedPictures(): array
{
    return array_values(array_filter(Storage::disk('public')->allFiles(), static fn (string $file): bool => str_ends_with($file, 'own.jpg')));
}

it('refuses an item saved on a page that a release replaced', function (): void {
    // Bug caught: the save said it worked, and the item was stored on the copy nobody sees.
    $fixture = pageDraftItemsFixture();
    ['page' => $page] = $fixture;
    $open = pageDraftItemsRow($page, 'Alpha');
    pageDraftItemsPlace($fixture, $page, 'Echo', 'main', 3);
    pageDraftItemsPublish(pageDraftItemsDraft($page, 'published meanwhile'));
    $count = WidgetAsset::query()->count();

    expect(fn (): WidgetAsset => pageDraftItemsPlace($fixture, $page, 'Foxtrot', 'main', 4))->toThrow(PageItemsNotSavedException::class, 'changed in another editor')
        ->and(fn () => WidgetAsset::query()->findOrFail($open->id)->update(['order' => 9]))->toThrow(PageItemsNotSavedException::class)
        ->and(fn () => WidgetAsset::query()->findOrFail($open->id)->delete())->toThrow(PageItemsNotSavedException::class)
        ->and(WidgetAsset::query()->count())->toBe($count)
        ->and(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Echo', 'Charlie', 'Delta']);
});

it('refuses an item saved on a page that is gone, and still lets one be removed', function (): void {
    // Rolling back one page removes the copy it replaces for good.
    $fixture = pageDraftItemsFixture();
    ['page' => $page] = $fixture;
    $left = pageDraftItemsRow($page, 'Alpha');
    DB::table('pages')->where('id', $page->id)->delete();

    expect(fn () => $left->update(['order' => 9]))->toThrow(PageItemsNotSavedException::class, 'changed in another editor')
        ->and($left->delete())->toBeTrue();
});

it('keeps the changes on the screen when the page was replaced or its draft went live', function (bool $draftIsOpen): void {
    ['page' => $page, 'layout' => $layout] = pageDraftItemsFixture();
    $draft = pageDraftItemsDraft($page, 'published meanwhile');
    test()->actingAsAdmin();
    $editor = Livewire::test(LayoutBuilder::class, ['layout' => $layout->refresh(), 'page' => $draftIsOpen ? $draft : $page])->call('reorderAssets', 'main', 0, 1, 0);
    $onScreen = $editor->get('assets');
    pageDraftItemsPublish($draft);

    $editor->call('saveLayout')->assertHasErrors('layoutConflict');

    expect($editor->errors()->first('layoutConflict'))->toContain('changed in another editor')
        ->and($editor->get('assets'))->toEqual($onScreen)
        ->and($editor->get('layoutModified'))->toBeTrue()
        ->and(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta']);
})->with(['the live page is open' => false, 'the draft is open' => true]);

it('says that somebody else is saving when a lock takes too long', function (string $code, int $number, string $message): void {
    // Bug caught: a save that waited too long ended in a server error.
    $exception = new PDOException($message);
    $exception->errorInfo = [$code, $number, $message];
    new ReflectionProperty(Exception::class, 'code')->setValue($exception, $code);

    expect(fn (): mixed => PageItemsLock::unlessBusy(fn () => throw new QueryException('testing', 'select 1', [], $exception)))
        ->toThrow(PageItemsNotSavedException::class, 'Your changes are still here');
})->with([
    'MySQL' => ['HY000', 1205, 'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'],
    'PostgreSQL' => ['55P03', 7, 'SQLSTATE[55P03]: Lock not available: canceling statement due to lock timeout'],
]);

it('leaves the pictures alone when nothing is there to copy them for a draft', function (): void {
    // Bug caught: beside an older Layout Builder a draft had the items without their pictures, and publishing it took them off the page.
    ['page' => $page] = pageDraftItemsFixture();
    $live = pageDraftItemsRow($page, 'Alpha');
    itemPicture($live);
    $listeners = Event::getRawListeners()['capell.references-copied: widget_assets'];
    Event::forget('capell.references-copied: widget_assets');
    $draft = pageDraftItemsDraft($page, 'begun beside an older version');
    expect(WidgetAsset::query()->where('pageable_id', $draft->id)->exists())->toBeFalse();

    // Layout Builder is updated before the draft is published.
    foreach ($listeners as $listener) {
        Event::listen('capell.references-copied: widget_assets', $listener);
    }

    pageDraftItemsPublish($draft);

    expect(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta'])
        ->and(pageDraftItemsRow(pageDraftItemsLive($page), 'Alpha')->id)->toBe($live->id)
        ->and(itemPictures($live))->toBe(['own.jpg']);
});

it('copies the files of a draft once its transaction is over', function (): void {
    // Bug caught: everybody else waited to save the page until the last file was copied.
    ['page' => $page] = pageDraftItemsFixture();
    itemPicture(pageDraftItemsRow($page, 'Alpha'));
    $level = DB::transactionLevel();

    DB::transaction(function () use ($page, $level): void {
        pageDraftItemsDraft($page, 'draft');
        expect(DB::transactionLevel())->toBe($level + 1)->and(storedPictures())->toHaveCount(1);
    });

    expect(storedPictures())->toHaveCount(2);
});

it('leaves no file, item or workspace behind when a draft cannot be started', function (): void {
    ['page' => $page] = pageDraftItemsFixture();
    itemPicture(pageDraftItemsRow($page, 'Alpha'));
    $before = [WidgetAsset::query()->count(), Media::query()->count(), Workspace::query()->withoutGlobalScopes()->count()];
    Event::listen('capell.references-copied: widget_assets', static fn () => throw new RuntimeException('Stopped half way.'));

    expect(fn (): Page => pageDraftItemsDraft($page, 'draft'))->toThrow(RuntimeException::class, 'Stopped half way.')
        ->and([WidgetAsset::query()->count(), Media::query()->count(), Workspace::query()->withoutGlobalScopes()->count()])->toBe($before)
        ->and(storedPictures())->toHaveCount(1);
});

it('copies a file that could not be copied earlier before it publishes the draft, or publishes nothing', function (bool $isBackInTime): void {
    ['page' => $page] = pageDraftItemsFixture();
    $picture = itemPicture(pageDraftItemsRow($page, 'Alpha'));
    Exceptions::fake();
    app()->bind(Filesystem::class, static fn () => throw new RuntimeException('The store is down.'));
    $draft = pageDraftItemsDraft($page, 'draft');
    app()->offsetUnset(Filesystem::class);
    $copy = pageDraftItemsRow($draft, 'Alpha');
    expect(storedPictures())->toHaveCount(1);
    Exceptions::assertReported(static fn (RuntimeException $exception): bool => $exception->getMessage() === 'The store is down.');

    if (! $isBackInTime) {
        Media::query()->whereKey($picture->id)->toBase()->delete();
        expect(fn (): Version => pageDraftItemsPublish($draft))->toThrow(RuntimeException::class, 'could not be copied')
            ->and(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta'])
            ->and(pageDraftItemsLive($page)->id)->toBe($page->id);

        return;
    }

    pageDraftItemsPublish($draft);
    expect(storedPictures())->toHaveCount(2)
        ->and(itemPictures($copy))->toBe(['own.jpg'])
        ->and(pageDraftItemsLive($page)->id)->toBe($draft->id);
})->with(['the file is there' => true, 'the picture is gone' => false]);

it('removes the copies of a draft with it, however it goes', function (Closure $remove): void {
    // Bug caught: only "Delete draft" on the page did, so items and picture files piled up.
    ['page' => $page] = pageDraftItemsFixture();
    $live = pageDraftItemsRow($page, 'Alpha');
    itemPicture($live);
    $draft = pageDraftItemsDraft($page, 'draft');
    expect(storedPictures())->toHaveCount(2);

    $remove(pageDraftItemsWorkspace($draft), $draft);

    expect(WidgetAsset::query()->where('pageable_id', $draft->id)->exists())->toBeFalse()
        ->and(storedPictures())->toHaveCount(1)
        ->and(Media::query()->where('model_type', $live->getMorphClass())->pluck('model_id')->all())->toEqual([$live->id])
        ->and(itemPictures($live))->toBe(['own.jpg'])
        ->and(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta']);
})->with([
    'deleted on the page' => [static function (Workspace $workspace, Page $draft): void {
        DeletePageDraftAction::run($draft);
    }],
    'deleted from the list' => [static fn (Workspace $workspace) => $workspace->delete()],
    'deleted for good' => [static fn (Workspace $workspace) => $workspace->forceDelete()],
    'pruned' => [static function (Workspace $workspace): void {
        DB::table('workspaces')->where('id', $workspace->id)->update(['status' => WorkspaceStatusEnum::Abandoned->value]);
        test()->artisan(PruneAbandonedPublishingStudioCommand::class)->assertSuccessful();
        expect(Workspace::query()->whereKey($workspace->id)->exists())->toBeFalse();
    }],
]);

it('gives a restored draft the items that are live then', function (): void {
    $fixture = pageDraftItemsFixture();
    ['page' => $page] = $fixture;
    itemPicture(pageDraftItemsRow($page, 'Alpha'));
    $draft = pageDraftItemsDraft($page, 'draft');
    $workspace = pageDraftItemsWorkspace($draft);
    $workspace->delete();
    pageDraftItemsPlace($fixture, $page, 'Echo', 'main', 3);
    Workspace::query()->withTrashed()->findOrFail($workspace->id)->restore();

    expect(WidgetAsset::query()->where('pageable_id', $draft->id)->count())->toBe(5)->and(storedPictures())->toHaveCount(2);
    pageDraftItemsPublish($draft);

    expect(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Echo', 'Charlie', 'Delta'])
        ->and(itemPictures(pageDraftItemsRow(pageDraftItemsLive($page), 'Alpha')))->toBe(['own.jpg']);
});

it('keeps a picture of a removed draft that another item still shows', function (): void {
    ['page' => $page, 'other' => $other] = pageDraftItemsFixture();
    itemPicture(pageDraftItemsRow($page, 'Alpha'));
    $draft = pageDraftItemsDraft($page, 'draft');
    $copied = pageDraftItemsRow($draft, 'Alpha')->getMedia(MediaCollectionEnum::Image->value)->sole();
    pageDraftItemsRow($other, 'Other')->update(['meta' => ['image' => $copied->uuid]]);

    DeletePageDraftAction::run($draft);

    Storage::disk('public')->assertExists($copied->getPathRelativeToRoot());
    expect(Media::query()->whereKey($copied->id)->exists())->toBeTrue();
});

it('tells the person on any screen, and leaves what they typed', function (Closure $refusal): void {
    test()->actingAsAdmin();
    $screen = new class extends Component
    {
        public string $words = '';

        public static ?Closure $refusal = null;

        public function save(): never
        {
            throw self::$refusal instanceof Closure ? (self::$refusal)() : new RuntimeException('Nothing to refuse with.');
        }

        public function render(): string
        {
            return '<div>{{ $words }}</div>';
        }
    };
    $screen::$refusal = $refusal;

    Livewire::test($screen::class)->set('words', 'Typed for an hour')->call('save')
        ->assertNotified()
        ->assertSee('Typed for an hour');
})->with([
    'an item' => [PageItemsNotSavedException::changedElsewhere(...)],
    'a draft' => [RecordInUseException::changedElsewhere(...)],
]);
