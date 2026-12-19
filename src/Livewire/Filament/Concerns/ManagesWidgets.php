<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\LayoutBuilder\Actions\MakeIndependentWidgetCopyAction;
use Capell\LayoutBuilder\Actions\Mutations\ReorderLayoutWidgetAction;
use Capell\LayoutBuilder\Actions\ResolveAdminWidgetPreviewDataAction;
use Capell\LayoutBuilder\Data\AdminWidgetPreviewData;
use Capell\LayoutBuilder\Data\LayoutBuilderStateData;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Exception;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphTo;

trait ManagesWidgets
{
    public function addWidgetToContainer(Widget $widget, string $containerKey): int
    {
        $this->assertCanUpdateLayout();
        $this->assertContainerIsDetached($containerKey);

        $occurrence = $this->getLastContainerWidgetOccurrence($containerKey, $widget->key);

        $this->containers[$containerKey]['widgets'][] = [
            'widget_key' => $widget->key,
            'occurrence' => $occurrence,
        ];

        $index = array_key_last($this->containers[$containerKey]['widgets']);

        $this->containerWidgets[$containerKey][$index] = $widget;

        $this->assets[$containerKey][$index] = [];

        return $index;
    }

    public function addWidgetToContainerAtPosition(Widget $widget, string $containerKey, ?int $position = null): int
    {
        $widgetIndex = $this->addWidgetToContainer($widget, $containerKey);

        if ($position === null || $position >= $widgetIndex) {
            return $widgetIndex;
        }

        $position = max(0, $position);

        $this->insertContainerWidgetAtPosition($containerKey, $widgetIndex, $position);

        return $position;
    }

    public function reorderWidgets(string $containerKey, string $containerWidgetIndex, int $widgetIndex): void
    {
        $this->assertCanUpdateLayout();

        if ($this->refuseReorderOfHeldPage()) {
            return;
        }

        $this->ensureLoaded();

        [$originalContainer, $originalIndex] = explode('.', $containerWidgetIndex);
        $this->assertContainerIsDetached($containerKey);
        $this->assertContainerIsDetached($originalContainer);

        $originalIndex = (int) $originalIndex;

        $this->moveLoadedContainerWidget($originalContainer, $originalIndex, $containerKey, $widgetIndex);

        $result = ReorderLayoutWidgetAction::run(
            state: LayoutBuilderStateData::fromLivewire($this->containers, $this->assets, $this->originalAssets, $this->selectedRecords),
            originalContainer: $originalContainer,
            targetContainer: $containerKey,
            originalIndex: $originalIndex,
            targetIndex: $widgetIndex,
        );

        $this->applyLayoutMutationResult($result);

        if (isset($this->containers[$containerKey]['widgets'][$widgetIndex])) {
            $this->updatePageAssets($containerKey, $widgetIndex);
        }
    }

    public function moveWidgetUp(string $containerKey, int $widgetIndex): void
    {
        if (! $this->canMoveWidgetUp($containerKey, $widgetIndex)) {
            return;
        }

        $this->reorderWidgets($containerKey, $containerKey . '.' . $widgetIndex, $widgetIndex - 1);
    }

    public function moveWidgetDown(string $containerKey, int $widgetIndex): void
    {
        if (! $this->canMoveWidgetDown($containerKey, $widgetIndex)) {
            return;
        }

        $this->reorderWidgets($containerKey, $containerKey . '.' . $widgetIndex, $widgetIndex + 1);
    }

    public function moveWidgetToContainer(string $containerKey, int $widgetIndex, string $targetContainerKey): void
    {
        if (! $this->canMoveWidgetToContainer($containerKey, $widgetIndex, $targetContainerKey)) {
            return;
        }

        $targetIndex = count($this->containerWidgets($targetContainerKey));

        $this->reorderWidgets($targetContainerKey, $containerKey . '.' . $widgetIndex, $targetIndex);
    }

    public function canMoveWidgetUp(string $containerKey, int $widgetIndex): bool
    {
        $this->ensureLoaded();

        return isset($this->containers[$containerKey]['widgets'][$widgetIndex])
            && $widgetIndex > 0;
    }

