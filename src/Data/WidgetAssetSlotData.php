<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Data;

use Capell\LayoutBuilder\Models\Widget;

/** One widget on the layout, with the stored items it shows, as a save works through them. */
final class WidgetAssetSlotData
{
    /**
     * @param  list<int>  $shownIds
     * @param  list<int>  $hiddenIds
     */
    public function __construct(
        public readonly string $containerKey,
        public readonly int $widgetIndex,
        public readonly Widget $widget,
        public readonly int $occurrence,
        public readonly string $storedContainerKey,
        public bool $ownItems,
        public readonly array $shownIds,
        public readonly array $hiddenIds,
    ) {}

    /** @return list<int> */
    public function ids(): array
    {
        return [...$this->shownIds, ...$this->hiddenIds];
    }
}
