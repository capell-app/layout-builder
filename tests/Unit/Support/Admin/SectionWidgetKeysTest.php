<?php

declare(strict_types=1);

use Capell\LayoutBuilder\Support\Admin\SectionWidgetKeys;

it('reads no component from a setting that the database returns as the word null', function (array $candidates, string $component): void {
    expect(SectionWidgetKeys::componentOf(array_values($candidates)))->toBe($component);
})->with([
    'a footer whose own setting is stored as null, on MySQL' => [[null, 'null', 'capell.widget.foundation.footer', null], 'capell.widget.foundation.footer'],
    'its own component comes first' => [['capell.widget.foundation.hero', 'null', 'capell.widget.foundation.footer', null], 'capell.widget.foundation.hero'],
    'its own setting comes before its type' => [[null, 'capell.widget.foundation.features', 'capell.widget.foundation.footer', null], 'capell.widget.foundation.features'],
    'nothing is set' => [[null, null, null, 'null'], ''],
]);
