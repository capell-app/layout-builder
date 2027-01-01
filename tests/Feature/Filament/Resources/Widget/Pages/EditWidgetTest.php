<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Enums\PresentationWidthMode;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\EditWidget;
use Capell\LayoutBuilder\Filament\Resources\Widgets\RelationManagers\WidgetAssetsRelationManager;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)
    ->group('widget');

beforeEach(function (): void {
    resolve(LayoutBuilderAdminRegistrar::class)->register();
    test()->actingAsAdmin();
    Permission::create([
        'name' => CapellPermission::ManageAdvancedPresentationSettings->name(),
        'guard_name' => 'web',
    ]);
    auth()->user()?->givePermissionTo(CapellPermission::ManageAdvancedPresentationSettings->name());
});

test('widget type select edit action preserves type identity and saves presentation settings', function (): void {
    $type = Blueprint::factory()->create([
        'name' => 'System',
        'key' => 'system',
        'type' => 'widget',
        'admin' => [
            'type_configurator' => 'Widget',
            'configurator' => 'System',
            'layout_widget_configurator' => 'Default',
        ],
        'meta' => [
            'component' => 'capell.layout-builder.widget.default',
            'resource_groups' => ['system'],
        ],
    ]);

    $widget = Widget::factory()->create([
        'name' => 'Breadcrumbs',
        'key' => 'breadcrumbs',
        'blueprint_id' => $type->getKey(),
    ]);

    $livewire = Livewire::test(EditWidget::class, [
        'record' => $widget->getRouteKey(),
    ])
        ->mountAction(TestAction::make('editOption')->schemaComponent('blueprint_id', schema: 'form'))
        ->set('mountedActions.0.data.name', 'Changed name')
        ->set('mountedActions.0.data.key', 'changed-key')
        ->set('mountedActions.0.data.type', 'page')
        ->set('mountedActions.0.data.meta.presentation.width_mode', PresentationWidthMode::Container->value);

    $livewire
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $type->refresh();

    expect($type->name)->toBe('Changed name')
        ->and($type->key)->toBe('changed-key')
        ->and($type->getRawOriginal('type'))->toBe('widget')
        ->and($type->component)->toBe('capell.layout-builder.widget.default')
        ->and($type->meta)->toMatchArray([
            'resource_groups' => ['system'],
        ])
        ->and(data_get($type->meta, 'presentation.width_mode'))->toBe(PresentationWidthMode::Container->value);
});

