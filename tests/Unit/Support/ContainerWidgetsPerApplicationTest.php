<?php

declare(strict_types=1);

use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\CapellLayoutManager;

it('keeps the widgets of a page while its application lives', function (): void {
    CapellLayoutManager::storeContainerWidget('main', 'latest-pages', new Widget);

    expect(CapellLayoutManager::getContainerWidgets())->toHaveCount(1);
});

it('starts a new application without the widgets of a page the last one drew', function (): void {
    expect(CapellLayoutManager::getContainerWidgets())->toBeEmpty();
})->depends('it keeps the widgets of a page while its application lives');
