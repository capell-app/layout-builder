<?php

declare(strict_types=1);

use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\Actions\BuildRollbackPreviewAction;
use Capell\Core\EventSourcing\Rollback\Actions\CompareWithPreviousVersionAction;
use Capell\Core\EventSourcing\Rollback\RollbackFieldChangeData;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\EventSourcing\Serializers\PageStateSerializer;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\ParkedWidgetItems;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function layoutRollbackPage(): Page
{
    $page = Page::factory()->create();
    Translation::factory()->translatable($page)->language(Language::factory()->create())
        ->create(['title' => 'Title', 'content' => '<p>content</p>']);

    return $page;
}

function recordLayoutRevision(Page $page): int
{
    $page->load(['translations', 'pageUrls']);
    $page->save();

    return resolve(RollbackService::class)->currentVersion((string) $page->uuid);
}

/**
 * @return array<int, array{widget_id: int|null, container: string|null, order: int, meta: mixed}>
 */
function pageLayout(Page $page): array
{
    return WidgetAsset::query()
        ->where('pageable_type', $page->getMorphClass())
        ->where('pageable_id', $page->getKey())
        ->orderBy('container')
        ->orderBy('order')
        ->get()
        ->map(static fn (WidgetAsset $asset): array => [
            'widget_id' => $asset->widget_id,
            'container' => $asset->container,
            'order' => $asset->order,
            'meta' => $asset->meta,
        ])
        ->all();
}

it('restores the page layout widgets when a page is rolled back', function (): void {
    $page = layoutRollbackPage();
    $hero = Widget::factory()->create();
    $features = Widget::factory()->create();
    $pricing = Widget::factory()->create();

    WidgetAsset::factory()->page($page, 'main')->widget($hero)->asset($page)->create(['order' => 1, 'meta' => ['tone' => 'bold']]);
    $removed = WidgetAsset::factory()->page($page, 'main')->widget($features)->asset($page)->create(['order' => 2]);
    $targetVersion = recordLayoutRevision($page);
    $layoutAtTarget = pageLayout($page);

    $removed->delete();
    WidgetAsset::query()->where('widget_id', $hero->id)->update(['order' => 5, 'meta' => json_encode(['tone' => 'quiet'])]);
    WidgetAsset::factory()->page($page, 'sidebar')->widget($pricing)->asset($page)->create(['order' => 1]);
    recordLayoutRevision($page->refresh());

    $preview = BuildRollbackPreviewAction::run($page->refresh(), $targetVersion);
    $paths = array_map(static fn (RollbackFieldChangeData $change): string => $change->path, $preview->fields);

    expect($paths)->toContain('layoutWidgets');

    ApplyRollbackAction::run($page->refresh(), $targetVersion);

    expect(pageLayout($page))->toBe($layoutAtTarget);
});

it('keeps the current layout when restoring a revision recorded before layouts were captured', function (): void {
    $page = layoutRollbackPage();
    $widget = Widget::factory()->create();
    WidgetAsset::factory()->page($page, 'main')->widget($widget)->asset($page)->create(['order' => 1]);

    $serializer = resolve(PageStateSerializer::class);
    $legacyState = $serializer->capture($page->refresh());
    unset($legacyState['layoutWidgets']);

    $serializer->restore($page->refresh(), $legacyState);

    expect(pageLayout($page))->toHaveCount(1);
});

it('only restores widgets placed on the rolled-back page', function (): void {
    $page = layoutRollbackPage();
    $otherPage = layoutRollbackPage();
    $widget = Widget::factory()->create();

    WidgetAsset::factory()->page($page, 'main')->widget($widget)->asset($page)->create(['order' => 1]);
    WidgetAsset::factory()->page($otherPage, 'main')->widget($widget)->asset($otherPage)->create(['order' => 1]);
    $targetVersion = recordLayoutRevision($page);

    WidgetAsset::factory()->page($page, 'main')->widget(Widget::factory()->create())->asset($page)->create(['order' => 2]);
    recordLayoutRevision($page->refresh());

    ApplyRollbackAction::run($page->refresh(), $targetVersion);

    expect(pageLayout($page))->toHaveCount(1)
        ->and(pageLayout($otherPage))->toHaveCount(1);
});

