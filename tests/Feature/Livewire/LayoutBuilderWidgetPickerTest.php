<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Enums\LayoutTypeEnum;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Livewire\Filament\WidgetPicker;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\WidgetExtensions\WidgetExtensionRegistry;
use Capell\LayoutBuilder\Tests\Fixtures\WidgetExtensions\ExampleFilamentWidget;
use Capell\LayoutBuilder\Tests\Fixtures\WidgetExtensions\ExampleWidgetExtensionDefinition;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function pickerWidget(string $name, string $blueprintKey, array $attributes = []): Widget
{
    $blueprint = Blueprint::query()->where('type', LayoutTypeEnum::Widget->value)->where('key', $blueprintKey)->first()
        ?? Blueprint::factory()->type(LayoutTypeEnum::Widget->value)->create(['key' => $blueprintKey]);

    return Widget::factory()->create([
        'name' => $name,
        'blueprint_id' => $blueprint->getKey(),
        'status' => true,
        ...$attributes,
    ]);
}

it('opens on the eight most used enabled widgets and finds the rest by search', function (): void {
    $used = pickerWidget('Used everywhere', 'default');
    pickerWidget('Retired banner', 'hero', ['status' => false]);

    foreach (range(1, 8) as $number) {
        pickerWidget(sprintf('Spare widget %02d', $number), 'default');
    }

    pickerWidget('Zebra crossing', 'default');

    Layout::factory()->create([
        'containers' => ['main' => ['widgets' => [['widget_key' => $used->key, 'occurrence' => 1]]]],
    ]);

    $picker = Livewire::test(WidgetPicker::class, ['area' => 'main'])
        ->assertOk()
        ->assertSeeInOrder(['Used everywhere', 'Spare widget 01', 'Spare widget 07'])
        ->assertDontSee('Spare widget 08')
        ->assertDontSee('Zebra crossing')
        ->assertDontSee('Retired banner')
        ->assertDontSee(__('capell-layout-builder::table.widget_category_suggested'))
        ->assertSee('Browse all 11 widgets');

    // PostgreSQL rejects ORDER BY on a column selected twice; SQLite and MariaDB accept it.
    $instance = $picker->instance();
    assert($instance instanceof WidgetPicker);
    $sql = (string) $instance->getFilteredSortedTableQuery()?->toSql();

    expect(preg_match_all('/\bas\s+[`"\[]?layouts_count[`"\]]?/i', $sql))->toBe(1);

    $picker->set('tableSearch', 'Zebra')
        ->assertSee('Zebra crossing')
        ->assertDontSee('Spare widget 01')
        ->assertDontSee('Browse all 11 widgets');

    $picker->set('tableSearch', '')
        ->call('browseAllWidgets')
        ->assertSee('Zebra crossing')
        ->assertSee('Retired banner')
        ->assertDontSee('Browse all 11 widgets');
});

it('groups picker cards with the suggestions for the area first and describes each one', function (): void {
    pickerWidget('Article text', 'default', ['admin' => ['notes' => 'Formatted text for the page body.']]);
    pickerWidget('Site menu', 'navigation');
    pickerWidget('Photo strip', 'image-gallery');

    Livewire::test(WidgetPicker::class, ['area' => 'header'])
        ->call('browseAllWidgets')
        ->assertOk()
        ->assertSeeInOrder([
            'Suggested for this area',
            'Site menu',
            'Content',
            'Article text',
            'Formatted text for the page body.',
            'Media',
            'Photo strip',
        ])
        ->assertSee('Adds Site menu to this area.')
        ->assertDontSeeHtml('fi-ta-record-checkbox');
});

