<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Actions\ApplyLayoutSidebarWidgetContributionsAction;
use Capell\LayoutBuilder\Actions\BulkChanges\ApplyLayoutBulkChangeRunAction;
use Capell\LayoutBuilder\Actions\BulkChanges\PreviewLayoutBulkChangeAction;
use Capell\LayoutBuilder\Actions\BulkChanges\RevertLayoutBulkChangeRunAction;
use Capell\LayoutBuilder\Actions\RepairStarterMainAreasAction;
use Capell\LayoutBuilder\Contracts\LayoutSidebarWidgetContributor;
use Capell\LayoutBuilder\Data\LayoutBulkChangeCriteriaData;
use Capell\LayoutBuilder\Data\LayoutBulkWidgetOperationData;
use Capell\LayoutBuilder\Enums\LayoutBulkWidgetOperationType;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\ParkedWidgetItems;
use Capell\LayoutBuilder\Tests\Fixtures\StandardLayoutSidebarContributor;
use Capell\Tests\Support\MySqlKeyOrder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;

// Every test here stores its JSON as MySQL does, which sorts the keys of an object.

/** @return list<mixed> the keys of the widgets in an area, from top to bottom */
function keyOrderWidgets(?Layout $layout, string $area): array
{
    $widgets = data_get($layout?->containers, $area . '.widgets');

    return is_array($widgets) ? array_values(array_map(static fn (mixed $widget): mixed => data_get($widget, 'widget_key'), $widgets)) : [];
}

/** @param array<string, mixed> $containers */
function keyOrderLayout(string $key, array $containers): Layout
{
    $layout = Layout::factory()->create(['key' => $key, 'status' => true]);
    $layout->forceFill(['containers' => $containers])->save();
    MySqlKeyOrder::store('layouts', 'containers', $layout->getKey());

    return $layout->refresh();
}

function keyOrderContributor(): void
{
    app()->bind(StandardLayoutSidebarContributor::class, fn (): StandardLayoutSidebarContributor => new StandardLayoutSidebarContributor);
    app()->tag([StandardLayoutSidebarContributor::class], LayoutSidebarWidgetContributor::TAG);
    Widget::factory()->create(['key' => 'standard-sidebar']);
}

it('makes room for a contributed sidebar beside an untouched main area', function (): void {
    keyOrderContributor();
    $layout = keyOrderLayout('default', ['main' => ['widgets' => [['widget_key' => 'page-content', 'occurrence' => 1]], 'meta' => ['colspan' => 12]]]);

    ApplyLayoutSidebarWidgetContributionsAction::run($layout);

    expect(data_get($layout->fresh()?->containers, 'main.meta.colspan'))->toBe(9)
        ->and(keyOrderWidgets($layout->fresh(), 'main'))->toBe(['page-content', 'page-slot']);
});

it('repairs a stored layout whose untouched main area was left too wide, once', function (): void {
    keyOrderContributor();
    $sidebar = ['widgets' => [['widget_key' => 'standard-sidebar'], ['widget_key' => 'mine']], 'meta' => ['colspan' => 3]];
    $layout = keyOrderLayout('default', ['main' => ['widgets' => [['widget_key' => 'page-content', 'occurrence' => 1]], 'meta' => ['colspan' => 12]], 'sidebar' => $sidebar]);

    expect(RepairStarterMainAreasAction::run())->toBe(1);
    $repaired = $layout->fresh()?->containers;

    expect(data_get($repaired, 'main.meta.colspan'))->toBe(9)
        ->and(keyOrderWidgets($layout->fresh(), 'sidebar'))->toBe(['standard-sidebar', 'mine'])
        ->and(RepairStarterMainAreasAction::run())->toBe(0)
        ->and($layout->fresh()?->containers)->toBe($repaired);
});

