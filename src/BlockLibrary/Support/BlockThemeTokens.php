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
        . '}'
        // The typography styles bring a dark grey of their own, which cannot be read on a dark page.
        . '.section .prose{color:var(--capell-block-ink);--tw-prose-body:var(--capell-block-ink);--tw-prose-headings:var(--capell-block-ink);'
        . '--tw-prose-lead:var(--capell-block-ink);--tw-prose-links:var(--capell-block-ink);--tw-prose-bold:var(--capell-block-ink);'
        . '--tw-prose-counters:var(--capell-block-ink-muted);--tw-prose-bullets:var(--capell-block-ink-muted);--tw-prose-quotes:var(--capell-block-ink);'
        . '--tw-prose-captions:var(--capell-block-ink-muted);--tw-prose-code:var(--capell-block-ink)}'
        // A content block with its picture: above or below the words, and beside them from a medium width on.
        . '.capell-block{display:grid;grid-template-columns:minmax(0,1fr);gap:1.5rem;align-items:start;margin-bottom:1.5rem}'
        . '.capell-block img{display:block;max-width:100%;height:auto;margin:0;border-radius:var(--capell-block-radius,0.625rem)}'
        // "Full width" in the editor, for a picture that is smaller than the column too.
        . '.capell-block-top img,.capell-block-bottom img{width:100%}'
        . '.capell-block-words>:first-child{margin-top:0}.capell-block-words>:last-child{margin-bottom:0}'
        . '@media(min-width:48rem){.capell-block-left{grid-template-columns:minmax(0,1fr) minmax(0,2fr)}.capell-block-right{grid-template-columns:minmax(0,2fr) minmax(0,1fr)}'
        . '.capell-block-left>div,.capell-block-right>div{grid-row:1}.capell-block-left>.capell-block-pictures,.capell-block-right>.capell-block-words{grid-column:1}'
        . '.capell-block-left>.capell-block-words,.capell-block-right>.capell-block-pictures{grid-column:2}'
        . '.capell-block-left img,.capell-block-right img{width:100%}}'
        // Sections start where the page's header and title do: on the theme's column and gutter where it names them,
        // and otherwise on the steps the default theme takes.
        . '.capell-sections{box-sizing:border-box;width:100%;margin-inline:auto;max-width:var(--site-column,none);color:var(--capell-block-ink);'
        . 'padding:calc(1.5rem*var(--capell-block-density,1)) var(--site-gutter,6%)}'
        . '@media(min-width:80rem){.capell-sections{max-width:var(--site-column,80rem);padding-inline:var(--site-gutter,2rem)}}'
        . '@media(min-width:96rem){.capell-sections{max-width:var(--site-column,96rem)}}';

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
