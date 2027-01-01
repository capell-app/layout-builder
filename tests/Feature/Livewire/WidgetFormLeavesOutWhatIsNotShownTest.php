<?php

declare(strict_types=1);

use Capell\Admin\Filament\Components\Forms\ImageSourcePicker;
use Capell\Admin\Filament\Components\Forms\TranslationsRepeater;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Enums\ConfiguratorTypeEnum;
use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
use Capell\LayoutBuilder\Enums\WidgetConfiguratorEnum;
use Capell\LayoutBuilder\Enums\WidgetGeneralFieldEnum;
use Capell\LayoutBuilder\Filament\Components\Forms\ActionsRepeater;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Schemas\WidgetForm;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar;
use Capell\LayoutBuilder\Support\Widgets\WidgetPickerCopyRegistry;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    resolve(LayoutBuilderAdminRegistrar::class)->register();
    test()->actingAsAdmin();
});

/** @param  array<string, mixed>  $meta */
function widgetDrawnBy(string $component, WidgetConfiguratorEnum $configurator, array $meta = []): Widget
{
    $blueprint = Blueprint::factory()->create(['type' => 'widget', 'admin' => [
        'type_configurator' => ConfiguratorTypeEnum::Widget->value,
        'configurator' => $configurator->value::getKey(),
    ]]);

    return Widget::factory()->create(['key' => 'drawn', 'blueprint_id' => $blueprint->getKey(), 'meta' => ['component' => $component, ...$meta]]);
}

/** @return list<string> the general fields in the whole form and beside the page */
function generalFieldsOffered(Widget $widget): array
{
    $layout = Layout::factory()->create(['containers' => ['main' => ['widgets' => [['widget_key' => 'drawn', 'occurrence' => 1]]]]]);
    $editor = Livewire::test(LayoutBuilder::class, ['layout' => $layout])->call('openInspectorWidget', 'main', 0)->instance();
    assert($editor instanceof LayoutBuilder);
    $beside = $editor->getSchema('inspectorWidgetForm');
    assert($beside instanceof Schema);
    $whole = WidgetForm::configure(Schema::make($editor)->statePath('inspectorWidgetData')->operation('editOption')->record($widget->fresh() ?? $widget));
    $offered = [];

    foreach (['whole' => $whole, 'beside' => $beside] as $place => $form) {
        foreach ($form->getFlatComponents(withHidden: true) as $component) {
            $field = match (true) {
                ! $component instanceof Component => null,
                $component instanceof TranslationsRepeater => WidgetGeneralFieldEnum::Words,
                $component instanceof ActionsRepeater && $component->getName() === 'actions' => WidgetGeneralFieldEnum::Buttons,
                $component instanceof ImageSourcePicker => WidgetGeneralFieldEnum::Picture,
                default => null,
            };

            if ($field !== null) {
                $offered[] = $place . ' ' . $field->value;
            }
        }
    }

    sort($offered);

    return array_values(array_unique($offered));
}

it('does not ask for words, buttons or a picture that the widget never shows', function (): void {
    // Bug caught: three groups in the form of a widget that shows nothing but what is added to it.
    resolve(WidgetPickerCopyRegistry::class)->registerDrawn('sample.sections');

    expect(generalFieldsOffered(widgetDrawnBy('sample.sections', WidgetConfiguratorEnum::Default)))->toBe([]);
});

it('keeps every field of a widget that shows them all, or does not say what it shows', function (string $component): void {
    expect(generalFieldsOffered(widgetDrawnBy($component, WidgetConfiguratorEnum::Default)))
        ->toBe(['beside buttons', 'beside picture', 'beside words', 'whole buttons', 'whole picture', 'whole words']);
})->with([WidgetComponentEnum::Default->value, 'sample.unknown']);

it('keeps a field that already holds something', function (): void {
    // Bug caught: a button somebody typed, which the view of their own theme shows, can no longer be changed or taken away.
    resolve(WidgetPickerCopyRegistry::class)->registerDrawn('sample.sections');
    $widget = widgetDrawnBy('sample.sections', WidgetConfiguratorEnum::Default, ['actions' => [['label' => 'Book', 'url' => '/book']]]);
    Translation::factory()->translatable($widget)->create(['title' => 'Opening hours']);

    expect(generalFieldsOffered($widget))->toBe(['beside buttons', 'beside words', 'whole buttons', 'whole words']);
});
