<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
});

/**
 * A layout whose main area has the same widget twice, and a page on it that holds one item in each.
 *
 * @return array{layout: Layout, widget: Widget, page: Page, first: WidgetAsset, second: WidgetAsset}
 */
function sharedRowsFixture(): array
{
    $widget = Widget::factory()->create(['key' => 'items', 'admin' => ['asset_types' => ['page']]]);
    $layout = Layout::factory()->site(Site::factory()->create())->create(['containers' => [
        'main' => ['widgets' => [['widget_key' => 'items', 'occurrence' => 1], ['widget_key' => 'items', 'occurrence' => 2]]],
        'aside' => ['widgets' => []],
    ]]);
    $page = Page::factory()->create(['site_id' => $layout->site_id, 'layout_id' => $layout->getKey()]);

    return ['layout' => $layout, 'widget' => $widget, 'page' => $page, 'first' => sharedRowsItem($page, 1), 'second' => sharedRowsItem($page, 2)];
}

/** @param array<string, mixed> $attributes */
function sharedRowsItem(Page $page, int $occurrence, array $attributes = []): WidgetAsset
{
    return WidgetAsset::factory()->widget(Widget::query()->where('key', 'items')->sole())->page($page, 'main', $occurrence)->create([
        'asset_type' => $page->getMorphClass(), 'asset_id' => Page::factory()->create(['site_id' => $page->site_id])->getKey(), ...$attributes,
    ]);
}

function sharedRowsEditor(Layout $layout, ?Page $page = null): Testable
{
    // The same person throughout, who holds the page's editing lock.
    auth()->check() || test()->actingAsAdmin();

    return Livewire::test(LayoutBuilder::class, array_filter(['layout' => $layout->refresh(), 'page' => $page?->refresh()]));
}

/** Where a row is stored: its area and number, or "parked" for one no widget shows. */
function sharedRowsPlace(WidgetAsset $row): string
{
    $row->refresh();

    return $row->occurrence > 1000 ? 'parked' : sprintf('%s/%d', $row->container ?? 'shared', $row->occurrence);
}

it('moves the items of every page on the layout, whoever may see them', function (string $whose): void {
    ['layout' => $layout] = sharedRowsFixture();
    $page = Page::factory()->create([
        'site_id' => $whose === 'a page on another site' ? Site::factory()->create()->getKey() : $layout->site_id,
        'layout_id' => $layout->getKey(),
        ...($whose === 'a page that is not published yet' ? ['visible_from' => now()->addMonth()] : []),
    ]);
    $row = sharedRowsItem($page, 1, $whose === 'a workspace' ? ['workspace_id' => 7] : []);

    if ($whose === 'a page in the bin') {
        $page->delete();
    }

    sharedRowsEditor($layout)->call('moveWidgetToContainer', 'main', 0, 'aside')->call('saveLayout')->assertHasNoErrors();

    expect(sharedRowsPlace($row))->toBe('aside/1');
})->with(['a page on another site', 'a page that is not published yet', 'a page in the bin', 'a workspace']);

it('leaves the pages of another layout and shared items where they are', function (): void {
    ['layout' => $layout, 'widget' => $widget] = sharedRowsFixture();
    $elsewhere = Layout::factory()->create(['site_id' => $layout->site_id, 'containers' => $layout->containers]);
    $row = sharedRowsItem(Page::factory()->create(['site_id' => $layout->site_id, 'layout_id' => $elsewhere->getKey()]), 1);
    $shared = WidgetAsset::factory()->widget($widget)->create(['asset_type' => 'page', 'asset_id' => $row->asset_id, 'occurrence' => 1, 'container' => null, 'pageable_id' => null, 'pageable_type' => null]);

    sharedRowsEditor($layout)->call('moveWidgetToContainer', 'main', 0, 'aside')->call('saveLayout')->assertHasNoErrors();

    expect(sharedRowsPlace($row))->toBe('main/1')->and(sharedRowsPlace($shared))->toBe('shared/1');
});

