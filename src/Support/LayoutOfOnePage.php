<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Layout;
use Illuminate\Database\Eloquent\Model;

/**
 * Giving a page another layout, or a copy of its own, leaves the layout it has as it is. So it takes the right to arrange
 * layouts on the site of that page, and not on each site that uses the shared one.
 */
final class LayoutOfOnePage
{
    /** The layout to ask the policy about: a shared one as if it were of the page's own site. */
    public static function asItsOwn(Layout $layout, Model|Pageable|null $page): Layout
    {
        $siteId = $page instanceof Model ? $page->getAttributes()['site_id'] ?? null : null;

        return $siteId === null || $layout->site_id !== null ? $layout : $layout->replicateQuietly()->forceFill(['site_id' => $siteId]);
    }
}
