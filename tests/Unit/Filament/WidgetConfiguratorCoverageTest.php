<?php

declare(strict_types=1);
use Capell\Admin\Filament\Components\Forms\ComponentSelect;
use Capell\Admin\Filament\Components\Forms\ConfiguratorSelect;
use Capell\LayoutBuilder\Enums\FeatureListLayout;
use Capell\LayoutBuilder\Enums\ImageGalleryColumnCount;
use Capell\LayoutBuilder\Enums\ModernAccentColor;
use Capell\LayoutBuilder\Enums\ModernCardGridColumnCount;
use Capell\LayoutBuilder\Enums\ModernCardGridHoverEffect;
use Capell\LayoutBuilder\Enums\ModernCardGridVariant;
use Capell\LayoutBuilder\Enums\ModernCtaLayout;
use Capell\LayoutBuilder\Enums\ModernFeatureListAnimation;
use Capell\LayoutBuilder\Enums\ModernFeatureListLayout;
use Capell\LayoutBuilder\Enums\ModernGridColumnCount;
use Capell\LayoutBuilder\Enums\ModernHeroHeight;
use Capell\LayoutBuilder\Enums\ModernImageGalleryLayout;
use Capell\LayoutBuilder\Enums\ModernPricingBillingOption;
use Capell\LayoutBuilder\Enums\ModernProcessStepsLayout;
use Capell\LayoutBuilder\Enums\ModernStatsLayout;
use Capell\LayoutBuilder\Enums\ModernTestimonialsColumnCount;
use Capell\LayoutBuilder\Enums\ModernTestimonialsDisplayMode;
use Capell\LayoutBuilder\Enums\ModernTextAlignment;
use Capell\LayoutBuilder\Enums\WidgetBasicSpacingValue;
use Capell\LayoutBuilder\Enums\WidgetConfiguratorEnum;
use Capell\LayoutBuilder\Enums\WidgetSizeValue;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\AdminSchema;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\ComponentSection;
use Capell\LayoutBuilder\Filament\Configurators\Types\WidgetTypeConfigurator;
use Capell\LayoutBuilder\Filament\Configurators\Widgets\DefaultWidgetConfigurator;
use Capell\LayoutBuilder\Filament\Configurators\Widgets\ModernAlternatingContentConfigurator;
use Capell\LayoutBuilder\Filament\Configurators\Widgets\ModernCardGridConfigurator;
use Capell\LayoutBuilder\Filament\Configurators\Widgets\ModernCTASectionConfigurator;
use Capell\LayoutBuilder\Filament\Configurators\Widgets\ModernFaqConfigurator;
use Capell\LayoutBuilder\Filament\Configurators\Widgets\ModernFeatureListConfigurator;
use Capell\LayoutBuilder\Filament\Configurators\Widgets\ModernHeroBannerConfigurator;
use Capell\LayoutBuilder\Filament\Configurators\Widgets\ModernImageGalleryConfigurator;
use Capell\LayoutBuilder\Filament\Configurators\Widgets\ModernPricingTableConfigurator;
use Capell\LayoutBuilder\Filament\Configurators\Widgets\ModernProcessStepsConfigurator;
use Capell\LayoutBuilder\Filament\Configurators\Widgets\ModernStatsSectionConfigurator;
use Capell\LayoutBuilder\Filament\Configurators\Widgets\ModernTeamMembersConfigurator;
use Capell\LayoutBuilder\Filament\Configurators\Widgets\ModernTestimonialsConfigurator;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderCoverageSchemaHarness;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;

it('asks for a name when a widget is made, whatever kind it is', function (WidgetConfiguratorEnum $kind, string $operation): void {
    expect(array_keys(layoutBuilderWidgetFormFields($kind, $operation)))->toContain('name');
})->with(WidgetConfiguratorEnum::cases())->with(['create', 'createOption']);

