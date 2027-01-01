<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\ContentRights;

use Capell\ContentSections\Models\Section;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\WidgetItemAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;

/**
 * Which sections a page of another site shows: on the page itself, through a widget that shows the section on every page,
 * attached to a record, or inside another section that lists it. What lies in the bin counts as well: it can come back.
 */
final class SectionsOnOtherSites
{
    /**
     * @param  list<int>  $ids
     * @param  list<int>  $ownSiteIds
     * @return list<int>
     */
    public static function among(array $ids, array $ownSiteIds): array
    {
        $lists = self::sectionsThatListOthers();
        $shownIn = [];
        $elsewhere = [];
        $seen = [];
        $next = $ids;

        // A draft of a section is a row of its own that no page names. Publishing it changes the pages of the live one.
        foreach (self::liveSectionsOf($ids) as $draftId => $live) {
            $shownIn[$live['id']][] = $draftId;

            if ($live['site_id'] === null) {
                $next[] = $live['id'];
            } elseif (! in_array($live['site_id'], $ownSiteIds, true)) {
                $elsewhere[$live['id']] = true;
            }
        }

        for ($next = array_values(array_unique($next)); $next !== [];) {
            $seen += array_fill_keys($next, true);
            [$attached, $holders] = self::attached($next, $ownSiteIds);
            $elsewhere += array_fill_keys([...self::placed(self::rowsOf($next), 'asset_id', $ownSiteIds), ...$attached], true);

            foreach ($lists as $holder) {
                foreach (array_intersect($holder['lists'], $next) as $id) {
                    $holders[] = ['id' => $holder['id'], 'site_id' => $holder['site_id'], 'holds' => $id];
                }
            }

            $next = [];

            foreach ($holders as ['id' => $holderId, 'site_id' => $siteId, 'holds' => $id]) {
                if ($siteId !== null) {
                    $elsewhere += in_array($siteId, $ownSiteIds, true) ? [] : [$id => true];
                } else {
                    // A section without a site is where the sections and pages are that show it.
                    $shownIn[$holderId][] = $id;
                    $next = isset($seen[$holderId]) ? $next : [...$next, $holderId];
                }
            }

            $next = array_values(array_unique($next));
        }

        for ($queue = array_keys($elsewhere); $queue !== [];) {
            foreach ($shownIn[array_pop($queue)] ?? [] as $id) {
                if (! isset($elsewhere[$id])) {
                    $elsewhere[$id] = true;
                    $queue[] = $id;
                }
            }
        }

        return array_values(array_intersect($ids, array_keys($elsewhere)));
    }

