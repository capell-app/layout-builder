@props(['asset', 'meta' => [], 'summary' => null, 'title' => null])

@include('capell-block-library::blocks.tokens')

<div
    {{ $attributes->merge(['class' => 'section section-divider py-[calc(2rem*var(--capell-block-density,1))]']) }}
>
    @if (filled((string) $summary))
        {{-- A divider only has a heading of its own when someone wrote words for it. The text is an object, true even when empty. --}}
        <header class="mb-6 text-center">
            @if ($title)
                <h2 class="text-2xl font-bold">{{ $title }}</h2>
            @endif

            <div class="mt-3 opacity-80">
                @safeBlockHtml($summary)
            </div>
        </header>
    @endif

    @if (($meta['style'] ?? 'line') === 'dots')
        <div class="text-center tracking-widest">...</div>
    @elseif (($meta['style'] ?? 'line') === 'line')
        <hr
            class="border-[var(--capell-block-line,light-dark(#e7e5e4,#44403c))]"
        />
    @endif
</div>
