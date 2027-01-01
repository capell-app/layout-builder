@props(['widget'])

@php
    use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
    use Capell\LayoutBuilder\Enums\WidgetGeneralFieldEnum;

    $drawsPicture = in_array(WidgetGeneralFieldEnum::Picture, WidgetComponentEnum::tryFrom((string) $widget->getMetaComponent())?->draws() ?? [], true);
@endphp

@if ($drawsPicture && $widget->image)
    <div style="display: flex; justify-content: center">
        <x-capell::media
            :media="$widget->image"
            format="webp"
            size="xl"
            fit="fit"
            loading="lazy"
            style="max-width: 100%; max-height: 32rem; object-fit: contain"
        />
    </div>
@endif
