<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab\AdvancedPartTab;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab\WidgetAdvancedTab;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\CreateWidget;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\EditWidget;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\RenderedHtml;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\ViewErrorBag;
use Livewire\Component as LivewireComponent;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)
    ->group('widget');

beforeEach(function (): void {
    resolve(LayoutBuilderAdminRegistrar::class)->register();
    test()->actingAsAdmin();
});

/**
 * @return list<Component>
 */
function widgetFormLayoutComponents(Schema $schema): array
{
    $components = [];

    foreach ($schema->getComponents(withHidden: false) as $component) {
        if (! $component instanceof Component) {
            continue;
        }

        $components[] = $component;

        foreach ($component->getChildSchemas() as $childSchema) {
            array_push($components, ...widgetFormLayoutComponents($childSchema));
        }
    }

    return $components;
}

function widgetFormLayoutSchema(Testable $page): Schema
{
    $instance = $page->assertSuccessful()->instance();
    throw_unless($instance instanceof CreateWidget || $instance instanceof EditWidget, RuntimeException::class, 'Expected a Widget form page.');
    $form = $instance->getSchema('form');
    throw_unless($form instanceof Schema, RuntimeException::class, 'Expected the widget form schema.');

    return $form;
}

/**
 * @return list<string>
 */
function widgetFormLayoutStatePaths(Schema $form): array
{
    return array_values(array_map(
        static fn (Field $field): string => (string) $field->getStatePath(),
        array_filter(widgetFormLayoutComponents($form), static fn (Component $component): bool => $component instanceof Field),
    ));
}

/**
 * @return list<string>
 */
function widgetFormLayoutTabLabels(Schema $form): array
{
    $tabs = collect(widgetFormLayoutComponents($form))->first(fn (Component $component): bool => $component instanceof Tabs);
    throw_unless($tabs instanceof Tabs, RuntimeException::class, 'Expected the widget tabs.');

    $labels = [];
    foreach ($tabs->getChildSchemas() as $childSchema) {
        foreach ($childSchema->getComponents(withHidden: false) as $tab) {
            if ($tab instanceof Tab) {
                $label = $tab->getLabel();
                $labels[] = $label instanceof Htmlable ? $label->toHtml() : (string) $label;
            }
        }
    }

    return $labels;
}

function widgetFormLayoutEditPage(): Testable
{
    $widget = Widget::factory()->create(['name' => 'Footer call to action']);

    return Livewire::test(EditWidget::class, ['record' => $widget->getRouteKey()]);
}

test('create widget shows Name, Key and Blueprint once', function (): void {
    Language::factory()->english()->create();

    $form = widgetFormLayoutSchema(Livewire::test(CreateWidget::class));
    $paths = widgetFormLayoutStatePaths($form);

    expect(array_count_values($paths)['data.name'] ?? 0)->toBe(1)
        ->and(array_count_values($paths)['data.blueprint_id'] ?? 0)->toBe(1)
        ->and(array_count_values($paths)['data.key'] ?? 0)->toBe(1);
});

test('widget forms put spacing, width, appearance and background in collapsed sections under Style', function (string $operation): void {
    Language::factory()->english()->create();

    $form = widgetFormLayoutSchema($operation === 'create' ? Livewire::test(CreateWidget::class) : widgetFormLayoutEditPage());
    $labels = widgetFormLayoutTabLabels($form);

    expect($labels)->toContain(__('capell-layout-builder::tab.style'))
        ->not->toContain(__('capell-layout-builder::tab.spacing_and_width'))
        ->not->toContain(__('capell-layout-builder::tab.appearance'))
        ->not->toContain(__('capell-layout-builder::tab.background'))
        ->not->toContain(__('capell-layout-builder::tab.rendering'))
        ->not->toContain(__('capell-admin::generic.admin'))
        ->and(end($labels))->toBe(__('capell-layout-builder::tab.advanced'));

    $headings = collect(widgetFormLayoutComponents($form))
        ->filter(fn (Component $component): bool => $component instanceof Section)
        ->map(fn (Section $section): mixed => $section->getHeading())
        ->all();

    expect($headings)->toContain(__('capell-layout-builder::tab.rendering'))
        ->toContain(__('capell-admin::generic.admin'));

    $styleSections = collect(widgetFormLayoutComponents($form))
        ->filter(fn (Component $component): bool => $component instanceof Section && in_array($component->getHeading(), [
            __('capell-layout-builder::tab.spacing_and_width'),
            __('capell-layout-builder::tab.appearance'),
            __('capell-layout-builder::tab.background'),
        ], true));

    expect($styleSections)->toHaveCount(3)
        ->and($styleSections->every(fn (Section $section): bool => $section->isCollapsed()))->toBeTrue();
})->with(['create', 'edit']);

