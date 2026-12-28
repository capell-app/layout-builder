<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('leaves the live page alone when its layout is edited in a workspace', function (bool $onPage, array $calls, bool $itemsChanged): void {
    // Bug caught: the layout went to a draft, but the items moved at once and visitors lost one before anything was published.
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
    $widget = Widget::factory()->create(['key' => 'items', 'admin' => ['asset_types' => ['page']]]);
    $placement = static fn (int $number): array => ['widget_key' => 'items', 'occurrence' => $number];
    $layout = Layout::factory()->site(Site::factory()->create())->create(['containers' => ['main' => ['widgets' => [$placement(1), $placement(2), $placement(3)], 'meta' => []], 'aside' => ['widgets' => [], 'meta' => []]]]);
    $edited = Page::factory()->create(['site_id' => $layout->site_id, 'layout_id' => $layout->getKey()]);
    $item = static fn (): array => ['asset_type' => 'page', 'asset_id' => Page::factory()->create(['site_id' => $layout->site_id])->getKey()];
    $first = WidgetAsset::factory()->widget($widget)->page($edited, 'main', 1)->create($item());
    WidgetAsset::factory()->widget($widget)->page($edited, 'main', 2)->create($item());
    WidgetAsset::factory()->widget($widget)->create([...$item(), 'occurrence' => 3]);
    $live = static fn (): array => [
        DB::table('widget_assets')->orderBy('id')->get()->all(),
        DB::table('layouts')->where('id', $layout->getKey())->value('containers'),
        DB::table('pages')->where('id', $edited->getKey())->value('layout_id'),
    ];
    $before = $live();
    $new = $item()['asset_id'];
    test()->actingAsAdmin();

    $editor = WorkspaceContext::runWith(Workspace::factory()->create(), function () use ($layout, $edited, $calls, $new, $first, $onPage): Testable {
        $editor = Livewire::test(LayoutBuilder::class, array_filter(['layout' => $layout->refresh(), 'page' => $onPage ? $edited->refresh() : null]));

        foreach ($calls as $call) {
            assert(is_array($call) && is_string($call[0]));

            if ($call[0] === 'removeSelectedAssets') {
                $editor->set('selectedRecords.main.0', [$first->asset_key]);
            }

            $editor->call(...$call[0] === 'addAssetsToWidget' ? [...$call, [$new]] : $call);
        }

        return $editor->call('saveLayout')->assertHasNoErrors();
    });

    expect($live())->toEqual($before)
        ->and(DB::table('layouts')->where('workspace_id', '>', 0)->count())->toBe($calls[0][0] === 'addAssetsToWidget' ? 0 : 1);
    $notice = __('capell-layout-builder::message.item_changes_not_in_workspace');
    $itemsChanged ? $editor->assertNotified($notice) : $editor->assertNotNotified($notice);
})->with([
    'widget removed' => [true, [['removeWidget', 'main', 0]], false],
    'widget moved' => [true, [['moveWidgetToContainer', 'main', 0, 'aside']], false],
    'widget repeated' => [true, [['duplicateWidget', 'main', 0]], false],
    'item taken off and widget moved' => [true, [['moveWidgetDown', 'main', 1], ['removeSelectedAssets', 'main', 0]], true],
    'item added' => [true, [['addAssetsToWidget', ['containerKey' => 'main', 'widgetIndex' => 0, 'hasPageAssets' => true], 'page']], true],
    'shared item widget moved on the Layouts screen' => [false, [['moveWidgetToContainer', 'main', 2, 'aside']], false],
]);
