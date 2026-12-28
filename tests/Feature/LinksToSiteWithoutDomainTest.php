<?php

declare(strict_types=1);

use Capell\ContentSections\Actions\BuildSectionAssetRenderDataAction;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Hero\Data\HeroAssetSlideData;
use Capell\LayoutBuilder\Actions\ContentBlocks\DrawPageBlocksAction;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\FullPageAddress;

/** @return array{Page, Site, Language} */
function linkedPageWithoutDomain(): array
{
    $language = Language::factory()->english()->createOne();
    $site = Site::factory()->language($language)->withTranslations($language)->createOne();
    $page = Page::factory()->site($site)->withTranslations($language, slug: 'contact')->createOne();
    SiteDomain::query()->where('site_id', $site->getKey())->get()->each->forceDelete();
    $page = $page->refresh()->load('pageUrl');
    expect($page->pageUrl)->not->toBeNull();

    return [$page, $site->refresh(), $language];
}

it('draws a hero slide and a section without the link when the page has no full address', function (): void {
    [$page, $site] = linkedPageWithoutDomain();
    $slide = new WidgetAsset;
    $slide->setRelation('asset', $page);
    $section = Section::factory()->site($site)->createOne();
    $section->setRelation('linkedPage', $page);

    expect(HeroAssetSlideData::fromWidgetAsset($slide, new Widget, 'fallback')->url)->toBeNull()
        ->and(BuildSectionAssetRenderDataAction::run(asset: $section, componentItem: 'section.widget', withLinkText: true, withSummary: true, withUrl: true)->url)->toBeNull();
});

it('draws the blocks of a page that has no full address', function (): void {
    [$page, $site, $language] = linkedPageWithoutDomain();

    expect(DrawPageBlocksAction::run($page, [], $site, $language))->toBe([]);
});

it('keeps the full address of a page whose site has a domain', function (): void {
    $language = Language::factory()->english()->createOne();
    $site = Site::factory()->language($language)->withTranslations($language, siteDomainData: ['scheme' => 'https', 'domain' => 'example.com', 'path' => null])->createOne();
    $page = Page::factory()->site($site)->withTranslations($language, slug: 'contact')->createOne()->refresh();

    expect(FullPageAddress::of($page->pageUrl))->toBe('https://example.com/contact');
});
