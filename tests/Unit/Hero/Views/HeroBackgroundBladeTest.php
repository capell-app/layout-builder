<?php

declare(strict_types=1);

use Capell\Hero\Data\HeroBackgroundData;
use Illuminate\Support\Facades\Blade;

function drawHeroBackground(string $style = 'mesh', string $accent = '#315f8f'): string
{
    $defaults = HeroBackgroundData::defaults();

    return Blade::render('<x-capell-hero::hero.background :background="$background" />', [
        'background' => new HeroBackgroundData(true, $defaults->backgroundColor, $style, $defaults->overlayOpacity, $accent, $defaults->accentColorAlt),
    ]);
}

it('turns the drawn background dark in dark mode', function (): void {
    $css = (string) file_get_contents(dirname(__DIR__, 4) . '/resources/modules/hero/css/hero.css');

    preg_match('/\.dark\s+\.hero-item:has\(\.hero-background\).*?\n}/s', $css, $dark);

    expect($dark[0] ?? '')->toContain('--hero-surface-color: color-mix(', '--tw-prose-headings:', '--tw-prose-body:');
});

it('draws no line or shape behind the words of the soft mesh', function (): void {
    expect(drawHeroBackground())->toContain('hero-background--mesh')->not->toContain('<svg')->not->toContain('<path');
});

it('still draws the pattern an owner chose, and only that one', function (string $style): void {
    $html = drawHeroBackground($style);

    expect($html)->toContain("hero-background__{$style}")
        ->and(array_filter(['ribbons', 'grid', 'contours'], static fn (string $one): bool => str_contains($html, "hero-background__{$one}")))->toHaveCount(1)
        // Without this a closed line would be a black shape.
        ->and($html)->not->toMatch('/class="hero-background__(ribbons|grid|contours)"(?![^>]*fill="none")/');
})->with(['ribbons', 'grid', 'contours']);

it('keeps the colours an owner chose, and otherwise takes those of the site', function (): void {
    expect(drawHeroBackground(accent: '#aa3300'))->toContain('#aa3300')->not->toContain('hero-background--of-site')
        ->and(drawHeroBackground())->toContain('hero-background--of-site')->not->toContain('--hero-accent-color:');
});

it('gives a slide its colour and nothing else', function (string $saved, bool $isColour): void {
    $html = Blade::render('<x-capell-hero::hero.slide :background-color="$colour">Words</x-capell-hero::hero.slide>', ['colour' => $saved]);

    expect(str_contains($html, 'background-color: ' . $saved))->toBe($isColour)
        ->and($html)->not->toContain('position');
})->with([
    ['#1a2b3c', true],
    ['rgb(10 20 30 / 50%)', true],
    ['var(--color-primary)', true],
    ['red; position: fixed', false],
]);
