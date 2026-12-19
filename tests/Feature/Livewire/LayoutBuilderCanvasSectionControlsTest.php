<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Actions\RenderAdminLayoutPreviewAction;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\RenderedHtml;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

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

it('inserts the new section at the position of the plus that was used', function (): void {
    test()->actingAsAdmin();

    $component = Livewire::test(LayoutBuilder::class, ['layout' => sectionControlsLayout()])
        ->callAction(TestAction::make('addContainer')->arguments(['position' => 1]), data: [
            'key' => 'between',
            'meta' => ['area' => 'main', 'colspan' => 12],
        ])
        ->assertHasNoActionErrors();

    expect(array_keys($component->get('containers')))->toBe(['intro', 'between', 'offers', 'terms', 'related']);
});

it('puts duplicate, hide and remove on each section that can be changed', function (): void {
    test()->actingAsAdmin();

    $rendered = new RenderedHtml(
        Livewire::test(LayoutBuilder::class, ['layout' => sectionControlsLayout()])->call('showAdvancedLayout')->html(),
    );

    foreach (['duplicate-container' => 'Duplicate Container', 'toggle-hidden' => 'Hide container', 'delete-container' => 'Remove Container'] as $action => $label) {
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
    $page = Page::factory()->create(['site_id' => Site::factory()->create()->id, 'layout_id' => $layout->id]);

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
