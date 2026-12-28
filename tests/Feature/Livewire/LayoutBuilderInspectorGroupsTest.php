<?php

declare(strict_types=1);

use Capell\ContentSections\Models\Section;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Enums\ConfiguratorTypeEnum;
use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
use Capell\LayoutBuilder\Enums\WidgetConfiguratorEnum;
use Capell\LayoutBuilder\Filament\Components\Forms\ActionsRepeater;
use Capell\LayoutBuilder\Filament\Components\Forms\Inspector\InspectorFields;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Schemas\WidgetForm;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\RenderedDocument;
use Capell\Tests\Support\RenderedHtml;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\ToolbarButtonGroup;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    resolve(LayoutBuilderAdminRegistrar::class)->register();
    test()->actingAsAdmin();
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
});

/**
 * @param  array<string, mixed>  $widget
 * @param  array<string, mixed>  $admin
 */
function groupedWidget(WidgetConfiguratorEnum $configurator = WidgetConfiguratorEnum::Default, array $widget = [], array $admin = []): Widget
{
    $blueprint = Blueprint::factory()->create(['type' => 'widget', 'name' => 'Grouped kind', 'admin' => [
        'type_configurator' => ConfiguratorTypeEnum::Widget->value,
        'configurator' => $configurator->value::getKey(),
        ...$admin,
    ]]);

    return Widget::factory()->create(['key' => 'grouped', 'name' => 'Grouped', 'blueprint_id' => $blueprint->getKey(), ...$widget]);
}

function groupedLayout(Widget $widget, int $times = 1): Layout
{
    return Layout::factory()->create(['containers' => ['main' => ['widgets' => array_map(
        static fn (int $occurrence): array => ['widget_key' => $widget->key, 'occurrence' => $occurrence],
        range(1, $times),
    )]]]);
}

function groupedPanel(Widget $widget): Testable
{
    return Livewire::test(LayoutBuilder::class, ['layout' => groupedLayout($widget)])->call('openInspectorWidget', 'main', 0);
}

/** @return array<string, string> The line on each closed group, by the group's name. */
function groupLines(Testable $panel): array
{
    $document = new RenderedDocument($panel->html());
    $lines = [];

    foreach ($document->elements('//*[@data-layout-builder-surface="inspector-group"]//button[contains(@class, "layout-builder-inspector-group-button")]') as $button) {
        [$name, $value] = array_pad(array_map(
            static fn (DOMElement $part): string => trim($part->textContent),
            array_values(array_filter(iterator_to_array($button->childNodes), static fn (DOMNode $node): bool => $node instanceof DOMElement && $node->tagName === 'span')),
        ), 2, '');
        $lines[$name] = $value;
    }

    return $lines;
}

function layoutBuilderOf(Testable $panel): LayoutBuilder
{
    $builder = $panel->instance();
    throw_unless($builder instanceof LayoutBuilder, RuntimeException::class, 'Expected the layout builder.');

    return $builder;
}

it('keeps every field of the wide form, whatever kind of widget it is', function (WidgetConfiguratorEnum $configurator): void {
    // Bug caught: laying the form out again drops a field, or gives it another place to store its value.
    $widget = groupedWidget($configurator);
    $builder = layoutBuilderOf(groupedPanel($widget));

    $wide = WidgetForm::configure(Schema::make($builder)->statePath('inspectorWidgetData')->operation('editOption')->record($widget));
    $wide = array_keys($wide->getFlatFields(withHidden: true));
    // The compact picture field has a switch of its own that is never stored.
    $panel = array_keys(array_filter(
        $builder->getSchema('inspectorWidgetForm')?->getFlatFields(withHidden: true) ?? [],
        static fn (Field $field): bool => ! str_ends_with((string) $field->getStatePath(), 'image_source_choosing') || $field->isDehydrated(),
    ));

    expect(['lost' => array_values(array_diff($wide, $panel)), 'new' => array_values(array_diff($panel, $wide))])->toBe(['lost' => [], 'new' => []])
        ->and($panel)->toHaveCount(count($wide))->not->toBe([]);
})->with(WidgetConfiguratorEnum::cases());

