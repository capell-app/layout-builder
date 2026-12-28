@props([
    'widgets' => [],
    'context' => [],
])

@php
    use Capell\LayoutBuilder\Actions\ContentBlocks\RenderContentBlockAction;

    if (! $widgets) {
        return '';
    }
@endphp

{{-- Each block is drawn on its own, so one that cannot be shown leaves the rest of the page as it is. --}}
@foreach (is_array($widgets) ? array_values($widgets) : [$widgets] as $widgetIndex => $widgetData)
    {!! RenderContentBlockAction::run($widgetData, $context, $attributes, $builderBlockRenderData[$widgetIndex] ?? null) !!}
@endforeach
