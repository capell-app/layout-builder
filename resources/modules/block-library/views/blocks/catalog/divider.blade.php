@props(['asset', 'meta' => []])

@include('capell-block-library::blocks.tokens')

<div
    {{ $attributes->merge(['class' => 'section section-divider py-[calc(2rem*var(--capell-block-density,1))]']) }}
>
    @if (($meta['style'] ?? 'line') === 'dots')
        <div class="text-center tracking-widest">...</div>
    @elseif (($meta['style'] ?? 'line') === 'line')
        <hr
            class="border-[var(--capell-block-line,light-dark(#e7e5e4,#44403c))]"
        />
    @endif
</div>