it('shows layout widget changes in a version comparison and restores them from that version', function (): void {
    $page = layoutRollbackPage();
    $hero = Widget::factory()->create();
    WidgetAsset::factory()->page($page, 'main')->widget($hero)->asset($page)->create(['order' => 1]);
    $withHero = recordLayoutRevision($page);
    $layoutWithHero = pageLayout($page);

    WidgetAsset::factory()->page($page, 'sidebar')->widget(Widget::factory()->create())->asset($page)->create(['order' => 1]);
    $withSidebar = recordLayoutRevision($page->refresh());

    $comparison = CompareWithPreviousVersionAction::run($page->refresh(), $withSidebar);
    $layoutChange = collect($comparison->fields)->firstWhere('path', 'layoutWidgets');

    throw_unless($layoutChange instanceof RollbackFieldChangeData, RuntimeException::class, 'The comparison must list the layout widget change.');

    expect($comparison->previousVersion)->toBe($withHero)
        ->and(count((array) $layoutChange->after))->toBe(count((array) $layoutChange->before) + 1);

    ApplyRollbackAction::run($page->refresh(), $withHero);

    expect(pageLayout($page))->toBe($layoutWithHero);
});

/** @param  array<string, list<string>>  $areas  the widgets of each area, as key and number */
function rollbackLayoutBecomes(Page $page, array $areas): void
{
    Layout::query()->findOrFail($page->layout_id)->update(['containers' => array_map(static fn (array $widgets): array => ['widgets' => array_map(static fn (string $widget): array => [
        'widget_key' => explode('.', $widget)[0],
        'occurrence' => (int) explode('.', $widget)[1],
    ], $widgets)], $areas)]);
}

/** @return array<string, string> where each item is, by its order */
function rollbackItemPlaces(Page $page): array
{
    return WidgetAsset::query()->where('pageable_id', $page->id)->orderBy('order')->get()
        ->mapWithKeys(static fn (WidgetAsset $item): array => ['item ' . $item->order => $item->occurrence >= ParkedWidgetItems::FIRST_POSITION ? 'aside' : $item->container . '.' . $item->occurrence])->all();
}

