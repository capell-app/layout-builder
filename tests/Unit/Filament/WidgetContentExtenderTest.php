<?php

declare(strict_types=1);

use Capell\Admin\Filament\Components\Forms\TranslationsRepeater;
use Capell\LayoutBuilder\Contracts\Extenders\WidgetContentExtender;
use Capell\LayoutBuilder\Contracts\Extenders\WidgetSchemaExtender;
use Capell\LayoutBuilder\Filament\Configurators\Widgets\DefaultWidgetConfigurator;
use Capell\LayoutBuilder\Models\Widget;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;

beforeEach(function (): void {
    app()->bind('test.widget-content', static fn (): WidgetContentExtender => new class implements WidgetContentExtender
    {
        public function contentComponents(Schema $schema, string $component): array
        {
            return match ($component) {
                'acme.prices' => [TextInput::make('meta.heading'), Select::make('meta.variant')],
                'acme.buttons' => [Repeater::make('meta.actions')],
                default => [],
            };
        }
    });
    app()->bind('test.widget-display', static fn (): WidgetSchemaExtender => new class implements WidgetSchemaExtender
    {
        public function extendDisplayComponents(Schema $schema, array $components): array
        {
            return [...$components, Select::make('variant'), Select::make('tone')];
        }
    });
    app()->tag(['test.widget-content', 'test.widget-display'], WidgetContentExtender::TAG);
});

/** @return list<string> every field of the form, by name, and the class of the translations when they are there */
function widgetFormFields(string $component): array
{
    $names = [];
    $collect = static function (array $components) use (&$collect, &$names): void {
        foreach ($components as $component) {
            if ($component instanceof TranslationsRepeater) {
                $names[] = TranslationsRepeater::class;
            } elseif ($component instanceof Component) {
                if ($component instanceof Field) {
                    $names[] = $component->getName();
                }

                $children = $component->getDefaultChildComponents();
                $collect(is_array($children) ? $children : []);
            }
        }
    };
    $schema = Schema::make()->operation('editOption')->record((new Widget)->forceFill(['component' => $component]));
    $collect((new DefaultWidgetConfigurator)->make($schema));

    return $names;
}

it("shows a widget's own fields in place of a title and text its view never prints", function (): void {
    expect(widgetFormFields('acme.prices'))->toContain('meta.heading', 'meta.variant')->not->toContain(TranslationsRepeater::class);
});

it('drops the general field for a value the widget has its own field for', function (): void {
    // Two fields for one value would each refuse what the other allows.
    expect(widgetFormFields('acme.prices'))->not->toContain('variant')->toContain('tone', 'reverse_order');
});

it('offers one list of buttons when the widget has a list of its own', function (): void {
    // Bug caught: with two lists for one value, a button that was added never showed in the panel.
    $names = array_filter(widgetFormFields('acme.buttons'), static fn (string $name): bool => in_array($name, ['actions', 'meta.actions'], true));

    expect(array_values($names))->toBe(['meta.actions'])
        ->and(widgetFormFields('acme.prices'))->toContain('actions');
});

it('leaves every other widget as it was', function (): void {
    expect(widgetFormFields('acme.other'))->toContain(TranslationsRepeater::class, 'variant', 'tone')->not->toContain('meta.heading');
});