test('edit widget shows one Name field, content first, and Save as the only primary header button', function (): void {
    Language::factory()->english()->create();

    $page = widgetFormLayoutEditPage();
    $form = widgetFormLayoutSchema($page);
    $paths = widgetFormLayoutStatePaths($form);

    expect($paths)->toContain('data.translations')
        ->and($paths)->toContain('data.meta.max_width')
        ->and(array_count_values($paths)['data.name'] ?? 0)->toBe(1)
        ->and((int) array_search('data.translations', $paths, true))->toBeLessThan((int) array_search('data.meta.max_width', $paths, true));

    $instance = $page->instance();
    throw_unless($instance instanceof EditWidget, RuntimeException::class, 'Expected the EditWidget page.');

    $topLevel = [];
    $grouped = [];
    foreach ($instance->getCachedHeaderActions() as $action) {
        if ($action instanceof ActionGroup) {
            array_push($grouped, ...array_keys($action->getFlatActions()));
        } elseif ($action instanceof Action) {
            $topLevel[] = $action->getName();
        }
    }

    expect($topLevel)->not->toContain('bulkChangeLayouts')
        ->not->toContain('delete')
        ->and($grouped)->toContain('bulkChangeLayouts')
        ->toContain('delete');
});

test('the rendered widget form shows Advanced as the last tab, with Rendering and Admin inside it and not as tabs', function (string $operation): void {
    Language::factory()->english()->create();

    $page = $operation === 'create' ? Livewire::test(CreateWidget::class) : widgetFormLayoutEditPage();
    $page->assertSuccessful()
        ->assertSee(__('capell-layout-builder::tab.advanced'))
        ->assertSee(__('capell-layout-builder::tab.rendering'))
        ->assertSee(__('capell-admin::generic.admin'));

    $document = new RenderedHtml($page->html());
    $tab = static fn (string $label): string => '//*[@role="tab"][normalize-space()="' . $label . '"]';

    expect($document->count($tab(__('capell-layout-builder::tab.advanced'))))->toBe(1)
        ->and($document->count($tab(__('capell-layout-builder::tab.style'))))->toBe(1)
        ->and($document->count($tab(__('capell-layout-builder::tab.spacing_and_width'))))->toBe(0)
        ->and($document->count($tab(__('capell-layout-builder::tab.rendering'))))->toBe(0)
        ->and($document->count($tab(__('capell-admin::generic.admin'))))->toBe(0);
})->with(['create', 'edit']);

test('the rendered create widget form has one Name input and one Key input', function (): void {
    Language::factory()->english()->create();

    $document = new RenderedHtml(Livewire::test(CreateWidget::class)->assertSuccessful()->html());

    expect($document->count('//*[@*[starts-with(name(), "wire:model")]="data.name"]'))->toBe(1)
        ->and($document->count('//*[@*[starts-with(name(), "wire:model")]="data.key"]'))->toBe(1);
});

test('an Advanced part keeps its hidden condition when it becomes a section', function (): void {
    $host = new class extends LivewireComponent implements HasSchemas
    {
        use InteractsWithSchemas;

        /** @var array<string, mixed> */
        public array $data = [];
    };
    $schema = Schema::make($host)->statePath('data')->components([
        Tabs::make()->tabs(WidgetAdvancedTab::fold([
            Tab::make('Content part'),
            AdvancedPartTab::make('Hidden rendering part')->hidden(),
            AdvancedPartTab::make('Visible admin part'),
        ])),
    ]);
    $schema->fill();
    view()->share('errors', new ViewErrorBag);

    $html = $schema->toHtml();

    expect($html)->toContain('Visible admin part')
        ->and($html)->not->toContain('Hidden rendering part');
});
