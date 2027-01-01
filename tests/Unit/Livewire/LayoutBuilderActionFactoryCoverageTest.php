<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Livewire\Filament\Support\LayoutBuilderActionFactory;
use Capell\LayoutBuilder\Livewire\Filament\WidgetPicker;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderActionFlowHarness;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderActionSchemaHarness;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderMutationHarness;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Livewire as LivewireComponent;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Translation\Translator;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('shows the layout copy action only when the page context and layout permissions allow them', function (
    bool $inPageContext,
    bool $shared,
    bool $canEditPageLayout,
    bool $canEditLayout,
    bool $duplicateVisible,
): void {

    $policy = new class($canEditPageLayout, $canEditLayout)
    {
        public function __construct(
            private bool $canEditPageLayout,
            private bool $canEditLayout,
        ) {}

        public function editContent(Authenticatable $actor, Model $record): bool
        {
            return true;
        }

        public function editLayout(Authenticatable $actor, Model $record): bool
        {
            return $record instanceof Page ? $this->canEditPageLayout : $this->canEditLayout;
        }
    };

    app()->instance($policy::class, $policy);
    Gate::policy(Page::class, $policy::class);
    Gate::policy(Layout::class, $policy::class);

    $layout = Layout::factory()->create();
    $layoutBuilder = new LayoutBuilder;
    $layoutBuilder->layout = $layout;

    if ($inPageContext) {
        $layoutBuilder->page = Page::factory()->create(['layout_id' => $layout->getKey()]);
    }

    if ($shared) {
        Page::factory()->create(['layout_id' => $layout->getKey()]);
    }

    test()->actingAs(User::factory()->create());
    $factory = new LayoutBuilderActionFactory($layoutBuilder);

    expect($layoutBuilder->canEditContent())->toBeTrue()
        ->and($factory->duplicateLayoutAction()->livewire($layoutBuilder)->isVisible())->toBe($duplicateVisible);
})->with([
    'shared layout editor' => [true, true, true, true, true],
    'shared content only editor' => [true, true, false, false, false],
    'shared page layout permission only' => [true, true, true, false, false],
    'shared layout permission only' => [true, true, false, true, false],
    'unshared layout editor' => [true, false, true, true, true],
    'layout editor outside page context' => [false, true, true, true, false],
]);

it('does what each button of the editor says, and can undo a move', function (): void {
    test()->actingAsAdmin();
    $first = Widget::factory()->create(['key' => 'first']);
    $second = Widget::factory()->create(['key' => 'second']);
    $layout = Layout::factory()->create(['containers' => [
        'main' => ['widgets' => [['widget_key' => $first->key, 'occurrence' => 1], ['widget_key' => $second->key, 'occurrence' => 1]]],
        'aside' => ['widgets' => []],
    ]]);
    $builder = Livewire::test(LayoutBuilder::class, ['layout' => $layout]);
    $press = static function (string $button, array $arguments = [], array $data = []) use ($builder): array {
        $builder->callAction($button, data: $data, arguments: $arguments)->assertHasNoActionErrors();

        return array_map(
            static fn (mixed $container): array => array_column(capell_test_array(data_get($container, 'widgets', [])), 'widget_key'),
            capell_test_array($builder->get('containers')),
        );
    };

    expect($press('moveWidgetDown', ['containerKey' => 'main', 'widgetIndex' => 0]))->toBe(['main' => ['second', 'first'], 'aside' => []])
        ->and($press('moveWidgetUp', ['containerKey' => 'main', 'widgetIndex' => 1]))->toBe(['main' => ['first', 'second'], 'aside' => []])
        ->and($press('moveWidgetToContainer', ['containerKey' => 'main', 'widgetIndex' => 0], ['target_container' => 'aside']))->toBe(['main' => ['second'], 'aside' => ['first']])
        ->and($press('duplicateWidget', ['containerKey' => 'aside', 'widgetIndex' => 0]))->toBe(['main' => ['second'], 'aside' => ['first', 'first']])
        ->and($press('removeWidget', ['containerKey' => 'aside', 'widgetIndex' => 1]))->toBe(['main' => ['second'], 'aside' => ['first']])
        ->and($press('moveContainerDown', ['containerKey' => 'main']))->toBe(['aside' => ['first'], 'main' => ['second']])
        ->and($press('moveContainerUp', ['containerKey' => 'main']))->toBe(['main' => ['second'], 'aside' => ['first']])
        ->and($press('undoLayoutMutation'))->toBe(['aside' => ['first'], 'main' => ['second']])
        ->and($press('redoLayoutMutation'))->toBe(['main' => ['second'], 'aside' => ['first']])
        ->and(array_values($press('duplicateContainer', ['containerKey' => 'main'])))->toBe([['second'], ['second'], ['first']])
        ->and(array_values($press('removeContainer', ['containerKey' => 'aside'])))->toBe([['second'], ['second']]);

    $press('editContainer', ['containerKey' => 'main'], ['key' => 'main', 'meta' => ['area' => 'main', 'html_class' => 'featured']]);
    $press('saveLayout');

    $saved = capell_test_array($layout->refresh()->containers);
    expect($saved)->toHaveCount(2)->not->toHaveKey('aside')
        ->and(data_get($saved, 'main.widgets.0.widget_key'))->toBe('second')
        ->and(data_get($saved, 'main.meta.html_class'))->toBe('featured');
});

