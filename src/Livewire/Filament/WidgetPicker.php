<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament;

use Capell\Core\Models\Blueprint;
use Capell\LayoutBuilder\Enums\WidgetPickerCategory;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Tables\WidgetSelectionTable;
use Capell\LayoutBuilder\Models\Widget;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Facades\Filament;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Enums\Size;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithoutUrlPagination;

/**
 * The Add widget picker. It opens on a short list of common widgets; searching, or
 * choosing to browse everything, shows every widget grouped by kind. One click on a
 * card adds that widget through the parent layout builder's mounted Add widget action,
 * so the action keeps every check it runs.
 */
class WidgetPicker extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;
    use WithoutUrlPagination;

    /** How many widgets the picker opens on before a search or Browse all. */
    public const int COMMON_LIMIT = 8;

    private const int SUGGESTED_RANK = 0;

    #[Locked]
    public ?string $area = null;

    public bool $browseAll = false;

    /** @var array<int, int>|null */
    private ?array $blueprintRanks = null;

    private ?int $widgetCount = null;

    public function mount(): void
    {
        throw_if(! Filament::auth()->check(), AuthenticationException::class);
    }

    public function table(Table $table): Table
    {
        WidgetSelectionTable::configure($table);

        $group = Group::make('blueprint_id')
            ->label(__('capell-layout-builder::table.widget_category'))
            ->titlePrefixedWithLabel(false)
            ->getKeyFromRecordUsing(fn (Widget $record): string => (string) $this->rankFor($record))
            ->getTitleFromRecordUsing(fn (Widget $record): string => $this->groupTitle($this->rankFor($record)))
            ->orderQueryUsing(fn (Builder $query): Builder => $this->orderByRank($query));

        $table->searchPlaceholder(__('capell-layout-builder::table.widget_picker_search'));

        return $table
            ->modifyQueryUsing(fn (Builder $query, bool $isResolvingRecord): Builder => $this->showsCommonWidgets() && ! $isResolvingRecord
                ? $this->commonWidgets($query)
                : $query)
            ->filters([])
            ->headerActions([])
            ->toolbarActions([])
            ->emptyStateActions([])
            ->selectable(false)
            ->defaultGroup(fn (): ?Group => $this->showsCommonWidgets() ? null : $group)
            ->groupingSettingsHidden()
            ->paginated(fn (): bool => ! $this->showsCommonWidgets())
            ->defaultSort('name')
            ->recordAction(fn (Widget $record): ?string => $record->status === true ? 'pick' : null)
            ->recordActions([
                Action::make('pick')
                    ->label(__('capell-layout-builder::button.add'))
                    ->icon('heroicon-m-plus')
                    ->size(Size::Small)
                    ->link()
                    ->disabled(fn (Widget $record): bool => $record->status !== true)
                    ->action(fn (Widget $record) => $this->pick($record)),
            ]);
    }

    public function render(): string
    {
        return <<<'BLADE'
            <div class="capell-layout-builder-widget-picker">
                {{ $this->table }}
                @if ($this->showsCommonWidgets() && $this->hiddenWidgetCount() > 0)
                    <div class="mt-3 text-center">
                        <x-filament::link tag="button" wire:click="browseAllWidgets" size="sm">
                            {{ $this->browseAllLabel() }}
                        </x-filament::link>
                    </div>
                @endif
            </div>
            BLADE;
    }

    public function browseAllLabel(): string
    {
        return trans_choice('capell-layout-builder::table.widget_picker_browse_all', $this->widgetCount(), ['count' => $this->widgetCount()]);
    }

    public function browseAllWidgets(): void
    {
        $this->browseAll = true;
        $this->resetPage();
    }

    public function showsCommonWidgets(): bool
    {
        return ! $this->browseAll && blank($this->tableSearch);
    }

    public function widgetCount(): int
    {
        return $this->widgetCount ??= Widget::query()->count();
    }

    public function hiddenWidgetCount(): int
    {
        $shown = min(self::COMMON_LIMIT, Widget::query()->where('status', true)->count());

        return max(0, $this->widgetCount() - $shown);
    }

    protected function pick(Widget $record): void
    {
        if ($record->status !== true) {
            return;
        }

        $this->js('$wire.$parent.callMountedAction(' . json_encode(['widget' => $record->getKey()], JSON_THROW_ON_ERROR) . ')');
    }

    /**
     * The common set: enabled widgets that layouts use most, then the kinds that suit
     * this area, then by name, so a new site still opens on a sensible short list.
     *
     * @param  Builder<Widget>  $query
     * @return Builder<Widget>
     */
    private function commonWidgets(Builder $query): Builder
    {
        /** @var Builder<Widget> $query */
        $query = $query->where($query->qualifyColumn('status'), true);
        // WidgetsTable already counts layouts; counting again selects layouts_count twice, which PostgreSQL rejects in ORDER BY.
        $query->orderByDesc('layouts_count');

        return $this->orderByRank($query)->limit(self::COMMON_LIMIT);
    }

    private function rankFor(Widget $record): int
    {
        $blueprintId = filter_var($record->getAttribute('blueprint_id'), FILTER_VALIDATE_INT);

        return ($blueprintId === false ? null : $this->blueprintRanks()[$blueprintId] ?? null) ?? $this->categoryRank(WidgetPickerCategory::Content);
    }

    private function groupTitle(int $rank): string
    {
        if ($rank === self::SUGGESTED_RANK) {
            return __('capell-layout-builder::table.widget_category_suggested');
        }

        return (WidgetPickerCategory::cases()[$rank - 1] ?? WidgetPickerCategory::Content)->label();
    }

    private function categoryRank(WidgetPickerCategory $category): int
    {
        if (in_array($category, WidgetPickerCategory::suggestedForArea($this->area), true)) {
            return self::SUGGESTED_RANK;
        }

        return (int) array_search($category, WidgetPickerCategory::cases(), true) + 1;
    }

    /**
     * @param  Builder<Widget>  $query
     * @return Builder<Widget>
     */
    private function orderByRank(Builder $query): Builder
    {
        $ranks = $this->blueprintRanks();
        $fallback = $this->categoryRank(WidgetPickerCategory::Content);

        if ($ranks === []) {
            return $query;
        }

        $sql = 'CASE blueprint_id';
        $bindings = [];

        foreach ($ranks as $blueprintId => $rank) {
            $sql .= ' WHEN ? THEN ?';
            $bindings[] = $blueprintId;
            $bindings[] = $rank;
        }

        $bindings[] = $fallback;

        return $query->orderByRaw($sql . ' ELSE ? END', $bindings);
    }

    /**
     * @return array<int, int>
     */
    private function blueprintRanks(): array
    {
        return $this->blueprintRanks ??= Blueprint::query()
            ->whereIn('id', Widget::query()->select('blueprint_id'))
            ->get(['id', 'key', 'admin'])
            ->mapWithKeys(fn (Blueprint $blueprint): array => [
                (int) filter_var($blueprint->getKey(), FILTER_VALIDATE_INT) => $this->categoryRank(WidgetPickerCategory::forBlueprint($blueprint)),
            ])
            ->all();
    }
}
