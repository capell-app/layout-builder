{{--
    Lets a click on the picture of a card open the address its title or button already leads to.

    The picture keeps its description. The link over it is for the pointer only: a screen reader hears the card's own
    link once, and the keyboard stops there once. Words beside the picture stay selectable. Without an address the
    picture is drawn as it is.

    Around a picture:       <x-capell-block-library::picture-link :url="$url"> ... </x-capell-block-library::picture-link>
    Over a positioned card: <x-capell-block-library::picture-link :url="$url" class="z-10" />
    A card with no other link gives a label, so the keyboard and a screen reader reach this one.
--}}
@props([
    'label' => null,
    'navigate' => false,
    'url' => null,
])

@php
    $linkClass = 'absolute inset-0 cursor-pointer transition-colors after:hidden! hover:bg-white/10! focus-visible:outline-3 focus-visible:-outline-offset-3 focus-visible:outline-[var(--foundation-focus-ring,currentColor)]';
@endphp

@if (blank($url))
    {{ $slot }}
@elseif ($slot->isEmpty())
    <a
        href="{{ $url }}"
        @if (filled($label))
            aria-label="{{ $label }}"
        @else
            tabindex="-1"
            aria-hidden="true"
        @endif
        draggable="false"
        {{ $attributes->class($linkClass) }}
        @if ($navigate) @wireNavigate @endif
    ></a>
@else
    <span {{ $attributes->class('relative block') }}>
        {{ $slot }}
        <a
            href="{{ $url }}"
            tabindex="-1"
            aria-hidden="true"
            draggable="false"
            class="{{ $linkClass }}"
            @if ($navigate) @wireNavigate @endif
        ></a>
    </span>
@endif
