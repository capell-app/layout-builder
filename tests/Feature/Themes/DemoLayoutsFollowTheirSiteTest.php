<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\LayoutBuilder\Support\Creator\DemoFingerprint;
use Capell\LayoutBuilder\Support\Creator\DemoLayout;

/** @return array{business: Theme, blog: Theme, site: Site} */
function siteInTheBusinessTheme(): array
{
    $business = Theme::factory()->createOne(['key' => 'business', 'name' => 'Business']);
    $blog = Theme::factory()->createOne(['key' => 'blog', 'name' => 'Blog']);

    return ['business' => $business, 'blog' => $blog, 'site' => Site::factory()->theme($business)->createOne()];
}

/** A layout as the demo made it before layouts followed their site. */
function layoutOfDemo(Site $site, Theme $theme, string $demoTheme = 'business'): Layout
{
    $layout = Layout::factory()->createOne([
        'site_id' => $site->getKey(),
        'theme_id' => $theme->getKey(),
        'meta' => ['theme_demo' => ['theme_key' => $demoTheme, 'surface' => 'homepage']],
    ])->refresh();
    DemoFingerprint::mark($layout, DemoLayout::content($layout));
    $layout->save();

    return $layout;
}

it('gives the pages of a demo the new theme when the site changes theme', function (): void {
    ['business' => $business, 'blog' => $blog, 'site' => $site] = siteInTheBusinessTheme();
    $untouched = layoutOfDemo($site, $business);
    $edited = layoutOfDemo($site, $business);
    $edited->forceFill(['name' => 'Our own home page'])->save();
    $ofAnotherSite = layoutOfDemo(Site::factory()->theme($business)->createOne(), $business);

    $site->forceFill(['theme_id' => $blog->getKey()])->save();

    expect($untouched->refresh()->theme_id)->toBeNull()
        ->and(DemoFingerprint::matches($untouched, DemoLayout::content($untouched)))->toBeTrue()
        ->and($edited->refresh()->theme_id)->toBeNull()
        ->and(DemoFingerprint::matches($edited, DemoLayout::content($edited)))->toBeFalse()
        ->and($ofAnotherSite->refresh()->theme_id)->toBe($business->getKey());
});

it('keeps a theme that somebody chose for a layout', function (): void {
    ['business' => $business, 'blog' => $blog, 'site' => $site] = siteInTheBusinessTheme();
    $shop = Theme::factory()->createOne(['key' => 'shop', 'name' => 'Shop']);
    $own = Layout::factory()->createOne(['site_id' => $site->getKey(), 'theme_id' => $business->getKey()]);
    $demo = layoutOfDemo($site, $business);
    $demo->forceFill(['theme_id' => $shop->getKey()])->save();
    $chosenLater = layoutOfDemo($site, $business);

    $site->forceFill(['theme_id' => $blog->getKey()])->save();
    // The page follows its site now; putting the old theme back on it is a choice.
    $chosenLater->refresh()->forceFill(['theme_id' => $business->getKey()])->save();
    $site->forceFill(['theme_id' => $shop->getKey()])->save();

    expect($own->refresh()->theme_id)->toBe($business->getKey())
        ->and($demo->refresh()->theme_id)->toBe($shop->getKey())
        ->and($chosenLater->refresh()->theme_id)->toBe($business->getKey());
});

it('changes no layout when something else about the site changes', function (): void {
    ['business' => $business, 'site' => $site] = siteInTheBusinessTheme();
    $layout = layoutOfDemo($site, $business);

    $site->forceFill(['name' => 'Another name'])->save();

    expect($layout->refresh()->theme_id)->toBe($business->getKey());
});