it('leaves a layout alone that somebody changed, or that has no contributed widget', function (string $key, array $containers): void {
    keyOrderContributor();
    $layout = keyOrderLayout($key, $containers);
    $before = DB::table('layouts')->where('id', $layout->getKey())->first();

    RepairStarterMainAreasAction::run();

    expect(DB::table('layouts')->where('id', $layout->getKey())->first())->toEqual($before)
        ->and(Widget::query()->where('key', 'page-slot')->exists())->toBeFalse();
})->with([
    'main area with padding' => ['default', ['main' => ['widgets' => [['widget_key' => 'page-content', 'occurrence' => 1]], 'meta' => ['colspan' => 12, 'padding' => ['lg']]], 'sidebar' => ['widgets' => [['widget_key' => 'standard-sidebar']], 'meta' => ['colspan' => 3]]]],
    'main area with another widget' => ['default', ['main' => ['widgets' => [['widget_key' => 'page-content', 'occurrence' => 1], ['widget_key' => 'mine', 'occurrence' => 1]], 'meta' => ['colspan' => 12]], 'sidebar' => ['widgets' => [['widget_key' => 'standard-sidebar']], 'meta' => ['colspan' => 3]]]],
    'contributed widget removed' => ['default', ['main' => ['widgets' => [['widget_key' => 'page-content', 'occurrence' => 1]], 'meta' => ['colspan' => 12]], 'sidebar' => ['widgets' => [['widget_key' => 'mine']], 'meta' => ['colspan' => 3]]]],
    'layout of their own' => ['landing', ['main' => ['widgets' => [['widget_key' => 'page-content', 'occurrence' => 1]], 'meta' => ['colspan' => 12]], 'sidebar' => ['widgets' => [['widget_key' => 'standard-sidebar']], 'meta' => ['colspan' => 3]]]],
]);

it('repairs the other layouts when one cannot be saved', function (): void {
    keyOrderContributor();
    $areas = static fn (string $main): array => ['main' => ['widgets' => [['widget_key' => $main, 'occurrence' => 1]], 'meta' => ['colspan' => 12]], 'sidebar' => ['widgets' => [['widget_key' => 'standard-sidebar']], 'meta' => ['colspan' => 3]]];
    $broken = keyOrderLayout('default', $areas('page-content'));
    $other = keyOrderLayout('results', $areas('page-slot'));
    DB::table('layouts')->where('id', $broken->getKey())->update(['meta' => '{"layout_file":"gone::view"}']);

    expect(RepairStarterMainAreasAction::run())->toBe(1)
        ->and(data_get($broken->refresh()->containers, 'main.meta.colspan'))->toBe(12)
        ->and(data_get($other->refresh()->containers, 'main.meta.colspan'))->toBe(9);
});

it('repairs stored layouts only on MySQL, where the fault was', function (): void {
    keyOrderContributor();
    $layout = keyOrderLayout('default', ['main' => ['widgets' => [['widget_key' => 'page-content', 'occurrence' => 1]], 'meta' => ['colspan' => 12]], 'sidebar' => ['widgets' => [['widget_key' => 'standard-sidebar']], 'meta' => ['colspan' => 3]]]);
    $migration = require dirname(__DIR__, 2) . '/database/migrations/2026_12_23_000020_repair_starter_main_areas_beside_sidebars.php';
    assert($migration instanceof Migration && method_exists($migration, 'up'));
    $connection = DB::connection();

    $migration->up();

    expect(data_get($layout->refresh()->containers, 'main.meta.colspan'))->toBe($connection instanceof MySqlConnection && ! $connection->isMaria() ? 9 : 12);
});

it('applies and reverts a bulk change, with the areas in their order', function (): void {
    $layout = keyOrderLayout('landing', [
        'sidebar' => ['widgets' => []],
        'main' => ['widgets' => [['widget_key' => 'crumbs', 'occurrence' => 1, 'meta' => ['title' => 'A', 'size' => 1]], ['widget_key' => 'hero', 'occurrence' => 1]]],
        'end' => ['widgets' => []],
    ]);
    $before = $layout->containers;
    $run = PreviewLayoutBulkChangeAction::run(
        LayoutBulkChangeCriteriaData::fromPayload(['active_only' => true, 'layout_keys' => ['landing']]),
        LayoutBulkWidgetOperationData::fromPayload(['type' => LayoutBulkWidgetOperationType::MoveWidget->value, 'source_widget_key' => 'crumbs', 'target_widget_key' => 'hero', 'placement' => 'after']),
    );
    $result = $run->results()->firstOrFail();
    MySqlKeyOrder::store('layout_bulk_change_results', 'original_containers', $result->getKey());
    MySqlKeyOrder::store('layout_bulk_change_results', 'proposed_containers', $result->getKey());

    expect(ApplyLayoutBulkChangeRunAction::run($run)['applied_layouts'])->toBe(1);
    MySqlKeyOrder::store('layouts', 'containers', $layout->getKey());
    expect(array_keys($layout->refresh()->containers ?? []))->toBe(['sidebar', 'main', 'end'])
        ->and(keyOrderWidgets($layout, 'main'))->toBe(['hero', 'crumbs'])
        ->and(RevertLayoutBulkChangeRunAction::run($run->refresh())['reverted_layouts'])->toBe(1);
    MySqlKeyOrder::store('layouts', 'containers', $layout->getKey());

    expect($layout->refresh()->containers)->toEqual($before)
        ->and(array_keys($layout->containers ?? []))->toBe(['sidebar', 'main', 'end']);
});