it('adds a widget with one click through the open Add widget action', function (): void {
    $widget = pickerWidget('Site menu', 'navigation');
    $disabled = pickerWidget('Retired banner', 'hero', ['status' => false]);

    $picker = Livewire::test(WidgetPicker::class, ['area' => 'main'])
        ->callTableAction('pick', $widget);

    $scripts = json_encode($picker->effects['xjs'] ?? [], JSON_THROW_ON_ERROR);

    expect($scripts)
        ->toContain('$wire.$parent.callMountedAction(')
        ->toContain(substr(json_encode(json_encode(['widget' => $widget->getKey()], JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR), 1, -1));

    $disabledPick = Livewire::test(WidgetPicker::class, ['area' => 'main'])
        ->callTableAction('pick', $disabled);

    expect($disabledPick->effects['xjs'] ?? [])->toBe([]);

    $existing = Widget::factory()->create();
    $layout = Layout::factory()->create([
        'containers' => ['main' => ['widgets' => [['widget_key' => $existing->key, 'occurrence' => 1]]]],
    ]);

    Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->callAction('addWidget', arguments: ['containerKey' => 'main', 'widget' => $widget->getKey()])
        ->assertHasNoActionErrors()
        ->assertSet('containers.main.widgets.0.widget_key', $existing->key)
        ->assertSet('containers.main.widgets.1.widget_key', $widget->key)
        ->callAction('addWidget', arguments: ['containerKey' => 'main', 'widget' => $disabled->getKey()])
        ->assertNotified(__('capell-layout-builder::message.widget_unavailable'))
        ->assertCount('containers.main.widgets', 2);
});

it('refuses to replace a missing block with a disabled widget', function (): void {
    $first = Widget::factory()->create();
    $disabled = pickerWidget('Retired banner', 'hero', ['status' => false]);
    $layout = Layout::factory()->create([
        'containers' => ['main' => ['widgets' => [
            ['widget_key' => $first->key, 'occurrence' => 1],
            ['widget_key' => 'removed-package-widget', 'occurrence' => 1],
        ]]],
    ]);

    Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->call('replaceMissingWidget', 'main', 1, $disabled->getKey())
        ->assertNotified(__('capell-layout-builder::message.widget_unavailable'))
        ->assertCount('containers.main.widgets', 2)
        ->assertSet('containers.main.widgets.1.widget_key', 'removed-package-widget');
});

it('keeps a layout with a deleted widget editable as a missing block that can be replaced or removed', function (): void {
    $first = Widget::factory()->create();
    $last = Widget::factory()->create();
    $replacement = pickerWidget('Replacement text', 'default');
    $layout = Layout::factory()->create([
        'containers' => ['main' => ['widgets' => [
            ['widget_key' => $first->key, 'occurrence' => 1],
            ['widget_key' => 'removed-package-widget', 'occurrence' => 1],
            ['widget_key' => $last->key, 'occurrence' => 1],
        ]]],
    ]);

    Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->assertOk()
        ->call('showAdvancedLayout')
        ->assertSee('Missing block')
        ->assertSee('The widget removed-package-widget was deleted or its package was removed.')
        ->assertSee('Replace')
        ->assertActionHidden(TestAction::make('editWidget')->arguments(['containerKey' => 'main', 'widgetIndex' => 1]))
        ->assertActionVisible(TestAction::make('editWidget')->arguments(['containerKey' => 'main', 'widgetIndex' => 0]))
        ->callAction('addWidget', arguments: [
            'containerKey' => 'main',
            'position' => 1,
            'replaceIndex' => 1,
            'widget' => $replacement->getKey(),
        ])
        ->assertHasNoActionErrors()
        ->assertSet('containers.main.widgets.0.widget_key', $first->key)
        ->assertSet('containers.main.widgets.1.widget_key', $replacement->key)
        ->assertSet('containers.main.widgets.2.widget_key', $last->key)
        ->assertDontSee('Missing block');

    $builder = Livewire::test(LayoutBuilder::class, ['layout' => $layout->refresh()])
        ->callAction('removeWidget', arguments: ['containerKey' => 'main', 'widgetIndex' => 1])
        ->assertHasNoActionErrors()
        ->callAction('removeWidget', arguments: ['containerKey' => 'main', 'widgetIndex' => 0])
        ->assertHasNoActionErrors()
        ->callAction('saveLayout');

    $savedWidgets = data_get($layout->refresh()->containers, 'main.widgets');

    expect(is_array($savedWidgets) ? array_column($savedWidgets, 'widget_key') : null)
        ->toBe([$last->key]);

    $builder->assertDontSee('Missing block');
});

it('names a block an extension places by type instead of calling it missing', function (): void {
    // Catches: a fresh install's header showing "Missing block (widget Unknown was deleted)" for the theme's sign-in menu.
    $definition = ExampleWidgetExtensionDefinition::make();
    resolve(WidgetExtensionRegistry::class)->register($definition);
    $layout = Layout::factory()->create([
        'containers' => ['header' => ['widgets' => [
            ['type' => $definition->key, 'data' => ['__capell' => ['instance_id' => 'header-slideshow', 'state_version' => 2]]],
        ]]],
    ]);

    $label = ExampleFilamentWidget::make()->getLabel();
    expect($label)->toBeString()->not->toBe('');

    Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->assertOk()
        ->call('showAdvancedLayout')
        ->assertSee(is_string($label) ? $label : '')
        ->assertSee(__('capell-layout-builder::message.extension_widget_description'))
        ->assertDontSee('Missing block')
        ->assertDontSee('was deleted or its package was removed');
});

it('still reports a block whose type no extension provides as missing', function (): void {
    $layout = Layout::factory()->create([
        'containers' => ['header' => ['widgets' => [['type' => 'capell-app.removed-extension']]]],
    ]);

    Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->call('showAdvancedLayout')
        ->assertSee('Missing block');
});
