<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderWithForgetfulAction;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/** An open page builder with a widget of two items, an area linked to a preset and an empty one. Its changes are saved. */
function undoStepEditor(): Testable
{
    $site = Site::factory()->create();
    $widget = Widget::factory()->create(['key' => 'items', 'admin' => ['asset_types' => ['page']]]);
    Widget::factory()->create(['key' => 'other']);
    $layout = Layout::factory()->site($site)->create(['containers' => [
        'main' => ['meta' => ['responsive' => ['tablet' => ['colspan' => 6]]], 'widgets' => [
            ['widget_key' => 'items', 'occurrence' => 1],
            ['widget_key' => 'other', 'occurrence' => 1],
        ]],
        'linked' => ['widgets' => [['widget_key' => 'other', 'occurrence' => 1]]],
        'empty' => ['widgets' => []],
    ]]);
    $page = Page::factory()->create(['site_id' => $site->getKey(), 'layout_id' => $layout->getKey()]);

    foreach (['first', 'second'] as $order => $name) {
        $item = Page::factory()->create(['site_id' => $site->getKey(), 'layout_id' => $layout->getKey(), 'name' => $name]);
        WidgetAsset::factory()->widget($widget)->page($page, 'main', 1)->create(['asset_type' => $item->getMorphClass(), 'asset_id' => $item->getKey(), 'order' => $order + 1]);
    }

    return Livewire::test(LayoutBuilder::class, ['layoutId' => $layout->getKey(), 'siteId' => $site->getKey(), 'pageId' => $page->getKey(), 'pageClass' => Page::class])
        ->call('showAdvancedLayout')
        ->call('saveLinkedLayoutPreset', ['linked'], 'Shared header')
        ->call('saveLayout')
        ->assertHasNoErrors();
}

/** @return array{array<array-key, mixed>, array<array-key, mixed>} the areas with their widgets, and the items in them, as the person sees them */
function undoStepLayout(Testable $editor): array
{
    return [(array) $editor->get('containers'), (array) $editor->get('assets')];
}

dataset('actions that change the layout', function (): array {
    $other = static fn (): mixed => Widget::query()->where('key', 'other')->sole()->getKey();
    $anItem = static fn (): Page => Page::query()->where('name', 'first')->sole();

    return [
        'add an area' => [static fn (Testable $editor): Testable => $editor->call('insertContainerAtPosition', 1)],
        'copy an area' => [static fn (Testable $editor): Testable => $editor->call('duplicateContainer', 'main')],
        'copy an area with its button' => [static fn (Testable $editor): Testable => $editor->callAction(TestAction::make('duplicateContainer')->arguments(['containerKey' => 'main']))],
        'remove an area' => [static fn (Testable $editor): Testable => $editor->call('removeContainer', 'main')],
        'save the settings of an area' => [static fn (Testable $editor): Testable => $editor->call('saveContainer', ['key' => 'main', 'meta' => ['colspan' => 4]], 'main')],
        'rename an area' => [static fn (Testable $editor): Testable => $editor->call('saveContainer', ['key' => 'top', 'meta' => []], 'main')],
        'move an area' => [static fn (Testable $editor): Testable => $editor->call('moveContainerDown', 'main')],
        'resize an area' => [static fn (Testable $editor): Testable => $editor->call('resizeContainer', 'main', 5)],
        'hide an area' => [static fn (Testable $editor): Testable => $editor->call('toggleContainerHidden', 'main')],
        'drop the settings of an area for one screen size' => [static fn (Testable $editor): Testable => $editor->call('setActiveBreakpoint', 'tablet')->call('resetResponsiveContainerOverride', 'main')],
        'paste an area' => [static fn (Testable $editor): Testable => $editor->call('copyLayoutContainer', 'main')->call('pasteLayoutFragment', 'main')],
        'link an area to a preset' => [static fn (Testable $editor): Testable => $editor->call('saveLinkedLayoutPreset', ['main'], 'Another preset')],
        'take an area off its preset' => [static fn (Testable $editor): Testable => $editor->call('detachContainerFromPreset', 'linked')],
        'insert a preset' => [static fn (Testable $editor): Testable => $editor->call('insertLayoutPreset', 'Shared header', 'main')],
        'start from a ready-made arrangement' => [static fn (Testable $editor): Testable => $editor->call('applyStarterLayoutPreset', 'landing')],
        'add a widget' => [static fn (Testable $editor): Testable => $editor->call('addWidgetsToContainer', 'main', [$other()], null, 0)],
        'add a widget from the picker' => [static fn (Testable $editor): Testable => $editor->dispatch('add-widgets-to-container', containerKey: 'main', widgets: [$other()])],
        'copy a widget' => [static fn (Testable $editor): Testable => $editor->call('duplicateWidget', 'main', 0)],
        'give a widget a copy of its own' => [static fn (Testable $editor): Testable => $editor->call('makeIndependentWidgetCopy', 'main', 0)],
        'remove a widget' => [static fn (Testable $editor): Testable => $editor->call('removeWidget', 'main', 0)],
        'save the settings of a widget in its place' => [static fn (Testable $editor): Testable => $editor->call('editLayoutWidget', 'main', 0, ['html_class' => 'featured'])],
        'move a widget' => [static fn (Testable $editor): Testable => $editor->call('moveWidgetDown', 'main', 0)],
        'move a widget to another area' => [static fn (Testable $editor): Testable => $editor->call('moveWidgetToContainer', 'main', 0, 'empty')],
        'hide a widget' => [static fn (Testable $editor): Testable => $editor->call('toggleWidgetHidden', 'main', 0)],
        'paste a widget' => [static fn (Testable $editor): Testable => $editor->call('copyLayoutWidget', 'main', 0)->call('pasteLayoutFragment', 'empty')],
        'add an item' => [static fn (Testable $editor): Testable => $editor->call('addAssetsToWidget', ['containerKey' => 'main', 'widgetIndex' => 0, 'hasPageAssets' => true], 'page', [Page::factory()->create(['site_id' => $anItem()->site_id])->getKey()])],
        'move an item' => [static fn (Testable $editor): Testable => $editor->call('moveAssetDown', 'main', 0, 0)],
        'remove an item' => [static fn (Testable $editor): Testable => $editor->set('selectedRecords.main.0', ['page.' . $anItem()->id])->call('removeSelectedAssets', 'main', 0)],
    ];
});

