<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Actions\RenderAdminLayoutPreviewAction;
use Capell\LayoutBuilder\Filament\Components\Forms\Inspector\AdvancedAreaSection;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\RenderedHtml;
use Filament\Actions\Testing\TestAction;
use Filament\Schemas\Components\Section;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

function sectionControlsLayout(): Layout
{
    return Layout::factory()->create(['containers' => [
        'intro' => ['widgets' => []],
        'offers' => ['widgets' => []],
        'terms' => ['meta' => ['preset' => ['preset_id' => 1, 'preset_item_id' => 'terms-item', 'key' => 'terms', 'locked' => true]], 'widgets' => []],
        'related' => ['meta' => ['area' => 'sidebar'], 'widgets' => []],
    ]]);
}

function sectionControlsCanvas(string $title): string
{
    return '//section[@data-clb-preview-node-type="container"][.//h3[normalize-space()="' . $title . '"]]';
}

it('offers a plus before each main section and after the last one, at the position it inserts into', function (): void {
    test()->actingAsAdmin();

    $rendered = new RenderedHtml(
        Livewire::test(LayoutBuilder::class, ['layout' => sectionControlsLayout()])->call('showAdvancedLayout')->html(),
    );
    $plus = static fn (string $title, int $position): int => $rendered->count(
        sectionControlsCanvas($title) . '/button[@data-clb-preview-action="insert-container"][@data-clb-preview-position="' . $position . '"]',
    );

    expect($plus('Intro', 0))->toBe(1)
        ->and($plus('Offers', 1))->toBe(1)
        ->and($plus('Terms', 2))->toBe(1)
        ->and($plus('Terms', 3))->toBe(1)
        ->and($rendered->count('//*[@data-clb-preview-action="insert-container"]'))->toBe(4)
        // New sections go into the main area, so the sidebar offers none.
        ->and($rendered->count(sectionControlsCanvas('Related') . '/button[@data-clb-preview-action="insert-container"]'))->toBe(0);
});

it('adds a section at once where the plus was used, with a key of its own, and chooses it', function (): void {
    // Bug caught: the plus opened a form that asked for a "Key", which nobody but a developer knows what to do with.
    test()->actingAsAdmin();
    $layout = sectionControlsLayout();
    $layout->update(['containers' => [...$layout->containers ?? [], 'section-6' => ['widgets' => []]]]);

    $component = Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->mountAction(TestAction::make('addContainer')->arguments(['position' => 1]))
        ->assertHasNoActionErrors()
        ->assertActionNotMounted();

    expect(array_keys($component->get('containers')))->toBe(['intro', 'section-7', 'offers', 'terms', 'related', 'section-6'])
        ->and($component->get('containers.section-7'))->toBe(['widgets' => [], 'meta' => ['area' => 'main']])
        ->and($component->get('selectedContainerKey'))->toBe('section-7')
        ->and($component->get('selectedWidgetIndex'))->toBeNull();

    $component->call('undoLayoutMutation');
    expect(array_keys($component->get('containers')))->toBe(['intro', 'offers', 'terms', 'related', 'section-6']);

    $component->mountAction('addContainer');
    expect(array_key_last($component->get('containers')))->toBe('section-7');
});

it('refuses to add a section for someone who may not change the layout', function (): void {
    Permission::findOrCreate('EditContent:Layout');
    Permission::findOrCreate('EditLayout:Layout');
    Permission::findOrCreate('Update:Layout');
    test()->actingAs(test()->createUserWithPermission('EditContent:Layout'));

    Livewire::test(LayoutBuilder::class, ['layout' => sectionControlsLayout()])
        ->call('insertContainerAtPosition', 0)
        ->assertForbidden();
});

it('shows the key of a section only in the closed Advanced group of its settings, and still changes it there', function (): void {
    test()->actingAsAdmin();

    $component = Livewire::test(LayoutBuilder::class, ['layout' => sectionControlsLayout()])
        ->mountAction(TestAction::make('editContainer')->arguments(['containerKey' => 'offers']));
    $builder = $component->instance();
    assert($builder instanceof LayoutBuilder);
    $key = $builder->getSchema('mountedActionSchema0')?->getFlatFields(withHidden: true)['key'] ?? null;
    $group = $key?->getContainer()->getParentComponent();

    expect($group)->toBeInstanceOf(AdvancedAreaSection::class);
    assert($group instanceof AdvancedAreaSection);
    expect($group->isCollapsed())->toBeTrue();

    $component->setActionData(['key' => 'spring-offers', 'meta.area' => 'main'])->callMountedAction()->assertHasNoActionErrors();
    expect(array_keys($component->get('containers')))->toBe(['intro', 'spring-offers', 'terms', 'related']);
});

