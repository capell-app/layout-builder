<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Enums\ConfiguratorTypeEnum;
use Capell\LayoutBuilder\Enums\WidgetConfiguratorEnum;
use Capell\LayoutBuilder\Enums\WidgetOpeningEnum;
use Capell\LayoutBuilder\Filament\Resources\Widgets\WidgetResource;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar;
use Capell\LayoutBuilder\Support\WidgetOpening;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    resolve(LayoutBuilderAdminRegistrar::class)->register();
    test()->actingAsAdmin();
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
});

/** @return array{Widget, Testable} */
function widgetThatOpens(?WidgetOpeningEnum $opensIn, WidgetConfiguratorEnum $configurator = WidgetConfiguratorEnum::Default): array
{
    $blueprint = Blueprint::factory()->create(['type' => 'widget', 'name' => 'Some kind', 'admin' => array_filter([
        'type_configurator' => ConfiguratorTypeEnum::Widget->value,
        'configurator' => $configurator->value::getKey(),
        WidgetOpening::ADMIN_KEY => $opensIn?->value,
    ])]);
    $widget = Widget::factory()->create(['key' => 'opens', 'name' => 'Opening hours', 'blueprint_id' => $blueprint->getKey()]);
    Translation::factory()->translatable($widget)->create(['title' => 'Opening hours']);
    $layout = Layout::factory()->create(['containers' => ['main' => ['widgets' => [['widget_key' => 'opens', 'occurrence' => 1]]]]]);

    return [$widget, Livewire::test(LayoutBuilder::class, ['layout' => $layout])];
}

function titleOf(Widget $widget): Translation
{
    return Translation::query()->whereMorphedTo('translatable', $widget)->sole();
}

it('opens a clicked widget where the administrator chose', function (WidgetOpeningEnum $opensIn, bool $fullScreen): void {
    // Bug caught: the choice on the widget's type is kept but a click ignores it.
    [, $editor] = widgetThatOpens($opensIn);

    $editor->call('openInspectorWidget', 'main', 0, '', true)->assertSet('inspectorOpensFullScreen', $fullScreen);

    $fullScreen ? $editor->assertActionMounted('editWidget') : $editor->assertActionNotMounted('editWidget');
})->with([
    'side panel' => [WidgetOpeningEnum::Panel, false],
    'full screen' => [WidgetOpeningEnum::FullScreen, true],
]);

it('opens a widget with a list of rows full screen when nobody chose', function (): void {
    // Bug caught: a widget with rows and buttons is squeezed into the narrow panel again.
    [, $editor] = widgetThatOpens(null);

    $editor->call('openInspectorWidget', 'main', 0, '', true)->assertActionMounted('editWidget');
});

it('keeps a widget with few fields in the panel when nobody chose', function (): void {
    // Bug caught: every widget opens a whole screen for one or two fields.
    [, $editor] = widgetThatOpens(null, WidgetConfiguratorEnum::System);

    $editor->call('openInspectorWidget', 'main', 0, '', true)->assertSet('inspectorOpensFullScreen', false)->assertActionNotMounted('editWidget');
});

it('opens nothing over the page when a widget is chosen without a click on it', function (): void {
    // Bug caught: the full-screen form comes back by itself after every save.
    [, $editor] = widgetThatOpens(WidgetOpeningEnum::FullScreen);

    $editor->call('openInspectorWidget', 'main', 0)
        ->assertSet('inspectorOpensFullScreen', true)
        ->assertSet('mountedActions', []);
});

it('takes what was typed in the panel along and saves it from the full screen', function (): void {
    // Bug caught: "Edit full screen" throws away what was typed, or the panel puts the old text back afterwards.
    [$widget, $editor] = widgetThatOpens(WidgetOpeningEnum::Panel);
    $field = 'translations.record-' . titleOf($widget)->id . '.title';

    $editor->call('openInspectorWidget', 'main', 0)
        ->set('inspectorWidgetData.' . $field, 'Open on Sundays')
        ->call('editInspectorWidgetFullScreen')
        ->assertActionMounted('editWidget')
        ->assertSet('mountedActions.0.data.' . $field, 'Open on Sundays')
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertSet('inspectorWidgetData.' . $field, 'Open on Sundays');

    expect(titleOf($widget)->title)->toBe('Open on Sundays');
});

it('leaves the stored text alone when the full screen is closed without saving', function (): void {
    // Bug caught: closing the form writes what was typed.
    [$widget, $editor] = widgetThatOpens(WidgetOpeningEnum::FullScreen);
    $field = 'mountedActions.0.data.translations.record-' . titleOf($widget)->id . '.title';

    $editor->call('openInspectorWidget', 'main', 0, '', true)->set($field, 'Never saved')->call('unmountAction');

    expect(titleOf($widget)->title)->toBe('Opening hours');
});

it('gives the widget an address of its own', function (): void {
    // Bug caught: the link to a new tab is missing or leads somewhere else.
    [$widget, $editor] = widgetThatOpens(WidgetOpeningEnum::Panel);

    $editor->call('openInspectorWidget', 'main', 0)
        ->assertSeeHtml('data-layout-builder-action="open-widget-in-new-tab"')
        ->assertSeeHtml(WidgetResource::getUrl('edit', ['record' => $widget]));
});

it('gives the browser the whole script that asks before typed text is lost', function (): void {
    // Bug caught: a quotation mark in the script ends the attribute early, and Escape and Cancel do nothing.
    [, $editor] = widgetThatOpens(WidgetOpeningEnum::FullScreen);
    $editor->call('openInspectorWidget', 'main', 0, '', true);

    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="utf-8">' . $editor->getMountedActionModalHtml());
    $found = new DOMXPath($document)->query('//*[@data-layout-builder-surface="widget-full-screen"]');
    $window = $found instanceof DOMNodeList ? $found->item(0) : null;

    throw_unless($window instanceof DOMElement, RuntimeException::class, 'Expected the window of the widget.');

    expect(trim($window->getAttribute('x-data')))->toEndWith('}')->toContain('leaveByEscape');
});