it('builds change layout options from site-aware layout state', function (): void {
    $site = Site::factory()->create();
    $otherSite = Site::factory()->create();
    $currentLayout = Layout::factory()->site($site)->create(['name' => 'Current Site Layout', 'default' => true]);
    $globalLayout = Layout::factory()->create(['name' => 'Global Layout', 'site_id' => null]);
    $otherSiteLayout = Layout::factory()->site($otherSite)->create(['name' => 'Other Site Layout']);
    Page::factory()->count(2)->site($site)->create(['layout_id' => $currentLayout->getKey()]);

    $layoutBuilder = new LayoutBuilderActionFlowHarness;
    $layoutBuilder->site = $site;
    $layoutBuilder->layout = $currentLayout;
    $layoutBuilder->page = Page::factory()->site($site)->create(['layout_id' => $currentLayout->getKey()]);

    $factory = new LayoutBuilderActionFactory($layoutBuilder);
    $schema = $factory->changeLayoutAction()->livewire($layoutBuilder)->getSchema(Schema::make($layoutBuilder))?->getComponents(withHidden: true);
    throw_unless(is_array($schema), RuntimeException::class);
    $select = $schema[0] ?? null;

    expect($select)->toBeInstanceOf(Select::class);

    /** @var Select $select */
    $options = $select->getOptions();

    expect($options)->toHaveKeys([$currentLayout->getKey(), $globalLayout->getKey()])
        ->and($options)->not->toHaveKey($otherSiteLayout->getKey())
        ->and($select->getDefaultState())->toBeInt();
});