it('takes back one action with one Undo and brings it back with one Redo', function (Closure $act): void {
    $editor = undoStepEditor()->call('toggleContainerHidden', 'empty')->assertSet('containers.empty.meta.hidden', true);
    $before = undoStepLayout($editor);

    $act($editor)->assertHasNoErrors();
    $after = undoStepLayout($editor);
    expect($after)->not->toBe($before);

    // The change made before it is still there.
    $editor->call('undoLayoutMutation');
    expect(undoStepLayout($editor))->toBe($before);

    $editor->call('redoLayoutMutation');
    expect(undoStepLayout($editor))->toBe($after);

    // What came back can be saved: an area that was gone for a moment is no stranger to the save.
    $editor->call('undoLayoutMutation')->call('saveLayout')->assertHasNoErrors();
    expect(array_keys((array) Layout::query()->whereKey($editor->get('layout')->getKey())->sole()->containers))->toBe(array_keys($before[0]));
})->with('actions that change the layout');

it('takes back the replacement of a widget that is gone with one Undo', function (): void {
    $widget = Widget::factory()->create(['key' => 'other']);
    $layout = Layout::factory()->create(['containers' => ['main' => ['widgets' => [['widget_key' => 'gone', 'occurrence' => 1]]]]]);
    $editor = Livewire::test(LayoutBuilder::class, ['layout' => $layout])->call('insertContainerAtPosition', 1);
    $before = undoStepLayout($editor);

    $editor->call('replaceMissingWidget', 'main', 0, $widget->getKey())
        ->assertSet('containers.main.widgets.0.widget_key', 'other')
        ->call('undoLayoutMutation');

    expect(undoStepLayout($editor))->toBe($before);
});

it('offers Undo after the first change', function (): void {
    undoStepEditor()->call('removeContainer', 'main')->assertActionVisible('undoLayoutMutation');
});

it('keeps an item that Undo brought back when its widget is removed afterwards', function (): void {
    $editor = undoStepEditor();
    $item = Page::query()->where('name', 'first')->sole();

    $editor->set('selectedRecords.main.0', ['page.' . $item->id])
        ->call('removeSelectedAssets', 'main', 0)
        ->call('undoLayoutMutation')
        ->call('removeWidget', 'main', 0)
        ->call('saveLayout')
        ->assertHasNoErrors();

    // A widget that comes back brings its items along, so only an item that was taken off itself is deleted.
    expect(WidgetAsset::query()->where('asset_id', $item->getKey())->exists())->toBeTrue();
});