it('shows closed groups that say what is set, and no tabs', function (): void {
    // Bug caught: four tabs that did not fit the panel, with nothing to say what was behind each.
    $widget = groupedWidget();
    $lines = groupLines(groupedPanel($widget));

    expect($lines)->toMatchArray([
        __('capell-layout-builder::generic.inspector_words') => __('capell-admin::generic.none'),
        __('capell-layout-builder::generic.inspector_buttons') => __('capell-admin::generic.none'),
        __('capell-layout-builder::generic.inspector_look') => __('capell-layout-builder::generic.inspector_standard'),
        __('capell-layout-builder::tab.spacing_and_width') => __('capell-layout-builder::form.theme_default'),
        __('capell-layout-builder::tab.background') => __('capell-admin::generic.none'),
        __('capell-layout-builder::tab.advanced') => __('capell-layout-builder::generic.inspector_type', ['type' => 'Grouped kind']),
    ]);

    $widget->update(['meta' => [
        'actions' => [['label' => 'Book a visit'], ['label' => 'Call us']],
        'container' => 'full',
        'background_color' => '#ffffff',
    ]]);
    $lines = groupLines(groupedPanel($widget));

    expect($lines[__('capell-layout-builder::generic.inspector_buttons')])->toBe('Book a visit, Call us')
        ->and($lines[__('capell-layout-builder::generic.inspector_look')])
        ->toContain(__('capell-layout-builder::form.width_full'))
        ->toContain(__('capell-layout-builder::form.background_mode_color'))
        ->and($lines[__('capell-layout-builder::tab.spacing_and_width')])->toContain(__('capell-layout-builder::form.width_full'));
});

it('draws no group that holds nothing', function (): void {
    // Bug caught: an empty group opened on nothing.
    $lines = groupLines(groupedPanel(groupedWidget(WidgetConfiguratorEnum::System)));

    expect($lines)->not->toHaveKey(__('capell-layout-builder::generic.inspector_buttons'))
        ->and($lines)->toHaveKey(__('capell-layout-builder::tab.advanced'));
});

it('says a widget is used in other places only when it is', function (string $where, bool $elsewhere): void {
    // Bug caught: the line stood there for every widget, so nobody read it when it mattered.
    $widget = groupedWidget();
    Translation::factory()->translatable($widget)->create(['title' => 'Words']);
    $layout = groupedLayout($widget, $where === 'twice in this layout' ? 2 : 1);

    if ($where === 'in another layout') {
        groupedLayout($widget);
    }

    $pages = Page::factory()->count($where === 'on two pages' ? 2 : 1)->create(['layout_id' => $layout->getKey()]);

    $panel = Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $pages->first()])->call('openInspectorWidget', 'main', 0);

    $elsewhere
        ? $panel->assertSee(__('capell-layout-builder::message.inspector_used_elsewhere'))
        : $panel->assertDontSee(__('capell-layout-builder::message.inspector_used_elsewhere'));
})->with([
    ['here only', false],
    ['twice in this layout', true],
    ['in another layout', true],
    ['on two pages', true],
]);

it('says in one sentence what each of our own widgets shows', function (): void {
    $widget = groupedWidget();
    $builder = layoutBuilderOf(groupedPanel($widget));

    foreach (WidgetComponentEnum::cases() as $component) {
        $widget->meta = ['component' => $component->value];

        expect($builder->widgetSummary($widget))->toBe($component->summary())
            ->and((string) $component->summary())->not->toContain('::');
    }

    // The owner's own note says it better.
    $widget->admin = ['notes' => '<p>Our opening hours</p>'];
    expect($builder->widgetSummary($widget))->toBe('Our opening hours');
});

