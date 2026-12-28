<?php

declare(strict_types=1);

use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\OwnSectionWidgetRegistry;

it('knows the widgets that draw their own sections by their component', function (): void {
    $registry = (new OwnSectionWidgetRegistry)->register('example.own-sections');

    expect($registry->draws(new Widget(['component' => 'example.own-sections'])))->toBeTrue()
        ->and($registry->draws(new Widget(['meta' => ['component' => 'example.own-sections']])))->toBeTrue()
        ->and($registry->draws(new Widget(['component' => 'capell.widget.default'])))->toBeFalse();
});
