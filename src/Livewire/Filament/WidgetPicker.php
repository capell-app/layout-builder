<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament;

use Capell\LayoutBuilder\Actions\ResolveWidgetPickerPreviewAction;
use Capell\LayoutBuilder\Enums\WidgetPickerCategory;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Schemas\WidgetForm;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Widgets\SampleWidget;
use Capell\LayoutBuilder\Support\Widgets\WidgetPlaces;
use Filament\Facades\Filament;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * The Add widget window: every widget that can be added, the most used first. All of them are on the page from the
 * start, so searching and choosing with the keyboard need no request. One click or Enter adds the widget through the
 * parent layout builder's mounted Add widget action, so the action keeps every check it runs. A widget made for one page
 * of a sample is listed only once something is typed that finds it, unless it stands in this layout.
 */
class WidgetPicker extends Component
{
    /** How many widgets stand under "Most used". */
    public const int COMMON_LIMIT = 6;

    #[Locked]
    public ?string $area = null;

    /** @var list<string> The keys of the widgets in the layout as it stands in the editor. */
    #[Locked]
    public array $placedKeys = [];

    public function mount(): void
    {
        $this->assertSignedIn();
    }

    public function render(): View
    {
        $widgets = $this->widgets();
        // What a record covers, read once for all the widgets that have one.
        new EloquentCollection($widgets->filter(SampleWidget::isRecorded(...))->all())->load(['translations', 'media', 'layoutWidgetAssets']);
        $samples = $widgets->filter(SampleWidget::is(...));
        $plain = $widgets->diffKeys($samples);
        $samplesHere = $samples->filter(fn (Widget $widget): bool => in_array($widget->key, $this->placedKeys, true));
        $samplesElsewhere = $samples->diffKeys($samplesHere);
        $used = $plain->filter(static fn (Widget $widget): bool => self::uses($widget) > 0);
        $common = ($used->isEmpty() ? $plain : $used)->take(self::COMMON_LIMIT);
        $others = $plain->diffKeys($common)->concat($samplesHere);

        $commonCards = $this->cards($common);
        $otherCards = $this->cards($others->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE));
        $cards = $this->withPlaces(
            [...$commonCards, ...$otherCards, ...$this->cards($samplesElsewhere)],
            $widgets,
        );

        return view('capell-layout-builder::livewire.filament.layout-builder.widget-picker', [
            'groups' => array_filter([
                $used->isEmpty() ? __('capell-layout-builder::table.widget_category_suggested') : __('capell-layout-builder::table.widget_picker_most_used') => array_slice($cards, 0, count($commonCards)),
                __('capell-layout-builder::table.widget_picker_others') => array_slice($cards, count($commonCards), count($otherCards)),
            ]),
            // On the page, and shown by the browser once somebody types a word that finds them.
            'samples' => array_slice($cards, count($commonCards) + count($otherCards)),
            'widgetCount' => count($commonCards) + count($otherCards),
        ]);
    }

    /** The picture of one widget, fetched when it is chosen: all of them together would make the window slow to open. */
    #[Renderless]
    public function picture(int $widgetId): ?string
    {
        $this->assertSignedIn();

        $widget = Widget::query()->with(['image', 'blueprint'])->whereKey($widgetId)->where('status', true)->first();

        return $widget instanceof Widget ? ResolveWidgetPickerPreviewAction::run($widget)->imageUrl : null;
    }

    private static function uses(Widget $widget): int
    {
        $count = $widget->getAttribute('layouts_count');

        return is_numeric($count) ? (int) $count : 0;
    }

    private function assertSignedIn(): void
    {
        throw_if(! Filament::auth()->check(), AuthenticationException::class);
    }

    /**
     * The widgets that layouts use most, then the kinds that suit this area, then by name, so a new site still opens
     * on a sensible few.
     *
     * @return Collection<int, Widget>
     */
    private function widgets(): Collection
    {
        $suggested = WidgetPickerCategory::suggestedForArea($this->area);

        return Widget::query()
            ->with(['image', 'blueprint'])
            ->where('status', true)
            ->withLayoutsCount()
            ->orderBy('name')
            ->get()
            ->filter(WidgetForm::isKnownFor(...))
            ->sortBy([
                static fn (Widget $first, Widget $second): int => self::uses($second) <=> self::uses($first),
                static fn (Widget $first, Widget $second): int => (int) in_array(WidgetPickerCategory::forBlueprint($second->blueprint), $suggested, true)
                    <=> (int) in_array(WidgetPickerCategory::forBlueprint($first->blueprint), $suggested, true),
            ])
            ->values()
            ->toBase();
    }

    /**
     * @param  Collection<int, Widget>  $widgets
     * @return list<array{id: int, name: string, icon: string, description: string, source: string, next: string, search: string}>
     */
    private function cards(Collection $widgets): array
    {
        return array_values($widgets->map(static function (Widget $widget): array {
            $preview = ResolveWidgetPickerPreviewAction::run($widget, withImage: false);
            $description = $preview->description !== ''
                ? $preview->description
                : (string) __('capell-layout-builder::table.widget_description_fallback', ['widget' => $preview->name]);

            return [
                'id' => $widget->id,
                'name' => $preview->name,
                'icon' => $preview->icon,
                'description' => $description,
                'source' => $preview->source?->label() ?? '',
                'next' => $preview->source?->nextStep() ?? '',
                'search' => Str::lower(Str::squish($preview->name . ' ' . $description . ' ' . $preview->words)),
            ];
        })->all());
    }

    /**
     * Widgets with the same name say where they are used.
     *
     * @param  list<array{id: int, name: string, icon: string, description: string, source: string, next: string, search: string}>  $cards
     * @param  Collection<int, Widget>  $widgets
     * @return list<array{id: int, name: string, icon: string, description: string, source: string, next: string, search: string}>
     */
    private function withPlaces(array $cards, Collection $widgets): array
    {
        $names = array_count_values(array_map(static fn (array $card): string => Str::lower($card['name']), $cards));
        $ids = array_column(array_filter($cards, static fn (array $card): bool => $names[Str::lower($card['name'])] > 1), 'id');

        if ($ids === []) {
            return $cards;
        }

        $wanted = array_flip($ids);
        $lines = WidgetPlaces::lines($widgets->filter(static fn (Widget $widget): bool => isset($wanted[$widget->id])));

        return array_map(static function (array $card) use ($lines): array {
            $card['description'] = trim(($lines[$card['id']] ?? '') . ' ' . $card['description']);

            return $card;
        }, $cards);
    }
}
