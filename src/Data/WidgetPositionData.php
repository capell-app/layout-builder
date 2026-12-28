<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Data;

/** Where a page's own items are stored: an area, a widget and its number within that area. */
final readonly class WidgetPositionData
{
    public function __construct(
        public string $containerKey,
        public string $widgetKey,
        public int $occurrence,
    ) {}

    /** No area key contains "|", so two positions never share an id. */
    public function id(): string
    {
        return implode('|', [$this->containerKey, $this->occurrence, $this->widgetKey]);
    }
}
