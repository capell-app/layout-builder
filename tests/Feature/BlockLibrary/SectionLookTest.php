<?php

declare(strict_types=1);

use Capell\BlockLibrary\Support\BlockThemeTokens;
use Illuminate\View\ComponentAttributeBag;

it('lines sections up with the column and gutter of the theme, and of the default theme without them', function (): void {
    expect(BlockThemeTokens::CSS)
        ->toContain('max-width:var(--site-column,none)')
        ->toContain('var(--site-gutter,6%)')
        ->toContain('@media(min-width:80rem){.capell-sections{max-width:var(--site-column,80rem);padding-inline:var(--site-gutter,2rem)}}')
        ->toContain('@media(min-width:96rem){.capell-sections{max-width:var(--site-column,96rem)}}');
});

it('keeps the proportions of a tall or wide picture, at the start of its text', function (string $type): void {
    $html = view()->first(['capell-block-library::blocks.catalog.' . $type], [
        'asset' => null,
        'meta' => ['image' => ['url' => 'https://example.com/tall.jpg', 'width' => 1000, 'height' => 1500], 'shows_picture' => true],
        'summary' => null,
        'title' => 'Boats',
        'linkText' => null,
        'url' => null,
        'attributes' => new ComponentAttributeBag,
    ])->render();

    // With only the height limited, the width attribute would hold the box wide and float the picture inside it.
    expect($html)->toMatch('/<img[^>]*style="[^"]*width:auto;height:auto;max-height:[^"]*"/s');
})->with(['content', 'hero', 'call-to-action']);

it('starts the heading of a list at the left, where its cards start', function (string $type): void {
    $html = view()->first(['capell-block-library::blocks.catalog.' . $type], [
        'asset' => null, 'meta' => [], 'summary' => 'Words', 'title' => 'Boats', 'attributes' => new ComponentAttributeBag,
    ])->render();

    expect($html)->not->toContain('text-center')->not->toContain('mx-auto');
})->with(['pricing', 'logos', 'counter']);