it('offers Add content only where the widget takes content', function (): void {
    // Bug caught: every widget offered items of every kind, also one that never shows any.
    $plain = groupedWidget();
    $builder = layoutBuilderOf(groupedPanel($plain));

    expect($builder->widgetTakesContent($plain, 0))->toBeFalse()
        ->and($builder->widgetTakesContent($plain, 1))->toBeTrue();

    $plain->admin = ['asset_types' => ['page']];
    expect($builder->widgetTakesContent($plain, 0))->toBeTrue();
});

it('links to the words of the page only for someone who may edit the page', function (): void {
    $layout = groupedLayout(groupedWidget());
    $page = Page::factory()->create(['layout_id' => $layout->getKey()]);
    $builder = layoutBuilderOf(Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page]));

    expect($builder->pageWordsUrl())->toContain((string) $page->getKey());

    $viewer = test()->createUser();
    throw_unless($viewer instanceof Authenticatable, RuntimeException::class, 'Expected a user.');
    test()->actingAs($viewer);
    Filament::auth()->setUser($viewer);

    expect($builder->pageWordsUrl())->toBeNull();
});

it('keeps moving, copying and removing in one menu, each with what it does', function (): void {
    // Bug caught: a wall of buttons, and no way to tell a repeat from a copy before pressing one.
    $document = new RenderedHtml(groupedPanel(groupedWidget())->html());
    $menu = '//*[@data-layout-builder-surface="inspector-more"]';

    foreach (['panel-move-up', 'panel-move-down'] as $move) {
        expect($document->count($menu . '//button[@data-layout-builder-action="' . $move . '"]'))->toBe(1);
    }

    foreach (['repeat-widget' => 'duplicate_widget', 'separate-copy' => 'make_independent_widget_copy', 'remove-widget' => 'remove_from_layout'] as $action => $label) {
        $button = $menu . '//button[@data-layout-builder-action="' . $action . '"]';

        expect($document->element($button)->textContent)->toContain(__('capell-layout-builder::button.' . $label))
            ->and($document->count($button . '//small[normalize-space()]'))->toBe(1);
    }
});

it('stores only what was changed, and leaves every other setting as it was', function (WidgetConfiguratorEnum $configurator): void {
    // Bug caught: choosing a colour also stored "off" for a carousel's arrows, which a widget with nothing stored shows.
    $stored = ['padding' => ['lg'], 'carousel_loop' => false, 'kept_by_a_package' => 'as it was'];
    $widget = groupedWidget($configurator, ['meta' => $stored]);
    Translation::factory()->translatable($widget)->create(['title' => 'Words']);

    groupedPanel($widget)
        ->set('inspectorWidgetData.meta.content_divider', 'below_heading')
        ->call('saveInspector', false, true)
        ->assertHasNoErrors();

    $meta = (array) $widget->fresh()?->meta;
    ksort($meta);

    expect($meta)->toBe(['carousel_loop' => false, 'content_divider' => 'below_heading', 'kept_by_a_package' => 'as it was', 'padding' => ['lg']]);

    // A switch that was turned on can be turned off again.
    groupedPanel($widget)
        ->set('inspectorWidgetData.meta.content_divider')
        ->set('inspectorWidgetData.meta.carousel_arrows', true)
        ->call('saveInspector', false, true)
        ->set('inspectorWidgetData.meta.carousel_arrows', false)
        ->call('saveInspector', false, true)
        ->assertHasNoErrors();

    expect(data_get($widget->fresh(), 'meta.carousel_arrows'))->toBeFalse()
        ->and(data_get($widget->fresh(), 'meta.content_divider'))->toBeNull();
})->with([WidgetConfiguratorEnum::Default, WidgetConfiguratorEnum::Assets, WidgetConfiguratorEnum::System]);