it('adds an item to a widget, and stores the words changed on it', function (): void {
    $layoutBuilder = new LayoutBuilderActionFlowHarness;
    $layoutBuilder->layout = Layout::factory()->create(['name' => 'Asset workflow layout']);
    // Nobody is signed in, and changes to a live page need somebody who may publish it.
    $layoutBuilder->page = Page::factory()->create(['visible_from' => PublishSentinel::draftValue()]);
    $layoutBuilder->containers = [
        'main' => [
            'widgets' => [
                ['widget_key' => 'hero', 'meta' => [], 'occurrence' => 1],
            ],
        ],
    ];
    $layoutBuilder->assets = ['main' => [[]]];
    $layoutBuilder->selectedRecords = ['main' => [[]]];

    $assetPage = Page::factory()->create(['name' => 'Hero asset page']);
    $widget = Widget::factory()->create([
        'name' => 'Hero widget',
        'key' => 'hero',
        'admin' => ['asset_types' => ['page']],
    ]);
    $widget->setRelation('assets', new EloquentCollection);

    $layoutBuilder->containerWidgetRecord = $widget;

    $newWidgetAsset = WidgetAsset::query()->make([
        'widget_id' => $widget->getKey(),
        'workspace_id' => 0,
        'asset_type' => 'page',
        'asset_id' => $assetPage->getKey(),
        'meta' => [],
        'order' => 1,
        'occurrence' => 1,
    ]);
    $newWidgetAsset->setRelation('asset', $assetPage);

    $layoutBuilder->mountedActionSchemaForTest = Schema::make(new LayoutBuilderActionSchemaHarness)
        ->record($newWidgetAsset);

    $factory = new LayoutBuilderActionFactory($layoutBuilder);

    invokeLayoutBuilderAction(
        $factory->addAssetAction(),
        $layoutBuilder,
        data: [
            $assetPage->getKey() => ['caption' => 'Added through the action'],
        ],
        arguments: [
            'containerKey' => 'main',
            'widgetIndex' => 0,
            'type' => 'page',
        ],
    );

    $addedAssetState = $layoutBuilder->assets['main'][0][0] ?? [];

    $persistedAsset = WidgetAsset::factory()
        ->widget($widget)
        ->asset($assetPage)
        ->create([
            'workspace_id' => 0,
            'container' => 'main',
            'occurrence' => 1,
            'order' => 1,
            'meta' => ['caption' => 'Before edit'],
            'pageable_id' => $layoutBuilder->page->getKey(),
            'pageable_type' => $layoutBuilder->page->getMorphClass(),
        ]);
    $persistedAsset->setRelation('asset', $assetPage);

    $widget->setRelation('assets', new EloquentCollection([$persistedAsset]));
    $layoutBuilder->assets = [
        'main' => [
            [
                [
                    'id' => $persistedAsset->getKey(),
                    'widget_id' => $widget->getKey(),
                    'workspace_id' => 0,
                    'asset_id' => $assetPage->getKey(),
                    'asset_type' => $assetPage->getMorphClass(),
                    'meta' => ['caption' => 'Before edit'],
                    'order' => 1,
                    'occurrence' => 1,
                    'pageable_id' => $layoutBuilder->page->getKey(),
                    'pageable_type' => $layoutBuilder->page->getMorphClass(),
                    'container' => 'main',
                ],
            ],
        ],
    ];

    $editSchema = Schema::make(new LayoutBuilderActionSchemaHarness)
        ->record($persistedAsset);
    $editAction = $factory->editWidgetAssetAction();

    invokeLayoutBuilderWidgetAssetEditAction(
        $editAction,
        $layoutBuilder,
        $persistedAsset,
        $editSchema,
        data: ['meta' => ['caption' => 'Edited through the action']],
        arguments: [
            'containerKey' => 'main',
            'widgetIndex' => 0,
            'index' => 0,
            'type' => $assetPage->getMorphClass(),
            'contentInventorySignature' => $layoutBuilder->contentInventorySignature(),
        ],
    );

    expect($layoutBuilder->assets['main'][0][0])->toMatchArray([
        'meta' => ['caption' => 'Edited through the action'],
    ])
        ->and($addedAssetState)->toMatchArray([
            'asset_id' => $assetPage->getKey(),
            'asset_type' => 'page',
            'meta' => ['caption' => 'Added through the action'],
            'pageable_id' => $layoutBuilder->page->getKey(),
            'pageable_type' => $layoutBuilder->page->getMorphClass(),
            'container' => 'main',
        ])
        ->and($persistedAsset->fresh()?->meta)->toBe(['caption' => 'Edited through the action'])
        ->and($layoutBuilder->assets['main'][0][0]['meta'])->toBe(['caption' => 'Edited through the action']);
});

