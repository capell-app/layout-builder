<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Bridges\FrontendAuthoring;

/** Where a widget stands on the public page. Sites address their own styles by it, so the name and the place stay. */
final class LayoutBuilderEditableRegionContributor
{
    public static function widgetSelector(int|string $layoutId, string $containerKey, int $widgetIndex): string
    {
        return '#layout-widget-' . hash('xxh128', $layoutId . ':' . $containerKey . ':' . $widgetIndex);
    }
}