it('still clears the background colour when the background is set to none', function (): void {
    $widget = groupedWidget(widget: ['meta' => ['background_color' => '#ffffff', 'size' => 'sm']]);
    Translation::factory()->translatable($widget)->create(['title' => 'Words']);

    groupedPanel($widget)
        ->set('inspectorWidgetData.background_mode', 'none')
        ->call('saveInspector', false, true)
        ->assertHasNoErrors();

    expect(array_filter((array) $widget->fresh()?->meta))->toBe(['size' => 'sm']);
});

it('says a picture is chosen only when there is one', function (): void {
    // Bug caught: where a picture would come from was read as a picture.
    $name = __('capell-layout-builder::generic.inspector_picture');
    $widget = groupedWidget(widget: ['meta' => ['image_source' => ['type' => 'media']]]);

    expect(groupLines(groupedPanel($widget))[$name])->toBe(__('capell-admin::generic.none'));

    $widget->update(['meta' => ['image_source' => ['type' => 'url', 'url' => 'https://example.test/a.jpg']]]);

    expect(groupLines(groupedPanel($widget))[$name])->toBe(__('capell-layout-builder::generic.inspector_set'));
});

it('shows each switch as the page behaves while nothing is stored', function (WidgetConfiguratorEnum $configurator, WidgetComponentEnum $component, string ...$sources): void {
    // Bug caught: a carousel showed its arrows while their box was empty, and it took two saves to switch them off.
    $page = implode('', array_map(static fn (string $source): string => (string) file_get_contents(dirname(__DIR__, 4) . '/' . $source), $sources));
    preg_match_all("/(?:[mM]eta|metaBoolean)\\((?:\\$\\w+, )?'(\\w+)', true\\)/", $page, $on);
    expect($on[1])->not->toBe([]);

    $panel = groupedPanel(groupedWidget($configurator, ['component' => $component->value]));
    $switches = array_filter(
        layoutBuilderOf($panel)->getSchema('inspectorWidgetForm')?->getFlatFields(withHidden: true) ?? [],
        static fn (Field $field): bool => ($field instanceof Checkbox || $field instanceof Toggle) && str_starts_with((string) $field->getStatePath(), 'inspectorWidgetData.meta.'),
    );
    $shown = [];
    $expected = [];

    foreach ($switches as $switch) {
        $key = Str::after((string) $switch->getStatePath(), 'inspectorWidgetData.meta.');
        // Where the page says nothing about touch, dragging decides it.
        $decidedBy = $key === 'carousel_touch' && ! in_array($key, $on[1], true) ? 'carousel_drag' : $key;
        $shown[$key] = $panel->get('inspectorWidgetData.meta.' . $key);
        $expected[$key] = in_array($decidedBy, $on[1], true);
    }

    expect($shown)->toBe($expected)->and(array_filter($shown))->not->toBe([]);
})->with([
    'a carousel' => [WidgetConfiguratorEnum::Carousel, WidgetComponentEnum::AssetCarousel, 'theme-foundation/resources/views/components/widget/asset/carousel.blade.php'],
    'testimonials' => [WidgetConfiguratorEnum::Carousel, WidgetComponentEnum::AssetTestimonials, 'theme-foundation/src/Support/ResponsiveAssetLayoutOptions.php', 'theme-foundation/resources/views/components/widget/asset/index.blade.php'],
    'a hero' => [WidgetConfiguratorEnum::Hero, WidgetComponentEnum::Hero, 'layout-builder/src/Hero/View/Components/Widget/Hero.php'],
    'a list of items' => [WidgetConfiguratorEnum::Assets, WidgetComponentEnum::Assets, 'theme-foundation/src/Support/ResponsiveAssetLayoutOptions.php', 'theme-foundation/resources/views/components/widget/asset/index.blade.php'],
    'features' => [WidgetConfiguratorEnum::Assets, WidgetComponentEnum::AssetFeatures, 'theme-foundation/src/Support/ResponsiveAssetLayoutOptions.php', 'theme-foundation/resources/views/components/widget/asset/index.blade.php'],
    'a list of widgets' => [WidgetConfiguratorEnum::Assets, WidgetComponentEnum::AssetWidget, 'theme-foundation/src/Support/ResponsiveAssetLayoutOptions.php', 'theme-foundation/resources/views/components/widget/asset/index.blade.php'],
    'breadcrumbs' => [WidgetConfiguratorEnum::System, WidgetComponentEnum::PageBreadcrumbs, 'theme-foundation/src/View/Components/Widget/Page/Breadcrumbs.php'],
]);

