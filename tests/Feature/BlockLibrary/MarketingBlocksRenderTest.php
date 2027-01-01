<?php

declare(strict_types=1);

use Capell\BlockLibrary\Actions\BuildBuilderBlockRenderDataAction;
use Capell\BlockLibrary\View\Components\BuilderBlock;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;

/**
 * @param  array<string, mixed>  $state
 * @param  array<string, array{url: string, alt: ?string, width?: int, height?: int}>  $images
 */
function renderMarketingBlock(string $type, array $state, array $images = []): string
{
    return new BuilderBlock($type, BuildBuilderBlockRenderDataAction::run($type, $state, $images))->render()->render();
}

function marketingDom(string $html): DOMXPath
{
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>');

    return new DOMXPath($dom);
}

function marketingCount(DOMXPath $xpath, string $query): int
{
    $nodes = $xpath->query($query);

    return $nodes === false ? 0 : $nodes->length;
}

function marketingText(DOMXPath $xpath, string $query, int $index = 0): ?string
{
    $nodes = $xpath->query($query);

    $node = $nodes === false ? null : $nodes->item($index);

    return $node instanceof DOMNode ? trim($node->textContent) : null;
}

/** @return array<string, array{url: string, alt: string, width: int, height: int}> */
function marketingImages(): array
{
    return [
        'one' => ['url' => 'https://cdn.example.test/one.jpg', 'alt' => 'Studio desk', 'width' => 1200, 'height' => 800],
        'two' => ['url' => 'https://cdn.example.test/two.jpg', 'alt' => 'Team at work', 'width' => 800, 'height' => 1200],
    ];
}

it('renders a split hero with the chosen image beside the text', function (): void {
    $xpath = marketingDom(renderMarketingBlock('hero', ['title' => 'Launch', 'layout' => 'split', 'image' => 'one', 'url' => '/start'], marketingImages()));

    expect(marketingCount($xpath, '//section[@data-hero-layout="split"]'))->toBe(1)
        ->and(marketingCount($xpath, '//figure//img[@alt="Studio desk"][@width="1200"]'))->toBe(1)
        ->and(marketingText($xpath, '//h1', 0))->toBe('Launch')
        ->and(marketingCount($xpath, '//a[@href="/start"][not(@aria-hidden)]'))->toBe(1);
});

it('renders a media-led hero with the image as decoration behind the text', function (): void {
    $xpath = marketingDom(renderMarketingBlock('hero', ['title' => 'Launch', 'layout' => 'media', 'image' => 'one'], marketingImages()));

    expect(marketingCount($xpath, '//section[@data-hero-layout="media"]'))->toBe(1)
        ->and(marketingCount($xpath, '//img[@alt=""]'))->toBe(1)
        ->and(marketingCount($xpath, '//div[@aria-hidden="true"]'))->toBe(1);
});

it("falls back to the centred hero when the chosen image is missing or not one of this block's images", function (string $layout, mixed $image): void {
    $xpath = marketingDom(renderMarketingBlock('hero', ['title' => 'Launch', 'layout' => $layout, 'image' => $image], marketingImages()));

    expect(marketingCount($xpath, '//section[@data-hero-layout="centered"]'))->toBe(1)
        ->and(marketingCount($xpath, '//img'))->toBe(0);
})->with([
    'no image' => ['split', null],
    'foreign reference' => ['media', 'someone-elses-media'],
    'unknown layout' => ['diagonal', 'one'],
]);

it('renders a gallery as a list of figures with alt text and captions, skipping missing images', function (): void {
    $xpath = marketingDom(renderMarketingBlock('gallery', [
        'title' => 'Work',
        'columns' => '3',
        'images' => [
            ['image' => 'one', 'caption' => 'The desk'],
            ['image' => 'missing', 'caption' => 'Gone'],
            ['image' => 'two'],
        ],
    ], marketingImages()));

    expect(marketingCount($xpath, '//ul[@role="list"]/li/figure/img'))->toBe(2)
        ->and(marketingCount($xpath, '//img[@alt="Team at work"][@loading="lazy"]'))->toBe(1)
        ->and(marketingText($xpath, '//figcaption', 0))->toBe('The desk')
        ->and(marketingCount($xpath, '//*[contains(., "Gone")]'))->toBe(0)
        ->and(marketingCount($xpath, '//ul[contains(@class, "md:grid-cols-3")]'))->toBe(1);
});

it('lays a masonry gallery out in columns so each image keeps its own height', function (): void {
    $xpath = marketingDom(renderMarketingBlock('gallery', ['layout' => 'masonry', 'columns' => '4', 'images' => [['image' => 'two']]], marketingImages()));

    expect(marketingCount($xpath, '//ul[contains(@class, "md:columns-4")]'))->toBe(1)
        ->and(marketingCount($xpath, '//img[contains(@class, "object-cover")]'))->toBe(0);
});

it('places the media split image on the side the editor chose and keeps text first on phones', function (string $position, int $orderedImages): void {
    $xpath = marketingDom(renderMarketingBlock('media_split', ['title' => 'Why', 'summary' => 'Because.', 'media_position' => $position, 'image' => 'one'], marketingImages()));

    expect(marketingCount($xpath, '//figure/img[@alt="Studio desk"]'))->toBe(1)
        ->and(marketingCount($xpath, '//figure[contains(@class, "md:order-1")]'))->toBe($orderedImages)
        ->and(marketingText($xpath, '//section/div/div[1]/h2', 0))->toBe('Why');
})->with([
    'left' => ['left', 1],
    'right' => ['right', 0],
    'invalid falls back to right' => ['top', 0],
]);

it("links to the editor's page from the newsletter block when the Newsletter package is absent", function (): void {
    $xpath = marketingDom(renderMarketingBlock('newsletter', ['title' => 'News', 'url' => '/newsletter', 'button_label' => 'Get updates', 'note' => 'Monthly.']));

    expect(marketingCount($xpath, '//form'))->toBe(0)
        ->and(marketingText($xpath, '//a[@href="/newsletter"]', 0))->toContain('Get updates')
        ->and(marketingCount($xpath, '//p[contains(., "Monthly.")]'))->toBe(1);
});

it('renders the Newsletter package sign-up form in place of the link once it is installed', function (): void {
    Route::post('/newsletter/subscribe', static fn (): string => '')->name('capell-newsletter.subscribe');
    resolve('router')->getRoutes()->refreshNameLookups();
    View::addNamespace('capell-newsletter', dirname(__DIR__, 2) . '/Fixtures/BlockLibrary/newsletter-views');

    $xpath = marketingDom(renderMarketingBlock('newsletter', ['title' => 'News', 'url' => '/newsletter']));

    expect(marketingCount($xpath, '//form[contains(@class, "capell-newsletter-subscribe")][@method="post"]'))->toBe(1)
        ->and(marketingCount($xpath, '//input[@type="email"]'))->toBe(1)
        ->and(marketingCount($xpath, '//a[@href="/newsletter"]'))->toBe(0);
});
