@php
    use Illuminate\Contracts\Support\Htmlable;

    $text = static fn (mixed $words): string => trim($words instanceof Htmlable ? strip_tags($words->toHtml()) : (string) $words);
@endphp

@include('capell-layout-builder::filament.components.inspector-group-frame', [
    'name' => $text($getHeading()),
    'value' => $text($getDescription()),
    'fields' => [$getChildSchema()],
    'attributes' => $getExtraAttributeBag(),
])
