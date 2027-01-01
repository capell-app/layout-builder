@props(['asset', 'meta' => [], 'summary' => null, 'title' => null])

@include('capell-block-library::blocks.tokens')

<section
    {{ $attributes->merge(['class' => 'section section-content font-[family-name:var(--capell-block-font-body,inherit)]']) }}
>
    @if ($title)
        <h2
            class="mb-4 text-3xl font-[family-name:var(--capell-block-font-display,inherit)] font-bold tracking-[var(--capell-block-heading-tracking,normal)]"
        >
            {{ $title }}
        </h2>
    @endif

    <x-capell-block-library::picture
        :image="$meta['image'] ?? null"
        style="max-width:min(100%,48rem);width:auto;height:auto;max-height:32rem;object-fit:contain;margin-bottom:1.5rem;border-radius:var(--capell-block-radius,0.625rem)"
    />

    @if ($summary)
        <div class="prose max-w-[var(--capell-block-measure,68ch)] text-lg">
            @safeBlockHtml($summary)
        </div>
    @endif
</section>
