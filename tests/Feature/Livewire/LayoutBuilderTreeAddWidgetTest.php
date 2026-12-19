<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\RenderedHtml;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('puts an Add widget button in each container of the tree that opens the picker for that container', function (): void {
    test()->actingAsAdmin();

    $widget = Widget::factory()->create(['key' => 'intro', 'name' => 'Intro']);
    $layout = Layout::factory()->create(['containers' => [
        'main' => ['widgets' => [['widget_key' => $widget->key, 'occurrence' => 1]]],
        'sidebar' => ['widgets' => []],
    ]]);

    $component = Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->call('showAdvancedLayout');

    $rendered = new RenderedHtml($component->html());
    // The tree is drawn twice: in the side panel, and in the drawer narrow screens open.
    $buttons = '//aside[contains(@class, "layout-builder-visual-panel-tree")]//button[@data-layout-builder-action="tree-add-widget"]';

    expect($rendered->count('//*[@data-layout-builder-surface="visual-editor"]'))->toBe(1)
        ->and($rendered->count($buttons))->toBe(2)
        ->and($rendered->count('//*[@data-layout-builder-surface="structure-drawer"]//button[@data-layout-builder-action="tree-add-widget"]'))->toBe(2)
        ->and($rendered->element($buttons . '[@data-layout-builder-container="main"]')->getAttribute('aria-label'))->toBe('Add a widget to Main')
        ->and($rendered->element($buttons . '[@data-layout-builder-container="sidebar"]')->getAttribute('wire:click'))
        ->toContain("mountAction('addWidget'")->toContain('sidebar')
        // The tree selects a container on Enter or Space; the button keeps those keys for itself.
        ->and($rendered->element($buttons . '[@data-layout-builder-container="main"]')->hasAttribute('x-on:keydown.enter.stop'))->toBeTrue()
        ->and($rendered->element($buttons . '[@data-layout-builder-container="main"]')->hasAttribute('x-on:keydown.space.stop'))->toBeTrue();

    $component->call('mountAction', 'addWidget', ['containerKey' => 'sidebar'])
        ->assertActionMounted('addWidget');
});

it('leaves the Add widget button out of a container kept in step with a linked preset', function (): void {
    test()->actingAsAdmin();

    $layout = Layout::factory()->create(['containers' => [
        'main' => ['widgets' => []],
        'promo' => [
            'widgets' => [],
            'meta' => ['preset' => ['preset_id' => 1, 'preset_item_id' => 'promo-item', 'key' => 'promo', 'locked' => true]],
        ],
    ]]);

    $component = Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->call('showAdvancedLayout');
    $rendered = new RenderedHtml($component->html());
    $panel = '//aside[contains(@class, "layout-builder-visual-panel-tree")]';

    $builder = $component->instance();
    throw_unless($builder instanceof LayoutBuilder, RuntimeException::class, 'Expected the layout builder.');

    expect($builder->containerIsLinkedToPreset('promo'))->toBeTrue()
        ->and($rendered->count($panel . '//*[@data-layout-builder-tree-container]'))->toBe(2)
        ->and($rendered->count($panel . '//button[@data-layout-builder-action="tree-add-widget"][@data-layout-builder-container="main"]'))->toBe(1)
        ->and($rendered->count($panel . '//button[@data-layout-builder-action="tree-add-widget"][@data-layout-builder-container="promo"]'))->toBe(0);
});
