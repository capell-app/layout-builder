<?php

declare(strict_types=1);

use Capell\Hero\Data\HeroBackgroundData;
use Illuminate\Support\Facades\Blade;

it('draws the hero background on the dark surface in dark mode', function (): void {
    $css = (string) file_get_contents(dirname(__DIR__, 4) . '/resources/modules/hero/css/hero.css');
    $html = Blade::render(
        '<x-capell-hero::hero.background :background="$background" instance-key="dark-test" />',
        ['background' => HeroBackgroundData::defaults()],
    );

    preg_match('/\.dark\s+\.hero-item:has\(\.hero-background\).*?\n}/s', $css, $dark);
    preg_match('/^\.hero-background__base\s*\{.*?\n}/ms', $css, $base);

    expect($dark[0] ?? '')->toContain('--hero-surface-color: color-mix(', '--tw-prose-headings:', '--tw-prose-body:')
        ->and($dark[0] ?? '')->toContain('opacity: min(var(--hero-overlay-opacity, 0.2), 0.2)', 'opacity: 0.4;')
        ->and($base[0] ?? '')->toContain('var(--hero-surface-color,')
        ->and($html)->toMatch('/<rect[^>]+fill="var\(--hero-surface-color,/');
});

it('renders decorative hero paths with safe presentation defaults', function (): void {
    $background = HeroBackgroundData::defaults();

    $html = Blade::render(
        '<x-capell-hero::hero.background :background="$background" instance-key="test" />',
        ['background' => $background],
    );

    expect(substr_count($html, 'class="hero-background__ribbons"'))->toBe(2)
        ->and($html)->not->toMatch('/class="hero-background__(ribbons|grid|contours)"(?![^>]*fill="none")/');
});