it('refuses to revert a bulk change when the areas were put in another order since', function (): void {
    $layout = keyOrderLayout('landing', ['main' => ['widgets' => [['widget_key' => 'crumbs', 'occurrence' => 1], ['widget_key' => 'hero', 'occurrence' => 1]]], 'end' => ['widgets' => []]]);
    $run = PreviewLayoutBulkChangeAction::run(
        LayoutBulkChangeCriteriaData::fromPayload(['active_only' => true, 'layout_keys' => ['landing']]),
        LayoutBulkWidgetOperationData::fromPayload(['type' => LayoutBulkWidgetOperationType::MoveWidget->value, 'source_widget_key' => 'crumbs', 'target_widget_key' => 'hero', 'placement' => 'after']),
    );
    ApplyLayoutBulkChangeRunAction::run($run);
    $layout->refresh()->update(['containers' => array_reverse($layout->containers ?? [], true)]);

    expect(RevertLayoutBulkChangeRunAction::run($run->refresh())['revert_drifted_layouts'])->toBe(1);
});

it('keeps the order of the areas in a layout preset, and reads one stored before', function (): void {
    $preset = LayoutPreset::factory()->for(Site::factory())->create(['snapshot' => ['containers' => ['sidebar' => ['widgets' => []], 'main' => ['widgets' => []]]]]);
    MySqlKeyOrder::store('layout_presets', 'snapshot', $preset->getKey());

    expect(array_keys((array) data_get($preset->refresh()->snapshot, 'containers')))->toBe(['sidebar', 'main']);

    // An older release reads the column as it is, so the areas stay where it looks for them.
    expect(json_decode((string) $preset->getRawOriginal('snapshot'), true))->toHaveKey('containers.sidebar.widgets')
        ->and($preset->snapshot)->toBe(['containers' => ['sidebar' => ['widgets' => []], 'main' => ['widgets' => []]]]);

    DB::table('layout_presets')->where('id', $preset->getKey())->update(['snapshot' => '{"containers":{"main":{"widgets":[]}}}']);

    expect($preset->refresh()->snapshot)->toBe(['containers' => ['main' => ['widgets' => []]]]);
});

it('puts the items of two alike widgets back with their layout, also when an earlier release set them aside', function (bool $earlier): void {
    $widget = Widget::factory()->create(['key' => 'cards']);
    $placement = static fn (int $occurrence, string $title): array => ['widget_key' => 'cards', 'occurrence' => $occurrence, 'meta' => ['title' => $title, 'size' => ['wide' => 1, 'at' => 2]]];
    $areas = ['main' => ['widgets' => [$placement(1, 'First'), $placement(2, 'Second')]]];
    $layout = keyOrderLayout('landing', $areas);
    $page = Page::factory()->create(['layout_id' => $layout->getKey()]);
    $items = array_map(static fn (int $occurrence): WidgetAsset => WidgetAsset::factory()->widget($widget)->asset($page)->page($page, 'main', $occurrence)->create(), [1, 2]);

    $layout->update(['containers' => ['main' => ['widgets' => []]]]);

    foreach ($items as $index => $item) {
        expect(ParkedWidgetItems::isParked((string) $item->refresh()->container))->toBeTrue();

        if ($earlier) {
            $item->forceFill(['container' => ParkedWidgetItems::area(ParkedWidgetItems::earlierLayoutMark($areas), 'main', $index + 1)])->saveQuietly();
        }
    }

    // Two alike widgets come back at once, so only the mark of the layout says whose items these are.
    $layout->refresh()->update(['containers' => $areas]);

    expect(array_map(static fn (WidgetAsset $item): array => [$item->refresh()->container, $item->occurrence], $items))->toBe([['main', 1], ['main', 2]]);
})->with(['this release' => false, 'an earlier release' => true]);

it('names an arrangement of widgets the same whatever the database did to the keys', function (): void {
    $areas = static fn (array $meta): array => ['main' => ['widgets' => [['widget_key' => 'cards', 'occurrence' => 1, 'meta' => $meta]]]];

    expect(ParkedWidgetItems::layoutMark($areas(['title' => 'A', 'at' => 1])))->toBe(ParkedWidgetItems::layoutMark($areas(['at' => 1, 'title' => 'A'])))
        ->not->toBe(ParkedWidgetItems::layoutMark($areas(['title' => 'B', 'at' => 1])));
});