it('notices an action that keeps no step of its own', function (): void {
    $layout = Layout::factory()->create(['containers' => ['main' => ['widgets' => []]]]);

    expect(fn (): Testable => Livewire::test(LayoutBuilderWithForgetfulAction::class, ['layout' => $layout])->call('dropEveryArea'))
        ->toThrow('dropEveryArea');
});

it('switches a widget to the shared items and back to items of this page', function (): void {
    // Bug caught: the button said it was done and changed nothing.
    $editor = undoStepEditor();
    $widget = Widget::query()->where('key', 'items')->sole();
    $own = Page::query()->where('name', 'first')->sole();

    foreach (['third', 'fourth'] as $order => $name) {
        $item = Page::factory()->create(['site_id' => $own->site_id, 'layout_id' => $own->layout_id, 'name' => $name]);
        WidgetAsset::factory()->widget($widget)->create(['asset_type' => $item->getMorphClass(), 'asset_id' => $item->getKey(), 'order' => $order + 1]);
    }

    $switch = TestAction::make('togglePageAssets')->arguments(['containerKey' => 'main', 'widgetIndex' => 0]);
    $names = static fn (bool $isShared): array => WidgetAsset::query()->with('asset')
        ->where('widget_id', $widget->getKey())
        ->where('pageable_id', $isShared ? '=' : '!=', null)
        ->orderBy('order')
        ->get()
        ->map(static fn (WidgetAsset $row): mixed => $row->asset?->getAttribute('name'))
        ->all();

    // One Undo takes the switch back, and the page's own items are still there after a save.
    $editor->callAction($switch)->call('undoLayoutMutation')->call('saveLayout')->assertHasNoErrors();
    expect($names(false))->toBe(['first', 'second']);

    // An item added now is a shared one too; asking for that ended in an error.
    $editor->callAction($switch);
    $builder = $editor->instance();
    assert($builder instanceof LayoutBuilder);
    expect($builder->shouldAddPageAssets('main', 0))->toBeFalse();

    $editor->call('saveLayout')->assertHasNoErrors();
    expect($names(false))->toBe([])->and($names(true))->toBe(['third', 'fourth']);

    // The page gets copies: what other pages show stays as it is.
    $editor->callAction($switch)->call('saveLayout')->assertHasNoErrors();
    expect($names(false))->toBe(['third', 'fourth'])->and($names(true))->toBe(['third', 'fourth']);
});

it('shows the shared items of the widgets in a preset as soon as it is inserted', function (string $save): void {
    // Bug caught: the widgets looked empty until the layout was saved and opened again.
    $editor = undoStepEditor();
    $shared = Widget::factory()->create(['key' => 'shared']);
    $item = Page::query()->where('name', 'first')->sole();
    WidgetAsset::factory()->widget($shared)->create(['asset_type' => $item->getMorphClass(), 'asset_id' => $item->getKey()]);

    $editor->call('addWidgetsToContainer', 'empty', [$shared->getKey()], null, 0);
    $save === 'linked'
        ? $editor->call('saveLinkedLayoutPreset', ['empty'], 'With items')
        : $editor->call('saveLayoutPreset', 'empty', 'With items');
    $editor->call('saveLayout')->assertHasNoErrors();

    [$areas] = undoStepLayout($editor);
    $editor->call('insertLayoutPreset', 'With items', 'main');
    [$areasAfter, $items] = undoStepLayout($editor);
    $new = array_key_first(array_diff_key($areasAfter, $areas));

    expect(array_column((array) data_get($items, [$new, 0]), 'asset_id'))->toEqual([$item->getKey()]);

    $editor->call('undoLayoutMutation');
    expect(undoStepLayout($editor)[0])->toBe($areas);

    // The save writes the area and leaves the one shared item as it is.
    $editor->call('redoLayoutMutation')->call('saveLayout')->assertHasNoErrors();
    expect(WidgetAsset::query()->where('widget_id', $shared->getKey())->pluck('pageable_id')->all())->toBe([null]);
})->with(['linked', 'plain']);
