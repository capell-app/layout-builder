<?php

declare(strict_types=1);

namespace Capell\Hero\Data;

use Capell\Core\Contracts\Media\MediaContract;
use Capell\Frontend\Support\SafeHtml;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;

final readonly class HeroWidgetRenderData
{
    /**
     * @param  array{
     *     align: string,
     *     arrows: bool,
     *     autoPlay: bool,
     *     autoDelay: int,
     *     buttonClass: string,
     *     disableOnInteraction: bool,
     *     drag: bool,
     *     effect: string,
     *     fade: bool,
     *     loop: bool,
     *     pagination: bool,
     *     pauseOnHover: bool,
     *     rewind: bool,
     *     speed: int,
     *     touch: bool|null,
     *     wheel: bool
     * } $carousel
     * @param  LengthAwarePaginator<int, mixed>|null  $paginationResults
     * @param  Collection<int, HeroAssetSlideData>  $slides
     */
    public function __construct(
        public ?string $backgroundColor,
        public string $color,
        public array $carousel,
        public string $containerClass,
        public string $contentAlignmentClass,
        public string $contentWidthClass,
        public ?string $height,
        public string $mediaPosition,
        public string $mediaSize,
        public ?MediaContract $pageBackgroundImage,
        public ?string $pageBackgroundColor,
        public string $pageBackgroundSize,
        public string $pageBackgroundPosition,
        public string $pageBackgroundAttachment,
        public string $pageBackgroundRepeat,
        public ?HeroBackgroundData $pageHeroBackground,
        public ?HeroMediaData $pageHeroMedia,
        public ?SafeHtml $pageHeroContentHtml,
        public ?string $pageHeroTitle,
        public ?string $widgetFallbackTitle,
        public ?LengthAwarePaginator $paginationResults,
        public bool $hasPaginationSummary,
        public string $slideClass,
        public Collection $slides,
        public int $total,
        public bool $shouldRender,
        /** What stands in the h1: the page's hero heading with the formatting it may have, or its plain words. */
        public Htmlable|string|null $pageHeroHeading = null,
        /** The one slide made of words and a picture, for a hero that has no slides. */
        public bool $hasFallbackSlide = false,
    ) {}
}
