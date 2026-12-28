<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Assets;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * The records a page's widgets may show: those of the page's site or of every site, in the
 * page's workspace. The picker lists them and the server checks a choice with the same rule.
 */
final class PlaceableAssetScope
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function apply(Builder $query, int|string|null $siteId, ?int $workspaceId): Builder
    {
        $model = $query->getModel();
        $table = $model->getTable();

        if ($siteId !== null && Schema::hasColumn($table, 'site_id')) {
            $query->where(
                fn (Builder $query): Builder => $query->where($model->qualifyColumn('site_id'), $siteId)
                    ->orWhereNull($model->qualifyColumn('site_id')),
            );
        }

        // A page without a workspace is a live one, which shows live records only.
        if (Schema::hasColumn($table, 'workspace_id')) {
            $query->whereIn($model->qualifyColumn('workspace_id'), [$workspaceId ?? 0, 0]);
        }

        return $query;
    }
}