it('puts the items of an older version where their widgets are once it is back', function (Closure $change, array $expected, bool $isShared): void {
    // Bug caught: an item went back to a place the layout no longer has, or to the wrong one of two alike widgets.
    $page = layoutRollbackPage();

    // A layout that other pages use stays as it is. One of the page's own goes back too, with every item where it was.
    if ($isShared) {
        Page::factory()->create(['layout_id' => $page->layout_id]);
    } else {
        $expected = ['item 1' => 'main.1', 'item 2' => 'main.1', 'item 3' => 'main.2', 'item 4' => 'main.1'];
    }

    $card = Widget::factory()->create(['key' => 'card']);
    $list = Widget::factory()->create(['key' => 'list']);
    rollbackLayoutBecomes($page, ['main' => ['card.1', 'card.2', 'list.1'], 'side' => []]);

    foreach ([1 => [$card, 1], 2 => [$card, 1], 3 => [$card, 2], 4 => [$list, 1]] as $order => [$widget, $number]) {
        WidgetAsset::factory()->page($page, 'main', $number)->widget($widget)->asset(Page::factory()->create())->create(['order' => $order]);
    }

    $target = recordLayoutRevision($page);
    $change($page, static fn (int $order): WidgetAsset => WidgetAsset::query()->where('pageable_id', $page->id)->where('order', $order)->sole());
    recordLayoutRevision($page->refresh());

    ApplyRollbackAction::run($page->refresh(), $target);

    expect(rollbackItemPlaces($page))->toBe($expected);
})->with([
    'nothing moved' => [static fn (Page $page): null => null, ['item 1' => 'main.1', 'item 2' => 'main.1', 'item 3' => 'main.2', 'item 4' => 'main.1']],
    'a widget moved after one of its items was removed' => [static function (Page $page, Closure $item): void {
        $item(1)->delete();
        rollbackLayoutBecomes($page, ['main' => ['card.2', 'list.1'], 'side' => ['card.1']]);
    }, ['item 1' => 'side.1', 'item 2' => 'side.1', 'item 3' => 'main.2', 'item 4' => 'main.1']],
    'one item was moved to the other widget by hand' => [static function (Page $page, Closure $item): void {
        $item(1)->forceFill(['occurrence' => 2, 'updated_at' => now()->addMinute()])->save();
    }, ['item 1' => 'main.1', 'item 2' => 'main.1', 'item 3' => 'main.2', 'item 4' => 'main.1']],
    'a widget moved after its only item was edited' => [static function (Page $page, Closure $item): void {
        $item(4)->forceFill(['meta' => ['tone' => 'loud'], 'updated_at' => now()->addMinute()])->save();
        rollbackLayoutBecomes($page, ['main' => ['card.1', 'card.2'], 'side' => ['list.1']]);
    }, ['item 1' => 'main.1', 'item 2' => 'main.1', 'item 3' => 'main.2', 'item 4' => 'side.1']],
    'an area was renamed after the only item in it was removed' => [static function (Page $page, Closure $item): void {
        $item(4)->delete();
        rollbackLayoutBecomes($page, ['main' => ['card.1', 'card.2'], 'side' => ['list.1']]);
    }, ['item 1' => 'main.1', 'item 2' => 'main.1', 'item 3' => 'main.2', 'item 4' => 'side.1']],
    'a widget was removed' => [static function (Page $page): void {
        rollbackLayoutBecomes($page, ['main' => ['card.1', 'card.2'], 'side' => []]);
    }, ['item 1' => 'main.1', 'item 2' => 'main.1', 'item 3' => 'main.2', 'item 4' => 'aside']],
    'the page has another layout since' => [static function (Page $page): void {
        $before = clone $page;
        $page->update(['layout_id' => Layout::factory()->create()->id]);
        rollbackLayoutBecomes($before, ['main' => ['card.1', 'card.2'], 'centre' => ['list.1']]);
    }, ['item 1' => 'main.1', 'item 2' => 'main.1', 'item 3' => 'main.2', 'item 4' => 'centre.1']],
])->with(['on a shared layout' => true, 'on a layout of its own' => false]);

it('gives a widget its items back when it is added again after the page was rolled back', function (): void {
    // Bug caught: the rollback took the note of which widget the items belong to off them.
    $page = layoutRollbackPage();
    $list = Widget::factory()->create(['key' => 'list']);
    rollbackLayoutBecomes($page, ['main' => ['list.1']]);
    WidgetAsset::factory()->page($page, 'main', 1)->widget($list)->asset(Page::factory()->create())->create(['order' => 1]);
    $target = recordLayoutRevision($page);
    rollbackLayoutBecomes($page, ['main' => []]);
    recordLayoutRevision($page->refresh());
    ApplyRollbackAction::run($page->refresh(), $target);

    rollbackLayoutBecomes($page, ['main' => ['list.1']]);

    expect(rollbackItemPlaces($page))->toBe(['item 1' => 'main.1']);
});

it('gives an item a new id without the pictures of an item of another page that has its id now', function (): void {
    Storage::fake('public');
    $page = layoutRollbackPage();
    $list = Widget::factory()->create(['key' => 'list']);
    rollbackLayoutBecomes($page, ['main' => ['list.1']]);
    $item = WidgetAsset::factory()->page($page, 'main', 1)->widget($list)->asset(Page::factory()->create())->create(['order' => 1]);
    $target = recordLayoutRevision($page);
    $elsewhere = layoutRollbackPage();
    WidgetAsset::query()->whereKey($item->id)->update(['pageable_id' => $elsewhere->id]);
    $item->addMedia(UploadedFile::fake()->image('elsewhere.jpg'))->toMediaCollection(MediaCollectionEnum::Image->value, 'public');
    recordLayoutRevision($page->refresh());

    ApplyRollbackAction::run($page->refresh(), $target);

    $restored = WidgetAsset::query()->where('pageable_id', $page->id)->sole();
    expect($restored->id)->not->toBe($item->id)
        ->and($restored->media()->count())->toBe(0)
        ->and(WidgetAsset::query()->where('pageable_id', $elsewhere->id)->sole()->media()->count())->toBe(1);
});
