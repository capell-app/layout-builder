<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Enums\ConfiguratorTypeEnum;
use Capell\LayoutBuilder\Enums\WidgetConfiguratorEnum;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\ContentRights\WidgetContentFields;
use Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Field;
use Filament\Schemas\Schema;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    resolve(LayoutBuilderAdminRegistrar::class)->register();
    test()->actingAsAdmin();
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
});

/**
 * @param  array<string, mixed>  $meta
 * @return array{Widget, Testable}
 */
function widgetInPanel(WidgetConfiguratorEnum $configurator, array $meta = []): array
{
    $blueprint = Blueprint::factory()->create(['type' => 'widget', 'admin' => [
        'type_configurator' => ConfiguratorTypeEnum::Widget->value,
        'configurator' => $configurator->value::getKey(),
    ]]);
    $widget = Widget::factory()->create(['key' => 'beside', 'blueprint_id' => $blueprint->getKey(), 'meta' => $meta]);
    Translation::factory()->translatable($widget)->create(['title' => 'Opening hours']);
    $layout = Layout::factory()->create(['containers' => ['main' => ['widgets' => [['widget_key' => 'beside', 'occurrence' => 1]]]]]);

    return [$widget, Livewire::test(LayoutBuilder::class, ['layout' => $layout])->call('openInspectorWidget', 'main', 0)];
}

function builderIn(Testable $editor): LayoutBuilder
{
    $builder = $editor->instance();
    assert($builder instanceof LayoutBuilder);

    return $builder;
}

it('shows no setting of how a widget is drawn or built beside the page', function (WidgetConfiguratorEnum $configurator): void {
    // Bug caught: a new option of a widget lands in the narrow panel, where people only change words and pictures.
    [, $editor] = widgetInPanel($configurator);
    $form = builderIn($editor)->getSchema('inspectorWidgetForm');
    throw_unless($form instanceof Schema, RuntimeException::class, 'Expected the form of the panel.');

    $names = array_map(
        static fn (Field $field): string => str_replace($form->getStatePath() . '.', '', (string) $field->getStatePath()),
        array_filter($form->getFlatFields(withHidden: true), static fn (Field $field): bool => ! WidgetContentFields::isMainChoice($field)),
    );
    $settings = preg_grep('/^(name|key|status|blueprint_id|site_id|admin\b.*|visible_from|visible_until|meta\.(component|component_item|view_file|is_livewire|html_class|columns|size|align.*|margin|padding|gap|spacing|max_width|width|height|color|heading_.*|content_(align|width|divider)|background_.*|with_.*|hide_.*|limit|pagination|cache_frequency|asset_types))$/', $names);

    expect(array_values($settings ?: []))->toBe([]);
})->with(WidgetConfiguratorEnum::cases());

it('leaves every other setting as it was when a heading is saved from the panel', function (WidgetConfiguratorEnum $configurator): void {
    // Bug caught: what the panel does not show is emptied by its Save.
    $meta = ['padding' => ['xl'], 'color' => 'primary', 'columns' => 3, 'align' => 'center', 'limit' => 7, 'html_class' => 'mine', 'unknown' => ['kept' => true],
        // What some kinds ask for before they save.
        'navigation' => $configurator === WidgetConfiguratorEnum::Navigation ? Navigation::factory()->create()->key : null, 'family' => 'reference', 'sections' => [['key' => 'one', 'heading' => 'First']]];
    [$widget, $editor] = widgetInPanel($configurator, $meta);
    $before = $widget->refresh()->only(['name', 'key', 'status', 'blueprint_id', 'admin']);
    $title = Translation::query()->whereMorphedTo('translatable', $widget)->sole();

    if (! array_key_exists('translations', $editor->get('inspectorWidgetData'))) {
        expect($configurator)->toBe(WidgetConfiguratorEnum::PageContent);

        return;
    }

    $editor->set('inspectorWidgetData.translations.record-' . $title->id . '.title', 'Open on Sundays')->call('saveInspectorWidget')->assertHasNoErrors();

    expect($title->refresh()->title)->toBe('Open on Sundays')
        ->and(array_intersect_key($widget->refresh()->meta ?? [], $meta))->toMatchArray(array_diff_key($meta, ['sections' => true]))
        ->and($widget->only(array_keys($before)))->toEqual($before);
})->with(WidgetConfiguratorEnum::cases());

it('says how many settings are changed that the panel does not show', function (): void {
    // Bug caught: something is set out of sight and nothing says so.
    [, $plain] = widgetInPanel(WidgetConfiguratorEnum::Default);
    $plain->assertDontSeeHtml('data-layout-builder-action="see-changed-settings"');

    Widget::query()->where('key', 'beside')->sole()->update(['meta' => ['padding' => ['xl'], 'background_color' => '#112233']]);
    $changed = Livewire::test(LayoutBuilder::class, ['layout' => Layout::query()->latest('id')->firstOrFail()])->call('openInspectorWidget', 'main', 0);

    $changed->assertSeeHtml('data-layout-builder-action="see-changed-settings"');

    expect(builderIn($changed)->inspectorSettingsElsewhere())->toHaveCount(2);
});

it('takes the settings that the panel does not show along to the full screen', function (): void {
    // Bug caught: "Edit full screen" opens with empty settings, and Save then removes them.
    [$widget, $editor] = widgetInPanel(WidgetConfiguratorEnum::Default, ['padding' => ['xl'], 'reverse_order' => true]);

    $editor->call('editInspectorWidgetFullScreen')->callMountedAction()->assertHasNoActionErrors();

    expect($widget->refresh()->meta)->toMatchArray(['padding' => ['xl'], 'reverse_order' => true]);
});
