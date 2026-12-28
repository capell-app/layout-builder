<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderAssetHarness;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
    Queue::fake();
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');
    config()->set('media-library.queue_conversions_by_default', true);
});

function sharedConversionHarness(Page $page, Widget $widget): LayoutBuilderAssetHarness
{
    $harness = new LayoutBuilderAssetHarness;
    $harness->layout = Layout::factory()->create();
    $harness->page = $page;
    $harness->containers = ['main' => ['widgets' => [['widget_key' => $widget->key, 'occurrence' => 1]]]];
    $harness->selectedRecords = ['main' => [[]]];
    $harness->setContainerWidgets(['main' => [$widget->fresh() ?? $widget]]);

    return $harness;
}

/** @return array{widget: Widget, shared: WidgetAsset, page: Page, otherPage: Page} */
function sharedConversionFixture(): array
{
    $page = Page::factory()->withTranslations()->create();
    $otherPage = Page::factory()->withTranslations()->create();
    $widget = Widget::factory()->create(['key' => 'hero']);
    $shared = WidgetAsset::factory()->widget($widget)->asset($otherPage)->create([
        'occurrence' => 1, 'order' => 1, 'workspace_id' => 0,
        'container' => null, 'pageable_id' => null, 'pageable_type' => null,
        'meta' => ['heading' => ['en' => 'Shared heading']],
    ]);
    $shared->addMediaFromString((string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Z3h8AAAAASUVORK5CYII=', true))
        ->usingFileName('hero.png')->toMediaCollection('image');

    return ['widget' => $widget, 'shared' => $shared, 'page' => $page, 'otherPage' => $otherPage];
}

/** @return array<int, int> */
function resolvedAssetIds(Page $page, Widget $widget): array
{
    $harness = sharedConversionHarness($page, $widget);

    return $harness->exposeFilterContainerWidgetAssets(WidgetAsset::query()->where('widget_id', $widget->getKey())->get(), 'main', 1, $widget)
        ->map(fn (WidgetAsset $asset): int => $asset->id)->values()->all();
}

/** Convert the widget on $page to page-specific assets and save, as the toggle and Save do. */
function convertToPageAssets(Page $page, Widget $widget): LayoutBuilderAssetHarness
{
    $harness = sharedConversionHarness($page, $widget);
    $harness->assets = ['main' => [$harness->exposeMapWidgetAssets($widget->load('assets'), 'main')]];
    $harness->exposeUpdatePageAssets('main', 0, true);
    $harness->exposeSaveAssets();

    return $harness;
}

it('copies shared assets, their settings and media to the page and leaves the shared output on other pages', function (): void {
    // Catches: converting moving the shared row onto one page, which emptied the widget on every other page.
    ['widget' => $widget, 'shared' => $shared, 'page' => $page, 'otherPage' => $otherPage] = sharedConversionFixture();

    $harness = convertToPageAssets($page, $widget);

    $copy = WidgetAsset::query()->where('pageable_id', $page->getKey())->where('pageable_type', $page->getMorphClass())->sole();
    $shared->refresh();

    expect($shared->pageable_id)->toBeNull()
        ->and($shared->getMedia('image'))->toHaveCount(1)
        ->and($copy->getKey())->not->toBe($shared->getKey())
        ->and($copy->asset_id)->toBe($shared->asset_id)
        ->and($copy->container)->toBe('main')
        ->and($copy->meta['heading'] ?? null)->toBe(['en' => 'Shared heading'])
        ->and($copy->getMedia('image'))->toHaveCount(1)
        ->and($copy->getFirstMedia('image')?->getKey())->not->toBe($shared->getFirstMedia('image')?->getKey())
        ->and(data_get($harness->assets, 'main.0.0.id'))->toBe($copy->getKey())
        ->and(resolvedAssetIds($page, $widget))->toBe([$copy->getKey()])
        ->and(resolvedAssetIds($otherPage, $widget))->toBe([$shared->getKey()]);
});

it('never deletes the shared row when an asset is removed from the page copy', function (): void {
    // Catches: a page save treating the shared row as its own and deleting it for every page.
    ['widget' => $widget, 'shared' => $shared, 'page' => $page] = sharedConversionFixture();
    convertToPageAssets($page, $widget);

    $harness = sharedConversionHarness($page, $widget);
    $harness->assets = ['main' => [$harness->exposeMapWidgetAssets($widget->load(['assets' => fn (Relation $query): Relation => $query->where('pageable_id', $page->getKey())]), 'main')]];
    $harness->selectedRecords = ['main' => [['page.' . $shared->asset_id]]];
    $harness->removeSelectedAssets('main', 0);
    $harness->exposeSaveAssets();

    expect(WidgetAsset::query()->whereKey($shared->getKey())->exists())->toBeTrue()
        ->and(WidgetAsset::query()->where('pageable_id', $page->getKey())->where('asset_id', (string) $shared->asset_id)->exists())->toBeFalse();
});

it('goes back to the shared assets by dropping the page copies, without changing the shared rows', function (): void {
    // Catches: the reverse toggle promoting the page copy over the shared assets every other page shows.
    ['widget' => $widget, 'shared' => $shared, 'page' => $page, 'otherPage' => $otherPage] = sharedConversionFixture();
    convertToPageAssets($page, $widget);

    $harness = sharedConversionHarness($page, $widget);
    $harness->assets = ['main' => [$harness->exposeMapWidgetAssets($widget->load('assets'), 'main')]];

    expect($harness->exposeShowSharedAssetsInstead('main', 0))->toBeTrue()
        ->and(data_get($harness->assets, 'main.0.*.id'))->toBe([$shared->getKey()]);

    $harness->exposeSaveAssets();

    expect(WidgetAsset::query()->where('widget_id', $widget->getKey())->pluck('id')->all())->toBe([$shared->getKey()])
        ->and($shared->refresh()->pageable_id)->toBeNull()
        ->and($shared->getMedia('image'))->toHaveCount(1)
        ->and(resolvedAssetIds($page, $widget))->toBe([$shared->getKey()])
        ->and(resolvedAssetIds($otherPage, $widget))->toBe([$shared->getKey()]);
});

it('promotes page assets to shared when the widget has no shared assets to go back to', function (): void {
    // Catches: the reverse toggle discarding a page's only assets when nothing shared exists.
    $page = Page::factory()->withTranslations()->create();
    $widget = Widget::factory()->create(['key' => 'hero']);
    $own = WidgetAsset::factory()->widget($widget)->asset($page)->create([
        'occurrence' => 1, 'order' => 1, 'workspace_id' => 0,
        'container' => 'main', 'pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass(),
    ]);

    $harness = sharedConversionHarness($page, $widget);
    $harness->assets = ['main' => [$harness->exposeMapWidgetAssets($widget->load('assets'), 'main')]];

    expect($harness->exposeShowSharedAssetsInstead('main', 0))->toBeFalse();

    $harness->exposeUpdatePageAssets('main', 0, false);
    $harness->exposeSaveAssets();

    expect($own->refresh()->pageable_id)->toBeNull()
        ->and($own->container)->toBeNull()
        ->and(WidgetAsset::query()->where('widget_id', $widget->getKey())->count())->toBe(1);
});
