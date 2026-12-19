<?php

declare(strict_types=1);

use Capell\Admin\Filament\Components\Tables\Filters\StatusFilter;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Tables\WidgetSelectionTable;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\RenderedDocument;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\Layout\View as LayoutView;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

uses(CreatesAdminUser::class);

it('configures a card gallery without changing widget selection semantics', function (): void {
    test()->actingAsAdmin();

    $activeWidget = Widget::factory()->create([
        'key' => 'selection-active-widget',
        'status' => true,
    ]);
    $disabledWidget = Widget::factory()->create([
        'key' => 'selection-disabled-widget',
        'status' => false,
    ]);

    $table = configureWidgetSelectionTable();
    $columns = array_values($table->getColumns());
    $cardColumn = collect($table->getColumnsLayout())->first(
        fn (mixed $column): bool => $column instanceof LayoutView,
    );

    if (! $cardColumn instanceof LayoutView) {
        throw new RuntimeException('Expected the widget selection table to expose a card view column.');
    }

    $columnNames = collect($columns)
        ->filter(fn (mixed $column): bool => $column instanceof Column)
        ->map(fn (Column $column): string => $column->getName())
        ->values()
        ->all();

    $query = $table->getQuery();

    if (! $query instanceof Builder) {
        throw new RuntimeException('Expected the widget selection table to expose an Eloquent query.');
    }

    $loadedWidget = $query->whereKey($activeWidget)->first();

    if (! $loadedWidget instanceof Widget) {
        throw new RuntimeException('Expected the widget selection table query to load the active widget.');
    }

    expect($table->getContentGrid())->toBe([
        'sm' => 1,
        'md' => 2,
        'xl' => 3,
    ])
        ->and($cardColumn->getView())->toBe('capell-layout-builder::filament.resources.widgets.widget-card')
        ->and($table->getRecordClasses($activeWidget))->toContain('capell-layout-builder-widget-selection-card-record')
        ->and($table->isRecordSelectable($activeWidget))->toBeTrue()
        ->and($table->isRecordSelectable($disabledWidget))->toBeFalse()
        ->and($columnNames)->toContain('key')
        ->and($columnNames)->not->toContain('name')
        ->and($table->isSearchable())->toBeTrue()
        ->and($table->getExtraSearchableColumns())->toBe([
            'name',
            'key',
            'admin->notes',
            'component',
            'component_item',
            'view_file',
        ])
        ->and($columnNames)->not->toContain('component')->not->toContain('component_item')->not->toContain('view_file')->not->toContain('layouts_count')->not->toContain('widget_assets_count')
        ->and($loadedWidget->getKey())->toBe($activeWidget->getKey())
        ->and($loadedWidget->key)->toBe($activeWidget->key)
        ->and($loadedWidget->getAttribute('layouts_count'))->toBe(0)
        ->and($loadedWidget->getAttribute('widget_assets_count'))->toBe(0);
});

it('describes an empty widget selection with translated filter-safe copy', function (): void {
    $table = configureWidgetSelectionTable();

    expect(__('capell-layout-builder::table.widget_selection_empty_heading'))->toBe('No widgets found')
        ->and(__('capell-layout-builder::table.widget_selection_empty_description'))
        ->toBe('No widgets are available for the current selection. Try adjusting your search or filters.')
        ->and($table->getEmptyStateHeading())->toBe('No widgets found')
        ->and($table->getEmptyStateDescription())
        ->toBe('No widgets are available for the current selection. Try adjusting your search or filters.');
});

it('keeps the empty state truthful when a filter excludes an existing widget', function (): void {
    test()->actingAsAdmin();

    $widget = Widget::factory()->create([
        'key' => 'selection-filtered-widget',
        'status' => true,
    ]);
    $table = configureWidgetSelectionTable();
    $statusFilter = $table->getFilter('status');
    $query = $table->getQuery();

    if (! $statusFilter instanceof StatusFilter) {
        throw new RuntimeException('Expected the widget selection table to expose a status filter.');
    }

    if (! $query instanceof Builder) {
        throw new RuntimeException('Expected the widget selection table to expose an Eloquent query.');
    }

    $filteredQuery = $statusFilter->apply(clone $query, ['value' => false]);

    expect($query->whereKey($widget)->exists())->toBeTrue()
        ->and($filteredQuery->count())->toBe(0)
        ->and($filteredQuery->whereKey($widget)->exists())->toBeFalse()
        ->and($table->getEmptyStateDescription())
        ->toBe('No widgets are available for the current selection. Try adjusting your search or filters.');
});

it('renders an accessible preview without developer usage badges and uses an icon fallback', function (): void {
    $widget = Widget::factory()->make([
        'name' => 'Hero Widget',
        'key' => 'internal-hero-key',
        'admin' => [
            'image' => 'widget-previews/hero.png',
        ],
        'status' => true,
        'widget_assets_count' => 2,
        'layouts_count' => 3,
    ]);
    $widget->setRelation('image', null);

    $html = view(
        'capell-layout-builder::filament.resources.widgets.widget-card',
        ['getRecord' => fn (): Widget => $widget],
    )->render();

    expect($html)
        ->toContain('Hero Widget')
        ->toContain('widget-previews/hero.png')
        ->toContain('alt="' . __('capell-layout-builder::table.widget_preview_alt', ['widget' => $widget->name]) . '"')
        ->not->toContain('internal-hero-key')
        ->not->toContain('component_item');

    expect(new RenderedDocument($html)->elements('//article//ul'))->toBe([]);

    $widget->setAttribute('admin', []);
    $html = view(
        'capell-layout-builder::filament.resources.widgets.widget-card',
        ['getRecord' => fn (): Widget => $widget],
    )->render();

    expect($html)
        ->not->toContain(__('capell-layout-builder::table.widget_preview_fallback'))
        ->toContain('<svg')
        ->toContain('role="img"')
        ->not->toContain('<img');
    expect(new RenderedDocument($html)->element('//article//div[@role="img"]')->getAttribute('aria-label'))
        ->toBe(__('capell-layout-builder::table.widget_icon_alt', ['widget' => $widget->name]));
});

function configureWidgetSelectionTable(): Table
{
    $livewire = Mockery::mock(HasTable::class);
    $table = Table::make($livewire)->query(Widget::query());

    $livewire->shouldReceive('makeFilamentTranslatableContentDriver')->andReturn(null)->byDefault();
    $livewire->shouldReceive('getTable')->andReturn($table)->byDefault();

    return WidgetSelectionTable::configure($table);
}
