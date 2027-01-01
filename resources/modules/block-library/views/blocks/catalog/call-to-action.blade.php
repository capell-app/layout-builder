@props(['asset', 'linkText' => null, 'meta' => [], 'summary' => null, 'title' => null, 'url' => null])

@php
    $actions = is_array($meta['actions'] ?? null) ? $meta['actions'] : [];
    $alignment = $meta['alignment'] ?? 'center';
@endphp

@include('capell-block-library::blocks.tokens')

<section
    @class([
    'capell-section-call-to-action',
    'section section-call-to-action',
    'text-left' => $alignment === 'start',
    'text-center' => $alignment === 'center',
    'text-right' => $alignment === 'end',
    $attributes->get('class'),
])
>
    <x-capell-block-library::picture
        :image="$meta['image'] ?? null"
        style="display:inline-block;max-width:min(100%,48rem);width:auto;height:auto;max-height:24rem;object-fit:contain;margin-bottom:1.5rem;border-radius:var(--capell-block-radius,0.625rem)"
    />

    @if ($title)
        <h2
            class="text-3xl font-[family-name:var(--capell-block-font-display,inherit)] font-bold"
        >
            {{ $title }}
        </h2>
    @endif

    @if ($summary)
        <div class="mx-auto mt-4 max-w-3xl text-lg opacity-80">
            @safeBlockHtml($summary)
        </div>
    @endif

    @if ($actions !== [] || ($url && $linkText))
        <div
            class="@if ($alignment === 'center') justify-center @elseif ($alignment === 'end') justify-end @endif mt-6 flex flex-wrap gap-3"
        >
            @include('capell-block-library::blocks.actions', ['actions' => $actions])

            @if ($actions === [] && $url && $linkText)
                <a
                    href="{{ $url }}"
                    class="inline-flex rounded-[var(--capell-block-radius,0.625rem)] bg-[var(--capell-block-accent,light-dark(#1c1917,#fafaf9))] px-5 py-3 font-semibold text-[var(--capell-block-accent-ink,light-dark(#fff,#1c1917))]"
                >
                    {{ $linkText }}
                </a>
            @endif
        </div>
    @endif
</section>
