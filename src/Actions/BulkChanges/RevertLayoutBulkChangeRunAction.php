<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\BulkChanges;

use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Actions\BulkChanges\Concerns\HasPageScopedAssetBatches;
use Capell\LayoutBuilder\Enums\LayoutBulkChangeResultStatus;
use Capell\LayoutBuilder\Enums\LayoutBulkChangeRunStatus;
use Capell\LayoutBuilder\Models\LayoutBulkChangeResult;
use Capell\LayoutBuilder\Models\LayoutBulkChangeRun;
use Capell\LayoutBuilder\Support\LayoutBulkChangeNote;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static array<string, mixed> run(LayoutBulkChangeRun $run, ?int $actorId = null)
 */
final class RevertLayoutBulkChangeRunAction
{
    use AsFake;
    use AsObject;
    use HasPageScopedAssetBatches;

    /** @return array<string, mixed> */
    public function handle(LayoutBulkChangeRun $run, ?int $actorId = null): array
    {
        throw_unless(in_array($run->status, [LayoutBulkChangeRunStatus::Applied, LayoutBulkChangeRunStatus::PartiallyApplied], true), LogicException::class, 'Only applied bulk layout changes can be reverted.');

        return DB::transaction(function () use ($run, $actorId): array {
            $reverted = 0;
            $drifted = 0;

            LayoutBulkChangeResult::query()
                ->where('run_id', $run->id)
                ->where('status', LayoutBulkChangeResultStatus::Applied)
                ->lockForUpdate()
                ->get()
                ->each(function (LayoutBulkChangeResult $result) use (&$reverted, &$drifted): void {
                    $layout = $result->layout_id === null
                        ? null
                        : Layout::query()->whereKey($result->layout_id)->lockForUpdate()->first();

                    if (! $layout instanceof Layout) {
                        $drifted++;
                        $result->update([
                            'status' => LayoutBulkChangeResultStatus::RevertDrifted,
                            'skipped_reason' => LayoutBulkChangeNote::store('layout_gone'),
                        ]);

                        return;
                    }

                    $current = is_array($layout->containers) ? $layout->containers : [];

                    if (PreviewLayoutBulkChangeAction::hashContainers($current) !== PreviewLayoutBulkChangeAction::hashContainers($result->proposed_containers ?? [])) {
                        $drifted++;
                        $result->update([
                            'status' => LayoutBulkChangeResultStatus::RevertDrifted,
                            'skipped_reason' => LayoutBulkChangeNote::store('changed_after_apply'),
                        ]);

                        return;
                    }

                    $layout->setAttribute('containers', LayoutWidgetData::withMovedOrigins($result->original_containers ?? [], array_flip($this->movedPositions($result))));
                    $layout->save();

                    $reverted++;
                    $result->update([
                        'status' => LayoutBulkChangeResultStatus::Reverted,
                        'reverted_at' => Date::now(),
                    ]);
                });

            $summary = [
                ...($run->summary ?? []),
                'reverted_layouts' => $reverted,
                'revert_drifted_layouts' => $drifted,
            ];

            $run->forceFill([
                'status' => $drifted > 0 ? LayoutBulkChangeRunStatus::PartiallyReverted : LayoutBulkChangeRunStatus::Reverted,
                'summary' => $summary,
                'reverted_by' => $actorId,
                'reverted_at' => Date::now(),
            ])->save();

            return $summary;
        });
    }
}
