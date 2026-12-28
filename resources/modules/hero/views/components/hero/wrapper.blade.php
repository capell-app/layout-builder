@props([
    'key',
    'total',
    'carouselAlign' => 'center',
    'carouselArrows' => false,
    // kept old name for backward compatibility but prefer carouselButtonClass
    'carouselArrowClass' => 'hover:text-primary focus:text-primary absolute top-0 bottom-0 flex w-10 cursor-pointer items-center justify-center text-center hover:bg-white/50 disabled:opacity-50',
    'carouselButtonClass' => null,
    'carouselAutoPlay' => false,
    'carouselAutoDelay' => 8000,
    'carouselDisableOnInteraction' => true,
    'carouselDrag' => true,
    'carouselEffect' => 'slide',
    'carouselFade' => false,
    'carouselLoop' => false,
    'carouselPagination' => true,
    'carouselPauseOnHover' => true,
    'carouselRewind' => false,
    'carouselSpeed' => 300,
    'carouselTouch' => null,
    'carouselWheel' => true,
])
@php
    $carouselId = sprintf('hero-carousel-%s', $key);
@endphp

<div
    data-carousel="1"
    data-carousel-align="{{ $carouselAlign }}"
    data-carousel-autoplay="{{ (int) $carouselAutoPlay }}"
    data-carousel-autoplay-delay="{{ $carouselAutoDelay }}"
    data-carousel-disable-on-interaction="{{ (int) $carouselDisableOnInteraction }}"
    data-carousel-drag="{{ (int) $carouselDrag }}"
    data-carousel-effect="{{ $carouselEffect }}"
    data-carousel-id="{{ $carouselId }}"
    data-carousel-loop="{{ (int) $carouselLoop }}"
    data-carousel-navigation="{{ (int) $carouselArrows }}"
    data-carousel-pagination="{{ (int) $carouselPagination }}"
    data-carousel-pause-on-hover="{{ (int) $carouselPauseOnHover }}"
    data-carousel-rewind="{{ (int) $carouselRewind }}"
    data-carousel-speed="{{ $carouselSpeed }}"
    data-carousel-watch-overflow="1"
    data-carousel-wheel="{{ (int) $carouselWheel }}"
    @if ($carouselTouch !== null)
        data-carousel-touch="{{ (int) $carouselTouch }}"
    @endif
    style="--swiper-pagination-bottom: 1.5rem; --swiper-pagination-bullet-inactive-color: #fff"
    @class([
        'capell-wrapper',
        'grid min-h-full w-full',
        'swiper relative' => $total > 1,
    ])
>
    {{-- A lone slide has no carousel to give it the height of the hero, so the grid does. --}}
    <div
        @class([
        'swiper-wrapper min-h-full w-full',
        'grid' => $total <= 1,
    ])
    >
        {{ $slot }}
    </div>
    @if ($total > 1)
        <div
            class="swiper-controls"
            data-carousel-controls="{{ $carouselId }}"
        >
            @if ($carouselArrows)
                <button
                    class="{{ $carouselButtonClass ?? $carouselArrowClass }} swiper-button-prev left-6"
                    aria-label="{{ __('capell-frontend::generic.previous') }}"
                >
                    @svg('heroicon-o-chevron-left', 'swiper-button-svg')
                </button>
                <button
                    class="{{ $carouselButtonClass ?? $carouselArrowClass }} swiper-button-next right-6"
                    aria-label="{{ __('capell-frontend::generic.next') }}"
                >
                    @svg('heroicon-o-chevron-right', 'swiper-button-svg')
                </button>
            @endif

            @if ($carouselPagination)
                <div
                    class="swiper-pagination absolute right-0 bottom-8 left-0 z-10 flex justify-center select-none"
                    wire:ignore
                ></div>
            @endif
        </div>
    @endif
</div>
