<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\ContentRights;

use Capell\Admin\Support\SiteScope;
use Capell\ContentSections\Models\Section;
use Capell\ContentSections\Support\SectionSiteScope;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\SharedWidgetAccess;
use Capell\LayoutBuilder\Support\WidgetItemAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;

/**
 * Who may change the words, pictures and links of what a page shows, without the right to arrange its layout. It takes the
 * right to edit content, on the page and on its layout. {@see WidgetContentFields} says what counts as content, and
 * {@see SharedWidgetAccess} who may change the rest.
 */
final class WidgetContentAccess
{
    public static function allows(?Authenticatable $actor, ?Model $page, ?Layout $layout): bool
    {
        return $actor instanceof Authenticatable
            && $page instanceof Model
            && $layout instanceof Layout
            && self::allowsOn($actor, $page)
            && self::allowsOn($actor, $layout);
    }

    /**
     * Whether only sites of this person show the widget. A layout that belongs to no site counts for the sites whose pages
     * use it: somebody with one site may change the words there until a page of another site has that layout too.
     */
    public static function reachesOnlyOwnSites(?Authenticatable $actor, Widget $widget): bool
    {
        if (! $actor instanceof Authenticatable) {
            return false;
        }

        if (SharedWidgetAccess::reachesOnlyOwnSites($actor, $widget)) {
            return true;
        }

        $ownSiteIds = Site::query()->withoutGlobalScopes()->get()
            ->filter(static fn (Site $site): bool => SiteScope::actorCanUseSite($actor, $site))
            ->modelKeys();

        $id = $widget->getKey();

        return $widget->exists && is_numeric($id) && self::shownElsewhere([(int) $id], $ownSiteIds) === [];
    }

    /**
     * Which of these widgets another site shows than these sites.
     *
     * @param  list<int>  $widgetIds
     * @param  array<array-key, mixed>  $ownSiteIds
     * @return list<int>
     */
    public static function shownElsewhere(array $widgetIds, array $ownSiteIds): array
    {
        $shown = Widget::query()->withoutGlobalScopes()->whereKey($widgetIds)
            ->select(['id', 'key'])
            ->withLayoutsCount(self::layoutsOfOthers($ownSiteIds))
            ->get()
            ->filter(static fn (Widget $widget): bool => is_numeric($count = $widget->getAttribute('layouts_count')) && (int) $count > 0);

        return array_values($shown->map(static fn (Widget $widget): int => $widget->id)->all());
    }

    /**
     * Whether a section is of this person's site. One without a site is drawn wherever a section or a page names it, so each
     * of those has to be of their site too. The rows of widgets that show it are asked about where it is changed.
     */
    public static function allowsSection(Authenticatable $actor, Section $section): bool
    {
        if (! SectionSiteScope::actorCanUseSection($actor, $section)) {
            return false;
        }

        if (filled($section->site_id) || SiteScope::isGlobalActor($actor)) {
            return true;
        }

        $key = $section->getKey();
        $key = is_numeric($key) ? (int) $key : 0;

        $holders = Section::query()->withoutGlobalScopes()
            ->where(static fn (Builder $sections): Builder => $sections->whereJsonContains('meta->related', $key)->orWhereJsonContains('meta->related', (string) $key))
            ->get()->all();

        $attached = AssetAttachment::query()->withoutGlobalScopes()
            ->whereIn('asset_type', WidgetItemAccess::typeNames($section))->where('asset_id', (string) $key)
            ->get(['related_type', 'related_id']);

        foreach ($attached as $row) {
            $class = Relation::getMorphedModel($row->related_type) ?? $row->related_type;
            $holders[] = is_a($class, Model::class, true) ? $class::query()->withoutGlobalScopes()->find($row->related_id) : null;
        }

        foreach (array_filter($holders) as $holder) {
            $siteId = $holder->getAttributes()['site_id'] ?? null;

            if (blank($siteId) || ! SectionSiteScope::actorCanUseSiteId($actor, is_numeric($siteId) ? (int) $siteId : null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<array-key, mixed>  $ownSiteIds
     * @return Builder<Layout>
     */
    private static function layoutsOfOthers(array $ownSiteIds): Builder
    {
        return Layout::query()->withoutGlobalScopes()->where(static function (Builder $layouts) use ($ownSiteIds): void {
            $layouts->where(static fn (Builder $ofASite): Builder => $ofASite->whereNotNull('site_id')->whereNotIn('site_id', $ownSiteIds));

            foreach (array_unique(CapellCore::getPageVariationModels()) as $class) {
                if (! is_a($class, Model::class, true)) {
                    continue;
                }

                // A page in the bin counts as well: it can come back.
                $pages = $class::query()->withoutGlobalScopes();
                $layouts->orWhereExists($pages
                    ->whereColumn($pages->qualifyColumn('layout_id'), $layouts->qualifyColumn('id'))
                    ->where(static fn (Builder $pages): Builder => $pages->whereNull($pages->qualifyColumn('site_id'))->orWhereNotIn($pages->qualifyColumn('site_id'), $ownSiteIds))
                    ->toBase());
            }
        });
    }

    private static function allowsOn(Authenticatable $actor, Model $record): bool
    {
        $policy = Gate::getPolicyFor($record);

        return ! is_object($policy) || Gate::forUser($actor)->allows(method_exists($policy, 'editContent') ? 'editContent' : 'update', $record);
    }
}
