<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\RenderedDocument;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('renders the inspector actions as native Filament buttons without the custom button styles', function (): void {
    test()->actingAsAdmin();

    $widget = Widget::factory()->create();
    $layout = Layout::factory()->create([
        'containers' => ['main' => ['widgets' => [['widget_key' => $widget->key, 'occurrence' => 1]]]],
    ]);

    $html = Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->call('showAdvancedLayout')
        ->call('openInspectorWidget', 'main', 0)
        ->html();
    $document = new RenderedDocument($html);

    foreach (['layout-builder-inspector-action', 'layout-builder-inspector-save-button'] as $hook) {
        $buttons = $document->elements('//*[self::button or self::a][contains(concat(" ", normalize-space(@class), " "), " ' . $hook . ' ")]');

        expect($buttons)->not->toBe([]);

        foreach ($buttons as $button) {
            expect(' ' . $button->getAttribute('class') . ' ')->toContain(' fi-btn ');
        }
    }

    $css = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/css/layout-builder/admin/capell-layout-filament.css');

    expect($css)
        ->not->toMatch('/\\.layout-builder-inspector-(action|save-button)(?![a-z.-])/')
        ->not->toContain('.layout-container-widget')
        ->toContain('.layout-builder-inspector-action.is-loading::after');
});

it('draws the two buttons above the layout structure like the other buttons, also in dark mode', function (): void {
    // Catches: two plain white boxes on the dark panel.
    $css = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/css/layout-builder/admin/capell-layout-filament.css');
    $buttons = '\\.layout-builder-tree-header-actions\\s+:where\\(\\.fi-icon-btn, \\.layout-builder-tree-collapse-button\\)';

    expect($css)
        ->toMatch('/\\.dark\\s+' . $buttons . ' \\{\\s+background: rgba\\(255, 255, 255, 0\\.05\\);/')
        // An !important here would win over the dark rule.
        ->not->toMatch('/tree-header-actions[^{}]*\\{[^}]*!important/');
});
