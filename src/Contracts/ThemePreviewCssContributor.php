<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Contracts;

use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;

/**
 * For a theme that writes CSS of its own from the colours of the Theme panel. The canvas gets it while somebody chooses
 * a colour, so the page there looks as it will after the save.
 */
interface ThemePreviewCssContributor
{
    public const string TAG = 'capell.layout_builder.theme_preview_css_contributor';

    /**
     * @param  array<string, string>  $values  what would be stored for this theme, the unsaved values included
     * @return string CSS rules, or nothing for a theme that is not yours
     */
    public function themePreviewCss(Theme $theme, ?Site $site, array $values): string;
}
