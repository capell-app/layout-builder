<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Rollback;

use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Facades\CapellDatabase;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Who else shows a layout or a section of it, whatever site they are on and whether they are published. */
final readonly class LayoutContentSharing
{
    public function __construct(private RuntimeSchemaState $schema) {}

    /**
     * How many other pages use one of these layouts. A page and its drafts are one page.
     *
     * @param  list<int>  $layoutIds
     */
    public function otherPages(Page $page, array $layoutIds): int
    {
        $count = 0;
        $tables = [];

        foreach (array_unique(CapellCore::getPageVariationModels()) as $model) {
            if (is_a($model, Model::class, true)) {
                $tables[(new $model)->getTable()] = true;
            }
        }

        foreach (array_keys($tables) as $table) {
            if (! $this->schema->hasColumn($table, 'layout_id')) {
                continue;
            }

            $hasUuid = $this->schema->hasColumn($table, 'uuid');
            $pages = DB::table($table)
                ->whereIn('layout_id', $layoutIds)
                ->when($this->schema->hasColumn($table, 'deleted_at'), static fn (Builder $query): Builder => $query->whereNull('deleted_at'))
                ->when($table === $page->getTable(), static fn (Builder $query): Builder => $query->where('uuid', '!=', $page->uuid));

            $count += $hasUuid ? $pages->distinct()->count('uuid') : $pages->count();
        }

        return $count;
    }

    /** @return list<int> the other layouts that show this section */
    public function otherLayouts(int $layoutId, string $widgetKey): array
    {
        $layouts = Layout::query()->withoutGlobalScopes()->whereNull('deleted_at')->whereKeyNot($layoutId)->toBase();

        CapellDatabase::for(new Layout)->queryDialect()->jsonExactSearch(
            SqlFragment::raw($layouts->getGrammar()->wrap((new Layout)->qualifyColumn('containers'))),
            SqlFragment::value($widgetKey),
            '$.*.widgets[*].widget_key',
        )->applyWhere($layouts);

        return array_values(array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $layouts->pluck('id')->all()));
    }
}
