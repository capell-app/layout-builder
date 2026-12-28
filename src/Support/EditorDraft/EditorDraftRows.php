<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\EditorDraft;

use Capell\ContentSections\Models\Section;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Database\DatabasePlatformRegistry;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Rollback\LayoutContentPageStateContributor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * What the visual editor changes, row by row, exactly as the database holds it. For each row a draft has the columns that
 * differ, with what the live page had when they were first changed (`was`) and what they are in the draft (`now`). A row
 * that only the draft has was null, and one the draft removed is null now.
 *
 * @phpstan-type Row array<string, bool|float|int|string|null>
 * @phpstan-type Rows array<class-string<Model>, array<int, Row>>
 * @phpstan-type Change array{was: Row|null, now: Row|null}
 * @phpstan-type Changes array<class-string<Model>, array<int, Change>>
 */
final class EditorDraftRows
{
    /** They follow from other changes, so they neither make a draft nor stand in the way of one. */
    public const array FOLLOWS = ['updated_at', 'updated_by', '_lft', '_rgt', 'depth', 'generated_conversions', 'responsive_images'];

    /**
     * SQLite has one writer at a time. Somebody who has read before asking to write is refused and does not wait, so ask
     * first in the transaction. The other databases lock the rows that are changed.
     */
    public static function waitToWrite(): void
    {
        if (self::areInSqlite()) {
            DB::table((new PageDraft)->getTable())->where('id', 0)->update(['id' => 0]);
        }
    }

    public static function areInSqlite(): bool
    {
        return resolve(DatabasePlatformRegistry::class)->for(DB::connection())->family() === DatabaseFamily::Sqlite;
    }

    /** @param  class-string<Model>  $class */
    public static function order(string $class): int
    {
        $last = [WidgetAsset::class, AssetAttachment::class, Media::class, Translation::class, LayoutPreset::class];

        return match ($class) {
            Widget::class => 0,
            Layout::class => 1,
            default => in_array($class, $last, true) ? 3 + (int) array_search($class, $last, true) : 2,
        };
    }

    /** @param  class-string<Model>  $class */
    public static function isItem(string $class): bool
    {
        return self::order($class) === 2;
    }

    /**
     * @param  class-string<Model>  $class
     * @return string its short name, or the class itself when it has none
     */
    public static function typeOf(string $class): string
    {
        return (string) (array_search($class, Relation::morphMap(), true) ?: $class);
    }

    /**
     * Every row the editor can change on this page, in the order they can be written.
     *
     * @param  list<string>  $widgetKeys  widgets that are placed in the editor and not saved yet
     * @return Rows
     */
    public static function of(Page $page, int $layoutId, array $widgetKeys = []): array
    {
        return array_filter(self::everyKindOf($page, $layoutId, $widgetKeys));
    }

    /**
     * The same, with the kinds of which this page has none.
     *
     * @param  list<string>  $widgetKeys
     * @return Rows
     */
    public static function everyKindOf(Page $page, int $layoutId, array $widgetKeys = []): array
    {
        $layout = self::rows(new Layout, static fn (Builder $rows): Builder => $rows->where('id', $layoutId));
        $containers = $layout[$layoutId]['containers'] ?? null;
        $keys = [...LayoutContentPageStateContributor::widgetKeysIn(is_string($containers) ? $containers : null), ...$widgetKeys];
        $widgets = self::rows(new Widget, static fn (Builder $rows): Builder => $rows->where('workspace_id', 0)->whereIn('key', array_values(array_unique($keys))));
        $placements = self::rows(new WidgetAsset, static fn (Builder $rows): Builder => $rows
            ->where('workspace_id', 0)
            ->whereIn('widget_id', array_keys($widgets))
            ->where(static fn (Builder $owner): Builder => $owner
                ->whereNull('pageable_id')
                ->orWhere(static fn (Builder $own): Builder => $own->where('pageable_type', $page->getMorphClass())->where('pageable_id', $page->getKey()))));
        $items = self::items($placements);
        $holders = [Widget::class => $widgets, ...$items];
        $media = self::rows(new Media, self::ownedBy([...$holders, WidgetAsset::class => $placements], 'model_type', 'model_id'));

        return [
            Widget::class => $widgets,
            Layout::class => $layout,
            ...$items,
            WidgetAsset::class => $placements,
            AssetAttachment::class => self::rows(new AssetAttachment, self::ownedBy($holders, 'related_type', 'related_id')),
            Media::class => $media,
            Translation::class => self::rows(new Translation, self::ownedBy([...$holders, Media::class => $media], 'translatable_type', 'translatable_id')),
            LayoutPreset::class => self::rows(new LayoutPreset, static fn (Builder $rows): Builder => $rows->whereIn('id', self::presetsIn(is_string($containers) ? $containers : null))),
        ];
    }