it('switches off in one save what is on while nothing is stored', function (string $form): void {
    $widget = groupedWidget(WidgetConfiguratorEnum::Carousel, ['component' => WidgetComponentEnum::AssetCarousel->value]);
    Translation::factory()->translatable($widget)->create(['title' => 'Words']);
    [$panel, $data] = $form === 'the panel'
        ? [groupedPanel($widget), 'inspectorWidgetData']
        : [Livewire::test(LayoutBuilder::class, ['layout' => groupedLayout($widget)])->mountAction('editWidget', ['containerKey' => 'main', 'widgetIndex' => 0]), 'mountedActions.0.data'];
    $save = static fn (): Testable => $form === 'the panel' ? $panel->call('saveInspector', false, true) : $panel->callMountedAction();

    expect($panel->get($data . '.meta.carousel_arrows'))->toBeTrue();
    $panel->set($data . '.meta.carousel_arrows', false);
    $save()->assertHasNoErrors();

    // The switches that were left alone are still not stored.
    expect($widget->fresh()?->meta)->toBe(['carousel_arrows' => false]);
})->with(['the panel', 'the window']);

it('switches Loop on for testimonials in one save', function (): void {
    $widget = groupedWidget(WidgetConfiguratorEnum::Carousel, ['component' => WidgetComponentEnum::AssetTestimonials->value]);
    Translation::factory()->translatable($widget)->create(['title' => 'Words']);

    groupedPanel($widget)
        ->assertSet('inspectorWidgetData.meta.carousel_loop', false)
        ->set('inspectorWidgetData.meta.carousel_loop', true)
        ->call('saveInspector', false, true)
        ->assertHasNoErrors();

    expect($widget->fresh()?->meta)->toBe(['carousel_loop' => true]);
});

it('says that the package of a widget is gone, and offers to remove the widget', function (): void {
    // Bug caught: choosing a widget whose kind came from a removed package answered 500.
    $widget = groupedWidget(admin: ['configurator' => 'RemovedPackageKind']);

    groupedPanel($widget)
        ->assertOk()
        ->assertSet('inspectorWidgetId', $widget->id)
        ->assertSet('inspectorWidgetData', null)
        ->assertSee(__('capell-layout-builder::message.inspector_kind_is_gone'))
        ->assertSeeHtml('data-layout-builder-action="remove-widget-of-removed-package"');

    groupedPanel(groupedWidget(widget: ['key' => 'whole']))
        ->assertDontSee(__('capell-layout-builder::message.inspector_kind_is_gone'));
});

