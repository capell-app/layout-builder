<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Data\AdminLayoutPreviewData;
use Capell\LayoutBuilder\Data\AdminWidgetPreviewData;
use Capell\LayoutBuilder\Models\Widget;
use Illuminate\Contracts\View\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * @method static AdminLayoutPreviewData run(array<string, array<string, mixed>> $containers, array<string, array<int, Widget>> $containerWidgets, array<string, array<int, array<int, array<string, mixed>>>> $assets, ?Pageable $page, array<string, mixed> $pageFormState = [], bool $canEditLayout = true, list<string> $lockedContainerKeys = [])
 */
final class RenderAdminLayoutPreviewAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<string, array<string, mixed>>  $containers
     * @param  array<string, array<int, Widget>>  $containerWidgets
     * @param  array<string, array<int, array<int, array<string, mixed>>>>  $assets
     * @param  array<string, mixed>  $pageFormState
     * @param  array<int, string>  $lockedContainerKeys
     */
    public function handle(
        array $containers,
        array $containerWidgets,
        array $assets,
        ?Pageable $page,
        array $pageFormState = [],
        bool $canEditLayout = true,
        array $lockedContainerKeys = [],
    ): AdminLayoutPreviewData {
        $previewPage = $this->previewPage($page, $pageFormState);
        $nodeMap = [];

        $html = resolve(Factory::class)->make('capell-layout-builder::filament.layout-builder.admin-preview.page', [
            'containers' => $containers,
            'containerWidgets' => $containerWidgets,
            'assets' => $assets,
            'page' => $previewPage,
            'canEditLayout' => $canEditLayout,
            'lockedContainerKeys' => $lockedContainerKeys,
            'nodeMap' => &$nodeMap,
            'handleForContainer' => fn (string $containerKey): string => $this->handleForContainer($containerKey, $nodeMap),
            'handleForWidget' => fn (string $containerKey, int $widgetIndex): string => $this->handleForWidget($containerKey, $widgetIndex, $nodeMap),
            'resolveWidgetPreviewData' => fn (Widget $widget, array $containerWidget, string $containerKey, int $widgetIndex): AdminWidgetPreviewData => $this->resolveWidgetPreviewData(
                widget: $widget,
                containerWidget: $containerWidget,
                containerKey: $containerKey,
                widgetIndex: $widgetIndex,
                assets: $assets,
                page: $previewPage,
            ),
            'renderWidgetPreview' => fn (AdminWidgetPreviewData $previewData, Widget $widget, array $containerWidget, string $containerKey, int $widgetIndex): HtmlString => $this->renderWidgetPreview(
                previewData: $previewData,
                widget: $widget,
                containerWidget: $containerWidget,
                containerKey: $containerKey,
                widgetIndex: $widgetIndex,
            ),
        ])->render();

        return new AdminLayoutPreviewData(
            html: $html,
            signature: hash('sha256', json_encode([
                'containers' => $containers,
                'canEditLayout' => $canEditLayout,
                'assets' => $this->assetSignature($assets),
                'page' => $pageFormState,
            ], JSON_THROW_ON_ERROR)),
            nodeMap: $nodeMap,
        );
    }

    /**
     * @param  array<string, array{type: string, containerKey: string, widgetIndex?: int}>  $nodeMap
     */
    private function handleForContainer(string $containerKey, array &$nodeMap): string
    {
        $handle = hash('xxh128', 'container:' . $containerKey);
        $nodeMap[$handle] = [
            'type' => 'container',
            'containerKey' => $containerKey,
        ];

        return $handle;
    }

    /**
     * @param  array<string, array{type: string, containerKey: string, widgetIndex?: int}>  $nodeMap
     */
    private function handleForWidget(string $containerKey, int $widgetIndex, array &$nodeMap): string
    {
        $handle = hash('xxh128', 'widget:' . $containerKey . ':' . $widgetIndex);
        $nodeMap[$handle] = [
            'type' => 'widget',
            'containerKey' => $containerKey,
            'widgetIndex' => $widgetIndex,
        ];

        return $handle;
    }

    /**
     * @param  array<string, array<int, array<int, array<string, mixed>>>>  $assets
     * @param  array<string, mixed>  $containerWidget
     */
    private function resolveWidgetPreviewData(
        Widget $widget,
        array $containerWidget,
        string $containerKey,
        int $widgetIndex,
        array $assets,
        ?Pageable $page,
    ): AdminWidgetPreviewData {
        return ResolveAdminWidgetPreviewDataAction::run(
            widget: $widget,
            containerWidget: $containerWidget,
            page: $page,
            assetCount: count($assets[$containerKey][$widgetIndex] ?? []),
            hasPageAssets: $this->hasPageAssets($assets[$containerKey][$widgetIndex] ?? []),
        );
    }

    /**
     * @param  array<string, mixed>  $containerWidget
     */
    private function renderWidgetPreview(
        AdminWidgetPreviewData $previewData,
        Widget $widget,
        array $containerWidget,
        string $containerKey,
        int $widgetIndex,
    ): HtmlString {
        try {
            $view = $this->previewView($previewData->view);

            return new HtmlString(resolve(Factory::class)->make($view, [
                'previewData' => $previewData,
                'widget' => $widget,
                'containerWidget' => $containerWidget,
                'containerKey' => $containerKey,
                'widgetIndex' => $widgetIndex,
            ])->render());
        } catch (Throwable $throwable) {
            report($throwable);

            return new HtmlString(resolve(Factory::class)->make('capell-layout-builder::filament.layout-builder.admin-preview.widget-fallback', [
                'previewData' => $previewData,
            ])->render());
        }
    }

    /** @return view-string */
    private function previewView(string $view): string
    {
        if (Str::of($view)->contains('::filament.layout-builder.previews.')) {
            if (! resolve(Factory::class)->exists($view)) {
                throw new InvalidArgumentException("View [{$view}] not found.");
            }

            return $view;
        }

        return 'capell-layout-builder::filament.layout-builder.previews.default';
    }

    /**
     * @param  array<string, array<int, array<int, array<string, mixed>>>>  $assets
     * @return array<string, mixed>
     */
    private function assetSignature(array $assets): array
    {
        return collect($assets)
            ->map(fn (array $containerAssets): array => collect($containerAssets)
                ->map(fn (array $widgetAssets): array => collect($widgetAssets)
                    ->map(fn (array $asset): array => Arr::only($asset, [
                        'id',
                        'asset_id',
                        'asset_type',
                        'order',
                        'occurrence',
                        'pageable_id',
                        'pageable_type',
                    ]))
                    ->values()
                    ->all())
                ->all())
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $assets
     */
    private function hasPageAssets(array $assets): bool
    {
        foreach ($assets as $asset) {
            if (isset($asset['pageable_type'], $asset['pageable_id'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $pageFormState
     */
    private function previewPage(?Pageable $page, array $pageFormState): ?Pageable
    {
        if (! $page instanceof Model) {
            return $page;
        }

        $previewPage = clone $page;
        $previewPage->exists = true;
        $previewPage->forceFill(Arr::only($pageFormState, [
            'admin',
            'layout_id',
            'meta',
            'name',
            'order',
            'parent_id',
            'site_id',
            'blueprint_id',
        ]));

        if ($page->relationLoaded('translation')) {
            $previewPage->setRelation('translation', $this->previewTranslation($page, $pageFormState));
        }

        return $previewPage;
    }

    /**
     * @param  array<string, mixed>  $pageFormState
     */
    private function previewTranslation(Model $page, array $pageFormState): ?Translation
    {
        $translation = $page->getRelation('translation');

        if (! $translation instanceof Translation) {
            return null;
        }

        $previewTranslation = clone $translation;
        $stateTranslations = is_array($pageFormState['translations'] ?? null) ? $pageFormState['translations'] : [];

        foreach ($stateTranslations as $stateTranslation) {
            if (! is_array($stateTranslation)) {
                continue;
            }

            if ((int) ($stateTranslation['language_id'] ?? 0) !== (int) $translation->language_id) {
                continue;
            }

            $previewTranslation->forceFill(Arr::only($stateTranslation, ['content', 'language_id', 'meta', 'title']));

            return $previewTranslation;
        }

        return $previewTranslation;
    }
}
