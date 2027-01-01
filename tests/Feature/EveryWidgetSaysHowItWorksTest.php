<?php

declare(strict_types=1);

use Capell\Core\Support\Renderables\RenderableRegistry;
use Capell\LayoutBuilder\Enums\WidgetSourceEnum;
use Capell\LayoutBuilder\Support\Widgets\WidgetPickerCopyRegistry;

it('says of every widget what it shows and where that comes from', function (): void {
    // Bug caught: a widget is added, looks empty, and nothing says whether it fills itself or waits for somebody.
    $copy = resolve(WidgetPickerCopyRegistry::class);
    $silent = array_filter(
        array_map(strval(...), array_keys(resolve(RenderableRegistry::class)->allForType('layout-widget'))),
        static function (string $component) use ($copy): bool {
            $entry = $copy->forComponent($component);

            return $entry === null || $entry['description'] === '' || $entry['source'] === null;
        },
    );

    expect(array_values($silent))->toBe([]);
});

it('has a label and a next step for each kind, in both languages', function (WidgetSourceEnum $source, string $language): void {
    app()->setLocale($language);

    expect($source->label())->not->toBe('')->not->toContain('::')
        ->and($source->nextStep())->not->toBe('')->not->toContain('::');
})->with(WidgetSourceEnum::cases())->with(['en', 'de']);

it('reads the kind of a widget from the value a package gives, and leaves an unknown one out', function (): void {
    $copy = new WidgetPickerCopyRegistry;
    $copy->registerLines('sample.list', static fn (string $field): string => $field, 'heroicon-o-clock', null, 'automatic');
    $copy->registerLines('sample.later', static fn (string $field): string => $field, 'heroicon-o-clock', null, 'a kind of a later version');

    expect($copy->forComponent('sample.list')['source'] ?? null)->toBe(WidgetSourceEnum::Automatic)
        ->and($copy->forComponent('sample.later')['source'] ?? null)->toBeNull();
});