it("leaves another page's items with the original when a widget gets its own copy", function (): void {
    // An independent copy replaces the widget at its place, so the items there belong to the copy from now on.
    ['layout' => $layout, 'widget' => $widget, 'first' => $first] = sharedRowsFixture();

    sharedRowsEditor($layout)->call('makeIndependentWidgetCopy', 'main', 0)->call('saveLayout')->assertHasNoErrors();

    $copyKey = data_get($layout->refresh()->containers, 'main.widgets.0.widget_key');
    expect($copyKey)->not->toBe($widget->key)
        ->and(sharedRowsPlace($first))->toBe('main/1')
        ->and($first->widget?->key)->toBe($copyKey);
});

it('tells the second of two people that the layout changed, and lets the first one win', function (): void {
    ['layout' => $layout, 'first' => $first, 'second' => $second] = sharedRowsFixture();
    $one = sharedRowsEditor($layout);
    $two = sharedRowsEditor($layout);

    $one->call('moveWidgetDown', 'main', 0)->call('saveLayout')->assertHasNoErrors();
    $two->call('removeWidget', 'main', 0)->call('saveLayout')->assertHasErrors('layoutConflict');

    expect(data_get($layout->refresh()->containers, 'main.widgets.*.occurrence'))->toBe([2, 1])
        ->and(sharedRowsPlace($first))->toBe('main/1')->and(sharedRowsPlace($second))->toBe('main/2');
});

it('takes the items along when two alike widgets swap areas and the layout looks the same afterwards', function (bool $onPage, int $secondsLater): void {
    // Bug caught: the stored areas are identical, so nothing was saved, and every other page kept its items in the wrong widget.
    Date::setTestNow(now()->startOfSecond());
    ['layout' => $layout, 'page' => $page, 'first' => $first, 'second' => $second] = sharedRowsFixture();
    // As the editor stores it, so the save below really leaves the same areas behind.
    $area = static fn (int ...$numbers): array => ['widgets' => array_map(static fn (int $number): array => ['widget_key' => 'items', 'occurrence' => $number], $numbers), 'meta' => []];
    $layout->update(['containers' => ['main' => $area(1), 'aside' => $area(1), 'foot' => $area()]]);
    $second->update(['container' => 'aside', 'occurrence' => 1]);
    $other = Page::factory()->create(['site_id' => $layout->site_id, 'layout_id' => $layout->getKey()]);
    [$othersFirst, $othersSecond] = [sharedRowsItem($other, 1), sharedRowsItem($other, 1, ['container' => 'aside'])];
    $before = $layout->refresh()->containers;
    $savedAt = $layout->updated_at;
    $two = sharedRowsEditor($layout);
    Date::setTestNow(now()->addSeconds($secondsLater));

    sharedRowsEditor($layout, $onPage ? $page : null)->call('moveWidgetToContainer', 'main', 0, 'foot')->call('moveWidgetToContainer', 'aside', 0, 'main')->call('moveWidgetToContainer', 'foot', 0, 'aside')->call('saveLayout')->assertHasNoErrors();

    expect($layout->refresh()->containers)->toBe($before)
        ->and(array_map(sharedRowsPlace(...), [$first, $second, $othersFirst, $othersSecond]))->toBe(['aside/1', 'main/1', 'aside/1', 'main/1']);

    if ($secondsLater > 0) {
        expect($layout->updated_at?->toDateTimeString())->toBeGreaterThan((string) $savedAt?->toDateTimeString());
        $two->call('removeWidget', 'main', 0)->call('saveLayout')->assertHasErrors('layoutConflict');
    }
})->with(['page editor' => true, 'Layouts screen' => false])->with(['within the same second' => 0, 'later' => 5]);

it('knows a widget by its place when its note was made for another arrangement', function (): void {
    ['layout' => $layout, 'first' => $first, 'second' => $second] = sharedRowsFixture();

    $layout->update(['containers' => ['main' => ['widgets' => [
        ['widget_key' => 'items', 'occurrence' => 1, 'editor_origin' => 'gone|1|items'], ['widget_key' => 'items', 'occurrence' => 2],
    ]]]]);

    expect(sharedRowsPlace($first))->toBe('main/1')->and(sharedRowsPlace($second))->toBe('main/2');
});

it('follows a widget through several saves in one visit', function (): void {
    ['layout' => $layout, 'first' => $first, 'second' => $second] = sharedRowsFixture();

    sharedRowsEditor($layout)
        ->call('moveWidgetToContainer', 'main', 0, 'aside')->call('saveLayout')
        ->call('saveContainer', ['key' => 'top', 'meta' => []], 'aside')->call('saveLayout')
        ->call('duplicateWidget', 'top', 0)->call('removeWidget', 'top', 0)->call('saveLayout')
        ->assertHasNoErrors();

    expect(sharedRowsPlace($first))->toBe('top/2')->and(sharedRowsPlace($second))->toBe('main/2');
});

