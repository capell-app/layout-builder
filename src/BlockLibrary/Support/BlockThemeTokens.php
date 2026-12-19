<?php

declare(strict_types=1);

namespace Capell\BlockLibrary\Support;

use Capell\Core\Contracts\Security\ProvidesCspHashSources;
use Capell\Core\Support\Security\CspHashSource;
use Override;

/**
 * The one place that maps a theme's public tokens onto the names blocks read.
 *
 * Every block view reads `--capell-block-*` and carries the same neutral
 * fallback inline, so a block still renders if this style is missing. The right
 * side is the public theme contract: `--capell-density` is a unitless multiplier,
 * `--capell-radius` a length, `--capell-measure` a width in characters and
 * `--capell-shadow` a box-shadow value; themes and presets set all fourteen. Renaming
 * a theme token means changing only the right-hand side of a line below. The
 * body is static so its CSP hash stays valid in cached full-page HTML.
 */
final class BlockThemeTokens implements ProvidesCspHashSources
{
    public const string CSS = ':root{'
        . '--capell-block-surface:var(--capell-surface,light-dark(#fff,#1c1917));'
        . '--capell-block-surface-muted:var(--capell-surface-muted,light-dark(#f5f5f4,#292524));'
        . '--capell-block-line:var(--capell-line,light-dark(#e7e5e4,#44403c));'
        . '--capell-block-ink:var(--capell-ink,light-dark(#1c1917,#fafaf9));'
        . '--capell-block-ink-muted:var(--capell-ink-muted,light-dark(#57534e,#a8a29e));'
        . '--capell-block-accent:var(--capell-accent,light-dark(#1c1917,#fafaf9));'
        . '--capell-block-accent-ink:var(--capell-accent-ink,light-dark(#fff,#1c1917));'
        . '--capell-block-radius:var(--capell-radius,0.625rem);'
        . '--capell-block-font-display:var(--capell-font-display,inherit);'
        . '--capell-block-density:var(--capell-density,1);'
        . '--capell-block-font-body:var(--capell-font-body,inherit);'
        . '--capell-block-measure:var(--capell-measure,68ch);'
        . '--capell-block-shadow:var(--capell-shadow,0 10px 15px -3px rgb(0 0 0/10%));'
        . '--capell-block-heading-tracking:var(--capell-heading-tracking,normal);'
        . '}';

    #[Override]
    public function scriptHashSources(): array
    {
        return [];
    }

    #[Override]
    public function styleHashSources(): array
    {
        return [CspHashSource::forContent(self::CSS)];
    }
}