it('offers no carousel switches to a widget that holds sections, and keeps those that are stored', function (WidgetConfiguratorEnum $configurator): void {
    // Bug caught: the page shows sections one below the other, so the switches changed nothing.
    $widget = groupedWidget($configurator, ['component' => WidgetComponentEnum::AssetCarousel->value, 'meta' => ['carousel_arrows' => false]]);
    Translation::factory()->translatable($widget)->create(['title' => 'Words']);
    $switches = static fn (Testable $panel): array => array_filter(
        array_keys(layoutBuilderOf($panel)->getSchema('inspectorWidgetForm')?->getFlatFields() ?? []),
        static fn (string $field): bool => str_contains($field, 'carousel_') || str_contains($field, 'responsive_'),
    );

    expect($switches(groupedPanel($widget)))->not->toBe([]);

    WidgetAsset::factory()->create(['widget_id' => $widget->id, 'asset_type' => new Section()->getMorphClass(), 'asset_id' => Section::factory()->create()->getKey()]);

    $panel = groupedPanel($widget->refresh());
    expect($switches($panel))->toBe([]);
    $panel->set('inspectorWidgetData.meta.size', 'lg')->call('saveInspector', false, true)->assertHasNoErrors();
    expect($widget->fresh()?->meta)->toMatchArray(['carousel_arrows' => false, 'size' => 'lg']);
})->with([WidgetConfiguratorEnum::Carousel, WidgetConfiguratorEnum::Assets]);

it('names a closed row by its words, or by its number', function (): void {
    // Bug caught: every closed slide was called "Slides".
    $rows = Repeater::make('slides')->label('Slides')->schema([TextInput::make('alt'), TextInput::make('caption')]);
    $builder = layoutBuilderOf(groupedPanel(groupedWidget()));
    $schema = InspectorFields::fit(Schema::make($builder)->statePath('inspectorWordsData')->components([$rows]));
    $schema->fill(['slides' => [['alt' => 'A red door'], ['caption' => 'Open day'], ['alt' => ' ', 'caption' => null]]]);
    $rows = $schema->getFlatFields(withHidden: true)['slides'];
    assert($rows instanceof Repeater);
    $keys = array_keys((array) $rows->getRawState());

    expect(array_map(static fn (string $key): mixed => $rows->getItemLabel($key), $keys))->toBe(['A red door', 'Open day', 'Slide 3']);
});

it('shows a switch as the kind of widget sets it, and can switch it off for one widget', function (): void {
    $widget = groupedWidget(WidgetConfiguratorEnum::Assets);
    $widget->blueprint?->update(['meta' => ['with_date' => true]]);
    Translation::factory()->translatable($widget)->create(['title' => 'Words']);

    $panel = groupedPanel($widget);
    expect($panel->get('inspectorWidgetData.meta.with_date'))->toBeTrue();
    $panel->set('inspectorWidgetData.meta.with_date', false)->call('saveInspector', false, true)->assertHasNoErrors();

    expect($widget->fresh()?->meta)->toBe(['with_date' => false]);
});

it('says in the line of a group that a switch the page has on is off', function (): void {
    $widget = groupedWidget(WidgetConfiguratorEnum::Carousel, ['component' => WidgetComponentEnum::AssetCarousel->value, 'meta' => ['carousel_arrows' => false, 'carousel_drag' => true]]);
    $lines = implode(' ', groupLines(groupedPanel($widget)));

    expect($lines)->toContain(__('capell-layout-builder::generic.inspector_off', ['option' => __('capell-layout-builder::form.carousel_arrows')]))
        ->not->toContain(__('capell-layout-builder::form.carousel_drag'));
});

it('tells the browser which widget stands in each place, also after a separate copy', function (): void {
    // Bug caught: the browser compared places only, so the panel stayed empty when another widget stood in the same one.
    $widget = groupedWidget();
    Translation::factory()->translatable($widget)->create(['title' => 'Words']);
    $panel = groupedPanel($widget);
    $inPlace = static function () use ($panel): mixed {
        $payload = new RenderedHtml($panel->html())->element('//*[@x-ref="previewWidgetActionsPayload"]')->textContent;

        return data_get(array_values((array) json_decode(trim($payload), true)), '0.widgetId');
    };

    expect($inPlace())->toBe($widget->id);

    $panel->call('makeIndependentWidgetCopy', 'main', 0);
    $copy = $inPlace();
    expect($copy)->not->toBe($widget->id)->not->toBeNull();

    $panel->call('openInspectorWidget', 'main', 0)->assertSetStrict('inspectorWidgetId', $copy);
});

