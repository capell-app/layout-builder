<?php

declare(strict_types=1);

use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Media;

use function Pest\Laravel\get;

require_once dirname(__DIR__, 5) . '/tests/Packages/Support/PageWithWidgetSupport.php';

it('draws the background picture of a text block behind the words, and not beside them as well', function (bool $withPicture): void {
    [$pageUrl, $widget] = pageWithWidget();

    if (! $withPicture) {
        Media::query()->where('model_type', $widget->getMorphClass())->where('model_id', $widget->getKey())->delete();
    }

    $background = Media::factory()->collection(MediaCollectionEnum::BackgroundImage)
        ->create(['model_type' => $widget->getMorphClass(), 'model_id' => $widget->getKey(), 'order_column' => 0]);

    $html = (string) get($pageUrl->full_url)->assertOk()->assertSee('Bench by the river')->getContent();
    preg_match('~<section[^>]*class="[^"]*capell-widget-default.*?</section>~s', $html, $block);

    expect($block[0] ?? '')->toContain('--widget-background-image: url(')
        ->and(substr_count($block[0] ?? '', '<img'))->toBe($withPicture ? 1 : 0)
        ->and(preg_match('~<img[^>]*/' . $background->getKey() . '/~', $block[0] ?? ''))->toBe(0);
})->with(['a background only' => false, 'a background and a picture' => true]);