test('widget type cannot be reassigned from the edit form payload', function (): void {
    $type = Blueprint::factory()->create([
        'type' => 'widget',
        'admin' => [
            'type_configurator' => 'Widget',
        ],
    ]);
    $otherType = Blueprint::factory()->create([
        'type' => 'widget',
        'admin' => [
            'type_configurator' => 'Widget',
        ],
    ]);
    $widget = Widget::factory()->create([
        'blueprint_id' => $type->getKey(),
    ]);

    Livewire::test(EditWidget::class, [
        'record' => $widget->getRouteKey(),
    ])
        ->fillForm([
            'blueprint_id' => $otherType->getKey(),
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($widget->refresh()->blueprint_id)->toBe($type->getKey());
});

test('widget edit header shows authoritative layout usage alongside disabled state', function (): void {
    $widget = Widget::factory()->create([
        'key' => 'disabled-used-widget',
        'status' => false,
    ]);

    Layout::factory()->create([
        'containers' => [
            'main' => [
                'widgets' => [
                    ['widget_key' => $widget->key, 'occurrence' => 1],
                ],
            ],
        ],
    ]);

    Livewire::test(EditWidget::class, [
        'record' => $widget->getRouteKey(),
    ])
        ->assertSee(__('capell-admin::generic.disabled'))
        ->assertSee('1 layout');
});

test('widget edit derives the background mode from stored media before the upload hydrates', function (MediaCollectionEnum $collection, ?string $color, string $mode): void {
    Storage::fake('public');
    $widget = Widget::factory()->create([
        'meta' => ['background_color' => $color],
    ]);
    $widget->addMediaFromString('existing-image')
        ->usingFileName('existing.jpg')
        ->toMediaCollection($collection->value);

    Livewire::test(EditWidget::class, [
        'record' => $widget->getRouteKey(),
    ])
        ->assertSuccessful()
        ->assertSet('data.background_mode', $mode);
})->with([
    'background image' => [MediaCollectionEnum::BackgroundImage, null, 'image'],
    'background colour and image' => [MediaCollectionEnum::BackgroundImage, '#123456', 'color_image'],
    'foreground image only' => [MediaCollectionEnum::Image, null, 'none'],
    'foreground image and background colour' => [MediaCollectionEnum::Image, '#123456', 'color'],
]);

test('widget background replacement keeps the uploaded media attached', function (): void {
    Storage::fake('public');
    $widget = Widget::factory()->create([
        'meta' => [
            'background_image' => 'media/background_image/legacy.jpg',
        ],
    ]);
    $existing = $widget->addMediaFromString('existing-image')
        ->usingFileName('existing.jpg')
        ->toMediaCollection('background_image');
    $existingPath = $existing->getPathRelativeToRoot();

    $replacement = UploadedFile::fake()->image('replacement.jpg');

    Livewire::test(EditWidget::class, [
        'record' => $widget->getRouteKey(),
    ])
        ->fillForm([
            'background_mode' => 'image',
            'background_image' => [$replacement],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $saved = $widget->refresh()->getFirstMedia('background_image');

    expect($saved)->not->toBeNull()
        ->and($saved?->file_name)->not->toBe('existing.jpg')
        ->and($saved?->getPathRelativeToRoot())->not->toBe($existingPath);

    if ($saved !== null) {
        Storage::disk('public')->assertExists($saved->getPathRelativeToRoot());
    }
});

test('widget editor exposes the native assets manager when related records may be viewed', function (): void {
    $widget = Widget::factory()->create();
    $user = User::factory()->create();
    test()->actingAs($user);
    foreach (['Update:Widget', 'View:Widget', 'ViewAny:Widget'] as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission));
    }

    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'viewAny' && ($arguments[0] ?? null) === WidgetAsset::class ? true : null);

    Livewire::test(EditWidget::class, ['record' => $widget->getRouteKey()])
        ->assertSuccessful()
        ->assertSeeHtml('wire:name="' . WidgetAssetsRelationManager::class . '"');
});

test('widget editor hides the assets manager when related records may not be viewed', function (): void {
    $widget = Widget::factory()->create();
    $user = User::factory()->create();
    test()->actingAs($user);
    foreach (['Update:Widget', 'View:Widget', 'ViewAny:Widget'] as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission));
    }

    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'viewAny' && ($arguments[0] ?? null) === WidgetAsset::class ? false : null);

    Livewire::test(EditWidget::class, ['record' => $widget->getRouteKey()])
        ->assertSuccessful()
        ->assertDontSeeHtml('wire:name="' . WidgetAssetsRelationManager::class . '"');
});

test('native widget assets table distinguishes broken and unplaced references without changing them', function (): void {
    $widget = Widget::factory()->create();
    $broken = WidgetAsset::factory()->widget($widget)->create([
        'asset_type' => $widget->getMorphClass(),
        'asset_id' => 999999999,
    ]);
    $unplaced = WidgetAsset::factory()->widget($widget)->asset($widget)->create();
    $before = [$broken->refresh()->getRawOriginal(), $unplaced->refresh()->getRawOriginal()];

    Livewire::test(WidgetAssetsRelationManager::class, [
        'ownerRecord' => $widget,
        'pageClass' => EditWidget::class,
    ])
        ->assertCanSeeTableRecords([$broken, $unplaced])
        ->assertSee(__('capell-layout-builder::table.widget_asset_usage_broken'))
        ->assertSee(__('capell-layout-builder::table.widget_asset_usage_unscoped'));

    expect([$broken->refresh()->getRawOriginal(), $unplaced->refresh()->getRawOriginal()])->toBe($before);
});

