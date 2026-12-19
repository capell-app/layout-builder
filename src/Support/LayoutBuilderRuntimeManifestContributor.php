<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\Core\Data\Rendering\FrontendRuntimeManifestData;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Models\Layout;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Contracts\FrontendRuntimeManifestContributor;
use Capell\LayoutBuilder\Models\Widget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Override;

final class LayoutBuilderRuntimeManifestContributor implements FrontendRuntimeManifestContributor
{
    #[Override]
    public function contribute(FrontendContextReader $context, FrontendRuntimeManifestData $manifest): void
    {
        if ($manifest->renderingStrategy !== RenderingStrategyEnum::BladeOnly) {
            return;
        }

        $layout = $context->layout();
        $widgetKeys = $this->layoutWidgetKeys($layout);

        if ($widgetKeys === []) {
            return;
        }

        $manifest->usesAlpine = true;
        $manifest->modules['layout-builder'] = true;

        if (! $this->layoutUsesLivewireWidgets($layout, $widgetKeys)) {
            return;
        }

        $manifest->usesLivewire = true;
        $manifest->usesIslands = true;
    }

    /**
     * @return list<string>
     */
    private function layoutWidgetKeys(?Layout $layout): array
    {
        if (! $layout instanceof Layout) {
            return [];
        }

        $widgetKeys = collect();
        // A hidden container renders nothing, so its widgets ask for no runtime.
        $containers = LayoutContainerVisibility::visible($layout->containers);

        if ($containers !== []) {
            foreach ($containers as $container) {
                if (! is_array($container)) {
                    continue;
                }

                $widgets = $container['widgets'] ?? [];

                if (! is_array($widgets)) {
                    continue;
                }

                $widgetKeys = $widgetKeys->merge(collect($widgets)->map(
                    fn (mixed $widget): mixed => is_array($widget) ? ($widget['widget_key'] ?? $widget['key'] ?? null) : $widget,
                ));
            }
        }

        return array_values($widgetKeys
            ->filter(fn (mixed $widgetKey): bool => is_string($widgetKey) || is_numeric($widgetKey))
            ->map(fn (mixed $widgetKey): string => (string) $widgetKey)
            ->unique()
            ->values()
            ->all());
    }

    /**
     * @param  list<string>  $widgetKeys
     */
    private function layoutUsesLivewireWidgets(?Layout $layout, array $widgetKeys): bool
    {
        $loadedWidgets = $layout?->relationLoaded('layoutWidgets')
            ? $layout->getRelation('layoutWidgets')
            : null;

        if ($loadedWidgets instanceof Collection) {
            $widgets = $loadedWidgets
                ->filter(static fn (mixed $widget): bool => $widget instanceof Widget)
                ->whereIn('key', $widgetKeys);

            // Reuse only a complete, hydrated selection; partial container
            // preloads and unavailable widgets retain the existing query path.
            if (collect($widgetKeys)->every(static fn (string $key): bool => $widgets->contains('key', $key))
                && $widgets->every(static fn (Widget $widget): bool => $widget->relationLoaded('blueprint'))) {
                return $widgets->contains(static fn (Widget $widget): bool => $widget->getMetaComponentType() === 'livewire');
            }
        }

        return Widget::query()
            ->with('blueprint')
            ->whereIn('key', $widgetKeys)
            ->whereHas('blueprint', fn (Builder $query): Builder => $query->enabled()->accessible())
            ->enabled()
            ->publishedDate()
            ->get()
            ->contains(fn (Model $widget): bool => $widget->getMetaComponentType() === 'livewire');
    }
}
