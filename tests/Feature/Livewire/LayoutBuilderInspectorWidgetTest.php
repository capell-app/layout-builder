<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\RenderedHtml;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
});

/** @return array{Widget, Widget, Testable} */
function inspectorWidgetFixture(): array
{
    $hero = Widget::factory()->create(['key' => 'hero', 'name' => 'Hero banner']);
    $quote = Widget::factory()->create(['key' => 'quote', 'name' => 'Customer quote']);

    foreach ([$hero, $quote] as $widget) {
        Translation::factory()->translatable($widget)->create(['title' => $widget->name]);
    }

    $layout = Layout::factory()->create(['containers' => [
        'main' => ['widgets' => [
            ['widget_key' => 'hero', 'occurrence' => 1],
            ['widget_key' => 'quote', 'occurrence' => 1],
        ]],
    ]]);

    return [$hero, $quote, Livewire::test(LayoutBuilder::class, ['layout' => $layout])];
}

function inspectorWidgetHeading(Widget $widget): string
{
    return 'inspectorWidgetData.translations.record-' . $widget->translations()->sole()->id . '.title';
}

it('loads the selected widget into the panel and saves what is typed there', function (): void {
    // Bug caught: the panel shows empty fields, or Save reports success without writing the widget.
    [$hero, $quote, $component] = inspectorWidgetFixture();

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->assertSet('inspectorWidgetId', $hero->getKey())
        ->assertSet('selectedContainerKey', 'main')
        ->assertSet('selectedWidgetIndex', 0)
        ->assertSet(inspectorWidgetHeading($hero), 'Hero banner')
        ->set(inspectorWidgetHeading($hero), 'Summer hero')
        ->call('saveInspectorWidget')
        ->assertHasNoErrors()
        ->assertNotified(__('capell-layout-builder::message.widget_updated'));

    expect($hero->translations()->value('title'))->toBe('Summer hero')
        ->and($quote->translations()->value('title'))->toBe('Customer quote');
});

it('does not write into another widget when the layout changed under the open panel', function (): void {
    // Bug caught: with the panel open on slot 0, removing that widget moves the next one into slot 0 and Save
    // overwrites the neighbour with the removed widget's fields.
    [$hero, $quote, $component] = inspectorWidgetFixture();

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->set(inspectorWidgetHeading($hero), 'Summer hero')
        ->call('removeWidget', 'main', 0)
        ->call('saveInspectorWidget')
        ->assertNotified(__('capell-layout-builder::message.inspector_widget_moved'))
        ->assertSet('inspectorWidgetId', null);

    expect($hero->translations()->value('title'))->toBe('Hero banner')
        ->and($quote->translations()->value('title'))->toBe('Customer quote');
});

it('keeps the stored widget when a button has no address', function (): void {
    // Bug caught: the panel save skips the form's validation that the slide-over applies.
    [$hero, , $component] = inspectorWidgetFixture();

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->set(inspectorWidgetHeading($hero), 'Summer hero')
        ->set('inspectorWidgetData.meta.actions', ['new' => ['label' => 'Book', 'type' => 'link', 'url' => '']])
        ->call('saveInspectorWidget')
        ->assertHasErrors(['inspectorWidgetData.meta.actions.new.url']);

    expect($hero->translations()->value('title'))->toBe('Hero banner')
        ->and(data_get($hero->refresh(), 'meta.actions'))->toBeEmpty();
});

it('puts the widget form in the inspector, ahead of the action buttons', function (): void {
    // Bug caught: the form is rendered inside the inspector's x-if template, where Livewire never updates it.
    [, , $component] = inspectorWidgetFixture();

    $document = new RenderedHtml($component->call('openInspectorWidget', 'main', 0)->html());
    $form = '//form[@data-layout-builder-surface="inspector-fields"]';

    expect($document->count('//aside[@data-layout-builder-surface="inspector"]' . $form))->toBe(1)
        ->and($document->count('//template' . $form))->toBe(0);
});

it('saves a heading typed onto the canvas into that widget, and into the open panel', function (): void {
    // Bug caught: the typed heading is not stored, or the open panel still holds the old one and saves it back.
    [$hero, $quote, $component] = inspectorWidgetFixture();

    $component
        ->call('openInspectorWidget', 'main', 0)
        ->call('saveCanvasWidgetHeading', 'main', 0, $hero->getKey(), 'Summer is here')
        ->assertReturned(true)
        ->call('saveInspectorWidget')
        ->assertHasNoErrors();

    expect($hero->translations()->firstOrFail()->getAttribute('title'))->toBe('Summer is here')
        ->and($quote->translations()->firstOrFail()->getAttribute('title'))->toBe('Customer quote');
});

it('refuses a typed heading that is empty or aimed at a widget no longer in that slot', function (): void {
    // Bug caught: after a reorder the card's text lands in its neighbour, or a cleared heading blanks the page.
    [$hero, $quote, $component] = inspectorWidgetFixture();

    $component
        ->call('saveCanvasWidgetHeading', 'main', 0, $hero->getKey(), '   ')
        ->assertReturned(false)
        ->call('saveCanvasWidgetHeading', 'main', 0, $quote->getKey(), 'Wrong slot')
        ->assertReturned(false)
        ->assertNotified(__('capell-layout-builder::message.inspector_widget_moved'));

    expect($hero->translations()->firstOrFail()->getAttribute('title'))->toBe('Hero banner')
        ->and($quote->translations()->firstOrFail()->getAttribute('title'))->toBe('Customer quote');
});