it('keeps five tools on the text toolbar and every other tool behind More', function (): void {
    // Bug caught: nine tools took three rows of the narrow panel.
    $widget = groupedWidget();
    Translation::factory()->translatable($widget)->create(['title' => 'Welcome', 'content' => '<p>Words</p>']);

    $editors = array_filter(
        layoutBuilderOf(groupedPanel($widget))->getSchema('inspectorWidgetForm')?->getFlatFields(withHidden: true) ?? [],
        static fn (Field $field): bool => $field instanceof RichEditor,
    );
    $editor = array_values($editors)[0] ?? null;
    throw_unless($editor instanceof RichEditor, RuntimeException::class, 'Expected a text field.');

    $toolbar = $editor->getToolbarButtons();
    $menu = $toolbar[0][3] ?? null;
    throw_unless($menu instanceof ToolbarButtonGroup, RuntimeException::class, 'Expected More at the end of the toolbar.');
    $all = collect($editor->getDefaultToolbarButtons())->flatten()
        ->flatMap(static fn (mixed $tool): array => $tool instanceof ToolbarButtonGroup ? $tool->getButtons() : [$tool]);

    expect($toolbar)->toHaveCount(1)
        ->and(array_slice($toolbar[0], 0, -1))->toBe(['bold', 'italic', 'link'])
        ->and($toolbar[0])->toHaveCount(4)
        ->and($all->diff([...array_slice($toolbar[0], 0, 3), ...$menu->getButtons()])->all())->toBe([])
        ->and($menu->getButtons())->toContain('h2', 'bulletList', 'h3', 'orderedList', 'attachFiles', 'undo');
});

it('shows each button of a widget as one named row with one menu', function (): void {
    // Bug caught: a handle, copy, a red bin and an arrow side by side left room for "Get…".
    $widget = groupedWidget(widget: ['meta' => ['actions' => [
        ['type' => 'link', 'url' => 'https://example.com/start', 'label' => 'Get started with a free quote'],
        ['type' => 'link', 'url' => 'https://example.com/call'],
        ['label' => null],
    ]]]);
    $panel = groupedPanel($widget);
    $document = new RenderedDocument($panel->html());
    $row = '//*[contains(@class, "layout-builder-inspector-rows")]//li[contains(@class, "fi-fo-repeater-item ")]';
    $text = static fn (DOMElement $element): string => trim($element->textContent);
    $menus = array_chunk($document->elements($row . '//*[contains(@class, "layout-builder-inspector-row-menu")]//*[@role="menuitem"]'), 4);

    expect(array_map($text, $document->elements($row . '//*[contains(@class, "fi-fo-repeater-item-header-label")]')))
        ->toBe(['Get started with a free quote', 'Link: https://example.com/call', 'Button'])
        ->and(array_map(static fn (array $menu): array => array_map($text, $menu), $menus))
        ->toBe(array_fill(0, 3, ['Move up', 'Move down', 'Duplicate', 'Remove']))
        ->and($document->elements($row . '//button[@aria-label="More for Get started with a free quote"]'))->toHaveCount(1)
        ->and(array_map($text, $document->elements('//*[contains(@class, "layout-builder-inspector-rows")]//*[contains(@class, "fi-fo-repeater-add")]')))->toBe(['Add button']);

    // The menu runs the list's own actions.
    $rows = layoutBuilderOf($panel)->getSchema('inspectorWidgetForm')?->getFlatFields(withHidden: true)['meta.actions'] ?? null;
    throw_unless($rows instanceof ActionsRepeater, RuntimeException::class, 'Expected the list of buttons.');
    $keys = array_keys((array) $rows->getRawState());
    $panel->call('mountAction', 'moveDown', ['item' => $keys[0]], ['schemaComponent' => $rows->getKey()]);

    expect(array_column((array) $panel->get('inspectorWidgetData.meta.actions'), 'label'))->toBe([null, 'Get started with a free quote', null]);
});

