<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Actions\ApplyLayoutPresetAction;
use Capell\LayoutBuilder\Actions\CreateLinkedLayoutPresetAction;
use Capell\LayoutBuilder\Actions\SaveLayoutPresetAction;
use Capell\LayoutBuilder\Models\LayoutPreset;

/*
 * Hiding belongs to the layout it was set in. A preset that kept the flag
 * would hide the container in every layout that inserts or syncs it.
 */

function hiddenPresetSourceLayout(Site $site): Layout
{
    return Layout::factory()->site($site)->create(['containers' => [
        'promo' => [
            'meta' => ['hidden' => true, 'colspan' => 6],
            'widgets' => [['widget_key' => 'promo-banner', 'occurrence' => 1]],
        ],
    ]]);
}

it('saves a hidden container into an ordinary preset without the hidden flag', function (): void {
    $site = Site::factory()->create();

    $preset = SaveLayoutPresetAction::run(hiddenPresetSourceLayout($site), $site, 'Promo strip');

    expect(data_get($preset->snapshot, 'containers.promo.meta'))->toBe(['colspan' => 6])
        ->and(data_get($preset->snapshot, 'containers.promo.widgets.0.widget_key'))->toBe('promo-banner');
});

it('saves a hidden container into a linked preset without the hidden flag', function (): void {
    $site = Site::factory()->create();

    $preset = CreateLinkedLayoutPresetAction::run(
        layout: hiddenPresetSourceLayout($site),
        site: $site,
        containerKeys: ['promo'],
        name: 'Shared promo',
    );

    expect(data_get($preset->snapshot, 'items.0.container.meta.hidden'))->toBeNull()
        ->and(data_get($preset->snapshot, 'items.0.container.meta.colspan'))->toBe(6)
        ->and(data_get($preset->snapshot, 'items.0.container.widgets.0.widget_key'))->toBe('promo-banner');
});

it('inserts a preset saved with a hidden flag as a shown container', function (): void {
    $site = Site::factory()->create();
    $preset = LayoutPreset::factory()->create([
        'site_id' => $site->getKey(),
        'snapshot' => ['containers' => [
            'promo' => ['meta' => ['hidden' => true, 'colspan' => 6], 'widgets' => []],
        ]],
    ]);

    $layout = ApplyLayoutPresetAction::run($preset, Layout::factory()->site($site)->create(['containers' => []]), $site);

    expect(data_get($layout->containers, 'promo.meta'))->toBe(['colspan' => 6]);
});

it('keeps a widget hidden in a preset, so that inserting or syncing it shows nothing somebody hid', function (bool $linked): void {
    $site = Site::factory()->create();
    $layout = Layout::factory()->site($site)->create(['containers' => ['promo' => ['widgets' => [
        ['widget_key' => 'promo-banner', 'occurrence' => 1, 'meta' => ['hidden' => true]],
        ['widget_key' => 'promo-text', 'occurrence' => 1, 'meta' => ['hidden' => false]],
    ]]]]);

    $preset = $linked
        ? CreateLinkedLayoutPresetAction::run(layout: $layout, site: $site, containerKeys: ['promo'], name: 'Shared promo')
        : SaveLayoutPresetAction::run($layout, $site, 'Promo strip');
    $widgets = data_get($preset->snapshot, $linked ? 'items.0.container.widgets' : 'containers.promo.widgets');

    expect(data_get($widgets, '0.meta.hidden'))->toBeTrue()
        ->and(data_get($widgets, '1.meta.hidden'))->not->toBeTrue();
})->with(['linked' => true, 'ordinary' => false]);
