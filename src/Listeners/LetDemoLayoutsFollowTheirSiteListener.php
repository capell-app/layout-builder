<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Listeners;

use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Support\Creator\DemoLayout;

/**
 * When a site changes theme, the pages of its demo change with it. The demo wrote the theme on their layouts, and a
 * layout's theme goes before the site's. A theme that somebody chose for a layout stays.
 */
final class LetDemoLayoutsFollowTheirSiteListener
{
    public function handleSiteSaved(Site $site): void
    {
        if (! $site->wasChanged('theme_id')) {
            return;
        }

        // One by one, so that everything that watches a layout hears of it.
        Layout::query()
            ->where('site_id', $site->getKey())
            ->whereNotNull('theme_id')
            ->with('theme')
            ->get()
            ->filter(DemoLayout::hasThemeOfDemo(...))
            ->each(static function (Layout $layout): void {
                DemoLayout::followSite($layout);
                $layout->save();
            });
    }
}