    public function canMoveWidgetDown(string $containerKey, int $widgetIndex): bool
    {
        $this->ensureLoaded();

        return isset($this->containers[$containerKey]['widgets'][$widgetIndex])
            && $widgetIndex < count($this->containers[$containerKey]['widgets']) - 1;
    }

    public function canMoveWidgetToContainer(string $containerKey, int $widgetIndex, string $targetContainerKey): bool
    {
        $this->ensureLoaded();

        return isset($this->containers[$containerKey]['widgets'][$widgetIndex])
            && isset($this->containers[$targetContainerKey])
            && $containerKey !== $targetContainerKey;
    }

    public function canMoveWidgetToAnotherContainer(string $containerKey, int $widgetIndex): bool
    {
        $this->ensureLoaded();

        return isset($this->containers[$containerKey]['widgets'][$widgetIndex])
            && collect($this->containers)
                ->keys()
                ->contains(fn (string $targetContainerKey): bool => $targetContainerKey !== $containerKey);
    }

    public function resolveAdminWidgetPreviewData(string $containerKey, int $widgetIndex): AdminWidgetPreviewData
    {
        $widget = $this->getContainerWidget($containerKey, $widgetIndex);

        $containerWidget = $this->containerWidgets($containerKey)[$widgetIndex] ?? [];

        return ResolveAdminWidgetPreviewDataAction::run(
            widget: $widget,
            containerWidget: $containerWidget,
            page: $this->page,
            assetCount: $this->countWidgetAssets($containerKey, $widgetIndex),
            hasPageAssets: $this->hasPageAssets($containerKey, $widgetIndex),
        );
    }

    public function resolveAdminWidgetPreviewView(AdminWidgetPreviewData $previewData): string
    {
        return $previewData->view;
    }

    public function duplicateWidget(string $containerKey, int $originalIndex, bool $withAssets = true): void
    {
        throw_if($this->isContainerWidgetMissing($containerKey, $originalIndex), Exception::class, 'A missing widget cannot be duplicated; remove or replace it.');

        $this->assertCanUpdateLayout();
        $this->assertContainerIsDetached($containerKey);

        $this->ensureLoaded();

        $containerWidget = $this->containers[$containerKey]['widgets'][$originalIndex];

        $containerWidget['occurrence'] = $this->getLastContainerWidgetOccurrence($containerKey, $containerWidget['widget_key']) + 1;

        $this->containers[$containerKey]['widgets'][] = $containerWidget;

        $this->containerWidgets[$containerKey][] = $this->getContainerWidget($containerKey, $originalIndex);
        $widgetIndex = array_key_last($this->containerWidgets[$containerKey]);

        if ($withAssets) {
            $this->assets[$containerKey][$widgetIndex] = $this->assets[$containerKey][$originalIndex];
        }

        $this->layoutUpdated();
    }

    public function makeIndependentWidgetCopy(string $containerKey, int $widgetIndex): void
    {
        throw_if($this->isContainerWidgetMissing($containerKey, $widgetIndex), Exception::class, 'A missing widget cannot be copied; remove or replace it.');

        $this->assertCanUpdateLayout();
        $this->assertContainerIsDetached($containerKey);
        $this->ensureLoaded();

        $source = $this->getContainerWidget($containerKey, $widgetIndex);
        // An unsaved linked repeat still references the source placement's asset rows.
        $firstOccurrence = data_get($this->assets, [$containerKey, $widgetIndex, 0, 'occurrence']);
        $copy = MakeIndependentWidgetCopyAction::run(
            $source,
            $this->loadWidgetAssetsFor($source, $containerKey, $widgetIndex, is_numeric($firstOccurrence) ? (int) $firstOccurrence : null),
        );

        $containers = $this->containers ?? [];
        $container = $containers[$containerKey] ?? [];
        $placements = is_array($container['widgets'] ?? null) ? $container['widgets'] : [];
        $placement = is_array($placements[$widgetIndex] ?? null) ? $placements[$widgetIndex] : [];
        $placement['widget_key'] = $copy->key;
        $placement['occurrence'] = 1;
        $placements[$widgetIndex] = $placement;
        $container['widgets'] = $placements;
        $containers[$containerKey] = $container;
        $this->containers = $containers;
        $this->containerWidgets = $this->withContainerEntry($this->containerWidgets, $containerKey, $widgetIndex, $copy);
        $this->assets = $this->withContainerEntry($this->assets, $containerKey, $widgetIndex, $this->mapWidgetAssets($copy, $containerKey));
        // The new placement must never update or delete the original placement's assets.
        $this->originalAssets = $this->withContainerEntry($this->originalAssets ?? [], $containerKey, $widgetIndex, []);
        $this->selectedRecords = $this->withContainerEntry($this->selectedRecords, $containerKey, $widgetIndex, null, forget: true);

        $this->layoutUpdated();
    }