    /**
     * The items other pages on a layout have of their own: a widget that moves takes them along.
     *
     * @return array<int, Row>
     */
    public static function itemsOfOtherPages(Page $page, int $layoutId): array
    {
        $pages = [];

        foreach (array_unique(CapellCore::getPageVariationModels()) as $class) {
            if (is_a($class, Model::class, true)) {
                $pages[$class] = DB::table((new $class)->getTable())->where('layout_id', $layoutId)
                    ->when($class === $page::class, static fn (Builder $others): Builder => $others->where('id', '!=', $page->getKey()))
                    ->select('id');
            }
        }

        return self::rows(new WidgetAsset, static fn (Builder $rows): Builder => $rows->where(static function (Builder $any) use ($pages): void {
            $any->whereRaw('1 = 0');

            foreach ($pages as $class => $ids) {
                $any->orWhere(static fn (Builder $own): Builder => $own->where('pageable_type', (new $class)->getMorphClass())->whereIn('pageable_id', $ids));
            }
        }));
    }

    /**
     * @param  Rows|Changes  $like  the rows to read, by class and id
     * @return Rows
     */
    public static function named(array $like, bool $lock = false): array
    {
        $rows = [];

        foreach ($like as $class => $named) {
            $rows[$class] = self::rows(new $class, static fn (Builder $query): Builder => $query->whereIn('id', array_keys($named)), $lock);
        }

        return $rows;
    }

    /**
     * What differs between the live page and the draft.
     *
     * @param  Rows  $live
     * @param  Rows  $draft
     * @param  Changes  $before  the changes the draft had already: what was live when they were made stays known
     * @return Changes
     */
    public static function changes(array $live, array $draft, array $before): array
    {
        $changes = [];
        $putThereSince = self::putThereSince($live[WidgetAsset::class] ?? [], $before[WidgetAsset::class] ?? []);

        foreach (array_keys([...$draft, ...$live, ...$before]) as $class) {
            $ids = array_keys(($draft[$class] ?? []) + ($live[$class] ?? []) + ($before[$class] ?? []));

            foreach ($class === WidgetAsset::class ? array_diff($ids, $putThereSince) : $ids as $id) {
                $change = self::change($live[$class][$id] ?? null, $draft[$class][$id] ?? null, $before[$class][$id] ?? null);

                if ($change !== null) {
                    $changes[$class][$id] = $change;
                }
            }
        }

        return $changes;
    }

    /**
     * Whether somebody changed on the live page what this change replaces.
     *
     * @param  Change  $change
     * @param  Row|null  $live
     */
    public static function isOvertaken(array $change, ?array $live): bool
    {
        if ($change['was'] === null || $live === null) {
            return ($change['was'] === null) !== ($live === null);
        }

        foreach (array_diff_key($change['was'], array_flip(self::FOLLOWS)) as $column => $was) {
            $isReached = $change['now'] !== null && $live[$column] === ($change['now'][$column] ?? null);

            if (($live[$column] ?? null) !== $was && ! $isReached) {
                return true;
            }
        }

        return false;
    }

    /**
     * Puts the changes in the tables as they are, without any event. Only for a transaction that is undone.
     *
     * @param  Changes  $changes
     */
    public static function apply(array $changes): void
    {
        foreach ($changes as $class => $rows) {
            $table = (new $class)->getTable();
            $live = self::rows(new $class, static fn (Builder $query): Builder => $query->whereIn('id', array_keys($rows)));
            $changed = array_filter($rows, static fn (array $change, int $id): bool => $change['was'] === null || isset($live[$id]), ARRAY_FILTER_USE_BOTH);

            if ($class === WidgetAsset::class) {
                self::put($changed, $live);

                continue;
            }

            foreach ($changed as $id => $change) {
                match (true) {
                    $change['now'] === null => DB::table($table)->where('id', $id)->delete(),
                    $change['was'] === null => DB::table($table)->insert($change['now']),
                    default => DB::table($table)->where('id', $id)->update($change['now']),
                };
            }
        }
    }

    /**
     * Two items can have changed places, which no order of updates gets past the unique index. So all of them are taken out,
     * and then put where they belong.
     *
     * @param  array<int, Change>  $changes
     * @param  array<int, Row>  $live  the rows these start from; one that is gone stays gone
     */
    public static function put(array $changes, array $live): void
    {
        $table = (new WidgetAsset)->getTable();
        DB::table($table)->whereIn('id', array_keys($changes))->delete();

        foreach ($changes as $id => $change) {
            if ($change['now'] !== null && ($change['was'] === null || isset($live[$id]))) {
                $row = [...($live[$id] ?? []), ...$change['now']];

                // The draft's item takes the place of one that somebody put there since. Publishing has asked about that.
                $other = self::inTheWay($row, []);

                if ($other !== null) {
                    DB::table($table)->where('id', $other['id'])->delete();
                }

                DB::table($table)->insert($row);
            }
        }
    }

    /**
     * The same item, put in the same place on the live page by somebody else. The unique index takes it once.
     *
     * @param  Row  $row
     * @param  list<int>  $drafted  the items the draft changes itself
     * @return Row|null
     */
    public static function inTheWay(array $row, array $drafted): ?array
    {
        $place = self::placeOf($row);

        return $place === null ? null : array_values(self::rows(new WidgetAsset, static fn (Builder $rows): Builder => $rows->where($place)->whereNotIn('id', $drafted)))[0] ?? null;
    }

