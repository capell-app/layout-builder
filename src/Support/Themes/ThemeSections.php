<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Themes;

use Capell\Core\Enums\RenderableTypeEnum;
use Capell\Core\Support\Renderables\RenderableRegistry;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;

/**
 * Knows which theme a section was made for.
 *
 * A theme draws its own sections with its own views (`capell-theme-<theme key>::…`) or names them
 * `capell.widget.<theme key>.…`. Such a section stays on its page when the site gets another theme, whose stylesheet
 * knows nothing about it, so the page asks here and lets Foundation draw it.
 */
final readonly class ThemeSections
{
    private const string FOUNDATION = 'default';

    public function __construct(
        private ThemeRegistry $themes,
        private RenderableRegistry $renderables,
    ) {}

    /** The key of the theme the section was made for, or null for a section that every theme draws. */
    public function madeFor(?string $component): ?string
    {
        if ($component === null) {
            return null;
        }

        $view = (string) ($this->renderables->allForType(RenderableTypeEnum::LayoutWidget)[$component]->blade ?? '');

        foreach (['/\A(?:[a-z0-9-]+-)?theme-([a-z0-9-]+)::/' => $view, '/\Acapell\.widget\.([a-z0-9-]+)\./' => $component] as $pattern => $name) {
            if (preg_match($pattern, $name, $found) === 1 && $found[1] !== self::FOUNDATION && $this->themes->has($found[1])) {
                return $found[1];
            }
        }

        return null;
    }

    public function isFromAnotherTheme(?string $component, ?string $themeKey): bool
    {
        $madeFor = $this->madeFor($component);

        return $madeFor !== null && $themeKey !== null && ! in_array($madeFor, $this->withParents($themeKey), true);
    }

    /**
     * A theme built on another one brings its parent's sections with it.
     *
     * @return list<string>
     */
    private function withParents(string $themeKey): array
    {
        $keys = [];

        while (! in_array($themeKey, $keys, true)) {
            $keys[] = $themeKey;
            $themeKey = $this->themes->has($themeKey) ? $this->themes->definition($themeKey)->extends ?? $themeKey : $themeKey;
        }

        return $keys;
    }
}
