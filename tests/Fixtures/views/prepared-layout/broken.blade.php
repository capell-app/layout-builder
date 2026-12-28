@props(['widgetData'])
<p>Half drawn</p>
@php
    $widgetData['meta']['breaks'] === 'fails'
        ? throw new \RuntimeException('The widget fails.')
        : \Illuminate\Support\Facades\DB::select('select 1 as widget_query');
@endphp