    /**
     * @param  Row  $row
     * @return Row|null the columns of the unique index, which does not compare rows without a page or an area
     */
    private static function placeOf(array $row): ?array
    {
        if (($row['pageable_id'] ?? null) === null || ($row['container'] ?? null) === null) {
            return null;
        }

        $place = [];

        foreach (['pageable_type', 'pageable_id', 'widget_id', 'container', 'occurrence', 'asset_type', 'asset_id', 'workspace_id'] as $column) {
            $place[$column] = $row[$column] ?? null;
        }

        return $place;
    }

    /**
     * The items somebody put on the live page where the draft had the same one already. The editor showed the draft's, so
     * nobody took these out: publishing asks about them.
     *
     * @param  array<int, Row>  $live
     * @param  array<int, Change>  $before
     * @return list<int>
     */
    private static function putThereSince(array $live, array $before): array
    {
        $places = [];

        foreach ($before as $id => $change) {
            $place = $change['now'] === null ? null : self::placeOf([...($live[$id] ?? $change['was'] ?? []), ...$change['now']]);

            if ($place !== null) {
                $places[] = $place;
            }
        }

        $others = array_filter(array_diff_key($live, $before), static fn (array $row): bool => in_array(self::placeOf($row), $places, false));

        return array_keys($others);
    }

    /**
     * @param  Row|null  $live
     * @param  Row|null  $draft
     * @param  Change|null  $before
     * @return Change|null
     */
    private static function change(?array $live, ?array $draft, ?array $before): ?array
    {
        if ($live === null) {
            // The live row this changed is gone. The words stay in the draft, and whoever publishes is told.
            return $draft === null ? ($before !== null && $before['was'] !== null ? $before : null) : ['was' => null, 'now' => $draft];
        }

        if ($draft === null) {
            return ['was' => $before !== null && $before['now'] === null ? $before['was'] : $live, 'now' => null];
        }

        $was = [];
        $now = [];

        foreach ($draft as $column => $value) {
            $isKnown = array_key_exists($column, $before['was'] ?? []);
            $start = $isKnown ? $before['was'][$column] ?? null : $live[$column] ?? null;

            // Put back to what it was, so there is nothing to publish, whatever the live page has now.
            if (($live[$column] ?? null) !== $value && $start !== $value) {
                $was[$column] = $start;
                $now[$column] = $value;
            }
        }

        return array_diff_key($now, array_flip(self::FOLLOWS)) === [] ? null : ['was' => $was, 'now' => $now];
    }

    /**
     * @param  array<int, Row>  $placements
     * @return array<class-string<Model>, array<int, Row>>
     */
    private static function items(array $placements): array
    {
        $ids = [];

        foreach ($placements as $placement) {
            $type = is_string($placement['asset_type'] ?? null) ? $placement['asset_type'] : '';
            $class = Relation::getMorphedModel($type) ?? $type;

            // A linked page keeps its words in its own form.
            if (is_a($class, Model::class, true) && ! is_a($class, Pageable::class, true) && is_numeric($placement['asset_id'] ?? null)) {
                $ids[$class][] = (int) $placement['asset_id'];
            }
        }

        $items = [Section::class => []];

        foreach ($ids as $class => $found) {
            $items[$class] = self::rows(new $class, static fn (Builder $rows): Builder => $rows->whereIn('id', array_values(array_unique($found))));
        }

        return $items;
    }

    /** @return list<int> */
    private static function presetsIn(?string $containers): array
    {
        $areas = json_decode($containers ?? '', true);
        $ids = [];

        foreach (is_array($areas) ? $areas : [] as $area) {
            $id = data_get($area, 'meta.preset.preset_id');

            if (is_numeric($id)) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * @param  Rows  $owners
     * @return callable(Builder): Builder
     */
    private static function ownedBy(array $owners, string $typeColumn, string $idColumn): callable
    {
        return static fn (Builder $rows): Builder => $rows->where(static function (Builder $any) use ($owners, $typeColumn, $idColumn): void {
            $any->whereRaw('1 = 0');

            foreach (array_filter($owners) as $class => $named) {
                $any->orWhere(static fn (Builder $own): Builder => $own
                    ->whereIn($typeColumn, array_values(array_unique([self::typeOf($class), $class])))
                    ->whereIn($idColumn, array_keys($named)));
            }
        });
    }

    /**
     * @param  callable(Builder): Builder  $which
     * @return array<int, Row>
     */
    private static function rows(Model $model, callable $which, bool $lock = false): array
    {
        $rows = [];

        foreach ($which(DB::table($model->getTable())->orderBy('id'))->when($lock, static fn (Builder $query): Builder => $query->lockForUpdate())->get() as $row) {
            /** @var stdClass $row */
            /** @var Row $columns */
            $columns = (array) $row;
            $rows[is_numeric($columns['id']) ? (int) $columns['id'] : 0] = $columns;
        }

        return $rows;
    }
}
