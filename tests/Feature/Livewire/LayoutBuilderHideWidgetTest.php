<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\RenderedHtml;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

/** @param  array<string, mixed>  $meta */
function hideWidgetLayout(array $meta = []): Layout
{
    Widget::factory()->create(['key' => 'opening-hours', 'name' => 'Opening hours']);
    Widget::factory()->create(['key' => 'reviews', 'name' => 'Reviews']);

    return Layout::factory()->create(['containers' => ['main' => ['meta' => $meta, 'widgets' => [
        ['widget_key' => 'opening-hours', 'occurrence' => 1, 'meta' => ['html_class' => 'kept']],
        ['widget_key' => 'reviews', 'occurrence' => 1],
    ]]]]);
}

/** @return list<array<array-key, mixed>> what the panel and the canvas know about each widget */
function hideWidgetActions(string $html): array
{
    $payload = new RenderedHtml($html)->element('//script[@x-ref="previewWidgetActionsPayload"]')->textContent;

    return array_values(array_filter((array) json_decode($payload, true, flags: JSON_THROW_ON_ERROR), is_array(...)));
}

it('hides one widget, says so in the tree and the rows, and saves it with the layout', function (): void {
    test()->actingAsAdmin();
    $layout = hideWidgetLayout();

    $component = Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->call('showAdvancedLayout')
        ->call('toggleWidgetHidden', 'main', 0)
        ->assertSet('layoutModified', true)
        ->assertSet('containers.main.widgets.0.meta', ['html_class' => 'kept', 'hidden' => true])
        ->assertSet('containers.main.widgets.1.meta.hidden', null);

    $rendered = new RenderedHtml($component->html());
    $treeRow = '//aside[contains(@class, "layout-builder-visual-panel-tree")]//button[@data-layout-builder-tree-widget]';
    $row = '//article[contains(@class, "is-hidden")]';

    expect($rendered->count($treeRow))->toBe(2)
        ->and($rendered->count($treeRow . '//*[@data-layout-builder-hidden-marker][normalize-space()="Hidden"]'))->toBe(1)
        ->and($rendered->count($row))->toBe(1)
        ->and($rendered->count($row . '//button[@data-clb-preview-action="toggle-hidden"][normalize-space()="Show it again"]'))->toBe(1)
        ->and($rendered->count('//article//button[@data-clb-preview-action="toggle-hidden"][normalize-space()="Hide on the page"]'))->toBe(1)
        ->and(array_column(hideWidgetActions($component->html()), 'isHidden'))->toBe([true, false])
        ->and(array_column(hideWidgetActions($component->html()), 'canToggleHidden'))->toBe([true, true]);

    $component->call('saveLayout');

    expect(data_get($layout->refresh()->containers, 'main.widgets.0.meta'))->toBe(['html_class' => 'kept', 'hidden' => true])
        ->and(data_get($layout->containers, 'main.widgets.1.widget_key'))->toBe('reviews');
});

it('brings a hidden widget back with undo, and with Show it again, as it was', function (): void {
    test()->actingAsAdmin();
    $layout = hideWidgetLayout();

    Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->call('toggleWidgetHidden', 'main', 0)
        ->call('undoLayoutMutation')
        ->assertSet('containers.main.widgets.0.meta.hidden', null)
        ->call('redoLayoutMutation')
        ->assertSet('containers.main.widgets.0.meta.hidden', true)
        ->call('toggleWidgetHidden', 'main', 0)
        ->call('saveLayout');

    expect(data_get($layout->refresh()->containers, 'main.widgets.0.meta'))->toBe(['html_class' => 'kept']);
});

it('keeps a hidden widget hidden when it is moved or its settings here are saved', function (): void {
    test()->actingAsAdmin();

    Livewire::test(LayoutBuilder::class, ['layout' => hideWidgetLayout()])
        ->call('toggleWidgetHidden', 'main', 0)
        ->call('editLayoutWidget', 'main', 0, ['html_class' => 'changed'])
        ->call('moveWidgetDown', 'main', 0)
        ->assertSet('containers.main.widgets.1.meta.html_class', 'changed')
        ->assertSet('containers.main.widgets.1.meta.hidden', true)
        ->assertSet('containers.main.widgets.0.meta.hidden', null);
});

it('refuses to hide a widget for someone who may not change the layout', function (): void {
    Permission::findOrCreate('EditContent:Layout');
    Permission::findOrCreate('EditLayout:Layout');
    Permission::findOrCreate('Update:Layout');
    test()->actingAs(test()->createUserWithPermission('EditContent:Layout'));
    $layout = hideWidgetLayout();

    Livewire::test(LayoutBuilder::class, ['layout' => $layout])->call('toggleWidgetHidden', 'main', 0)->assertForbidden();

    expect(data_get($layout->refresh()->containers, 'main.widgets.0.meta'))->toBe(['html_class' => 'kept']);
});

it('refuses to hide a widget in an area kept in step with a linked preset, and does not offer it', function (): void {
    test()->actingAsAdmin();
    $layout = hideWidgetLayout(['preset' => ['preset_id' => 1, 'preset_item_id' => 'main-item', 'key' => 'main', 'locked' => true]]);
    $component = Livewire::test(LayoutBuilder::class, ['layout' => $layout])->call('showAdvancedLayout');

    expect(array_column(hideWidgetActions($component->html()), 'canToggleHidden'))->toBe([false, false])
        ->and(fn (): mixed => $component->call('toggleWidgetHidden', 'main', 0))
        ->toThrow(LogicException::class, 'Detach the linked preset before changing this container.');
});

it('changes nothing for a widget that is not there any more', function (): void {
    test()->actingAsAdmin();

    Livewire::test(LayoutBuilder::class, ['layout' => hideWidgetLayout()])
        ->call('toggleWidgetHidden', 'main', 7)
        ->assertSet('layoutModified', false);
});
