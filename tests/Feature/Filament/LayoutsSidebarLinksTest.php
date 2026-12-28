<?php

declare(strict_types=1);

use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Filament\Resources\LayoutBuilderResource;
use Capell\LayoutBuilder\Filament\Resources\LayoutPresets\LayoutPresetResource;
use Capell\LayoutBuilder\Filament\Resources\Layouts\Pages\ListLayouts;
use Capell\LayoutBuilder\Filament\Resources\Widgets\WidgetResource;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Livewire\Livewire;

use function Pest\Laravel\get;

uses(CreatesAdminUser::class);

/** @return list<NavigationItem> */
function layoutBuilderSidebarItems(): array
{
    $items = [];

    foreach (Filament::getNavigation() as $group) {
        foreach (collect($group->getItems())->all() as $item) {
            if (! $item instanceof NavigationItem) {
                continue;
            }

            $items[] = $item;

            foreach (collect($item->getChildItems())->all() as $child) {
                if ($child instanceof NavigationItem) {
                    $items[] = $child;
                }
            }
        }
    }

    return $items;
}

it('shows one Layouts item in the sidebar and leaves presets and widgets out of it', function (): void {
    $this->actingAsAdmin();

    get(LayoutBuilderResource::getUrl('index'))->assertOk();

    $designGroup = collect(Filament::getNavigation())
        ->first(fn (NavigationGroup $group): bool => $group->getLabel() === NavigationGroupEnum::Design->getLabel());
    throw_unless($designGroup instanceof NavigationGroup, RuntimeException::class, 'Expected the Design navigation group.');

    $layoutItems = collect(layoutBuilderSidebarItems())
        ->filter(fn (NavigationItem $item): bool => $item->getLabel() === LayoutBuilderResource::getNavigationLabel())
        ->map(fn (NavigationItem $item): ?string => $item->getUrl())
        ->values()
        ->all();
    $sidebarUrls = collect(layoutBuilderSidebarItems())->map(fn (NavigationItem $item): ?string => $item->getUrl())->all();

    expect($layoutItems)->toBe([LayoutBuilderResource::getUrl('index')])
        ->and($sidebarUrls)->not->toContain(LayoutPresetResource::getUrl('index'))
        ->and($sidebarUrls)->not->toContain(WidgetResource::getUrl('index'));

    get(LayoutPresetResource::getUrl('index'))->assertOk();
    get(WidgetResource::getUrl('index'))->assertOk();
});

it('links to widgets from the Layouts list header and to layout presets from its tabs', function (): void {
    $this->actingAsAdmin();

    get(LayoutBuilderResource::getUrl('index'))
        ->assertOk()
        ->assertSee(WidgetResource::getUrl('index'), escape: false)
        ->assertSeeText(WidgetResource::getNavigationLabel())
        ->assertSee(LayoutPresetResource::getUrl('index'), escape: false);

    Livewire::test(ListLayouts::class)
        ->assertActionVisible('widgets')
        ->assertActionHasUrl('widgets', WidgetResource::getUrl('index'));
});

it('keeps widgets in global search', function (): void {
    $this->actingAsAdmin();
    $widget = Widget::factory()->create(['name' => 'Searchable promo strip', 'key' => 'searchable-promo-strip']);

    get(LayoutBuilderResource::getUrl('index'))->assertOk();

    $urls = WidgetResource::getGlobalSearchResults('Searchable promo')
        ->map(fn (mixed $result): string => $result instanceof GlobalSearchResult ? $result->url : '')
        ->all();

    expect(WidgetResource::canGloballySearch())->toBeTrue()
        ->and($urls)->toContain(WidgetResource::getUrl('edit', ['record' => $widget]));
});

it('shows the details of a layout with no widgets and of one whose widget is gone', function (array $containers, string $seen): void {
    $this->actingAsAdmin();
    $layout = Layout::factory()->createOne(['containers' => $containers]);

    Livewire::test(ListLayouts::class)
        ->mountAction(TestAction::make('info')->table($layout))
        ->assertSuccessful()
        ->assertMountedActionModalSeeHtml($seen);
})->with([
    'no widgets' => [[], 'capell-entries-layout-widgets'],
    'a widget that was deleted' => [['main' => ['widgets' => [['widget_key' => 'deleted-widget']]]], 'deleted-widget'],
]);
