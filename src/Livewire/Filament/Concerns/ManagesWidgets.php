<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Actions\MakeIndependentWidgetCopyAction;
use Capell\LayoutBuilder\Actions\Mutations\ReorderLayoutWidgetAction;
use Capell\LayoutBuilder\Actions\Mutations\ToggleLayoutWidgetVisibilityAction;
use Capell\LayoutBuilder\Actions\ResolveAdminWidgetPreviewDataAction;
use Capell\LayoutBuilder\Data\AdminWidgetPreviewData;
use Capell\LayoutBuilder\Data\LayoutBuilderStateData;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\FreeWidgetNumber;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Capell\LayoutBuilder\Support\ParkedWidgetItems;
use Exception;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

trait ManagesWidgets
{
    /**
     * Where a new widget goes: where the button says, otherwise below the chosen widget or at the end of the chosen
     * section, otherwise at the end of the main section. Null when no section can take one.
     *
     * @param  array<array-key, mixed>  $arguments
     * @return array{containerKey: string, position: int|null}|null
     */
    public function newWidgetPlace(array $arguments): ?array
    {
        $takesWidgets = fn (string $key): bool => array_key_exists($key, $this->containers ?? [])
            && ! $this->containerIsLinkedToPreset($key);
        $containerKey = $arguments['containerKey'] ?? null;

        if (filled($containerKey)) {
            $position = filter_var($arguments['position'] ?? null, FILTER_VALIDATE_INT);

            return is_string($containerKey) && $takesWidgets($containerKey) ? ['containerKey' => $containerKey, 'position' => $position === false ? null : $position] : null;
        }

        $chosenKey = $this->selectedContainerKey;

        if ($chosenKey !== null && $takesWidgets($chosenKey)) {
            $chosen = $this->selectedWidgetIndex;

            return [
                'containerKey' => $chosenKey,
                'position' => $chosen !== null && data_get($this->containers, [$chosenKey, 'widgets', $chosen]) !== null ? $chosen + 1 : null,
            ];
        }

        $containerKey = array_find(['main', ...array_map(strval(...), array_keys($this->containers ?? []))], $takesWidgets);

        return $containerKey !== null ? ['containerKey' => $containerKey, 'position' => null] : null;
    }

    /** @param  array<array-key, mixed>  $arguments */
    public function newWidgetPlaceDescription(array $arguments): string
    {
        if (isset($arguments['replaceIndex'])) {
            return __('capell-layout-builder::message.widget_picker_replaces');
        }

        $place = $this->newWidgetPlace($arguments);

        if ($place === null) {
            return '';
        }

        ['containerKey' => $containerKey, 'position' => $position] = $place;

        if ($position === null) {
            $name = data_get($this->containers, [$containerKey, 'meta', 'name']);

            return __('capell-layout-builder::message.widget_picker_goes_last', [
                'container' => is_string($name) && $name !== '' ? $name : Str::headline($containerKey),
            ]);
        }

        $above = $position > 0 && data_get($this->containers, [$containerKey, 'widgets', $position - 1]) !== null && ! $this->isContainerWidgetMissing($containerKey, $position - 1)
            ? $this->getContainerWidget($containerKey, $position - 1)
            : null;

        return $above instanceof Widget
            ? __('capell-layout-builder::message.widget_picker_goes_below', ['widget' => $above->name])
            : __('capell-layout-builder::message.widget_picker_goes_here');
    }

