<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Creator;

use Capell\Core\Models\Layout;

/**
 * A layout that a theme's demo made.
 *
 * The demo used to write the site's theme on it, so its page kept that theme when the site changed to another one. A
 * demo layout follows its site. A theme that somebody chose for it stays.
 */
final class DemoLayout
{
    /** Stands in the layout's demo data once it follows its site. A theme on it from then on is somebody's choice. */
    private const string FOLLOWS_SITE = 'follows_site';

    /**
     * What the demo wrote, for the fingerprint that tells an untouched layout from a changed one.
     *
     * @return array<string, mixed>
     */
    public static function content(Layout $layout): array
    {
        return [
            ...$layout->only(['name', 'site_id', 'theme_id', 'group', 'meta', 'containers']),
            // The order of the areas is somebody's choice too; the fingerprint sorts the keys of what it is given.
            'areas' => array_keys($layout->containers ?? []),
        ];
    }

    /** Whether the theme on this layout was written by the demo, not chosen by a person. */
    public static function hasThemeOfDemo(Layout $layout): bool
    {
        $meta = $layout->meta ?? [];
        $demo = $meta['theme_demo'] ?? null;

        if ($layout->theme_id === null
            || ! is_array($demo)
            || ($demo[self::FOLLOWS_SITE] ?? false) === true) {
            return false;
        }

        // On a layout somebody changed, only the demo's own theme can be the demo's.
        return DemoFingerprint::matches($layout, self::content($layout)) || $layout->theme?->key === ($demo['theme_key'] ?? null);
    }

    /** Takes the demo's theme off the layout without saving it. A layout nobody changed still counts as unchanged. */
    public static function followSite(Layout $layout): void
    {
        $isUntouched = DemoFingerprint::matches($layout, self::content($layout));
        $meta = $layout->meta ?? [];
        $demo = is_array($meta['theme_demo'] ?? null) ? $meta['theme_demo'] : [];
        $layout->forceFill(['theme_id' => null, 'meta' => [...$meta, 'theme_demo' => [...$demo, self::FOLLOWS_SITE => true]]]);

        if ($isUntouched) {
            DemoFingerprint::mark($layout, self::content($layout));
        }
    }
}
