<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Bridges\FrontendAuthoring;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\PageEditingMode;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\TableName;
use Capell\FrontendAuthoring\Data\EditableRegionPayloadData;
use Capell\FrontendAuthoring\Enums\EditableRegionInputType;
use Capell\FrontendAuthoring\Enums\EditableRegionSurface;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\LayoutContainerVisibility;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use LogicException;

final class LayoutBuilderEditableRegionContributor
{
    /**
     * @return list<EditableRegionPayloadData>
     */
    public function __invoke(PageUrl $pageUrl): array
    {
        $page = $pageUrl->pageable;

        if (! $page instanceof Model || ! $page instanceof Pageable) {
            return [];
        }

        // A page whose form is title and content only offers no layout tools, on the page or here.
        if (! PageEditingMode::forPage($page)->showsLayout()) {
            return [];
        }

        $layoutId = (int) ($page->getAttribute('layout_id') ?? 0);
        if ($layoutId <= 0) {
            return [];
        }

        $layout = Layout::query()->find($layoutId);
        if (! $layout instanceof Layout) {
            return [];
        }

        $regions = [
            $this->pageLayoutRegion($pageUrl, $page, $layout),
        ];

        // A hidden container has no markup on the page, so it has no region to edit there.
        $stored = $layout->getAttribute('containers');
        $containers = LayoutContainerVisibility::visible($stored);

        $widgetKeys = collect($containers)
            ->flatMap(fn (mixed $container): array => LayoutWidgetData::fromContainer(is_array($container) ? $container : []))
            ->map(static fn (array $widgetData): ?string => LayoutWidgetData::key($widgetData))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($widgetKeys === [] || ! Schema::hasTable(TableName::resolve('widgets'))) {
            return $regions;
        }

        $widgets = Widget::query()
            ->whereIn('key', $widgetKeys)
            ->with('blueprint')
            ->get()
            ->keyBy('key');

        foreach ($containers as $containerKey => $container) {
            $editorIndexes = $this->editorIndexes(is_array($stored) ? ($stored[$containerKey] ?? null) : null);

            foreach (LayoutWidgetData::fromContainer(is_array($container) ? $container : []) as $widgetIndex => $widgetData) {
                $widgetKey = LayoutWidgetData::key($widgetData);
                $widget = $widgetKey === null ? null : $widgets->get($widgetKey);

                if (! $widget instanceof Widget) {
                    continue;
                }

                $editorIndex = $editorIndexes[$widgetIndex] ?? $widgetIndex;
                $regions[] = $this->widgetRegion($pageUrl, $page, $layout, $widget, (string) $containerKey, $widgetIndex, $editorIndex);
                $regions[] = $this->widgetAssetsRegion($pageUrl, $page, $layout, $widget, (string) $containerKey, $widgetIndex, $editorIndex);
            }
        }

        return $regions;
    }

    public static function widgetSelector(int|string $layoutId, string $containerKey, int $widgetIndex): string
    {
        return '#layout-widget-' . hash('xxh128', $layoutId . ':' . $containerKey . ':' . $widgetIndex);
    }

    /**
     * The place each widget on the page has in the editor, which also counts the hidden ones.
     *
     * @return list<int>
     */
    private function editorIndexes(mixed $container): array
    {
        $widgets = is_array($container) && is_array($container['widgets'] ?? null) ? $container['widgets'] : [];
        $onThePage = array_filter(
            $widgets,
            static fn (mixed $widget): bool => ! LayoutContainerVisibility::isHidden($widget)
                && LayoutWidgetData::key(LayoutWidgetData::normalize($widget)) !== null,
        );

        return array_map(intval(...), array_keys($onThePage));
    }

    private function pageLayoutRegion(PageUrl $pageUrl, Model $page, Layout $layout): EditableRegionPayloadData
    {
        return $this->region(
            pageUrl: $pageUrl,
            page: $page,
            layout: $layout,
            recordKey: (int) $layout->getKey(),
            field: 'layout',
            label: __('capell-layout-builder::button.advanced_layout'),
            selector: config('capell-frontend-authoring.selectors.layout', '#main'),
            regionKey: 'layout.page',
            target: 'layout.page',
            description: __('capell-layout-builder::generic.content_first_editor'),
        );
    }

    private function widgetRegion(PageUrl $pageUrl, Model $page, Layout $layout, Widget $widget, string $containerKey, int $widgetIndex, int $editorIndex): EditableRegionPayloadData
    {
        return $this->region(
            pageUrl: $pageUrl,
            page: $page,
            layout: $layout,
            recordKey: (int) $widget->getKey(),
            field: 'widget',
            label: __('capell-layout-builder::button.edit_widget') . ': ' . $widget->name,
            selector: self::widgetSelector((int) $layout->getKey(), $containerKey, $widgetIndex),
            regionKey: sprintf('layout.widget.%s.%d', $containerKey, $widgetIndex),
            target: sprintf('layout.widget.%s.%d', $containerKey, $widgetIndex),
            description: ($blueprint = $widget->relationLoaded('blueprint') ? $widget->getRelation('blueprint') : null) instanceof Blueprint
                ? $blueprint->name
                : null,
            containerKey: $containerKey,
            widgetIndex: $editorIndex,
        );
    }

    private function widgetAssetsRegion(PageUrl $pageUrl, Model $page, Layout $layout, Widget $widget, string $containerKey, int $widgetIndex, int $editorIndex): EditableRegionPayloadData
    {
        return $this->region(
            pageUrl: $pageUrl,
            page: $page,
            layout: $layout,
            recordKey: (int) $widget->getKey(),
            field: 'assets',
            label: __('capell-layout-builder::button.show_widget_assets') . ': ' . $widget->name,
            selector: self::widgetSelector((int) $layout->getKey(), $containerKey, $widgetIndex),
            regionKey: sprintf('layout.widget-assets.%s.%d', $containerKey, $widgetIndex),
            target: sprintf('layout.widget.%s.%d', $containerKey, $widgetIndex),
            description: __('capell-layout-builder::generic.assets'),
            containerKey: $containerKey,
            widgetIndex: $editorIndex,
        );
    }

    private function region(
        PageUrl $pageUrl,
        Model $page,
        Layout $layout,
        int $recordKey,
        string $field,
        string $label,
        string $selector,
        string $regionKey,
        string $target,
        ?string $description,
        ?string $containerKey = null,
        ?int $widgetIndex = null,
    ): EditableRegionPayloadData {
        if (! CapellCore::isPackageAvailable('capell-app/frontend-authoring')) {
            throw new LogicException('Editable regions need the Frontend Authoring package.');
        }

        return new EditableRegionPayloadData(
            model: $field === 'layout' ? Layout::class : Widget::class,
            recordKey: $recordKey,
            field: $field,
            label: $label,
            type: EditableRegionInputType::Html,
            selector: $selector,
            currentUrl: $pageUrl->full_url,
            pageUrlId: (int) $pageUrl->getKey(),
            siteId: (int) $pageUrl->site_id,
            languageId: (int) $pageUrl->language_id,
            regionKey: $regionKey,
            surface: EditableRegionSurface::LayoutBuilder,
            target: $target,
            description: $description,
            context: [
                'layoutId' => (int) $layout->getKey(),
                'siteId' => (int) ($pageUrl->site_id ?? 0),
                'pageId' => (int) $page->getKey(),
                'pageClass' => $page::class,
                'initialContainerKey' => $containerKey,
                'initialWidgetIndex' => $widgetIndex,
            ],
        );
    }
}