it('offers only the choices a widget draws, and starts a new feature list as a grid', function (): void {
    $gallery = layoutBuilderWidgetFormFields(WidgetConfiguratorEnum::ImageGallery, 'editOption');
    $features = layoutBuilderWidgetFormFields(WidgetConfiguratorEnum::FeatureList, 'editOption');

    expect($gallery)->toHaveKey('meta.columns')->not->toHaveKey('meta.layout')
        ->and($features)->toHaveKey('meta.layout')->not->toHaveKey('meta.columns')
        ->and($features['meta.layout']->getDefaultState())->toBe('horizontal');
});

it('starts a modern widget with a value only for what its form can change', function (string $configurator): void {
    $fields = Schema::make(new LayoutBuilderCoverageSchemaHarness)->components($configurator::getFormSchema())->getFlatFields(withHidden: true);
    $starts = array_map(strval(...), array_keys(capell_test_array($configurator::getDefaults())));
    $withoutField = array_filter($starts, static fn (string $start): bool => collect(array_keys($fields))
        ->doesntContain(static fn (string $field): bool => $field === 'data.' . $start || str_starts_with($field, 'data.' . $start . '.')));

    expect($starts)->not->toBeEmpty()
        ->and(array_values($withoutField))->toBe([]);
})->with([
    ModernAlternatingContentConfigurator::class,
    ModernCardGridConfigurator::class,
    ModernCTASectionConfigurator::class,
    ModernFaqConfigurator::class,
    ModernFeatureListConfigurator::class,
    ModernHeroBannerConfigurator::class,
    ModernImageGalleryConfigurator::class,
    ModernPricingTableConfigurator::class,
    ModernProcessStepsConfigurator::class,
    ModernStatsSectionConfigurator::class,
    ModernTeamMembersConfigurator::class,
    ModernTestimonialsConfigurator::class,
]);

/**
 * @param  class-string<BackedEnum>  $enumClass
 * @param  list<int|string>  $expectedValues
 */
/** @param class-string<BackedEnum> $enumClass */
it('backs persisted widget select options with labelled enums', function (string $enumClass, array $expectedValues): void {
    $cases = $enumClass::cases();

    expect(array_map(static fn (BackedEnum $case): int|string => $case->value, $cases))->toBe($expectedValues);

    foreach ($cases as $case) {
        if (! $case instanceof HasLabel) {
            throw new RuntimeException(sprintf('Expected %s to implement HasLabel.', $enumClass));
        }

        expect($case->getLabel())->toBeString();

        expect($case->getLabel())->not->toBe('');
    }
})->with([
    'feature list layout' => [FeatureListLayout::class, ['vertical', 'horizontal']],
    'image gallery columns' => [ImageGalleryColumnCount::class, [1, 2, 3, 4]],
    'modern accent color' => [ModernAccentColor::class, ['primary', 'secondary', 'tertiary']],
    'modern card grid columns' => [ModernCardGridColumnCount::class, [2, 3, 4]],
    'modern card grid hover effect' => [ModernCardGridHoverEffect::class, ['scale', 'shadow', 'lift']],
    'modern card grid variant' => [ModernCardGridVariant::class, ['default', 'elevated', 'glass']],
    'modern cta layout' => [ModernCtaLayout::class, ['centered', 'split']],
    'modern feature list animation' => [ModernFeatureListAnimation::class, ['fade-in', 'slide-up', 'zoom', 'bounce']],
    'modern feature list layout' => [ModernFeatureListLayout::class, ['vertical', 'grid']],
    'modern grid columns' => [ModernGridColumnCount::class, ['2', '3', '4']],
    'modern hero height' => [ModernHeroHeight::class, ['sm', 'md', 'lg', 'xl']],
    'modern image gallery layout' => [ModernImageGalleryLayout::class, ['grid', 'masonry']],
    'modern pricing billing option' => [ModernPricingBillingOption::class, ['monthly', 'annual', 'both']],
    'modern process steps layout' => [ModernProcessStepsLayout::class, ['horizontal', 'vertical']],
    'modern stats layout' => [ModernStatsLayout::class, ['horizontal', 'vertical']],
    'modern testimonials columns' => [ModernTestimonialsColumnCount::class, ['1', '2', '3']],
    'modern testimonials display mode' => [ModernTestimonialsDisplayMode::class, ['grid', 'carousel']],
    'modern text alignment' => [ModernTextAlignment::class, ['left', 'center', 'right']],
    'widget basic spacing' => [WidgetBasicSpacingValue::class, ['none', 'sm', 'md', 'lg']],
    'widget size' => [WidgetSizeValue::class, ['sm', 'md', 'lg']],
]);