it('changes nothing for other pages when a removal is undone before saving', function (): void {
    ['layout' => $layout, 'first' => $first, 'second' => $second] = sharedRowsFixture();

    sharedRowsEditor($layout)->call('removeWidget', 'main', 0)->call('undoLayoutMutation')->call('saveLayout')->assertHasNoErrors();

    expect(sharedRowsPlace($first))->toBe('main/1')->and(sharedRowsPlace($second))->toBe('main/2');
});

it('opens and saves a widget whose number starts at two without losing its items', function (): void {
    // Bug caught: the editor numbered widgets from one, so it looked for the items under a number they never had.
    ['layout' => $layout, 'page' => $page, 'second' => $second] = sharedRowsFixture();
    $other = sharedRowsItem(Page::factory()->create(['site_id' => $layout->site_id, 'layout_id' => $layout->getKey()]), 2);
    $layout->update(['containers' => ['main' => ['widgets' => [['widget_key' => 'items', 'occurrence' => 2]]]]]);

    $editor = sharedRowsEditor($layout, $page);
    expect($editor->get('assets.main.0'))->toHaveCount(1);
    $editor->call('layoutUpdated')->call('saveLayout')->assertHasNoErrors();

    expect(sharedRowsPlace($second))->toBe('main/2')->and(sharedRowsPlace($other))->toBe('main/2');
});

it('starts a pasted widget empty on every other page', function (): void {
    ['layout' => $layout, 'first' => $first, 'second' => $second] = sharedRowsFixture();

    sharedRowsEditor($layout)
        ->call('copyLayoutWidget', 'main', 0)->call('removeWidget', 'main', 0)->call('pasteLayoutFragment', 'aside')
        ->call('saveLayout')->assertHasNoErrors();

    expect(sharedRowsPlace($first))->toBe('parked')->and(sharedRowsPlace($second))->toBe('main/2');
});

it('does not touch an item, its settings or its dates, and never needs a query for each page', function (): void {
    ['layout' => $layout, 'first' => $first] = sharedRowsFixture();
    WidgetAsset::query()->whereKey($first->getKey())->toBase()->update(['meta' => json_encode(['note' => 'Kept']), 'updated_at' => '2026-01-02 03:04:05']);
    $before = $first->refresh()->getAttributes();
    $move = static function () use ($layout): int {
        $containers = $layout->refresh()->containers;
        DB::flushQueryLog();
        DB::enableQueryLog();
        $layout->update(['containers' => ['main' => $containers['aside'] ?? [], 'aside' => $containers['main'] ?? []]]);
        DB::disableQueryLog();

        return count(array_filter(DB::getQueryLog(), static fn (array $query): bool => Str::contains($query['query'], 'widget_assets')));
    };

    $forOnePage = $move();
    expect($first->refresh()->getAttributes())->toBe([...$before, 'container' => 'aside']);

    Page::factory()->count(12)->create(['site_id' => $layout->site_id, 'layout_id' => $layout->getKey()])->each(static fn (Page $page): WidgetAsset => sharedRowsItem($page, 1, ['container' => 'aside']));

    expect($move())->toBe($forOnePage)
        ->and(WidgetAsset::query()->where('container', 'main')->where('occurrence', 1)->count())->toBe(13);
});

it('stores no working notes in the layout or in a preset made from it', function (): void {
    ['layout' => $layout] = sharedRowsFixture();
    $editor = sharedRowsEditor($layout)->call('saveLayoutPreset', 'main', 'Kept')->call('saveLinkedLayoutPreset', ['main'], 'Linked')->call('layoutUpdated')->call('saveLayout')->assertHasNoErrors();

    expect(json_encode($editor->get('containers'), JSON_THROW_ON_ERROR))->toContain('editor_origin');

    foreach (['layouts', 'layout_presets'] as $table) {
        expect(DB::table($table)->count())->toBeGreaterThan(0)
            ->and(json_encode(DB::table($table)->get(), JSON_THROW_ON_ERROR))->not->toContain('editor_origin');
    }
});
