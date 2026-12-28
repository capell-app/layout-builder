<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\LayoutBuilder\Actions\Mutations\ReorderLayoutContainerAction;
use Capell\LayoutBuilder\Actions\Mutations\ResizeLayoutContainerAction;
use Capell\LayoutBuilder\Actions\Mutations\ToggleLayoutContainerVisibilityAction;
use Capell\LayoutBuilder\Data\LayoutBuilderStateData;
use Capell\LayoutBuilder\Data\LayoutContainerSchemaContextData;
use Capell\LayoutBuilder\Enums\ConfiguratorTypeEnum;
use Capell\LayoutBuilder\Enums\LayoutBreakpoint;
use Capell\LayoutBuilder\Filament\Components\Forms\Inspector\AdvancedAreaSection;
use Capell\LayoutBuilder\Filament\Configurators\Layouts\DefaultLayoutContainerConfigurator;
use Capell\LayoutBuilder\Support\LayoutAreas\LayoutAreaRegistry;
use Capell\LayoutBuilder\Support\LayoutContainerVisibility;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Support\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Str;
use Livewire\Attributes\On;
use LogicException;
use ReflectionMethod;

trait ManagesContainers
{
    public function addContainer(string $key, ?int $position = null): void
    {
        $this->assertCanUpdateLayout();

        $container = [
            'widgets' => [],
        ];

        if ($position === null) {
            $this->containers[$key] = $container;
            $this->containerWidgets[$key] = [];
            $this->assets[$key] = [];
            $this->trackKnownContainerKey($key);

            return;
        }

        $this->containers ??= [];

        $position = min(count($this->containers), max(0, $position));

        $this->containers = array_slice($this->containers, 0, $position, true) +
            [$key => $container] +
            array_slice($this->containers, $position, null, true);

        $containerWidgets = $this->containerWidgets ?? [];
        $this->containerWidgets = array_slice($containerWidgets, 0, $position, true) +
            [$key => []] +
            array_slice($containerWidgets, $position, null, true);

        $this->assets = array_slice($this->assets, 0, $position, true) +
            [$key => []] +
            array_slice($this->assets, $position, null, true);

        $this->trackKnownContainerKey($key);
    }

    public function reorderContainers(string $containerKey, int $position): void
    {
        $this->assertCanUpdateLayout();

        if ($this->refuseReorderOfHeldPage()) {
            return;
        }

        $this->assertContainerIsDetached($containerKey);

        $result = ReorderLayoutContainerAction::run(
            state: LayoutBuilderStateData::fromLivewire($this->containers, $this->assets, $this->originalAssets, $this->selectedRecords),
            containerKey: $containerKey,
            position: $position,
        );

        $this->applyLayoutMutationResult($result);
    }

    public function moveContainerUp(string $containerKey): void
    {
        $this->moveContainer($containerKey, -1);
    }

    public function moveContainerDown(string $containerKey): void
    {
        $this->moveContainer($containerKey, 1);
    }

    /**
     * Adds an empty section at once, under a key made for it, and chooses it. Without a position it comes last.
     */
    public function insertContainerAtPosition(?int $position = null): void
    {
        $this->assertCanUpdateLayout();

        $this->ensureLoaded();

        $containerKey = $this->uniqueContainerKey();

        $this->rememberLayoutMutation();
        $this->addContainer($containerKey, $position);
        $this->containers[$containerKey]['meta'] = ['area' => LayoutAreaRegistry::MAIN];
        $this->selectContainer($containerKey);

        $this->layoutUpdated();
    }

    public function resizeContainer(string $containerKey, int $colspan, ?string $breakpoint = null): void
    {
        $this->assertCanUpdateLayout();
        $this->assertContainerIsDetached($containerKey);

        $this->ensureLoaded();

        $result = ResizeLayoutContainerAction::run(
            state: LayoutBuilderStateData::fromLivewire($this->containers, $this->assets, $this->originalAssets, $this->selectedRecords),
            containerKey: $containerKey,
            colspan: $colspan,
            breakpoint: $this->currentLayoutBreakpoint($breakpoint),
        );

        $this->applyLayoutMutationResult($result);
    }

