<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Rollback;

use Capell\Core\EventSourcing\Contracts\PageStateContributor;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Bridges\PublishingStudio\WidgetItemDraftBridge;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\PageItemsLock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Override;

/**
 * Adds a page's Layout Builder placements (its `widget_assets` rows) to page
 * revisions, so rolling a page back restores its layout with its content.
 *
 * Rows are captured raw and restored with their original ids. Restore runs
 * event-silently, so deleting a placement leaves its media rows in place and
 * restoring the placement with the same id reattaches them. A row that another
 * copy of the page still has, such as the one that was live before a publish,
 * comes back as a new row with its own copy of the pictures. So does one with
 * pictures that a staged copy does not have now. A widget that moved since takes
 * its restored rows along, see {@see RestoredItemPositions}.
 */
final class LayoutWidgetsPageStateContributor implements PageStateContributor
{
    /**
     * @var list<string>
     */
    private const array COLUMNS = [
        'id',
        'workspace_id',
        'widget_id',
        'container',
        'occurrence',
        'asset_type',
        'asset_id',
        'order',
        'meta',
        'created_by',
        'updated_by',
        'created_at',
        'updated_at',
    ];

    /**
     * @var list<string>|null
     */
    private ?array $columns = null;

    #[Override]
    public function key(): string
    {
        return 'layoutWidgets';
    }

    #[Override]
    public function capture(Page $page): array
    {
        return $this->placements($page)
            ->orderBy('id')
            ->get($this->columns())
            ->map(static fn (object $row): array => (array) $row)
            ->values()
            ->all();
    }

    #[Override]
    public function restore(Page $page, array $state): void
    {
        PageItemsLock::forPage($page, null, fn () => $this->restorePlacements($page, $state));
    }

    /** @param  array<array-key, mixed>  $state */
    private function restorePlacements(Page $page, array $state): void
    {
        $table = new WidgetAsset()->getTable();
        $columns = $this->columns();
        $state = array_values(array_filter($state, is_array(...)));

        // Only an earlier release recorded rows of a workspace, for a staged copy, and then without the ordinary ones.
        // Such a version does not say which items the copy had, so they stay as they are.
        if (array_filter(array_column($state, 'workspace_id')) !== []) {
            return;
        }

        $now = $this->placements($page)->lockForUpdate()->get($columns)->keyBy('id')->map(static fn (object $row): array => (array) $row)->all();
        $layout = Layout::query()->withoutGlobalScopes()->find($page->layout_id);
        $positions = $layout instanceof Layout ? new RestoredItemPositions($layout, $state, $now, sameLayout: ! $page->wasChanged('layout_id')) : null;

        $this->placements($page)->delete();
        $recorded = array_map(intval(...), array_filter(array_column($state, 'id'), is_numeric(...)));
        // Any that still exist are on another page, or on another copy of this one.
        $taken = DB::table($table)->whereIn('id', $recorded)->get(['id', 'pageable_type', 'pageable_id'])->keyBy('id');
        $lent = array_flip(WidgetItemDraftBridge::itemsToCopyIntoDraft($page, array_values(array_diff($recorded, array_keys($now), $taken->keys()->all()))));
        $copies = [];

        foreach ($state as $row) {
            // A staged copy's placements are stored like those of the live page, or visitors would not get them once it is published.
            $attributes = array_intersect_key([...$row, 'workspace_id' => 0], array_flip($columns));
            $attributes['pageable_type'] = $page->getMorphClass();
            $attributes['pageable_id'] = $page->getKey();
            $placed = $positions?->place($attributes) ?? $attributes;

            // Two widgets that became one can both have held this item, and it is shown once. The other stays left over.
            $isTaken = $placed !== $attributes && $this->placements($page)
                ->where(array_intersect_key($placed, array_flip(['widget_id', 'container', 'occurrence', 'asset_type', 'asset_id'])))
                ->exists();

            $restored = $isTaken ? $attributes : $placed;
            $recordedId = $restored['id'] ?? null;

            if (is_numeric($recordedId) && ($taken->has((int) $recordedId) || isset($lent[(int) $recordedId]))) {
                $copies[(int) $recordedId] = DB::table($table)->insertGetId(Arr::except($restored, 'id'));
            } else {
                DB::table($table)->insert($restored);
            }
        }

        if ($copies !== []) {
            $copiesOfPage = Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->pluck('id');
            $ofThisPage = $taken->where('pageable_type', $page->getMorphClass())->whereIn('pageable_id', $copiesOfPage)->all();

            WidgetItemDraftBridge::copyPictures(array_intersect_key($copies, $ofThisPage + $lent));
        }
    }

    /** The page's own placements. Those of a staged copy have no workspace either: they are told apart by the copy they are on. */
    private function placements(Page $page): Builder
    {
        return DB::table(new WidgetAsset()->getTable())
            ->where('pageable_type', $page->getMorphClass())
            ->where('pageable_id', $page->getKey())
            ->when(in_array('workspace_id', $this->columns(), true), static fn (Builder $query): Builder => $query->where('workspace_id', 0));
    }

    /**
     * @return list<string>
     */
    private function columns(): array
    {
        return $this->columns ??= array_values(array_intersect(
            self::COLUMNS,
            DB::getSchemaBuilder()->getColumnListing(new WidgetAsset()->getTable()),
        ));
    }
}