    public function addWidgetToContainer(Widget $widget, string $containerKey): int
    {
        $this->assertCanUpdateLayout();
        $this->assertContainerIsDetached($containerKey);

        $this->containers[$containerKey]['widgets'][] = LayoutWidgetData::asNew([
            'widget_key' => $widget->key,
            'occurrence' => FreeWidgetNumber::forNew($this->containerWidgets($containerKey), $widget->key),
        ]);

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

        foreach ($result->changes as $change) {
            if ($change->type === 'widget_reordered' && $change->containerKey !== null && $change->widgetIndex !== null) {
                $this->followMovedWidget($originalContainer, $originalIndex, $change->containerKey, $change->widgetIndex);
            }
        }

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

    /**
     * Hides one widget from visitors, or shows it again. It keeps its place in the layout and in this editor.
     */
    public function toggleWidgetHidden(string $containerKey, int $widgetIndex): void
    {
        $this->assertCanUpdateLayout();
        $this->assertContainerIsDetached($containerKey);

        $this->ensureLoaded();

        if (! isset($this->containers[$containerKey]['widgets'][$widgetIndex])) {
            return;
        }

        $this->applyLayoutMutationResult(ToggleLayoutWidgetVisibilityAction::run(
            state: LayoutBuilderStateData::fromLivewire($this->containers, $this->assets, $this->originalAssets, $this->selectedRecords),
            containerKey: $containerKey,
            widgetIndex: $widgetIndex,
        ));
    }

    public function duplicateWidget(string $containerKey, int $originalIndex, bool $withAssets = true): void
    {
        throw_if($this->isContainerWidgetMissing($containerKey, $originalIndex), Exception::class, 'A missing widget cannot be duplicated; remove or replace it.');

        $this->assertCanUpdateLayout();
        $this->assertContainerIsDetached($containerKey);

        $this->ensureLoaded();

        $containerWidget = $this->containers[$containerKey]['widgets'][$originalIndex];

        $containerWidget['occurrence'] = FreeWidgetNumber::after($this->containerWidgets($containerKey), LayoutWidgetData::key(LayoutWidgetData::normalize($containerWidget)) ?? '');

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
        $placementNow = LayoutWidgetData::normalize($this->containerWidgets($containerKey)[$widgetIndex] ?? null);
        $hidden = $this->pageOrSharedRows(LayoutWidgetData::hiddenAssetIds($placementNow))->where('widget_id', $source->getKey())->get()
            ->each(fn (WidgetAsset $asset): ?string => $asset->container = $asset->container === null ? null : $containerKey);
        $copy = MakeIndependentWidgetCopyAction::run($source, $this->loadWidgetAssetsFor($source, $containerKey, $widgetIndex)->concat($hidden));

        $containers = $this->containers ?? [];
        $container = $containers[$containerKey] ?? [];
        $placements = is_array($container['widgets'] ?? null) ? $container['widgets'] : [];
        $placement = is_array($placements[$widgetIndex] ?? null) ? $placements[$widgetIndex] : [];
        $placement = LayoutWidgetData::withHiddenAssetIds($placement, []);
        $placement['widget_key'] = $copy->key;
        $placement['occurrence'] = 1;
        $placements[$widgetIndex] = $placement;
        $container['widgets'] = $placements;
        $containers[$containerKey] = $container;
        $this->containers = $containers;
        $copy->setRelation('assets', $this->showOnlyVisibleAssets($copy->assets, $containerKey, $widgetIndex));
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

    /** How many pages, apart from the one being edited, show something now that goes when this widget is removed. */
    public function pagesThatLoseWidgetCount(string $containerKey, int $widgetIndex): int
    {
        $this->ensureLoaded();

        $origin = LayoutWidgetData::origin(LayoutWidgetData::normalize($this->containerWidgets($containerKey)[$widgetIndex] ?? null));
        $claims = array_filter(LayoutWidgetData::origins($this->containers ?? []), static fn (string $claimed): bool => $claimed === $origin);

        // One that is not stored yet shows nowhere, and the items of a repeated one go to its copy.
        if ($origin === null || ParkedWidgetItems::isParked($origin) || count($claims) > 1) {
            return 0;
        }

        $widget = $this->getContainerWidget($containerKey, $widgetIndex);

        if ($widget->isMissingPlaceholder()) {
            return 0;
        }

        [$storedArea, $number] = explode('|', $origin);
        $items = WidgetAsset::query()->where('widget_id', $widget->getKey())->where('occurrence', $number);
        $pages = $this->layout->pages()->when($this->page instanceof Page, fn (BuilderContract $query): BuilderContract => $query->whereKeyNot($this->page?->getKey()));

        if ($this->ownAssetTypes($widget) !== [] && $items->clone()->whereNull(['pageable_id', 'pageable_type'])->doesntExist()) {
            $pages->whereIn('id', $items->where('container', $storedArea)->where('pageable_type', (new Page)->getMorphClass())->select('pageable_id'));
        }

        return $pages->count();
    }

    public function removeWidget(string $containerKey, int $widgetIndex): void
    {
        $this->assertCanUpdateLayout();
        $this->assertContainerIsDetached($containerKey);

        $this->ensureLoaded();
        $this->rememberLayoutMutation();

        $removes = isset($this->containers[$containerKey]['widgets'][$widgetIndex]);

        if ($removes) {
            unset($this->containers[$containerKey]['widgets'][$widgetIndex]);
            $this->containers[$containerKey]['widgets'] = array_values($this->containers[$containerKey]['widgets']);
        }

        if (isset($this->containerWidgets[$containerKey][$widgetIndex])) {
            unset($this->containerWidgets[$containerKey][$widgetIndex]);
            $this->containerWidgets[$containerKey] = array_values($this->containerWidgets[$containerKey]);
        }

        if (isset($this->assets[$containerKey][$widgetIndex])) {
            $this->noteRemovedAssets($this->slotAssets($containerKey, $widgetIndex), itemItself: false);
            unset($this->assets[$containerKey][$widgetIndex]);
            $this->assets[$containerKey] = array_values($this->assets[$containerKey]);
        }

        if (isset($this->selectedRecords[$containerKey][$widgetIndex])) {
            unset($this->selectedRecords[$containerKey][$widgetIndex]);
            $this->selectedRecords[$containerKey] = array_values($this->selectedRecords[$containerKey]);
        }

        if ($removes) {
            $this->followRemovedWidget($containerKey, $widgetIndex);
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

    protected function loadWidget(string $containerKey, int $widgetIndex, bool $withAssets = true): Widget
    {
        $container = $this->containers[$containerKey] ?? null;

        throw_if($container === null || ! isset($container['widgets'][$widgetIndex]), Exception::class, 'Container widget not found for container: ' . $containerKey . ' index: ' . $widgetIndex);

        $containerWidget = $container['widgets'][$widgetIndex];
        $widgetKey = $containerWidget['widget_key'];
        $occurrence = $containerWidget['occurrence'] ?? 1;

        $widget = $this->getWidget($widgetKey);

        if ($withAssets) {
            $widget->setRelation('assets', $this->showOnlyVisibleAssets($this->loadWidgetAssets($widget, $containerKey, $occurrence), $containerKey, $widgetIndex));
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
        if (isset($this->containers[$containerKey])) {
            $this->containers[$containerKey]['widgets'] = LayoutWidgetData::numbered($this->containerWidgets($containerKey));
        }

        foreach ($this->containerWidgets($containerKey) as $widgetIndex => $containerWidget) {
            $containerWidget = LayoutWidgetData::normalize($containerWidget);
            $widgetKey = LayoutWidgetData::key($containerWidget);

            if ($widgetKey === null) {
                continue;
            }

            // Only an unsaved rename still has its items under the old name.
            $oldContainerKey = $allWidgetAssets === null ? null : ($containerWidget['old_container'] ?? null);

            // A deleted or removed widget stays in the layout as a missing block the editor can remove or replace.
            if (! isset($allWidgets[$widgetKey])) {
                $this->placeMissingContainerWidget($containerKey, (int) $widgetIndex, $widgetKey);

                continue;
            }

            /** @var Widget $widget */
            $widget = clone $allWidgets[$widgetKey];

            $widgetOccurrence = LayoutWidgetData::occurrence($containerWidget);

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

            $widget->setRelation('assets', $this->showOnlyVisibleAssets(
                $this->filterContainerWidgetAssets($assets, $oldContainerKey ?? $containerKey, $widgetOccurrence, $widget),
                $containerKey,
                (int) $widgetIndex,
            ));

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
                        'widgetPageAssets as page_assets_count' => fn (EloquentBuilder $query): EloquentBuilder => $query->when(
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
                'widgetPageAssets as page_assets_count' => fn (EloquentBuilder $query): EloquentBuilder => $query->when(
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

        // Which of these a widget shows depends on its position, so filterContainerWidgetAssets chooses.
        return $this->getWidgetQuery()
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
