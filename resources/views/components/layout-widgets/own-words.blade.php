{{-- Prepared cards stand in place of the view of a widget that lists things, so its own words and picture come above them. --}}
@props(['widget'])

@php
    use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
    use Capell\LayoutBuilder\Enums\WidgetGeneralFieldEnum;
    use Capell\LayoutBuilder\Enums\WidgetSourceEnum;
    use Capell\LayoutBuilder\Support\Widgets\EmptyWidgetRules;

    $component = WidgetComponentEnum::tryFrom((string) $widget->getMetaComponent());
    $drawsWords = $component?->source() === WidgetSourceEnum::Chosen && in_array(WidgetGeneralFieldEnum::Words, $component->draws(), true);
    $title = $drawsWords ? $widget->translation?->title : null;
    $content = $drawsWords ? $widget->translation?->content : null;

    // A heading the widget was installed with was never on the page, so it does not turn up there now.
    if (in_array($title, resolve(EmptyWidgetRules::class)->installedTexts(), true)) {
        $title = null;
    }
@endphp

@if ($drawsWords && (filled($title) || filled($content) || $widget->image))
    <div
        class="capell-sections"
        style="display: grid; gap: 1.5rem; padding-top: 1.5rem"
    >
        @if (filled($title) || filled($content))
            <x-capell::content
                :compact="true"
                :content="$content"
                :content-type="$widget->blueprint?->content_structure"
                :block-media-owner="$widget"
                :title="$title"
                heading-tag="h2"
                :text-align="$widget->getMeta('align')"
                :heading-size="$widget->getMeta('heading_size')"
                :heading-style="$widget->getMeta('heading_style')"
            />
        @endif

        <x-capell-layout-builder::layout-widgets.own-picture :$widget />
    </div>
@endif
