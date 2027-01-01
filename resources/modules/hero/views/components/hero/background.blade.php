@props([
    'background' => null,
])

@php
    // Colours nobody chose follow the colour set of the site; chosen ones are printed as they are.
    $isChosen = $background != \Capell\Hero\Data\HeroBackgroundData::defaults();
@endphp

@if ($background?->enabled)
    <div
        aria-hidden="true"
        @class([
            'hero-background pointer-events-none absolute inset-0 overflow-hidden',
            'hero-background--' . $background->overlayStyle,
            'hero-background--of-site' => ! $isChosen,
        ])
        @if ($isChosen)
            style="@foreach ($background->cssVariables() as $property => $value) {{ $property }}: {{ $value }}; @endforeach"
        @endif
    >
        <div class="hero-background__base"></div>

        @if ($background->overlayStyle === 'mesh')
            {{-- One soft light and no shapes: hero.css draws it. --}}
            <div class="hero-background__overlay"></div>
        @else
            <svg class="hero-background__overlay" viewBox="0 0 1440 840" preserveAspectRatio="none" focusable="false">
                <rect
                    width="1440"
                    height="840"
                    fill="var(--hero-surface-color, var(--hero-background-color, #f4f7fb))"
                />
                @if ($background->overlayStyle === 'ribbons')
                    <path
                        class="hero-background__ribbons"
                        d="M-90 610 C 190 470, 370 478, 596 555 C 844 640, 1000 588, 1218 450 C 1328 380, 1410 360, 1530 392"
                        fill="none"
                        stroke="currentColor"
                    />
                    <path
                        class="hero-background__ribbons"
                        d="M-80 280 C 188 188, 376 216, 602 306 C 814 390, 996 382, 1216 266 C 1346 198, 1428 196, 1530 236"
                        fill="none"
                        stroke="currentColor"
                    />
                @elseif ($background->overlayStyle === 'grid')
                    <g
                        class="hero-background__grid"
                        fill="none"
                        stroke="currentColor"
                    >
                        <path
                            d="M0 120 H1440 M0 240 H1440 M0 360 H1440 M0 480 H1440 M0 600 H1440 M0 720 H1440"
                        />
                        <path
                            d="M120 0 V840 M240 0 V840 M360 0 V840 M480 0 V840 M600 0 V840 M720 0 V840 M840 0 V840 M960 0 V840 M1080 0 V840 M1200 0 V840 M1320 0 V840"
                        />
                    </g>
                @elseif ($background->overlayStyle === 'contours')
                    <g
                        class="hero-background__contours"
                        fill="none"
                        stroke="currentColor"
                    >
                        <path
                            d="M872 166 C1008 100 1164 124 1248 232 C1334 344 1300 488 1188 572 C1054 672 844 634 770 486 C704 354 748 224 872 166Z"
                        />
                        <path
                            d="M922 236 C1012 194 1116 210 1170 280 C1228 354 1204 452 1130 508 C1040 576 900 548 850 448 C806 358 840 276 922 236Z"
                        />
                        <path
                            d="M238 512 C346 456 472 476 536 562 C602 650 574 760 482 816 C370 884 208 834 162 718 C124 624 156 554 238 512Z"
                        />
                    </g>
                @endif
            </svg>
        @endif
    </div>
@endif