it('keeps widgets, items and settings together when areas are renamed, copied and removed', function (): void {
    $heroWidget = Widget::factory()->create(['key' => 'hero', 'name' => 'Hero']);
    $cardsWidget = Widget::factory()->create(['key' => 'cards', 'name' => 'Cards']);
    $featureWidget = Widget::factory()->create(['key' => 'feature', 'name' => 'Feature']);

    $layoutBuilder = new LayoutBuilderMutationHarness;
    $layoutBuilder->layout = Layout::factory()->create();
    $layoutBuilder->containers = [
        'main' => [
            'widgets' => [
                ['widget_key' => 'hero', 'meta' => ['html_class' => 'lead'], 'occurrence' => 1],
                ['widget_key' => 'cards', 'meta' => [], 'occurrence' => 1],
            ],
        ],
        'aside' => [
            'widgets' => [],
        ],
    ];
    $layoutBuilder->assets = [
        'main' => [
            [
                [
                    'asset_id' => 10,
                    'asset_type' => 'Page',
                    'container' => 'main',
                    'occurrence' => 1,
                ],
            ],
            [],
        ],
        'aside' => [],
    ];
    $layoutBuilder->originalAssets = $layoutBuilder->assets;
    $layoutBuilder->selectedRecords = ['main' => [['Page.10'], []], 'aside' => []];
    $layoutBuilder->knownContainerKeys = ['main', 'aside'];
    $layoutBuilder->seedContainerWidgets([
        'main' => [$heroWidget, $cardsWidget],
        'aside' => [],
    ]);

    $layoutBuilder->saveContainer([
        'key' => 'primary',
        'meta' => ['area' => 'content'],
    ], 'main');
    $renamedAssetContainer = $layoutBuilder->assets['primary'][0][0]['container'] ?? null;
    $layoutBuilder->duplicateContainer('primary');
    $addedWidgetIndex = $layoutBuilder->addWidgetToContainer($featureWidget, 'primary');
    $layoutBuilder->insertContainerWidgetAtPositionForTest('primary', $addedWidgetIndex, 0);
    $layoutBuilder->editLayoutWidget('primary', 0, ['html_class' => 'featured']);
    $layoutBuilder->duplicateWidget('primary', 0, withAssets: false);
    $layoutBuilder->removeWidget('primary', 1);
    $layoutBuilder->removeContainer('aside');

    $primaryWidgetsValue = data_get($layoutBuilder->containers, 'primary.widgets');
    $primaryWidgets = is_array($primaryWidgetsValue) ? $primaryWidgetsValue : [];

    expect($layoutBuilder->containers)->toHaveKey('primary')
        ->and($layoutBuilder->containers)->not->toHaveKey('main')
        ->and($layoutBuilder->containers)->not->toHaveKey('aside')
        ->and($renamedAssetContainer)->toBe('primary')
        ->and($layoutBuilder->knownContainerKeys)->toContain('primary')
        ->and($layoutBuilder->knownContainerKeys)->not->toContain('main')->not->toContain('aside')
        ->and($primaryWidgets[0]['widget_key'])->toBe('feature')
        ->and($primaryWidgets[0]['meta']['html_class'])->toBe('featured')
        ->and($primaryWidgets)->toHaveCount(3)
        ->and($layoutBuilder->containerWidgetsForTest()['primary'][0]->is($featureWidget))->toBeTrue()
        ->and($layoutBuilder->containerWidgetKeysForTest())->toContain('feature', 'hero')
        ->and($layoutBuilder->layoutModified)->toBeTrue();
});

it('loads persisted widget container definitions when loading layout state', function (): void {
    $layoutBuilder = new LayoutBuilderMutationHarness;
    $layoutBuilder->layout = Layout::factory()->create([
        'containers' => [
            'main' => [
                'widgets' => [
                    ['widget_key' => 'hero', 'meta' => ['html_class' => 'legacy']],
                    'raw-widget-key',
                ],
                'meta' => ['area' => 'main'],
            ],
        ],
    ]);
    $layoutBuilder->containers = null;

    $layoutBuilder->setupContainersFromLayoutForTest();
    $layoutBuilder->setupContainersFromLayoutForTest();

    $containers = capell_test_array($layoutBuilder->containers);
    $mainContainer = capell_test_array($containers['main'] ?? null);
    $widgets = capell_test_array($mainContainer['widgets'] ?? null);

    expect($widgets[0])->toMatchArray([
        'widget_key' => 'hero',
        'meta' => ['html_class' => 'legacy'],
    ])
        ->and($widgets[1])->toBe('raw-widget-key')
        ->and($layoutBuilder->knownContainerKeys)->toBe(['main']);
});

