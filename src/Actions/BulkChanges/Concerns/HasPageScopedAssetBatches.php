<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\BulkChanges\Concerns;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Data\WidgetPositionData;
use Capell\LayoutBuilder\Models\LayoutBulkChangeResult;
use Illuminate\Database\Eloquent\Model;

/** @internal */
trait HasPageScopedAssetBatches
{
    /** @return array<string, list<int|string>> */
    private function pageIdsByTypeForLayout(Layout $layout): array
    {
        $pageIdsByType = [];

        foreach (array_unique(CapellCore::getPageVariationModels()) as $pageModel) {
            if (! is_a($pageModel, Model::class, true)) {
                continue;
            }

            $pageModel::query()->where('layout_id', $layout->id)->get(['id'])->each(function (Model $page) use (&$pageIdsByType): void {
                $pageKey = $page->getKey();

                if (is_int($pageKey) || is_string($pageKey)) {
                    $pageIdsByType[$page->getMorphClass()][] = $pageKey;
                }
            });
        }

        return $pageIdsByType;
    }

    /** @return int<1, 1000> */
    private function assetChunkSize(): int
    {
        $configuredSize = config('capell-layout-builder.bulk_change_asset_delete_chunk_size');

        return min(1000, max(1, is_numeric($configuredSize) ? (int) $configuredSize : 500));
    }

    /** @return array<string, string> ids of the positions the run moved widgets from, by the id of the position they moved to */
    private function movedPositions(LayoutBulkChangeResult $result): array
    {
        $origins = [];

        foreach ($this->arrayList(($result->changes ?? [])['asset_moves'] ?? []) as $move) {
            $widgetKey = $this->stringValue($move['widget_key'] ?? null);
            $to = new WidgetPositionData($this->stringValue($move['to_container'] ?? null), $widgetKey, $this->integerValue($move['to_occurrence'] ?? null, 1));
            $from = new WidgetPositionData($this->stringValue($move['from_container'] ?? null), $widgetKey, $this->integerValue($move['from_occurrence'] ?? null, 1));
            $origins[$to->id()] = $from->id();
        }

        return $origins;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function arrayList(mixed $value): array
    {
        return array_map(
            static fn (array $item): array => array_filter($item, is_string(...), ARRAY_FILTER_USE_KEY),
            array_values(array_filter(is_array($value) ? $value : [], is_array(...))),
        );
    }

    private function stringValue(mixed $value): string
    {
        return is_string($value) || is_numeric($value) ? (string) $value : '';
    }

    private function integerValue(mixed $value, int $fallback): int
    {
        return is_numeric($value) ? (int) $value : $fallback;
    }
}