test('native widget assets table is searched while an item is left on a page of an uninstalled extension', function (): void {
    $widget = Widget::factory()->create();
    $wanted = WidgetAsset::factory()->widget($widget)->asset(Page::factory()->create(['name' => 'Opening hours']))->create();
    $other = WidgetAsset::factory()->widget($widget)->asset(Page::factory()->create(['name' => 'Contact']))->create();
    $leftBehind = WidgetAsset::factory()->widget($widget)->page(Page::factory()->create(), 'main', 1)->create();
    WidgetAsset::query()->whereKey($leftBehind->getKey())->update(['pageable_type' => 'record_of_an_uninstalled_extension']);

    Livewire::test(WidgetAssetsRelationManager::class, [
        'ownerRecord' => $widget,
        'pageClass' => EditWidget::class,
    ])
        ->call('loadTable')
        ->searchTable('Opening')
        ->assertCanSeeTableRecords([$wanted])
        ->assertCanNotSeeTableRecords([$other]);
});

test('the add menu on the widget screen adds an item of the chosen type', function (): void {
    // Bug caught: the menu sent no type with the click, and the screen answered with a server error.
    $blueprint = Blueprint::factory()->create(['type' => 'widget', 'admin' => ['configurator' => 'Assets', 'asset_types' => ['page', 'section']]]);
    $widget = Widget::factory()->create(['key' => 'items', 'blueprint_id' => $blueprint->getKey()]);
    $screen = Livewire::test(EditWidget::class, ['record' => $widget->getRouteKey()]);

    // Send what the rendered menu sends.
    preg_match_all('/mountAction\(\'add_asset\', JSON\.parse\(\'(.+?)\'\), JSON\.parse\(\'(.+?)\'\)\)/', html_entity_decode($screen->html(), ENT_QUOTES), $clicks);
    $plain = static fn (array $sent): array => str_replace('\u0022', '"', $sent);
    $choices = array_combine($plain($clicks[1]), $plain($clicks[2]));
    $context = (array) json_decode($choices['{"asset_type":"section"}'] ?? '', true);
    expect($choices)->toHaveKeys(['{"asset_type":"section"}', '{"asset_type":"page"}']);

    $screen->call('mountAction', 'add_asset', ['asset_type' => 'section'], $context)->assertHasNoErrors();
    $screen->call('mountAction', 'add_asset', ['asset_type' => 'page'], $context)->assertHasNoErrors();
    $items = (array) $screen->get('data.widgetAssets');
    expect(array_column($items, 'asset_type'))->toBe(['section', 'page']);

    // Choosing the page draws the link to it.
    $page = Page::factory()->create(['name' => 'Chosen page']);
    $screen->set('data.widgetAssets.' . array_key_last($items) . '.asset_id', $page->getKey())->assertHasNoErrors()->assertSee('Chosen page');
});

it('offers no second add button over the list of items', function (): void {
    // Bug caught: "Add Asset" over the list asked for no kind of item and ended in a server error. Items are added above it.
    $widget = Widget::factory()->create();

    Livewire::test(WidgetAssetsRelationManager::class, ['ownerRecord' => $widget, 'pageClass' => EditWidget::class])
        ->assertSuccessful()
        ->assertTableActionDoesNotExist('create');
});

it('shows the names of a widget and its type as typed in the heading', function (): void {
    $type = Blueprint::factory()->create([
        'name' => 'Salt <i>& vinegar</i>',
        'key' => 'system',
        'type' => 'widget',
        'admin' => ['type_configurator' => 'Widget', 'configurator' => 'System', 'layout_widget_configurator' => 'Default'],
        'meta' => ['component' => 'capell.layout-builder.widget.default', 'resource_groups' => ['system']],
    ]);
    $widget = Widget::factory()->create(['name' => 'Fish <b>& chips</b>', 'blueprint_id' => $type->getKey()]);

    Livewire::test(EditWidget::class, ['record' => $widget->getRouteKey()])
        ->assertSuccessful()
        ->assertSee('Fish <b>& chips</b>')
        ->assertDontSeeHtml('<b>& chips</b>')
        ->assertSee('Salt <i>& vinegar</i>')
        ->assertDontSeeHtml('<i>& vinegar</i>');
});
