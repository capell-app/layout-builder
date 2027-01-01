<?php

declare(strict_types=1);

use Capell\ContentSections\Models\Section;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
    CapellCore::forcePackageInstalled('capell-app/publishing-studio', false);
});

function headingInPanel(Widget $widget): string
{
    return 'inspectorWidgetData.translations.record-' . $widget->translations()->sole()->id . '.title';
}

/**
 * Three widgets in one area and one in another. The second, `quote`, is open with typed words that are not saved.
 *
 * @return array{Testable, array<string, Widget>, Section, string}
 */
function openPanelFixture(): array
{
    $widgets = [];

    foreach (['hero', 'quote', 'prices', 'aside'] as $key) {
        $widgets[$key] = Widget::factory()->create(['key' => $key, 'name' => 'Stored ' . $key]);
        Translation::factory()->translatable($widgets[$key])->create(['title' => 'Stored ' . $key]);
    }

    $section = Section::factory()->create();
    $section->translations()->delete();
    Translation::factory()->translatable($section)->create(['title' => 'Stored words']);
    WidgetAsset::factory()->widget($widgets['quote'])->asset($section)->occurrence(1)->create(['order' => 1]);

    $place = static fn (string $key): array => ['widget_key' => $key, 'occurrence' => 1];
    $layout = Layout::factory()->create(['containers' => [
        'main' => ['widgets' => [$place('hero'), $place('quote'), $place('prices')]],
        'side' => ['widgets' => [$place('aside')]],
    ]]);

    $component = Livewire::test(LayoutBuilder::class, ['layout' => $layout])->call('openInspectorWidget', 'main', 1);
    $translations = (array) data_get($component->get('inspectorWordsData'), 'asset.translations');
    $words = 'inspectorWordsData.asset.translations.' . array_key_first($translations) . '.title';

    $component->set(headingInPanel($widgets['quote']), 'Typed heading')->set($words, 'Typed words');

    return [$component, $widgets, $section, $words];
}

it('keeps the open widget and what is typed in its panel when widgets change place', function (string $method, array $arguments, string $container, int $index): void {
    // Bug caught: the panel stayed on the place, showed the neighbour, and the next save went to the wrong widget.
    [$component, $widgets, $section, $words] = openPanelFixture();
    $handle = $component->get('selectedPreviewNodeHandle');

    $component->call($method, ...$arguments)
        ->assertSet('inspectorWidgetId', $widgets['quote']->getKey())
        ->assertSet('inspectorContainerKey', $container)
        ->assertSet('inspectorWidgetIndex', $index)
        ->assertSet('selectedContainerKey', $container)
        ->assertSet('selectedWidgetIndex', $index)
        ->assertSet(headingInPanel($widgets['quote']), 'Typed heading')
        ->assertSet($words, 'Typed words');

    expect($component->get('selectedPreviewNodeHandle'))->when(
        $container !== 'main' || $index !== 1,
        fn ($chosen) => $chosen->not->toBe($handle),
    );

    $component->call('saveInspector', true, true)->assertHasNoErrors();

    expect($widgets['quote']->translations()->value('title'))->toBe('Typed heading')
        ->and($section->translations()->firstOrFail()->title)->toBe('Typed words');

    foreach (['hero', 'prices', 'aside'] as $other) {
        expect($widgets[$other]->translations()->value('title'))->toBe('Stored ' . $other);
    }
})->with([
    'moved up with the button or a key' => ['moveWidgetUp', ['main', 1], 'main', 0],
    'moved down with the button or a key' => ['moveWidgetDown', ['main', 1], 'main', 2],
    'dragged to the end' => ['reorderWidgets', ['main', 'main.1', 2], 'main', 2],
    'dragged into another area' => ['reorderWidgets', ['side', 'main.1', 0], 'side', 0],
    'moved into another area from the menu' => ['moveWidgetToContainer', ['main', 1, 'side'], 'side', 1],
    'another one dragged from above to below it' => ['reorderWidgets', ['main', 'main.0', 2], 'main', 0],
    'another one dragged from below to above it' => ['reorderWidgets', ['main', 'main.2', 0], 'main', 2],
    'one from another area dropped above it' => ['reorderWidgets', ['main', 'side.0', 0], 'main', 2],
    'one above it dragged to another area' => ['reorderWidgets', ['side', 'main.0', 0], 'main', 0],
    'one above it removed' => ['removeWidget', ['main', 0], 'main', 0],
    'one below it removed' => ['removeWidget', ['main', 2], 'main', 1],
    'a move that goes nowhere' => ['moveWidgetUp', ['main', 0], 'main', 1],
]);

it('chooses the area, not the next widget, when the open widget is removed', function (): void {
    // Bug caught: the neighbour slipped into the panel, ready to take the next edit.
    [$component, $widgets] = openPanelFixture();

    $component->call('removeWidget', 'main', 1)
        ->assertSet('inspectorWidgetId', null)
        ->assertSet('selectedContainerKey', 'main')
        ->assertSet('selectedWidgetIndex', null);

    expect($widgets['prices']->translations()->value('title'))->toBe('Stored prices');
});

it('keeps the open widget and what is typed when its area gets another name', function (): void {
    // Bug caught: the panel stayed on the old name, so the next save was refused and what was typed was gone.
    [$component, $widgets, , $words] = openPanelFixture();

    $component->call('saveContainer', ['key' => 'top', 'meta' => []], 'main')
        ->assertSet('inspectorContainerKey', 'top')
        ->assertSet('selectedContainerKey', 'top')
        ->assertSet('selectedWidgetIndex', 1)
        ->assertSet($words, 'Typed words')
        ->call('saveInspectorWidget')
        ->assertHasNoErrors();

    expect($widgets['quote']->translations()->value('title'))->toBe('Typed heading');
});

it('keeps the area chosen when it gets another name', function (): void {
    // Bug caught: the old name stayed chosen, so the next new widget went to another area.
    [$component] = openPanelFixture();

    $component->call('closeInspectorWidget')
        ->call('selectContainer', 'main')
        ->call('saveContainer', ['key' => 'top', 'meta' => []], 'main')
        ->assertSet('selectedContainerKey', 'top')
        ->assertSet('selectedWidgetIndex', null);
});

it('does not say that it saved a widget whose package was removed while its panel was open', function (): void {
    // Bug caught: the form was gone, nothing that was typed was stored, and the message said that the widget was updated.
    [$component, $widgets] = openPanelFixture();
    Blueprint::query()->whereKey($widgets['quote']->blueprint_id)->sole()->forceFill(['admin' => ['configurator' => 'RemovedPackageKind']])->save();

    $component->call('saveInspectorWidget')
        ->assertNotified(__('capell-layout-builder::message.inspector_kind_is_gone'))
        ->assertSet(headingInPanel($widgets['quote']), 'Typed heading');

    expect($widgets['quote']->translations()->value('title'))->toBe('Stored quote');
});

it('keeps the open widget when a copied one is put in above it', function (): void {
    [$component, $widgets] = openPanelFixture();

    $component->call('copyLayoutWidget', 'side', 0)
        ->call('pasteLayoutFragment', 'main', 0)
        ->assertSet('inspectorWidgetIndex', 2)
        ->assertSet('selectedWidgetIndex', 2)
        ->call('saveInspectorWidget')
        ->assertHasNoErrors();

    expect($widgets['quote']->translations()->value('title'))->toBe('Typed heading');
});