    public function duplicateContainer(string $containerKey): void
    {
        $this->assertCanUpdateLayout();

        $this->ensureLoaded();

        if (! isset($this->containers[$containerKey])) {
            return;
        }

        $newContainerKey = $this->uniqueContainerKey();
        $containerPosition = array_search($containerKey, array_keys($this->containers), true);

        if ($containerPosition === false) {
            return;
        }

        $insertPosition = $containerPosition + 1;

        $this->containers = array_slice($this->containers, 0, $insertPosition, true) +
            [$newContainerKey => $this->containers[$containerKey]] +
            array_slice($this->containers, $insertPosition, null, true);

        if ($this->containerIsLinkedToPreset($containerKey)) {
            $meta = $this->containers[$newContainerKey]['meta'] ?? [];
            $this->containers[$newContainerKey]['meta'] = array_diff_key(
                is_array($meta) ? $meta : [],
                ['preset' => true],
            );
        }

        $containerWidgets = $this->containerWidgets ?? [];
        $this->containerWidgets = array_slice($containerWidgets, 0, $insertPosition, true) +
            [$newContainerKey => $containerWidgets[$containerKey] ?? []] +
            array_slice($containerWidgets, $insertPosition, null, true);

        $this->assets = array_slice($this->assets, 0, $insertPosition, true) +
            [$newContainerKey => $this->assets[$containerKey] ?? []] +
            array_slice($this->assets, $insertPosition, null, true);

        $this->selectedRecords[$newContainerKey] = [];

        foreach (array_keys($this->containers[$newContainerKey]['widgets']) as $widgetIndex) {
            foreach ($this->assets[$newContainerKey][$widgetIndex] ?? [] as $assetIndex => $asset) {
                if (isset($asset['container'])) {
                    $this->assets[$newContainerKey][$widgetIndex][$assetIndex]['container'] = $newContainerKey;
                }
            }
        }

        $this->setupSelectedAssets();

        $this->trackKnownContainerKey($newContainerKey);
        $this->layoutUpdated();
    }

    /**
     * Hides the container from visitors, or shows it again. It stays in the
     * layout and in this editor, and the change is saved with the layout.
     */
    public function toggleContainerHidden(string $containerKey): void
    {
        $this->assertCanUpdateLayout();
        $this->assertContainerIsDetached($containerKey);

        $this->ensureLoaded();

        if (! isset($this->containers[$containerKey])) {
            return;
        }

        $wasHidden = LayoutContainerVisibility::isHidden($this->containers[$containerKey]);

        $this->applyLayoutMutationResult(ToggleLayoutContainerVisibilityAction::run(
            state: LayoutBuilderStateData::fromLivewire($this->containers, $this->assets, $this->originalAssets, $this->selectedRecords),
            containerKey: $containerKey,
        ));

        if (! $wasHidden) {
            // One click on the canvas hides a section, so say so and offer the way back.
            Notification::make('layout-container-hidden')
                ->title(__('capell-layout-builder::message.container_hidden_toast', ['container' => $this->containerLabel($containerKey)]))
                ->body(__('capell-layout-builder::message.container_hidden_from_visitors'))
                ->success()
                ->actions([
                    Action::make('undo')
                        ->label(__('capell-layout-builder::button.undo'))
                        ->button()
                        ->dispatchTo($this->getName(), 'show-hidden-container', ['containerKey' => $containerKey, 'builderId' => $this->getId()])
                        ->close(),
                ])
                ->send();
        }
    }