it('exposes create actions for widget admin configurator fields', function (): void {
    $selects = collect(layoutBuilderFlattenComponentTree(layoutBuilderMountedComponentTree(AdminSchema::make())))
        ->filter(fn (mixed $component): bool => $component instanceof ConfiguratorSelect)
        ->keyBy(fn (ConfiguratorSelect $component): string => $component->getName());

    expect($selects)->toHaveKeys([
        'configurator',
        'layout_widget_configurator',
    ]);

    foreach (['configurator', 'layout_widget_configurator'] as $name) {
        $select = $selects[$name] ?? null;
        expect($select)->toBeInstanceOf(ConfiguratorSelect::class)
            ->and($select?->getSuffixActions())->toHaveKey('createConfigurator');
    }
});

it('exposes create actions for widget type configurator fields', function (): void {
    $selects = collect(layoutBuilderFlattenComponentTree(layoutBuilderWidgetTypeAdminTabComponents()))
        ->filter(fn (mixed $component): bool => $component instanceof ConfiguratorSelect)
        ->keyBy(fn (ConfiguratorSelect $component): string => $component->getName());

    expect($selects)->toHaveKeys([
        'configurator',
        'layout_widget_configurator',
    ]);

    foreach (['configurator', 'layout_widget_configurator'] as $name) {
        $select = $selects[$name] ?? null;
        expect($select)->toBeInstanceOf(ConfiguratorSelect::class)
            ->and($select?->getSuffixActions())->toHaveKey('createConfigurator');
    }
});

it('explains widget rendering components and exposes component create actions', function (): void {
    $group = ComponentSection::make();

    expect($group)->toBeInstanceOf(Group::class);

    $components = collect(layoutBuilderFlattenRawComponentTree([$group]));
    $callout = $components->first(fn (mixed $component): bool => $component instanceof Callout);

    expect($callout)->toBeInstanceOf(Callout::class)
        ->and($callout?->getHeading())->toBe(__('capell-layout-builder::generic.widget_rendering_components'))
        ->and($callout?->getDescription())->toBe(__('capell-layout-builder::generic.widget_rendering_callout_description'));

    expect($components->contains(fn (mixed $component): bool => $component instanceof Section))->toBeFalse();

    $selects = $components
        ->filter(fn (mixed $component): bool => $component instanceof ComponentSelect)
        ->map(function (ComponentSelect $component): ComponentSelect {
            $mountedSelect = layoutBuilderMountedComponentTree([$component])[0] ?? null;
            expect($mountedSelect)->toBeInstanceOf(ComponentSelect::class);

            return $mountedSelect;
        })
        ->keyBy(fn (ComponentSelect $component): string => $component->getName());

    expect($selects)->toHaveKeys([
        'component',
        'component_item',
    ]);

    foreach (['component', 'component_item'] as $name) {
        $select = $selects[$name] ?? null;
        expect($select)->toBeInstanceOf(ComponentSelect::class);
        expect($select?->getSuffixActions())->toHaveKey('createComponent');
    }
});

it('puts spacing, width, appearance and background under one Style tab', function (): void {
    $configurator = new DefaultWidgetConfigurator;
    $components = $configurator->make(Schema::make()->operation('editOption'));

    $presentationTabs = collect(layoutBuilderMountedComponentTree($components))
        ->first(fn (mixed $component): bool => $component instanceof Tabs);

    expect($presentationTabs)->toBeInstanceOf(Tabs::class);

    $tabComponents = $presentationTabs->getChildSchema()->getComponents();

    $tabs = collect(is_array($tabComponents) ? $tabComponents : [])
        ->filter(fn (mixed $component): bool => $component instanceof Tab)
        ->map(fn (Tab $component): ?string => layoutBuilderHtmlableText($component->getLabel()))
        ->values()
        ->all();

    expect($tabs)->toContain('Style')
        ->toContain('Advanced')
        ->not->toContain('Placement')
        ->not->toContain('Spacing and width')
        ->not->toContain('Appearance')
        ->not->toContain('Background')
        ->not->toContain('Items')
        ->not->toContain('Rendering');
});

