<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\BulkChanges;

use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Actions\BulkChanges\Concerns\HasPageScopedAssetBatches;
use Capell\LayoutBuilder\Data\LayoutBulkWidgetOperationData;
use Capell\LayoutBuilder\Enums\LayoutBulkChangeResultStatus;
use Capell\LayoutBuilder\Enums\LayoutBulkChangeRunStatus;
use Capell\LayoutBuilder\Enums\LayoutBulkWidgetOperationType;
use Capell\LayoutBuilder\Models\LayoutBulkChangeResult;
use Capell\LayoutBuilder\Models\LayoutBulkChangeRun;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\LayoutBulkChangeNote;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Capell\LayoutBuilder\Support\PageItemsLock;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static array<string, mixed> run(LayoutBulkChangeRun $run, ?int $actorId = null)
 */
final class ApplyLayoutBulkChangeRunAction
{
    use AsFake;
    use AsObject;
    use HasPageScopedAssetBatches;

    /** @return array<string, mixed> */
    public function handle(LayoutBulkChangeRun $run, ?int $actorId = null): array
    {
        throw_if($run->status === LayoutBulkChangeRunStatus::Blocked, LogicException::class, __('capell-layout-builder::message.bulk_change_blocked'));

        if (in_array($run->status, [LayoutBulkChangeRunStatus::Applied, LayoutBulkChangeRunStatus::PartiallyApplied], true)) {
            return $run->summary ?? [];
        }

        return DB::transaction(function () use ($run, $actorId): array {
            if ($run->status === LayoutBulkChangeRunStatus::Queued) {
                $run->forceFill(['status' => LayoutBulkChangeRunStatus::Applying])->save();
            }

            $applied = 0;
            $drifted = 0;
            $skipped = 0;
            $operation = LayoutBulkWidgetOperationData::fromPayload($run->operation ?? []);

            $results = LayoutBulkChangeResult::query()->where('run_id', $run->id)->where('status', LayoutBulkChangeResultStatus::Changed)->lockForUpdate()->get();

            foreach ($results as $result) {
                $layout = $result->layout_id === null
                    ? null
                    : ScopeLayoutBulkChangeQueryForActorAction::run(Layout::query()->whereKey($result->layout_id), $actorId)
                        ->lockForUpdate()
                        ->first();

                if (! $layout instanceof Layout) {
                    $skipped++;
                    $result->update(['status' => LayoutBulkChangeResultStatus::Skipped, 'skipped_reason' => LayoutBulkChangeNote::store('out_of_reach')]);

                    continue;
                }

                $current = is_array($layout->containers) ? $layout->containers : [];

                // The stored hash of an older run may have been made another way, so the stored areas are compared.
                if (PreviewLayoutBulkChangeAction::hashContainers($current) !== PreviewLayoutBulkChangeAction::hashContainers($result->original_containers ?? [])) {
                    $drifted++;
                    $result->update(['status' => LayoutBulkChangeResultStatus::Drifted, 'skipped_reason' => LayoutBulkChangeNote::store('changed_after_preview')]);

                    continue;
                }

                // First, while the items are still where the removed widget was. The save moves or keeps all others.
                $this->deleteRemovedPageScopedAssets($layout, $operation, $result);
                $layout->setAttribute('containers', LayoutWidgetData::withMovedOrigins($result->proposed_containers ?? [], $this->movedPositions($result)));
                $layout->save();
                $applied++;
                $result->update(['status' => LayoutBulkChangeResultStatus::Applied, 'applied_at' => Date::now()]);
            }

            $summary = [...($run->summary ?? []), 'applied_layouts' => $applied, 'drifted_layouts' => $drifted, 'apply_skipped_layouts' => $skipped];

            $run->forceFill([
                'status' => ($drifted > 0 || $skipped > 0) ? LayoutBulkChangeRunStatus::PartiallyApplied : LayoutBulkChangeRunStatus::Applied,
                'summary' => $summary,
                'approved_by' => $actorId,
                'applied_by' => $actorId,
                'approved_at' => Date::now(),
                'applied_at' => Date::now(),
            ])->save();

            return $summary;
        });
    }

    private function deleteRemovedPageScopedAssets(Layout $layout, LayoutBulkWidgetOperationData $operation, LayoutBulkChangeResult $result): void
    {
        if ($operation->typeEnum() !== LayoutBulkWidgetOperationType::RemoveWidget || $operation->removeWidgetAssetMode !== 'delete_page_scoped') {
            return;
        }

        PageItemsLock::lockPagesOf($layout);
        $changes = $result->changes ?? [];
        $pageIdsByType = $this->pageIdsByTypeForLayout($layout);

        foreach ($this->arrayList($changes['asset_removals'] ?? []) as $assetRemoval) {
            $widget = Widget::query()->where('key', $this->stringValue($assetRemoval['widget_key'] ?? null))->first();

            if (! $widget instanceof Widget) {
                continue;
            }

            foreach ($pageIdsByType as $pageType => $pageIds) {
                foreach (array_chunk($pageIds, $this->assetChunkSize()) as $pageIdChunk) {
                    WidgetAsset::query()
                        ->where('widget_id', $widget->id)
                        ->where('container', $this->stringValue($assetRemoval['container'] ?? null))
                        ->where('occurrence', $this->integerValue($assetRemoval['occurrence'] ?? null, 1))
                        ->where('pageable_type', $pageType)
                        ->whereIn('pageable_id', $pageIdChunk)
                        ->delete();
                }
            }
        }
    }
}
