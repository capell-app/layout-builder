@props(['asset', 'meta' => [], 'summary' => null, 'title' => null, 'url' => null])

@php
    $alignment = $meta['alignment'] ?? 'center';
    $layout = in_array($meta['layout'] ?? null, ['centered', 'split', 'media'], true) ? $meta['layout'] : 'centered';
    $image = is_array($meta['image'] ?? null) && filled($meta['image']['url'] ?? null) ? $meta['image'] : null;
    // Without an image, split and media-led heroes fall back to the centred band rather than leaving an empty column.
    $layout = $image === null ? 'centered' : $layout;
    $headingLevel = \Capell\BlockLibrary\Enums\BlockHeadingLevel::tryFrom((string) ($meta['heading_level'] ?? ''))?->value ?? 'h1';
    $buttonLabel = filled($meta['button_label'] ?? null) ? $meta['button_label'] : __('capell-layout-builder::blocks.buttons.read_more');
    $onMedia = $layout === 'media';
    // A link without words or an address is not drawn, so it must not leave an empty row behind either.
    $actions = array_filter(is_array($meta['actions'] ?? null) ? $meta['actions'] : [], static fn (mixed $action): bool => filled($action['label'] ?? null)
        && filled(($action['type'] ?? '') === 'public_action' ? ($action['public_action_key'] ?? null) : ($action['url'] ?? null)));
@endphp

@include('capell-block-library::blocks.tokens')

<section
    data-hero-layout="{{ $layout }}"
    @class([
        'capell-section-hero',
        'section section-hero relative isolate overflow-hidden rounded-[var(--capell-block-radius,0.625rem)]',
        'text-[var(--capell-block-ink,light-dark(#1c1917,#fafaf9))]',
        'bg-[var(--capell-block-surface-muted,light-dark(#f5f5f4,#292524))]' => ! $onMedia,
        'p-[calc(2.5rem*var(--capell-block-density,1))]' => $layout !== 'split',
        'grid md:grid-cols-2 md:items-center' => $layout === 'split',
        'min-h-[28rem] flex items-end' => $onMedia,
        $attributes->get('class'),
    ])
>
    @if ($onMedia)
        <img
            src="{{ $image['url'] }}"
            alt=""
            @if (is_int($image['width'] ?? null) && is_int($image['height'] ?? null))
                width="{{ $image['width'] }}"
                height="{{ $image['height'] }}"
            @endif
            fetchpriority="high"
            class="absolute inset-0 -z-10 h-full w-full object-cover"
        />
        <div
            class="absolute inset-0 -z-10 bg-[var(--capell-block-surface,light-dark(#fff,#1c1917))] opacity-80"
            aria-hidden="true"
        ></div>
    @endif

    <div
        @class([
            'p-[calc(2.5rem*var(--capell-block-density,1))]' => $layout === 'split',
            'max-w-3xl' => $layout !== 'centered',
            'text-left' => $layout !== 'centered' || $alignment === 'start',
            'text-center' => $layout === 'centered' && $alignment === 'center',
            'text-right' => $layout === 'centered' && $alignment === 'end',
        ])
    >
        {{-- A section's own picture shows in every layout; a block's centred layout is words only. --}}
        @if ($layout === 'centered' && ($meta['shows_picture'] ?? false) === true)
            <x-capell-block-library::picture
                :image="$image"
                :url="$url"
                style="display:inline-block;max-width:min(100%,48rem);width:auto;height:auto;max-height:28rem;object-fit:contain;margin-bottom:1.5rem;border-radius:var(--capell-block-radius,0.625rem)"
            />
        @endif

        @if ($title)
            <{{ $headingLevel }}
                class="text-4xl font-[family-name:var(--capell-block-font-display,inherit)] font-bold tracking-tight md:text-5xl"
                >{{ $title }}</{{ $headingLevel }}
            >
        @endif

        @if ($summary)
            <div
                @class([
                    'mt-5 max-w-3xl text-xl',
                    'mx-auto' => $layout === 'centered' && $alignment === 'center',
                    'text-[var(--capell-block-ink-muted,light-dark(#57534e,#a8a29e))]' => ! $onMedia,
                ])
            >
                @safeBlockHtml($summary)
            </div>
        @endif

        @if ($actions !== [])
            <div
                @class([
                    'mt-8 flex flex-wrap gap-3',
                    'justify-center' => $layout === 'centered' && $alignment === 'center',
                    'justify-end' => $layout === 'centered' && $alignment === 'end',
                ])
            >
                @include('capell-block-library::blocks.actions', ['actions' => $actions])
            </div>
        @endif

        @if ($url)
            <a
                href="{{ $url }}"
                class="mt-8 inline-flex rounded-[var(--capell-block-radius,0.625rem)] bg-[var(--capell-block-accent,light-dark(#1c1917,#fafaf9))] px-5 py-3 font-semibold text-[var(--capell-block-accent-ink,light-dark(#fff,#1c1917))] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--capell-block-ink,light-dark(#1c1917,#fafaf9))]"
            >
                {{ $buttonLabel }}
            </a>
        @endif
    </div>

    @if ($layout === 'split')
        <figure class="h-full">
            <x-capell-block-library::picture-link
                :url="$url"
                class="h-full"
            >
                <img
                    src="{{ $image['url'] }}"
                    alt="{{ $image['alt'] ?? '' }}"
                    @if (is_int($image['width'] ?? null) && is_int($image['height'] ?? null))
                        width="{{ $image['width'] }}"
                        height="{{ $image['height'] }}"
                    @endif
                    fetchpriority="high"
                    class="block h-full min-h-64 w-full object-cover"
                />
            </x-capell-block-library::picture-link>
        </figure>
    @endif
</section>