    /**
     * Which of these sections have one beneath them, any number of steps down, that belongs to another site or is shown there.
     *
     * @param  list<int>  $ids
     * @param  list<int>  $ownSiteIds
     * @return list<int>
     */
    public static function aboveThoseOfOthers(array $ids, array $ownSiteIds): array
    {
        $parentOf = [];
        $ofOthers = [];
        $withoutSite = [];

        for ($parents = $ids; $parents !== [];) {
            $beneath = [];

            foreach (Section::query()->withoutGlobalScopes()->whereIn('parent_id', $parents)->toBase()->get(['id', 'parent_id', 'site_id']) as $section) {
                $id = (int) $section->id;

                // A section that leads back to itself is followed once.
                if (isset($parentOf[$id])) {
                    continue;
                }

                $parentOf[$id] = (int) $section->parent_id;
                $beneath[] = $id;

                if (! is_numeric($section->site_id)) {
                    $withoutSite[] = $id;
                } elseif (! in_array((int) $section->site_id, $ownSiteIds, true)) {
                    $ofOthers[] = $id;
                }
            }

            $parents = $beneath;
        }

        $above = [];

        foreach ([...$ofOthers, ...($withoutSite === [] ? [] : self::among($withoutSite, $ownSiteIds))] as $id) {
            for ($parent = $parentOf[$id] ?? null; $parent !== null && ! isset($above[$parent]); $parent = $parentOf[$parent] ?? null) {
                $above[$parent] = true;
            }
        }

        return array_values(array_intersect($ids, array_keys($above)));
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array{id: int, site_id: int|null}> the live section of each draft among these, by the id of the draft
     */
    private static function liveSectionsOf(array $ids): array
    {
        $drafts = Section::query()->withoutGlobalScopes()->whereKey($ids)->where('workspace_id', '>', 0)->whereNotNull('uuid')->pluck('uuid', 'id');

        if ($drafts->isEmpty()) {
            return [];
        }

        $live = Section::query()->withoutGlobalScopes()->where('workspace_id', 0)->whereIn('uuid', $drafts->all())->toBase()->get(['id', 'uuid', 'site_id'])->keyBy('uuid');
        $found = [];

        foreach ($drafts as $draftId => $uuid) {
            $section = is_string($uuid) ? $live->get($uuid) : null;

            if ($section !== null) {
                $found[(int) $draftId] = ['id' => (int) $section->id, 'site_id' => is_numeric($section->site_id) ? (int) $section->site_id : null];
            }
        }

        return $found;
    }

    /**
     * @param  list<int>  $ids
     * @return Builder<WidgetAsset>
     */
    private static function rowsOf(array $ids): Builder
    {
        // The column holds the keys of any model as text, and only text finds them through its index.
        return WidgetAsset::query()->withoutGlobalScopes()
            ->whereIn('asset_type', WidgetItemAccess::typeNames(new Section))
            ->whereIn('asset_id', array_map(strval(...), $ids));
    }

    /**
     * What these rows show on another site, by a column of theirs.
     *
     * @param  Builder<WidgetAsset>  $rows
     * @param  list<int>  $ownSiteIds
     * @return list<int>
     */
    private static function placed(Builder $rows, string $column, array $ownSiteIds): array
    {
        $found = new Collection;

        foreach ((clone $rows)->whereNotNull(['pageable_type', 'pageable_id'])->distinct()->pluck('pageable_type') as $type) {
            $pages = self::ofOtherSites($type, $ownSiteIds);

            if ($pages instanceof Builder) {
                $found = $found->merge((clone $rows)->where('pageable_type', $type)
                    ->whereExists($pages->whereColumn($pages->qualifyColumn($pages->getModel()->getKeyName()), (new WidgetAsset)->qualifyColumn('pageable_id'))->toBase())
                    ->distinct()->pluck($column));
            }
        }

        $shared = (clone $rows)->whereNull('pageable_id')->distinct()->get([$column, 'widget_id']);
        $widgetIds = $shared->isEmpty() ? [] : WidgetContentAccess::shownElsewhere(self::numbers($shared->pluck('widget_id')), $ownSiteIds);

        return self::numbers($found->merge($shared->whereIn('widget_id', $widgetIds)->pluck($column)));
    }

    /**
     * Sections attached to a record of another site, and the sections that others of them are attached to.
     *
     * @param  list<int>  $ids
     * @param  list<int>  $ownSiteIds
     * @return array{list<int>, list<array{id: int, site_id: int|null, holds: int}>}
     */
    private static function attached(array $ids, array $ownSiteIds): array
    {
        $elsewhere = [];
        $holders = [];
        $attachments = AssetAttachment::query()->withoutGlobalScopes()
            ->whereIn('asset_type', WidgetItemAccess::typeNames(new Section))
            ->whereIn('asset_id', array_map(strval(...), $ids))
            ->get(['asset_id', 'related_type', 'related_id']);

        foreach ($attachments->groupBy('related_type') as $type => $rows) {
            $class = self::modelClass($type);
            $holderIds = self::numbers($rows->pluck('related_id'));

            if ($class !== null && is_a($class, Section::class, true)) {
                $siteIds = Section::query()->withoutGlobalScopes()->whereKey($holderIds)->pluck('site_id', 'id');

                foreach ($rows as $row) {
                    if ($siteIds->has((int) $row->related_id)) {
                        $siteId = $siteIds->get((int) $row->related_id);
                        $holders[] = ['id' => (int) $row->related_id, 'site_id' => is_numeric($siteId) ? (int) $siteId : null, 'holds' => (int) $row->asset_id];
                    }
                }

                continue;
            }

            $others = $class !== null && is_a($class, WidgetAsset::class, true)
                ? self::placed(WidgetAsset::query()->withoutGlobalScopes()->whereKey($holderIds), 'id', $ownSiteIds)
                : self::numbers(self::ofOtherSites($type, $ownSiteIds)?->whereKey($holderIds)->pluck('id') ?? new Collection);

            $elsewhere = [...$elsewhere, ...self::numbers($rows->filter(static fn (AssetAttachment $row): bool => in_array((int) $row->related_id, $others, true))->pluck('asset_id'))];
        }

        return [$elsewhere, $holders];
    }

    /**
     * Every section with Related contents. The form stores the ids as numbers or as words. They stand inside a JSON column,
     * which no index reaches, so the table is read once for a whole list and not once for each of its rows.
     *
     * @return list<array{id: int, site_id: int|null, lists: list<int>}>
     */
    private static function sectionsThatListOthers(): array
    {
        $lists = [];

        foreach (Section::query()->withoutGlobalScopes()->whereNotNull('meta->related')->toBase()->get(['id', 'site_id', 'meta->related as related']) as $section) {
            $related = is_string($section->related) ? json_decode($section->related, true) : null;
            $related = self::numbers(new Collection(is_array($related) ? $related : []));

            if ($related !== []) {
                $lists[] = ['id' => (int) $section->id, 'site_id' => is_numeric($section->site_id) ? (int) $section->site_id : null, 'lists' => $related];
            }
        }

        return $lists;
    }

    /**
     * The records of this kind that belong to another site, or to none. Null for a kind that knows no site.
     *
     * @param  list<int>  $ownSiteIds
     * @return Builder<Model>|null
     */
    private static function ofOtherSites(mixed $type, array $ownSiteIds): ?Builder
    {
        $class = self::modelClass($type);

        if ($class === null || ! resolve(RuntimeSchemaState::class)->hasColumn((new $class)->getTable(), 'site_id')) {
            return null;
        }

        return $class::query()->withoutGlobalScopes()->where(static fn (Builder $records): Builder => $records
            ->whereNull($records->qualifyColumn('site_id'))
            ->orWhereNotIn($records->qualifyColumn('site_id'), $ownSiteIds));
    }

    /** @return class-string<Model>|null */
    private static function modelClass(mixed $type): ?string
    {
        $class = is_string($type) ? (Relation::getMorphedModel($type) ?? $type) : null;

        return $class !== null && is_a($class, Model::class, true) ? $class : null;
    }

    /**
     * @param  Collection<array-key, mixed>  $ids
     * @return list<int>
     */
    private static function numbers(Collection $ids): array
    {
        return array_values($ids->filter(static fn (mixed $id): bool => is_numeric($id))->map(static fn (mixed $id): int => (int) $id)->unique()->all());
    }
}
