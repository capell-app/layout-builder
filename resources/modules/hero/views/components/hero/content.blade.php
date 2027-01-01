@aware(['carouselArrows'])

@props([
    'color',
    'content_class' => 'hero-content prose w-full max-w-[min(62rem,100%)]',
    'heading' => null,
    'headingSize' => 'h1',
    'linkClass' => 'text-link hover:text-primary focus:text-primary font-medium focus:underline',
    'size' => 'md',
    'title' => '',
    'url' => '',
])
{{-- format-ignore-start --}}
<div
    {{
        $attributes->merge([
            'class' => implode(
                ' ',
                array_merge(
                    [$content_class],
                    array_keys(
                        array_filter([
                            'prose-invert' => $color === 'dark',
                            'lg:ml-10' => $carouselArrows,
                        ]),
                    ),
                ),
            ),
        ])
    }}
    @if ($color === 'dark') style="--tw-prose-invert-body: #fff;" @endif
>
    @if ($title)
        <{{ $headingSize }}
            @class([
                'hero-heading text-balance',
                'hero-heading--long' => mb_strlen(trim(strip_tags((string) $title))) > 36,
                'text-2xl md:text-4xl' => $size === 'sm',
                'text-3xl md:text-5xl' => $size === 'md',
                'text-4xl md:text-5xl' => $size === 'lg',
            ])
        >
            @if ($url)
                <a
                    class="{{ $linkClass }}"
                    href="{{ $url }}"
                    wire:navigate
                >
                    {{ $heading ?? $title }}
                </a>
            @else
                {{ $heading ?? $title }}
            @endif
        </{{ $headingSize }}>
    @endif

    {{ $slot }}
</div>

{{-- format-ignore-end --}}
