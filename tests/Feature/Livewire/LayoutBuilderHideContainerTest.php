<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\RenderedHtml;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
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
        ->and($rendered->count($canvasPromo . '//button[@data-clb-preview-action="toggle-hidden"][@aria-label="Show this area"]'))->toBe(1);

    $component->call('saveLayout');

    expect(data_get($layout->refresh()->containers, 'promo.meta.hidden'))->toBeTrue()
        ->and(data_get($layout->containers, 'promo.widgets.0.widget_key'))->toBe('promo-banner')
        ->and(data_get($layout->containers, 'main.meta.hidden'))->toBeNull();
});

it('brings a hidden container back with undo, and with Show this area', function (): void {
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

it('tells the editor a container was hidden and offers Undo that shows it again', function (): void {
    test()->actingAsAdmin();
    $layout = hideContainerLayout();

    $component = Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->call('toggleContainerHidden', 'promo')
        ->assertSet('containers.promo.meta.hidden', true);

    resolve(NotificationMailbox::class)->flush();
    $notifications = new Notifications;
    $notifications->mount();
    $notifications->pullNotifications();

    $notification = null;

    foreach ($notifications->notifications as $sent) {
        if ($sent instanceof Notification && $sent->getTitle() === __('capell-layout-builder::message.container_hidden_toast', ['container' => 'Promo'])) {
            $notification = $sent;
        }
    }

    $builder = $component->instance();
    assert($builder instanceof LayoutBuilder);
    $undo = $notification?->getActions()[0] ?? null;
    expect($undo)->toBeInstanceOf(Action::class);
    assert($undo instanceof Action);

    // Bug caught: Hide acted in one click with no notice and no way back short of finding Show.
    expect($notification)->not->toBeNull()
        ->and($undo->getName())->toBe('undo')
        ->and($undo->getLabel())->toBe(__('capell-layout-builder::button.undo'))
        ->and($undo->getEvent())->toBe('show-hidden-container')
        ->and($undo->getDispatchDirection())->toBe('to')
        ->and($undo->getDispatchToComponent())->toBe($builder->getName())
        ->and($undo->getEventData())->toBe(['containerKey' => 'promo', 'builderId' => $builder->getId()]);

    $component->dispatch('show-hidden-container', containerKey: 'promo', builderId: $builder->getId())
        ->assertSet('containers.promo.meta.hidden', null);
});

it('ignores an Undo addressed to another builder on the page', function (): void {
    test()->actingAsAdmin();
    $layout = hideContainerLayout();

    Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->call('toggleContainerHidden', 'promo')
        ->dispatch('show-hidden-container', containerKey: 'promo', builderId: 'some-other-builder')
        ->assertSet('containers.promo.meta.hidden', true);
});

it('names the container by its own name in the Hide notice', function (): void {
    test()->actingAsAdmin();
    $layout = Layout::factory()->create(['containers' => [
        'main' => ['widgets' => []],
        'promo' => ['meta' => ['name' => 'Spring offer strip'], 'widgets' => []],
    ]]);

    Livewire::test(LayoutBuilder::class, ['layout' => $layout])->call('toggleContainerHidden', 'promo');

    resolve(NotificationMailbox::class)->flush();
    $notifications = new Notifications;
    $notifications->mount();
    $notifications->pullNotifications();

    $titles = collect($notifications->notifications)->map(fn ($n): ?string => $n instanceof Notification ? $n->getTitle() : null)->all();

    expect($titles)->toContain('Hid Spring offer strip.');
});

it('does not hide a container again when Undo is used twice', function (): void {
    test()->actingAsAdmin();
    $layout = hideContainerLayout();

    Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->call('toggleContainerHidden', 'promo')
        ->dispatch('show-hidden-container', containerKey: 'promo')
        ->dispatch('show-hidden-container', containerKey: 'promo')
        ->assertSet('containers.promo.meta.hidden', null);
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
        // The canvas offers Hide on the detached container only: once in its bar, once in the menu a narrow area shows instead.
        ->and($rendered->count($canvasToggle('Promo')))->toBe(0)
        ->and($rendered->count($canvasToggle('Main') . '[@role="menuitem"]'))->toBe(1)
        ->and($rendered->count($canvasToggle('Main') . '[not(@role="menuitem")]'))->toBe(1);
});
