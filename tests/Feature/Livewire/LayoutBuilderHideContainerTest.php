<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\RenderedHtml;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

function hideContainerLayout(): Layout
{
    $widget = Widget::factory()->create(['key' => 'promo-banner', 'name' => 'Promo banner']);

    return Layout::factory()->create(['containers' => [
        'main' => ['widgets' => []],
        'promo' => ['meta' => ['colspan' => 12], 'widgets' => [['widget_key' => $widget->key, 'occurrence' => 1]]],
    ]]);
}

it('hides a container from visitors, marks it Hidden in the tree and on the canvas, and saves it with the layout', function (): void {
    test()->actingAsAdmin();
    $layout = hideContainerLayout();

    $component = Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->call('showAdvancedLayout')
        ->call('toggleContainerHidden', 'promo')
        ->assertSet('layoutModified', true)
        ->assertSet('containers.promo.meta.hidden', true);

    $rendered = new RenderedHtml($component->html());
    $panel = '//aside[contains(@class, "layout-builder-visual-panel-tree")]';
    $treeRow = $panel . '//*[@data-layout-builder-tree-item="promo"]//button[contains(@class, "layout-builder-tree-row-container")]';

    $canvasPromo = '//section[@data-clb-preview-node-type="container"][.//h3[normalize-space()="Promo"]]';

    // The marker is a word, not a colour, in both the tree and the canvas.
    expect(trim($rendered->element($treeRow . '//*[@data-layout-builder-hidden-marker]')->textContent))->toBe('Hidden')
        ->and($rendered->count($panel . '//*[@data-layout-builder-tree-item="main"]//*[@data-layout-builder-hidden-marker]'))->toBe(0)
        ->and($rendered->count($canvasPromo . '//*[@data-clb-preview-hidden-marker][normalize-space()="Hidden"]'))->toBe(1)
        ->and($rendered->count($canvasPromo . '//button[@data-clb-preview-action="toggle-hidden"][@aria-label="Show container"]'))->toBe(1);

    $component->call('saveLayout');

    expect(data_get($layout->refresh()->containers, 'promo.meta.hidden'))->toBeTrue()
        ->and(data_get($layout->containers, 'promo.widgets.0.widget_key'))->toBe('promo-banner')
        ->and(data_get($layout->containers, 'main.meta.hidden'))->toBeNull();
});

it('brings a hidden container back with undo, and with Show container', function (): void {
    test()->actingAsAdmin();
    $layout = hideContainerLayout();

    $component = Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->call('toggleContainerHidden', 'promo')
        ->assertSet('containers.promo.meta.hidden', true)
        ->call('undoLayoutMutation')
        ->assertSet('containers.promo.meta.hidden', null)
        ->call('redoLayoutMutation')
        ->assertSet('containers.promo.meta.hidden', true)
        ->call('toggleContainerHidden', 'promo')
        ->call('saveLayout');

    expect($component->get('containers.promo.meta.hidden'))->toBeNull()
        ->and(data_get($layout->refresh()->containers, 'promo.meta'))->toBe(['colspan' => 12]);
});

it('keeps a hidden container hidden when its settings are saved', function (): void {
    test()->actingAsAdmin();
    $layout = hideContainerLayout();

    Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->call('toggleContainerHidden', 'promo')
        ->callAction(TestAction::make('editContainer')->arguments(['containerKey' => 'promo']), data: [
            'key' => 'promo',
            'meta' => ['area' => 'main', 'colspan' => 6],
        ])
        ->assertHasNoActionErrors()
        ->assertSet('containers.promo.meta.colspan', 6)
        ->assertSet('containers.promo.meta.hidden', true);
});

it('refuses to hide a container for someone who may not change the layout', function (): void {
    Permission::findOrCreate('EditContent:Layout');
    Permission::findOrCreate('EditLayout:Layout');
    Permission::findOrCreate('Update:Layout');
    test()->actingAs(test()->createUserWithPermission('EditContent:Layout'));
    $layout = hideContainerLayout();

    Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->call('toggleContainerHidden', 'promo')
        ->assertForbidden();

    expect(data_get($layout->refresh()->containers, 'promo.meta'))->toBe(['colspan' => 12]);
});

it('refuses to hide a container kept in step with a linked preset', function (): void {
    test()->actingAsAdmin();
    $layout = Layout::factory()->create(['containers' => [
        'main' => ['widgets' => []],
        'promo' => [
            'widgets' => [],
            'meta' => ['preset' => ['preset_id' => 1, 'preset_item_id' => 'promo-item', 'key' => 'promo', 'locked' => true]],
        ],
    ]]);
    $component = Livewire::test(LayoutBuilder::class, ['layout' => $layout])->call('showAdvancedLayout');
    $rendered = new RenderedHtml($component->html());
    $canvasToggle = static fn (string $title): string => '//section[@data-clb-preview-node-type="container"][.//h3[normalize-space()="' . $title . '"]]//button[@data-clb-preview-action="toggle-hidden"]';

    expect(fn (): mixed => $component->call('toggleContainerHidden', 'promo'))
        ->toThrow(LogicException::class, 'Detach the linked preset before changing this container.')
        ->and($component->get('containers.promo.meta.hidden'))->toBeNull()
        // The canvas offers Hide on the detached container only.
        ->and($rendered->count($canvasToggle('Promo')))->toBe(0)
        ->and($rendered->count($canvasToggle('Main')))->toBe(1);
});
