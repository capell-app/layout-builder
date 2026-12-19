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
        ->html();
    $document = new RenderedDocument($html);

    foreach (['layout-builder-inspector-action', 'layout-builder-inspector-action-danger', 'layout-builder-inspector-row-button'] as $hook) {
        $buttons = $document->elements('//button[contains(concat(" ", normalize-space(@class), " "), " ' . $hook . ' ")]');

        expect($buttons)->not->toBe([]);

        foreach ($buttons as $button) {
            expect(' ' . $button->getAttribute('class') . ' ')->toContain(' fi-btn ');
        }
    }

    $css = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/css/layout-builder/admin/capell-layout-filament.css');

    expect($css)
        ->not->toMatch('/\\.layout-builder-inspector-(action|row-button)(?![a-z.-])/')
        ->not->toContain('.layout-container-widget')
        ->toContain('.layout-builder-inspector-action.is-loading::after');
});