/** @return array<Field> */
function layoutBuilderWidgetFormFields(WidgetConfiguratorEnum $kind, string $operation): array
{
    $form = resolve($kind->value);
    $schema = Schema::make(new LayoutBuilderCoverageSchemaHarness)->operation($operation)->model(Widget::class);

    return $form::configure($schema)->getFlatFields(withHidden: true);
}

/**
 * @return array<int, mixed>
 */
function layoutBuilderWidgetTypeAdminTabComponents(): array
{
    $schema = WidgetTypeConfigurator::configure(Schema::make(new LayoutBuilderCoverageSchemaHarness));
    $mountedTab = collect($schema->getFlatComponents(withHidden: true))
        ->first(fn (mixed $component): bool => $component instanceof Tab && $component->getLabel() === __('capell-admin::generic.admin'));

    if (! is_object($mountedTab) || ! method_exists($mountedTab, 'getDefaultChildComponents')) {
        return [];
    }

    $components = $mountedTab->getDefaultChildComponents();

    return is_array($components) ? layoutBuilderMountedComponentTree($components) : [];
}

function layoutBuilderHtmlableText(Htmlable|string|null $value): ?string
{
    if ($value instanceof Htmlable) {
        return $value->toHtml();
    }

    return $value;
}

/**
 * @param  array<int, mixed>  $components
 * @return array<int, mixed>
 */
function layoutBuilderMountedComponentTree(array $components): array
{
    return Schema::make(new LayoutBuilderCoverageSchemaHarness)
        ->components($components)
        ->getComponents();
}

/**
 * @param  array<int, mixed>  $components
 * @return array<int, mixed>
 */
function layoutBuilderFlattenComponentTree(array $components): array
{
    $flattened = [];

    foreach ($components as $component) {
        $flattened[] = $component;
        if (! is_object($component)) {
            continue;
        }

        if (! method_exists($component, 'getDefaultChildComponents')) {
            continue;
        }

        $children = [];

        if (method_exists($component, 'getChildSchemas')) {
            foreach ($component->getChildSchemas() as $childSchema) {
                if ($childSchema instanceof Schema) {
                    array_push($children, ...$childSchema->getComponents());
                }
            }
        }

        if ($children === []) {
            $children = $component->getDefaultChildComponents();
        }

        if ($children instanceof Schema) {
            $children = $children->getComponents();
        }

        if (! is_array($children)) {
            continue;
        }

        array_push($flattened, ...layoutBuilderFlattenComponentTree($children));
    }

    return $flattened;
}

/**
 * @param  array<int, mixed>  $components
 * @return array<int, mixed>
 */
function layoutBuilderFlattenRawComponentTree(array $components): array
{
    $flattened = [];

    foreach ($components as $component) {
        $flattened[] = $component;

        if (! is_object($component)) {
            continue;
        }

        foreach (layoutBuilderRawChildComponentGroups($component) as $childComponents) {
            array_push($flattened, ...layoutBuilderFlattenRawComponentTree($childComponents));
        }
    }

    return $flattened;
}

/**
 * @return array<int, array<int, mixed>>
 */
function layoutBuilderRawChildComponentGroups(object $component): array
{
    $class = new ReflectionClass($component);

    while ($class !== false) {
        if (! $class->hasProperty('childComponents')) {
            $class = $class->getParentClass();

            continue;
        }

        $property = $class->getProperty('childComponents');
        $groups = $property->getValue($component);

        if (! is_array($groups)) {
            return [];
        }

        return collect($groups)
            ->filter(fn (mixed $children): bool => is_array($children))
            ->values()
            ->all();
    }

    return [];
}
