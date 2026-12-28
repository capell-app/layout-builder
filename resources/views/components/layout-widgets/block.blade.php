<x-capell-layout-builder::layout-widgets.runtime-wrapper
    :settings="$settings"
    :resource-public-ids="$resourcePublicIds"
>
    @if ($blockComponent !== null)
        <x-dynamic-component
            :component="$blockComponent"
            :attributes="$blockAttributes"
            :$context
        />
    @else
        {!! $html !!}
    @endif
    <x-capell::interactions
        class="mt-4"
        :triggers="$interactions"
    />
</x-capell-layout-builder::layout-widgets.runtime-wrapper>