/**
 * @param  array<array-key, mixed>  $data
 * @param  array<array-key, mixed>  $arguments
 */
function invokeLayoutBuilderAction(
    Action $action,
    LayoutBuilderActionFlowHarness $layoutBuilder,
    array $data = [],
    array $arguments = [],
): void {
    $closure = $action->getActionFunction();

    expect($closure)->not->toBeNull();

    $action->evaluate(
        $closure,
        [
            'action' => $action,
            'livewire' => $layoutBuilder,
            'data' => $data,
            'arguments' => $arguments,
        ],
        [
            Action::class => $action,
            LayoutBuilder::class => $layoutBuilder,
            LayoutBuilderActionFlowHarness::class => $layoutBuilder,
        ],
    );
}

/**
 * @param  array<array-key, mixed>  $data
 * @param  array<array-key, mixed>  $arguments
 */
function invokeLayoutBuilderWidgetAssetEditAction(
    Action $action,
    LayoutBuilderActionFlowHarness $layoutBuilder,
    WidgetAsset $record,
    Schema $schema,
    array $data,
    array $arguments,
): void {
    $closure = $action->getActionFunction();

    expect($closure)->not->toBeNull();

    $action->evaluate(
        $closure,
        [
            'record' => $record,
            'data' => $data,
            'livewire' => $layoutBuilder,
            'arguments' => $arguments,
            'action' => $action,
            'schema' => $schema,
        ],
        [
            Action::class => $action,
            LayoutBuilder::class => $layoutBuilder,
            LayoutBuilderActionFlowHarness::class => $layoutBuilder,
            WidgetAsset::class => $record,
            Schema::class => $schema,
        ],
    );
}

it('adds the picked widget through the translated one-click picker', function (): void {
    __('capell-layout-builder::heading.add_widget_to_container');
    resolve(Translator::class)->addLines(['heading.add_widget_to_container' => 'Choose a component'], app()->getLocale(), 'capell-layout-builder');

    $hero = Widget::factory()->create(['key' => 'hero', 'status' => true]);
    $layoutBuilder = new LayoutBuilderMutationHarness;
    $layoutBuilder->layout = Layout::factory()->create();
    $layoutBuilder->containers = ['main' => ['widgets' => []]];
    $layoutBuilder->assets = ['main' => []];
    $layoutBuilder->selectedRecords = ['main' => []];
    $layoutBuilder->knownContainerKeys = ['main'];
    $layoutBuilder->seedContainerWidgets(['main' => []]);

    $arguments = ['containerKey' => 'main', 'position' => 0, 'widget' => $hero->getKey()];
    $action = new LayoutBuilderActionFactory($layoutBuilder)->addWidgetAction()
        ->livewire($layoutBuilder)->arguments($arguments);

    $text = static fn (mixed $value): string => $value instanceof Htmlable ? $value->toHtml() : (is_string($value) ? $value : '');
    expect($text($action->getModalHeading()))->toBe('Choose a component')
        ->and($action->getModalSubmitAction())->toBeNull();

    $schema = $action->getSchema(Schema::make($layoutBuilder));
    throw_unless($schema instanceof Schema, RuntimeException::class, 'Expected the widget picker schema.');
    $picker = collect($schema->getComponents())->first(fn ($component): bool => $component instanceof LivewireComponent);
    throw_unless($picker instanceof LivewireComponent, RuntimeException::class, 'Expected the widget picker component.');
    expect($picker->getComponent())->toBe(WidgetPicker::class);

    $handler = $action->getActionFunction();
    throw_unless($handler instanceof Closure, RuntimeException::class, 'Expected the add widget action.');
    $action->evaluate($handler, [
        'livewire' => $layoutBuilder,
        'data' => [],
        'arguments' => $arguments,
    ]);

    $widgets = capell_test_array(data_get($layoutBuilder->containers, 'main.widgets'));
    expect(array_column($widgets, 'widget_key'))->toBe(['hero'])
        ->and($layoutBuilder->layoutModified)->toBeTrue();
});