    public function isContainerWidgetMissing(string $containerKey, int $widgetIndex): bool
    {
        $this->ensureLoaded();

        $widgets = $this->containerWidgets[$containerKey] ?? [];
        $widget = is_array($widgets) ? ($widgets[$widgetIndex] ?? null) : null;

        return $widget instanceof Widget && $widget->isMissingPlaceholder();
    }

    public function replaceMissingWidget(string $containerKey, int $widgetIndex, int $widgetId): void
    {
        $this->assertCanUpdateLayout();
        $this->assertValidContainerKey($containerKey);

        if (! $this->isContainerWidgetMissing($containerKey, $widgetIndex)) {
            return;
        }

        if (! Widget::query()->whereKey($widgetId)->where('status', true)->exists()) {
            Notification::make('widget-unavailable')
                ->title(__('capell-layout-builder::message.widget_unavailable'))
                ->warning()
                ->send();

            return;
        }

        $this->removeWidget($containerKey, $widgetIndex);
        $this->addWidgetsToContainer($containerKey, [$widgetId], position: $widgetIndex);
    }

    public function removeWidget(string $containerKey, int $widgetIndex): void
    {
        $this->assertCanUpdateLayout();
        $this->assertContainerIsDetached($containerKey);

        $this->ensureLoaded();
        $this->rememberLayoutMutation();

        if (isset($this->containers[$containerKey]['widgets'][$widgetIndex])) {
            unset($this->containers[$containerKey]['widgets'][$widgetIndex]);
            $this->containers[$containerKey]['widgets'] = array_values($this->containers[$containerKey]['widgets']);
        }

        if (isset($this->containerWidgets[$containerKey][$widgetIndex])) {
            unset($this->containerWidgets[$containerKey][$widgetIndex]);
            $this->containerWidgets[$containerKey] = array_values($this->containerWidgets[$containerKey]);
        }

        if (isset($this->assets[$containerKey][$widgetIndex])) {
            unset($this->assets[$containerKey][$widgetIndex]);
            $this->assets[$containerKey] = array_values($this->assets[$containerKey]);
        }

        if (isset($this->selectedRecords[$containerKey][$widgetIndex])) {
            unset($this->selectedRecords[$containerKey][$widgetIndex]);
            $this->selectedRecords[$containerKey] = array_values($this->selectedRecords[$containerKey]);
        }

        $this->layoutUpdated();
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public function editLayoutWidget(string $containerKey, int $widgetIndex, array $data): void
    {
        $this->assertCanUpdateLayout();
        $this->assertContainerIsDetached($containerKey);

        $this->ensureLoaded();

        if (! isset($this->containers[$containerKey]['widgets'][$widgetIndex])) {
            return;
        }

        $this->rememberLayoutMutation();

        $this->containers[$containerKey]['widgets'][$widgetIndex]['meta'] = array_merge(
            $this->containers[$containerKey]['widgets'][$widgetIndex]['meta'] ?? [],
            $data,
        );

        $this->layoutUpdated();
    }

    public function getContainerWidget(string $containerKey, int $widgetIndex): Widget
    {
        if (! isset($this->containerWidgets[$containerKey][$widgetIndex])) {
            $this->ensureLoaded();
        }

        if (! isset($this->containerWidgets[$containerKey][$widgetIndex])) {
            $widget = $this->loadWidget($containerKey, $widgetIndex, withAssets: false);

            $assets = $this->loadWidgetAssetsFor($widget, $containerKey, $widgetIndex);

            $widget->setRelation('assets', $assets);

            return $widget;
        }

        $containerWidget = $this->containerWidgets[$containerKey][$widgetIndex];

        throw_unless($containerWidget instanceof Widget, Exception::class, 'Container widget is not a loaded widget.');

        return $containerWidget;
    }

    public function getContainerWidgetConfigurator(string $containerKey, int $widgetIndex): ?string
    {
        return $this->getContainerWidget($containerKey, $widgetIndex)?->type->admin['layout_widget_configurator']
            ?? null;
    }

    public function getContainerWidgetOccurrence(string $containerKey, int $widgetIndex): int
    {
        return (int) ($this->containerWidgets($containerKey)[$widgetIndex]['occurrence'] ?? 1);
    }

    protected function placeMissingContainerWidget(string $containerKey, int $widgetIndex, string $widgetKey): void
    {
        $widgets = $this->containerWidgets[$containerKey] ?? [];
        $widgets = is_array($widgets) ? $widgets : [];
        $widgets[$widgetIndex] = Widget::missingPlaceholder($widgetKey);
        $this->containerWidgets[$containerKey] = $widgets;

        $assets = $this->assets[$containerKey] ?? [];
        $assets = is_array($assets) ? $assets : [];
        $assets[$widgetIndex] = [];
        $this->assets[$containerKey] = $assets;
    }

    protected function moveContainerWidget(string $originalContainer, int $originalIndex, string $containerKey, int $widgetIndex): void
    {
        $widget = $this->getContainerWidget($originalContainer, $originalIndex);

        $containerWidget = $this->containerWidgets($originalContainer)[$originalIndex] ?? [];

        throw_unless(is_string($containerWidget['widget_key'] ?? null), Exception::class, 'Container widget widget key is missing.');

        if ($originalContainer !== $containerKey) {
            $containerWidget['occurrence'] = $this->getLastContainerWidgetOccurrence(
                containerKey: $containerKey,
                widgetKey: $containerWidget['widget_key'],
                widgets: $this->containerWidgets($containerKey),
            ) + 1;
        }

        $widgets = $this->containerWidgets($originalContainer);

        unset($widgets[$originalIndex]);

        $this->containers[$originalContainer]['widgets'] = array_values($widgets);

        $widgets = $this->containers[$containerKey]['widgets'];
        $widgets = array_merge(array_slice($widgets, 0, $widgetIndex), [$containerWidget], array_slice($widgets, $widgetIndex));
        $this->containers[$containerKey]['widgets'] = $widgets;

        if ($containerKey !== $originalContainer) {
            unset($this->containerWidgets[$originalContainer][$originalIndex]);
            $this->containerWidgets[$originalContainer] = array_values($this->containerWidgets[$originalContainer]);
        }

        $containerWidgets = $this->containerWidgets[$containerKey] ?? [];
        $containerWidgets = array_merge(array_slice($containerWidgets, 0, $widgetIndex), [$widget], array_slice($containerWidgets, $widgetIndex));
        $this->containerWidgets[$containerKey] = $containerWidgets;

        $this->originalAssets ??= [];

        $originalContainerWidgetAssets = $this->originalAssets[$originalContainer][$originalIndex] ?? [];

        if ($containerKey !== $originalContainer && isset($this->originalAssets[$originalContainer][$originalIndex])) {
            unset($this->originalAssets[$originalContainer][$originalIndex]);
            $this->originalAssets[$originalContainer] = array_values($this->originalAssets[$originalContainer]);
        }

        $targetOriginalAssets = $this->originalAssets[$containerKey] ?? [];
        $targetOriginalAssets = array_merge(
            array_slice($targetOriginalAssets, 0, $widgetIndex),
            [$originalContainerWidgetAssets],
            array_slice($targetOriginalAssets, $widgetIndex),
        );
        $this->originalAssets[$containerKey] = $targetOriginalAssets;

        $this->updatePageAssets($containerKey, $widgetIndex);
    }

    protected function insertContainerWidgetAtPosition(string $containerKey, int $originalIndex, int $position): void
    {
        if (isset($this->containers[$containerKey]['widgets'][$originalIndex])) {
            $this->containers[$containerKey]['widgets'] = $this->insertArrayItemAtPosition(
                $this->containers[$containerKey]['widgets'],
                $originalIndex,
                $position,
            );
        }

        foreach (['containerWidgets', 'assets', 'originalAssets', 'selectedRecords'] as $property) {
            if (! isset($this->{$property}[$containerKey][$originalIndex])) {
                continue;
            }

            $this->{$property}[$containerKey] = $this->insertArrayItemAtPosition(
                $this->{$property}[$containerKey],
                $originalIndex,
                $position,
            );
        }

        $this->updatePageAssets($containerKey, $position);
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return array<array-key, mixed>
     */
    protected function insertArrayItemAtPosition(array $items, int $originalIndex, int $position): array
    {
        $item = $items[$originalIndex];

        unset($items[$originalIndex]);

        $items = array_values($items);

        return array_merge(array_slice($items, 0, $position), [$item], array_slice($items, $position));
    }

    protected function moveLoadedContainerWidget(string $originalContainer, int $originalIndex, string $containerKey, int $widgetIndex): void
    {
        if (! isset($this->containerWidgets[$originalContainer][$originalIndex])) {
            return;
        }

        $widget = $this->containerWidgets[$originalContainer][$originalIndex];

        unset($this->containerWidgets[$originalContainer][$originalIndex]);
        $this->containerWidgets[$originalContainer] = array_values($this->containerWidgets[$originalContainer]);

        $containerWidgets = $this->containerWidgets[$containerKey] ?? [];
        $widgetIndex = min(count($containerWidgets), max(0, $widgetIndex));

        $this->containerWidgets[$containerKey] = array_merge(
            array_slice($containerWidgets, 0, $widgetIndex),
            [$widget],
            array_slice($containerWidgets, $widgetIndex),
        );
    }

    protected function normalizeContainerWidgetOccurrences(string $containerKey): void
    {
        if (! isset($this->containers[$containerKey]['widgets'])) {
            return;
        }

        $occurrences = [];

        $containerWidgets = $this->containers[$containerKey]['widgets'];

        if (! is_iterable($containerWidgets)) {
            return;
        }

        foreach ($containerWidgets as $widgetIndex => $containerWidget) {
            if (! is_array($containerWidget) || ! is_string($containerWidget['widget_key'] ?? null)) {
                continue;
            }

            $widgetKey = $containerWidget['widget_key'];
            $occurrences[$widgetKey] = ($occurrences[$widgetKey] ?? 0) + 1;
            $occurrence = $occurrences[$widgetKey];

            $this->containers[$containerKey]['widgets'][$widgetIndex]['occurrence'] = $occurrence;

            foreach (['assets', 'originalAssets'] as $property) {
                foreach (array_keys($this->{$property}[$containerKey][$widgetIndex] ?? []) as $assetIndex) {
                    $this->{$property}[$containerKey][$widgetIndex][$assetIndex]['occurrence'] = $occurrence;
                }
            }
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function getContainerWidgetKeys(): array
    {
        return collect($this->containers)
            ->pluck('widgets.*.widget_key')
            ->flatten()
            ->unique()
            ->toArray();
    }

    /**
     * @param  array<array-key, mixed>  $widgets
     */
    protected function getLastContainerWidgetOccurrence(string $containerKey, string $widgetKey, ?int $compareIndex = null, ?array $widgets = null): int
    {
        if ($widgets === null || $widgets === []) {
            $widgets = $this->containerWidgets($containerKey);
        }

        $occurrence = 1;

        foreach ($widgets as $widgetIndex => $widget) {
            if ($compareIndex !== null && $widgetIndex === $compareIndex) {
                return $occurrence;
            }

            if (is_array($widget) && ($widget['widget_key'] ?? null) === $widgetKey) {
                $occurrence++;
            }
        }

        return $occurrence;
    }

    protected function loadWidget(string $containerKey, int $widgetIndex, bool $withAssets = true): Widget
    {
        $container = $this->containers[$containerKey] ?? null;

        throw_if($container === null || ! isset($container['widgets'][$widgetIndex]), Exception::class, 'Container widget not found for container: ' . $containerKey . ' index: ' . $widgetIndex);

        $containerWidget = $container['widgets'][$widgetIndex];
        $widgetKey = $containerWidget['widget_key'];
        $occurrence = $containerWidget['occurrence'] ?? 1;

        $widget = $this->getWidget($widgetKey);

        if ($withAssets) {
            $widget->setRelation('assets', $this->loadWidgetAssets($widget, $containerKey, $occurrence));
        }

        $this->containerWidgets[$containerKey][$widgetIndex] = $widget;

        return $widget;
    }

    /**
     * @param  array<array-key, mixed>  $allWidgetAssets
     * @param  array<array-key, mixed>  $allWidgets
     */
    protected function setupContainerWidgets(string $containerKey, array $allWidgets, ?array $allWidgetAssets = null): void
    {
        $this->containers[$containerKey] ?? [];

        $widgetOccurrences = [];

        foreach ($this->containerWidgets($containerKey) as $widgetIndex => $containerWidget) {
            $containerWidget = LayoutWidgetData::normalize($containerWidget);
            $widgetKey = LayoutWidgetData::key($containerWidget);

            if ($widgetKey === null) {
                continue;
            }

            $oldContainerKey = $containerWidget['old_container'] ?? null;

            // A deleted or removed widget stays in the layout as a missing block the editor can remove or replace.
            if (! isset($allWidgets[$widgetKey])) {
                $this->placeMissingContainerWidget($containerKey, (int) $widgetIndex, $widgetKey);

                continue;
            }

            /** @var Widget $widget */
            $widget = clone $allWidgets[$widgetKey];

            if (! isset($widgetOccurrences[$widgetKey])) {
                $widgetOccurrences[$widgetKey] = 1;
            } else {
                $widgetOccurrences[$widgetKey]++;
            }

            $widgetOccurrence = $widgetOccurrences[$widgetKey];

            $this->containers[$containerKey]['widgets'][$widgetIndex]['occurrence'] = $widgetOccurrence;

            if ($allWidgetAssets !== null) {
                $assets = $allWidgetAssets[$containerKey][$widgetIndex] ?? new Collection;
            } elseif ($widget->relationLoaded('assets')) {
                $assets = $widget->assets;
            } else {
                $assets = $this->loadWidgetAssets($widget, $containerKey, $widgetOccurrence);
            }

            if (! $assets instanceof Collection) {
                $assets = new Collection(is_iterable($assets) ? [...$assets] : []);
            }

            $widget->setRelation(
                'assets',
                $this->filterContainerWidgetAssets($assets, $oldContainerKey ?? $containerKey, $widgetOccurrence, $widget),
            );

            $this->containerWidgets[$containerKey][$widgetIndex] = $widget;

            $this->assets[$containerKey][$widgetIndex] = $this->mapWidgetAssets($widget, $containerKey, $oldContainerKey);

            $this->updatePageAssets($containerKey, $widgetIndex);
        }
    }

    /**
     * @throws Exception
     */
    protected function getWidget(int|string $id, bool $withRelations = true): Widget
    {
        $query = $this->getWidgetQuery(withRelations: $withRelations);

        if (is_numeric($id)) {
            $query->whereKey($id);
        } else {
            $query->where('key', $id);
        }

        /** @var Widget|null $widget */
        $widget = $query->first();

        throw_unless($widget, Exception::class, sprintf("Unable to find '%s' widget", (string) $id));

        return $widget;
    }

    /**
     * @return EloquentBuilder<Widget>
     */
    protected function getWidgetQuery(bool $withRelations = true): EloquentBuilder
    {
        /** @var class-string<Widget> $model */
        $model = Widget::class;

        return $model::query()
            ->when(
                $withRelations,
                fn (EloquentBuilder $query) => $query
                    /** @phpstan-ignore-next-line Widget exposes this local scope through Eloquent. */
                    ->withLayoutsCount()
                    ->withCount([
                        'widgetPageAssets as page_assets_count' => fn (EloquentBuilder $query): EloquentBuilder => $query->distinct(['pageable_id', 'pageable_type'])
                            ->when(
                                $this->inPageContext(),
                                fn (EloquentBuilder $query) => $query->where([
                                    'pageable_type' => $this->pageContext()->getMorphClass(),
                                    'pageable_id' => $this->pageContext()->getKey(),
                                ]),
                            ),
                    ])
                    ->with([
                        'blueprint',
                        'backgroundImage',
                        'image',
                        'type',
                        'translation' => fn (BuilderContract $query): BuilderContract => $query->orderBy('language_id'),
                    ]),
            );
    }

    /**
     * @return EloquentBuilder<Widget>
     */
    protected function getWidgetDisplayQuery(): EloquentBuilder
    {
        return $this->getWidgetQuery(withRelations: false)
            /** @phpstan-ignore-next-line Widget exposes this local scope through Eloquent. */
            ->withLayoutsCount()
            ->withCount([
                'widgetPageAssets as page_assets_count' => fn (EloquentBuilder $query): EloquentBuilder => $query->distinct(['pageable_id', 'pageable_type'])
                    ->when(
                        $this->inPageContext(),
                        fn (EloquentBuilder $query) => $query->where([
                            'pageable_type' => $this->pageContext()->getMorphClass(),
                            'pageable_id' => $this->pageContext()->getKey(),
                        ]),
                    ),
            ])
            ->with([
                'assets' => fn (BuilderContract $query): BuilderContract => $query->when(
                    $this->page,
                    fn (EloquentBuilder $query): EloquentBuilder => $query->where(
                        fn (EloquentBuilder $query): EloquentBuilder => $query->where([
                            'pageable_id' => $this->pageContext()->getKey(),
                            'pageable_type' => $this->pageContext()->getMorphClass(),
                        ])
                            ->orWhereNull(['pageable_type', 'pageable_id']),
                    ),
                    fn (EloquentBuilder $query): EloquentBuilder => $query->whereNull(['pageable_id', 'pageable_type']),
                )
                    ->whereIn('workspace_id', $this->getCurrentContainerWidgetAssetWorkspaceIds())
                    ->ordered()
                    ->with(
                        'asset',
                        fn (MorphTo $query): MorphTo => $query->morphWith($this->getAssetRelations()),
                    ),
                'blueprint',
                'type',
                'translation' => fn (BuilderContract $query): BuilderContract => $query->orderBy('language_id'),
            ]);
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function preloadAllWidgets(bool $withAssets = true): array
    {
        $widgetKeys = $this->getContainerWidgetKeys();

        if ($widgetKeys === []) {
            return [];
        }

        $allWidgetAssets = $this->getWidgetQuery()
            ->whereIn('key', $widgetKeys)
            ->when(
                $withAssets,
                fn (EloquentBuilder $query): EloquentBuilder => $query->with([
                    'assets' => fn (BuilderContract $query): BuilderContract => $query->when(
                        $this->page,
                        fn (EloquentBuilder $query): EloquentBuilder => $query->where(
                            fn (EloquentBuilder $query): EloquentBuilder => $query->where([
                                'pageable_id' => $this->pageContext()->getKey(),
                                'pageable_type' => $this->pageContext()->getMorphClass(),
                            ])
                                ->orWhereNull(['pageable_type', 'pageable_id']),
                        ),
                        fn (EloquentBuilder $query): EloquentBuilder => $query->whereNull(['pageable_id', 'pageable_type']),
                    )
                        ->whereIn('workspace_id', $this->getCurrentContainerWidgetAssetWorkspaceIds())
                        ->ordered()
                        ->with(
                            'asset',
                            fn (MorphTo $query): MorphTo => $query->morphWith($this->getAssetRelations()),
                        ),
                ]),
            )
            ->get()
            ->keyBy('key')
            ->all();

        if ($withAssets) {
            foreach ($allWidgetAssets as $widgetAssets) {
                $hasPageAssets = $widgetAssets->assets
                    ->filter(fn (WidgetAsset $asset): bool => $asset->pageable_type !== null && $asset->pageable_id !== null)
                    ->isNotEmpty();

                if ($hasPageAssets) {
                    $widgetAssets->setRelation('assets', $widgetAssets->assets->filter(
                        fn (WidgetAsset $asset): bool => $asset->pageable_type !== null && $asset->pageable_id !== null,
                    ));
                }
            }
        }

        return $allWidgetAssets;
    }

    /**
     * @param  array<mixed>  $state
     * @return array<mixed>
     */
    private function withContainerEntry(array $state, string $containerKey, int $widgetIndex, mixed $value, bool $forget = false): array
    {
        $entries = is_array($state[$containerKey] ?? null) ? $state[$containerKey] : [];

        if ($forget) {
            unset($entries[$widgetIndex]);
        } else {
            $entries[$widgetIndex] = $value;
        }

        $state[$containerKey] = $entries;

        return $state;
    }
}