it('names a row that has no name of its own after its heading', function (): void {
    // Bug caught: rows without a name showed only icons.
    $widget = groupedWidget(WidgetConfiguratorEnum::KitchenSinkReference, ['meta' => ['sections' => [['key' => 'one', 'heading' => 'First heading', 'summary' => 'Short']]]]);
    $document = new RenderedDocument(groupedPanel($widget)->html());

    expect($document->elements('//*[contains(@class, "layout-builder-inspector-rows")]//*[contains(@class, "fi-fo-repeater-item-header-label")][normalize-space()="First heading"]'))->toHaveCount(1);
});

it('chooses the language in one row, and shows no row for a site with one language', function (): void {
    // Bug caught: language tabs and their box took a sixth of the panel's width from every field.
    $widget = groupedWidget();
    Translation::factory()->translatable($widget)->create(['title' => 'Welcome']);
    $language = '//*[@data-layout-builder-surface="inspector-language"]';
    $panel = '//*[@data-layout-builder-surface="inspector-fields"]';

    $english = Language::query()->sole();
    $document = new RenderedDocument(groupedPanel($widget)->html());
    expect($document->elements($language))->toBe([])
        ->and($document->elements($panel . '//*[@role="tab" or @role="tablist"]'))->toBe([]);

    $german = Language::factory()->create(['name' => 'German', 'code' => 'de']);
    Cache::flush();
    $other = groupedWidget(widget: ['key' => 'grouped-two']);
    Translation::factory()->translatable($other)->language($english)->create(['title' => 'Welcome']);
    $document = new RenderedDocument(groupedPanel($other)->html());
    expect($document->elements($language . '//option'))->toHaveCount(1)
        ->and(array_map(static fn (DOMElement $item): string => trim($item->textContent), $document->elements($language . '//*[@role="menuitem"]')))
        ->toBe(['Add German', 'Copy this text to German', 'Remove this language']);

    Translation::factory()->translatable($other)->language($german)->create(['title' => 'Willkommen']);
    $document = new RenderedDocument(groupedPanel($other->refresh())->html());

    expect($document->elements($language . '//option'))->toHaveCount(2)
        ->and($document->elements($panel . '//*[@role="tabpanel"]'))->toHaveCount(2)
        ->and($document->elements($panel . '//*[@role="tab" or @role="tablist"]'))->toBe([]);
});

it('opens a widget whose text is made of blocks, with one row and one menu for each block', function (): void {
    // Bug caught: the panel asked a block for its fields before the block had a form, and answered 500.
    $widget = groupedWidget();
    Blueprint::query()->findOrFail($widget->blueprint_id)->update(['meta' => ['content_structure' => ContentStructure::Blocks->value]]);
    Translation::factory()->translatable($widget)->create(['title' => 'Blocks', 'content' => json_encode([
        ['type' => 'content', 'data' => ['content' => '<p>First</p>']],
        ['type' => 'content', 'data' => ['content' => '<p>Second</p>']],
    ], JSON_THROW_ON_ERROR)]);

    $panel = groupedPanel($widget)->assertOk();
    $document = new RenderedDocument($panel->html());
    $row = '//*[contains(@class, "layout-builder-inspector-rows")]//li[contains(@class, "fi-fo-builder-item ")]';
    $editors = array_values(array_filter(
        layoutBuilderOf($panel)->getSchema('inspectorWidgetForm')?->getFlatFields(withHidden: true) ?? [],
        static fn (Field $field): bool => $field instanceof RichEditor,
    ));

    expect($document->elements($row))->toHaveCount(2)
        ->and($document->elements($row . '//*[contains(@class, "layout-builder-inspector-row-menu")]'))->toHaveCount(2)
        ->and($editors)->toHaveCount(2)
        ->and($editors[0]->getToolbarButtons())->toHaveCount(1);
});
