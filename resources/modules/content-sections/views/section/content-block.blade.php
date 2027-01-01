{{--
    One content block with its pictures, placed as chosen in the editor. It is drawn after the words of the block have
    been cleaned, because cleaning removes the classes that place a picture. The styles are in BlockThemeTokens.
--}}
@php
    /** @var list<\Capell\ContentSections\Data\SectionMediaData> $pictures */
    $chosen = in_array($alignment, ['top', 'bottom', 'left', 'right'], true) ? ' capell-block-' . $alignment : '';
    $beside = in_array($alignment, ['left', 'right'], true);
@endphp

<div class="capell-block{{ $chosen }}">
    @if ($after)
        <div class="capell-block-words"><!--words--></div>
    @endif

    <div class="capell-block-pictures">
        @foreach ($pictures as $picture)
            <img
                src="{{ $picture->url }}"
                alt="{{ $picture->alt }}"
                @if ($picture->width && $picture->height) width="{{ $picture->width }}" height="{{ $picture->height }}" @endif
                @if ($picture->srcset) srcset="{{ $picture->srcset }}" sizes="{{ $beside ? '(min-width: 48rem) 16rem, 100vw' : '(min-width: 48rem) 48rem, 100vw' }}" @endif
                loading="lazy"
                decoding="async"
            />
        @endforeach
    </div>

    @if (! $after)
        <div class="capell-block-words"><!--words--></div>
    @endif
</div>
