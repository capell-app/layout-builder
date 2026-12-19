<?php

declare(strict_types=1);

use Capell\BlockLibrary\Providers\BlockLibraryServiceProvider;
use Capell\BlockLibrary\Support\BlockThemeTokens;
use Capell\BlockLibrary\Support\DefaultBlockCatalog;
use Capell\Core\Actions\Security\ResolveCspHashSourcesAction;
use Capell\Core\Enums\VendorAssetEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Security\CspHashSource;
use Illuminate\View\ComponentAttributeBag;

/*
 * Blocks are shared by every theme and style preset, so they must take colour,
 * radius, display font and spacing from theme tokens. A hard-coded palette
 * class renders the same slate block in every preset and breaks dark mode.
 */
it('styles every catalog block through theme tokens rather than a fixed palette', function (string $key): void {
    $payload = DefaultBlockCatalog::fixturePayload($key);
    /** @var view-string $view */
    $view = DefaultBlockCatalog::viewName($key);
    $html = view($view, [
        'asset' => null,
        'title' => $payload['title'],
        'summary' => $payload['summary'],
        'meta' => $payload['meta'],
        'url' => $payload['url'] ?? null,
        'attributes' => new ComponentAttributeBag,
    ])->render();

    expect($html)->not->toMatch('/\b(?:bg|text|border|divide)-(?:slate|gray|zinc|neutral|stone)-\d{2,3}\b/')
        ->and($html)->not->toMatch('/(?<![\w-])(?:bg|text)-(?:white|black)\b/')
        ->and($html)->not->toMatch('/(?<![\w-])rounded(?:-lg)?(?=["\s])/');

    expect($html)->toContain('<style>' . BlockThemeTokens::CSS . '</style>');

    if (! in_array($key, ['content', 'divider'], true)) {
        expect($html)->toContain('var(--capell-block-');
    }
})->with(DefaultBlockCatalog::keys());

it('authorises the emitted token style through the public CSP hash sources', function (): void {
    preg_match('/<style>(.*?)<\/style>/s', view('capell-block-library::blocks.tokens')->render(), $match);

    $emitted = $match[1] ?? '';

    expect($emitted)->toBe(BlockThemeTokens::CSS)
        ->and(ResolveCspHashSourcesAction::run()->style)->toContain(CspHashSource::forContent($emitted));
});

it('maps exactly the public theme token contract onto the block token names', function (): void {
    preg_match_all('/(--capell-block-[a-z-]+):var\((--capell-[a-z-]+),/', BlockThemeTokens::CSS, $pairs);

    expect($pairs[2])->toBe([
        '--capell-surface', '--capell-surface-muted', '--capell-line', '--capell-ink', '--capell-ink-muted',
        '--capell-accent', '--capell-accent-ink', '--capell-radius', '--capell-font-display', '--capell-density',
        '--capell-font-body', '--capell-measure', '--capell-shadow', '--capell-heading-tracking',
    ])->and($pairs[1])->toBe(array_map(static fn (string $name): string => str_replace('--capell-', '--capell-block-', $name), $pairs[2]));
});

/*
 * Every block reads the theme through the block token names. Colour, radius and spacing tokens apply to every
 * block that draws a surface; the typographic tokens are read only where they matter, and the shadow token is read by no block (Pricing keeps its own fixed shadow), listed here
 * and in the Foundation token reference.
 */
it('reads the reading width in every block that sets long text', function (string $key): void {
    $payload = DefaultBlockCatalog::fixturePayload($key);
    /** @var view-string $view */
    $view = DefaultBlockCatalog::viewName($key);
    $html = view($view, [
        'asset' => null,
        'title' => $payload['title'],
        'summary' => $payload['summary'],
        'meta' => $payload['meta'],
        'url' => $payload['url'] ?? null,
        'attributes' => new ComponentAttributeBag,
    ])->render();

    expect($html)->toContain('max-w-[var(--capell-block-measure,68ch)]');
})->with(['content', 'faq', 'accordion', 'tabs']);

it('registers the block views as a public Tailwind source so their classes compile on installed sites', function (): void {
    expect(CapellCore::getVendorAssetsForType(VendorAssetEnum::TailwindSource)
        ->filter(static fn (mixed $asset): bool => data_get($asset, 'packageName') === BlockLibraryServiceProvider::$packageName)
        ->pluck('value')
        ->all())->toContain('resources/modules/block-library/views/**/*.blade.php');
});
