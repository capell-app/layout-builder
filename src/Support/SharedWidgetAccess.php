<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\Admin\Support\SiteScope;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Models\Widget;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * A widget and its shared assets are one row set for the whole installation, rendered by every layout that
 * names the widget's key. Access to one layout is therefore not enough to change them, and neither is a page of one's own
 * while published pages show the widget too (see {@see LayoutReviewGuard}).
 */
final class SharedWidgetAccess
{
    public static function canChange(?Authenticatable $actor, Widget $widget): bool
    {
        return self::reachesOnlyOwnSites($actor, $widget) && ! LayoutReviewGuard::widgetRequiresReview($actor, $widget);
    }

    /** Whether every site that shows the widget is one this person works on. */
    public static function reachesOnlyOwnSites(?Authenticatable $actor, Widget $widget): bool
    {
        if (! $actor instanceof Authenticatable) {
            return false;
        }

        if (SiteScope::isGlobalActor($actor)) {
            return true;
        }

        $siteIds = Layout::query()->withoutGlobalScopes()->distinct()->pluck('site_id');

        foreach ($siteIds as $siteId) {
            $site = is_numeric($siteId) ? Site::query()->withoutGlobalScopes()->find((int) $siteId) : null;

            if ($site instanceof Site && SiteScope::actorCanUseSite($actor, $site)) {
                continue;
            }

            // A layout with no site renders for every site, so it counts as someone else's.
            $layouts = Layout::query()->withoutGlobalScopes();
            $layouts = $siteId === null ? $layouts->whereNull('site_id') : $layouts->where('site_id', $siteId);

            $usage = Widget::query()->withoutGlobalScopes()->whereKey($widget->getKey())->withLayoutsCount($layouts)->first();
            $count = $usage?->getAttribute('layouts_count');

            if (is_numeric($count) && (int) $count > 0) {
                return false;
            }
        }

        return true;
    }
}