it('names the settings of an area with the same words on the button and on the window', function (): void {
    // Bug caught: "Area settings" opened a window called "Edit Container".
    test()->actingAsAdmin();

    $component = Livewire::test(LayoutBuilder::class, ['layout' => sectionControlsLayout()])
        ->mountAction(TestAction::make('editContainer')->arguments(['containerKey' => 'offers']));
    $builder = $component->instance();
    assert($builder instanceof LayoutBuilder);

    expect($builder->getMountedAction()?->getModalHeading())->toBe(__('capell-layout-builder::button.edit_container'));
});

it('lists no empty choice in the line of an area\'s border and background', function (): void {
    // Bugs caught: the line read "Theme default, Select an option and 4 more" while nobody had chosen anything, and then
    // "Theme default, Cover and 2 more", which is how a background picture would lie if there were one.
    test()->actingAsAdmin();

    $component = Livewire::test(LayoutBuilder::class, ['layout' => sectionControlsLayout()])
        ->mountAction(TestAction::make('editContainer')->arguments(['containerKey' => 'offers']));
    $builder = $component->instance();
    assert($builder instanceof LayoutBuilder);
    $lines = [];

    foreach ($builder->getSchema('mountedActionSchema0')?->getComponents() ?? [] as $part) {
        $line = $part instanceof Section ? $part->getDescription() : null;

        if (is_string($line) && $part->getHeading() === __('capell-layout-builder::generic.border_and_background')) {
            $lines[] = $line;
        }
    }

    expect($lines)->toBe([__('capell-layout-builder::form.theme_default')]);
});

it('puts duplicate, hide and remove on each section that can be changed', function (): void {
    test()->actingAsAdmin();

    $rendered = new RenderedHtml(
        Livewire::test(LayoutBuilder::class, ['layout' => sectionControlsLayout()])->call('showAdvancedLayout')->html(),
    );

    foreach (['duplicate-container' => 'duplicate_container', 'toggle-hidden' => 'hide_container', 'delete-container' => 'remove_container'] as $action => $word) {
        $label = __('capell-layout-builder::button.' . $word);
        $button = '//header//button[@data-clb-preview-action="' . $action . '"][@aria-label="' . $label . '"]';

        expect($rendered->count(sectionControlsCanvas('Offers') . $button))->toBe(1)
            // A section linked to a preset changes only after it is detached.
            ->and($rendered->count(sectionControlsCanvas('Terms') . $button))->toBe(0);
    }
});

it('offers Move up and Move down without dragging, and a place to announce the result', function (): void {
    // Bug caught: sections and widgets can only be reordered with a mouse.
    test()->actingAsAdmin();
    Widget::factory()->create(['key' => 'move-banner']);
    $layout = sectionControlsLayout();
    $layout->forceFill(['containers' => [...$layout->containers ?? [], 'offers' => ['widgets' => [['widget_key' => 'move-banner', 'occurrence' => 1]]]]])->save();
    $page = Page::factory()->create(['site_id' => Site::factory()->withTranslations()->create()->id, 'layout_id' => $layout->id]);

    $rendered = new RenderedHtml(
        Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page])->call('showAdvancedLayout')->html(),
    );

    foreach (['move-up' => 'Move up', 'move-down' => 'Move down'] as $action => $label) {
        $control = '//button[@data-clb-preview-action="' . $action . '"]';

        expect($rendered->count(sectionControlsCanvas('Offers') . '//header' . $control . '[@aria-label="' . $label . '"]'))->toBe(1)
            ->and($rendered->count(sectionControlsCanvas('Offers') . '//article' . $control . '[@role="menuitem"][normalize-space()="' . $label . '"]'))->toBe(1)
            // A section linked to a preset changes only after it is detached.
            ->and($rendered->count(sectionControlsCanvas('Terms') . $control))->toBe(0);
    }

    expect($rendered->count('//*[@x-ref="moveAnnouncer"][@role="status"][@aria-live="polite"]'))->toBe(1)
        ->and($rendered->count('//*[@x-ref="canvasFramePayload"][contains(@data-labels, "Move section")][contains(@data-labels, "Move widget")]'))->toBe(1);
});

it('shows no plus and no section bar to someone who may only edit content', function (): void {
    $preview = static fn (bool $canEditLayout): RenderedHtml => new RenderedHtml(RenderAdminLayoutPreviewAction::run(
        containers: ['intro' => ['widgets' => []], 'offers' => ['widgets' => []]],
        containerWidgets: [],
        assets: [],
        page: null,
        canEditLayout: $canEditLayout,
    )->html);

    $rendered = $preview(false);

    expect($preview(true)->count('//*[@data-clb-preview-action="insert-container"]'))->toBeGreaterThan(0);

    expect($rendered->count('//section[@data-clb-preview-node-type="container"]'))->toBeGreaterThan(0)
        ->and($rendered->count('//*[@data-clb-preview-action="insert-container"]'))->toBe(0)
        ->and($rendered->count('//*[@data-clb-preview-action="duplicate-container" or @data-clb-preview-action="delete-container" or @data-clb-preview-action="toggle-hidden" or @data-clb-preview-action="move-up" or @data-clb-preview-action="move-down"]'))->toBe(0);
});
