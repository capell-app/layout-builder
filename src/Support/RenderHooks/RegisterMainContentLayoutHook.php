<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\RenderHooks;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\Rendering\RenderHookExtensionInterface;
use Capell\Core\Data\Rendering\RenderHookContext;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Data\MainContentRenderHookData;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\CapellLayoutManager;
use Capell\LayoutBuilder\Support\LayoutAreas\LayoutAreaRegistry;
use Capell\LayoutBuilder\Support\LayoutContainerVisibility;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Capell\LayoutBuilder\Support\Loader\LayoutLoader;
use Illuminate\Support\Facades\View;
use Override;

final class RegisterMainContentLayoutHook implements RenderHookExtensionInterface
{
    public const string Scenario = 'frontend-main-layout';

    public const string Target = 'capell::layout.main';

    private const string PAGE_SLOT_WIDGET_KEY = 'page-slot';

    private const string NOTHING_TO_SHOW = "\n";

    #[Override]
    public function render(RenderHookContext $context): string
    {
        if (! $context->item instanceof MainContentRenderHookData) {
            return '';
        }

        $containers = $context->item->layout instanceof Layout
            ? $context->item->layout->getAttribute('containers')
            : data_get($context->item->layout, 'containers');
        if (! is_array($containers) || $containers === []) {
            return '';
        }

        $this->ensureLayoutWidgetsLoaded($context->item);

        $viewName = $this->customMainContentView($context->item)
            ?? 'capell-layout-builder::components.layout.main-content';
        $view = View::make($viewName, ['context' => $context->item]);

        // Keep the compiler and runtime in the caller's mode: nested views
        // share the compiled cache with previews and later public renders.
        $output = $view->render();

        $withheldMainContainers = $this->withheldMainContainers($containers);
        if ($withheldMainContainers === []) {
            return is_string($output) && trim($output) !== '' ? $output : '';
        }

        // A layout prints a slot that no widget rendered, so a slot that somebody hid counts as handled.
        if ($context->item->pageSlot && ! $context->item->slotRendered && $this->hasSlotWidget($withheldMainContainers)) {
            $context->item->slotRendered = true;
        }

        // Empty output tells a layout the page has no containers, and it prints the page's own content instead.
        return is_string($output) && trim($output) !== '' ? $output : self::NOTHING_TO_SHOW;
    }

    /**
     * The hidden main containers, and the others that hide a widget, with only what is hidden in them.
     *
     * @param  array<mixed, mixed>  $containers
     * @return array<string, array<string, mixed>>
     */
    private function withheldMainContainers(array $containers): array
    {
        $areas = resolve(LayoutAreaRegistry::class);

        return array_filter(
            $this->validContainers(LayoutContainerVisibility::withheld($containers)),
            static fn (array $container): bool => $areas->containerArea($container) === LayoutAreaRegistry::MAIN,
        );
    }

    /**
     * Reads the saved layout, because hidden widgets are never loaded for public output.
     *
     * @param  array<string, array<string, mixed>>  $containers
     */
    private function hasSlotWidget(array $containers): bool
    {
        foreach ($containers as $container) {
            foreach (LayoutWidgetData::fromContainer($container) as $widgetData) {
                if (LayoutWidgetData::key($widgetData) === self::PAGE_SLOT_WIDGET_KEY) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return view-string|null */
    private function customMainContentView(MainContentRenderHookData $context): ?string
    {
        $viewName = data_get($context->theme, 'meta.main_content_file');

        if (! is_string($viewName) || ! str_starts_with($viewName, 'capell-theme-') || ! view()->exists($viewName)) {
            return null;
        }

        return $viewName;
    }

    private function ensureLayoutWidgetsLoaded(MainContentRenderHookData $context): void
    {
        if (! $context->layout instanceof Layout || ! $context->page instanceof Pageable) {
            return;
        }

        $containers = $context->layout->getAttribute('containers');
        if (! is_array($containers) || $containers === []) {
            return;
        }

        $containers = $this->validContainers($containers);
        if ($this->hasStoredWidgets($containers)) {
            return;
        }

        $language = $this->frontendLanguage();
        if (! $language instanceof Language) {
            return;
        }

        $loader = resolve(LayoutLoader::class);
        $loader->preloadLayoutWidgets($context->layout, $language, $context->page);

        foreach ($containers as $containerKey => $container) {
            foreach (LayoutWidgetData::fromContainer($container) as $widgetData) {
                $widgetKey = LayoutWidgetData::key($widgetData);
                if ($widgetKey === null) {
                    continue;
                }

                $occurrence = LayoutWidgetData::occurrence($widgetData);
                $widget = $loader->getLayoutWidget(
                    $context->layout,
                    $widgetKey,
                    $language,
                    $context->page,
                    (string) $containerKey,
                    $occurrence,
                );

                if ($widget instanceof Widget) {
                    CapellLayoutManager::storeContainerWidget((string) $containerKey, $widgetKey, $widget, $occurrence);
                }
            }
        }
    }

    /**
     * @param  array<mixed, mixed>  $containers
     * @return array<string, array<string, mixed>>
     */
    private function validContainers(array $containers): array
    {
        $validContainers = [];

        foreach ($containers as $containerKey => $container) {
            if (is_string($containerKey) && is_array($container)) {
                $validContainers[$containerKey] = array_filter(
                    $container,
                    is_string(...),
                    ARRAY_FILTER_USE_KEY,
                );
            }
        }

        return $validContainers;
    }

    /**
     * @param  array<string, array<string, mixed>>  $containers
     */
    private function hasStoredWidgets(array $containers): bool
    {
        foreach ($containers as $containerKey => $container) {
            foreach (LayoutWidgetData::fromContainer($container) as $widgetData) {
                $widgetKey = LayoutWidgetData::key($widgetData);
                if ($widgetKey === null) {
                    continue;
                }

                if (CapellLayoutManager::getStoredContainerWidget(
                    (string) $containerKey,
                    $widgetKey,
                    LayoutWidgetData::occurrence($widgetData),
                ) instanceof Widget) {
                    return true;
                }
            }
        }

        return false;
    }

    private function frontendLanguage(): ?Language
    {
        if (! app()->bound(FrontendContextReader::class)) {
            return null;
        }

        $language = resolve(FrontendContextReader::class)->language();

        return $language instanceof Language ? $language : null;
    }
}
