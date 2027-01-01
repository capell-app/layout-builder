<?php

declare(strict_types=1);

use Capell\ContentSections\Actions\BuildSectionAssetRenderDataAction;
use Capell\ContentSections\Models\Section;
use Capell\Core\Contracts\Media\MediaContract;
use Capell\FoundationTheme\Actions\BuildWidgetAssetRenderDataAction;
use Capell\Hero\Data\HeroAssetSlideData;
use Capell\LayoutBuilder\Actions\ResolveAdminWidgetPreviewDataAction;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;

use function Pest\Laravel\get;

require_once dirname(__DIR__, 5) . '/tests/Packages/Support/PageWithWidgetSupport.php';
require_once dirname(__DIR__, 5) . '/tests/Packages/Support/LibraryPictureSupport.php';

it('shows visitors the picture that a widget takes from the library, and not the older one', function (): void {
    [$pageUrl, $widget] = pageWithWidget();
    $older = $widget->media()->firstOrFail();
    $widget->update(['meta' => [...($widget->meta ?? []), 'image_source' => ['type' => 'media'], 'image_id' => pictureFromLibrary('lighthouse')]]);

    $html = (string) get($pageUrl->full_url)->assertOk()->getContent();

    expect($html)->toContain('lighthouse')->not->toContain('/' . $older->file_name);
});

it('shows visitors the background that a widget takes from the library', function (): void {
    [$pageUrl, $widget] = pageWithWidget();
    $widget->update(['meta' => [...($widget->meta ?? []), 'background_image_id' => pictureFromLibrary('harbour')]]);

    expect((string) get($pageUrl->full_url)->assertOk()->getContent())->toMatch('~--widget-background-image: url\([^)]*harbour~');
});

it('shows a background whose file name has spaces and brackets', function (): void {
    [$pageUrl, $widget] = pageWithWidget();
    $widget->update(['meta' => [...($widget->meta ?? []), 'background_image_id' => pictureFromLibrary('harbour (1)')]]);

    // A bracket or a space would end the address before the end of the name.
    expect((string) get($pageUrl->full_url)->assertOk()->getContent())->toMatch('~--widget-background-image: url\([^()\s]*harbour[^()\s]*1[^()\s]*\);~');
});

it('gives cards and rows the picture that a section takes from the library, unless it is private', function (array $values, ?string $shown): void {
    $section = Section::factory()->create(['meta' => ['image_id' => pictureFromLibrary('boats', $values)]]);
    $item = WidgetAsset::factory()->widget(Widget::factory()->create())->asset($section)->create();
    // As a page loads the items of its widgets.
    $item->setRelation('asset', Section::query()->with(['image', 'media'])->findOrFail($section->getKey()));

    $inRow = data_get(BuildWidgetAssetRenderDataAction::run($item), 'image.media');
    $onCard = BuildSectionAssetRenderDataAction::run($item->getRelation('asset'), 'card', withImage: true)->image;

    foreach ([$inRow, $onCard] as $picture) {
        expect($picture instanceof MediaContract ? $picture->getName() : null)->toBe($shown);
    }
})->with(['public' => [[], 'boats'], 'private' => [['visibility' => 'private'], null]]);

it('never shows visitors a picture of a widget that is private in the library', function (): void {
    [$pageUrl, $widget] = pageWithWidget();
    $secret = pictureFromLibrary('secret', ['visibility' => 'private']);
    $widget->update(['meta' => [...($widget->meta ?? []), 'image_id' => $secret, 'background_image_id' => $secret]]);

    expect((string) get($pageUrl->full_url)->assertOk()->getContent())->not->toContain('secret');
});

it('puts the library picture of a section on its hero slide', function (): void {
    $section = Section::factory()->create(['meta' => ['image_id' => pictureFromLibrary('boats')]])->load(['image', 'media']);
    $slide = HeroAssetSlideData::fromWidgetAsset((new WidgetAsset)->setRelation('asset', $section), new Widget, 'fallback');

    expect($slide->images?->first()?->getName())->toBe('boats');
});

it('shows the editor the library picture in the preview of a widget', function (): void {
    $widget = Widget::factory()->create(['meta' => ['image_id' => pictureFromLibrary('lighthouse')]])->load(['image', 'blueprint', 'translations']);
    $preview = ResolveAdminWidgetPreviewDataAction::run($widget, [], null, 0, false);

    $html = view('capell-layout-builder::filament.layout-builder.previews.default', ['previewData' => $preview, 'widget' => $widget])->render();

    expect($html)->toMatch('~<img[^>]*lighthouse~');
});
