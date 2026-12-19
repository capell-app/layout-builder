@props(['count' => 0, 'pageName' => null])
<span style="opacity:0.375;">&mdash;</span>
<span
    style="display:inline-flex;flex-wrap:wrap;gap:0.5rem;"
    data-capell-section-name-badges
>
    @if ($pageName !== null)
        <x-filament::badge
            color="gray"
            icon="heroicon-o-document-text"
            :tooltip="__('capell-admin::table.page')"
            data-capell-section-page-chip
            >{{ $pageName }}</x-filament::badge
        >
    @endif
    @if ($count > 0)
        <x-filament::badge
            color="gray"
            >{{ __('capell-admin::generic.total_children', ['total' => $count]) }}</x-filament::badge
        >
    @endif
</span>