    /**
     * The Undo on the "hidden" notice. It only shows a container that is still hidden, so a second
     * click, or Show used first, leaves it as it is.
     */
    #[On('show-hidden-container')]
    public function showHiddenContainer(string $containerKey, ?string $builderId = null): void
    {
        // The event is addressed to this component class, so another builder on the page must ignore it.
        if ($builderId !== null && $builderId !== $this->getId()) {
            return;
        }

        $this->ensureLoaded();

        if (! isset($this->containers[$containerKey]) || ! LayoutContainerVisibility::isHidden($this->containers[$containerKey])) {
            return;
        }

        $this->toggleContainerHidden($containerKey);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public function saveContainer(array $data, ?string $key = null, ?int $position = null, bool $allowLinked = false): void
    {
        $this->assertCanUpdateLayout();

        $this->ensureLoaded();

        if (in_array($key, [null, '', '0'], true)) {
            $key = $data['key'];
        }

        if (! $allowLinked && is_string($key)) {
            $this->assertContainerIsDetached($key);
        }

        if ($key !== $data['key']) {
            $key = $this->updateContainerKey($key, $data['key']);
        }

        if (! isset($this->containers[$key])) {
            $this->addContainer($key, $position);
        }

        $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
        $meta['area'] ??= LayoutAreaRegistry::MAIN;

        // The settings form does not own Hide, so saving it keeps the container hidden or shown.
        unset($meta[LayoutContainerVisibility::META_KEY]);
        if (LayoutContainerVisibility::isHidden($this->containers[$key] ?? null)) {
            $meta[LayoutContainerVisibility::META_KEY] = true;
        }

        $this->containers[$key]['meta'] = $meta;

        $this->setupSelectedAssets();

        $this->layoutUpdated();
    }

    public function removeContainer(string $containerKey): void
    {
        $this->assertCanUpdateLayout();
        $this->assertContainerIsDetached($containerKey);

        $this->noteRemovedContainer($containerKey);
        unset($this->containers[$containerKey], $this->containerWidgets[$containerKey], $this->assets[$containerKey]);

        $this->forgetKnownContainerKey($containerKey);

        $this->layoutUpdated();
    }

    public function canMoveContainerUp(string $containerKey): bool
    {
        return $this->containerPosition($containerKey) > 0;
    }

    public function canMoveContainerDown(string $containerKey): bool
    {
        $position = $this->containerPosition($containerKey);

        return $position !== null && $position < count($this->containers ?? []) - 1;
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array<array-key, mixed>
     */
    public function getContainerSchema(Schema $configurator, array $arguments): array
    {
        $containerKey = $arguments['containerKey'] ?? null;

        $adminSchema = AdminSurfaceLookup::configurator(
            ConfiguratorTypeEnum::LayoutContainer->value,
            $this->layout->admin['container_schema'][$containerKey] ?? DefaultLayoutContainerConfigurator::getKey(),
        );

        $containerConfigurator = resolve($adminSchema);
        $context = LayoutContainerSchemaContextData::fromLayout($this->layout, is_string($containerKey) ? $containerKey : null);
        $makeMethod = new ReflectionMethod($containerConfigurator, 'make');
        $typeSchema = $makeMethod->getNumberOfParameters() > 1
            ? $containerConfigurator->make($configurator, $context)
            : $containerConfigurator->make($configurator);

        $keyField = TextInput::make('key')
            ->label(__('capell-admin::form.key'))
            ->placeholder(__('capell-admin::generic.key_placeholder'))
            ->helperText(__('capell-layout-builder::message.container_key_helper'))
            ->alphaDash()
            ->required()
            ->maxLength(128)
            ->afterStateHydrated(
                fn (TextInput $component, ?string $state): TextInput => $component->state(
                    str($state)->slug()->lower()->toString(),
                ),
            )
            ->dehydrateStateUsing(fn (?string $state): string => str($state)->slug()->lower()->toString())
            ->rules([
                fn (self $livewire): Closure => function (string $attribute, string $value, Closure $fail) use ($livewire, $containerKey): void {
                    if (! isset($livewire->containers[$value]) || ($containerKey && $containerKey === $value)) {
                        return;
                    }

                    $fail(__('capell-layout-builder::message.layout_container_key_not_unique', ['key' => $value]));
                },
            ]);

        return [
            Select::make('meta.area')
                ->label(__('capell-layout-builder::form.area'))
                ->options(fn (): array => $this->layoutAreaOptions())
                ->default(LayoutAreaRegistry::MAIN)
                ->required()
                ->native(false),
            ...AdvancedAreaSection::with(array_values($typeSchema), $keyField),
        ];
    }

    /**
     * @return Collection<array-key, mixed>
     */
    public function getContainerOptions(): SupportCollection
    {
        return collect($this->containers)
            ->keys()
            ->mapWithKeys(fn (string $container): array => [$container => __($container)]);
    }

    protected function updateContainerKey(string $oldKey, string $newKey): string
    {
        // The order of the areas is their order on the page, so the new name takes the place of the old one.
        $renamed = static fn (array $areas): array => array_combine(
            array_map(static fn (int|string $key): int|string => $key === $oldKey ? $newKey : $key, array_keys($areas)),
            $areas,
        );
        $this->containers = $renamed($this->containers ?? []);
        $this->containerWidgets = $renamed($this->containerWidgets);
        $this->assets = $renamed($this->assets);

        foreach ($this->containerWidgets($newKey) as $widgetIndex => $widget) {
            $widget['old_container'] ??= $oldKey;
            $widget['container_key'] = $newKey;

            $this->containers[$newKey]['widgets'][$widgetIndex] = $widget;
        }

        foreach ($this->assets[$newKey] ?? [] as $widgetIndex => $widgetAssets) {
            foreach ($widgetAssets as $assetIndex => $asset) {
                $asset['old_container'] ??= $oldKey;
                $asset['container'] = $newKey;

                $this->assets[$newKey][$widgetIndex][$assetIndex] = $asset;
            }
        }

        $originalContainerWidgetAssets = $this->originalAssets[$oldKey] ?? [];
        unset($this->originalAssets[$oldKey]);
        $this->originalAssets[$newKey] = $originalContainerWidgetAssets;

        if (isset($this->selectedRecords[$oldKey])) {
            $this->selectedRecords[$newKey] = $this->selectedRecords[$oldKey];

            unset($this->selectedRecords[$oldKey]);
        }

        $this->forgetKnownContainerKey($oldKey);
        $this->trackKnownContainerKey($newKey);
        $this->followRenamedContainer($oldKey, $newKey);

        return $newKey;
    }

    protected function uniqueContainerKey(): string
    {
        $index = count($this->containers ?? []) + 1;

        do {
            $key = 'section-' . $index;
            $index++;
        } while (isset($this->containers[$key]));

        return $key;
    }

    protected function setupContainers(): void
    {
        if ($this->containers !== null) {
            return;
        }

        $this->containers = [];

        $containers = $this->layout->getAttribute('containers');

        if (! is_array($containers) || $containers === []) {
            return;
        }

        foreach (LayoutWidgetData::withOrigins($containers) as $key => $container) {
            $container = is_array($container) ? $container : [];
            $widgets = is_array($container['widgets'] ?? null) ? $container['widgets'] : [];
            $meta = is_array($container['meta'] ?? null) ? $container['meta'] : [];

            $this->containers[(string) $key] = [
                'widgets' => $widgets,
                'meta' => $meta,
            ];
            $this->trackKnownContainerKey((string) $key);
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function containerWidgets(string $containerKey): array
    {
        $widgets = $this->containers[$containerKey]['widgets'] ?? [];

        return is_array($widgets) ? $widgets : [];
    }

    protected function assertContainerIsDetached(string $containerKey): void
    {
        throw_if(
            $this->containerIsLinkedToPreset($containerKey),
            LogicException::class,
            'Detach the linked preset before changing this container.',
        );
    }

    /**
     * The name the editor sees for a container, the same one the layout tree shows.
     */
    private function containerLabel(string $containerKey): string
    {
        $meta = $this->containers[$containerKey]['meta'] ?? null;
        $name = is_array($meta) ? ($meta['name'] ?? null) : null;

        return is_string($name) && $name !== '' ? $name : Str::of($containerKey)->headline()->toString();
    }

    private function moveContainer(string $containerKey, int $direction): void
    {
        $this->assertCanUpdateLayout();

        $this->ensureLoaded();

        $currentPosition = $this->containerPosition($containerKey);

        if ($currentPosition === null) {
            return;
        }

        $targetPosition = $currentPosition + $direction;

        if ($targetPosition < 0 || $targetPosition >= count($this->containers)) {
            return;
        }

        $this->reorderContainers($containerKey, $targetPosition);
    }

    private function containerPosition(string $containerKey): ?int
    {
        $position = array_search($containerKey, array_keys($this->containers ?? []), true);

        return is_int($position) ? $position : null;
    }

    private function currentLayoutBreakpoint(?string $breakpoint = null): ?LayoutBreakpoint
    {
        if ($breakpoint !== null) {
            return LayoutBreakpoint::fromNullable($breakpoint);
        }

        return $this->activeBreakpoint;
    }

    private function trackKnownContainerKey(string $containerKey): void
    {
        if (in_array($containerKey, $this->knownContainerKeys, true)) {
            return;
        }

        $this->knownContainerKeys[] = $containerKey;
    }

    private function forgetKnownContainerKey(string $containerKey): void
    {
        $this->knownContainerKeys = array_values(array_filter(
            $this->knownContainerKeys,
            fn (string $knownContainerKey): bool => $knownContainerKey !== $containerKey,
        ));
    }
}
