<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderItemForm as ItemForm;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Cache;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    ItemForm::useSitePermissions();
});

afterEach(function (): void {
    ItemForm::forgetSitePermissions();
});

it('does not change an item the person may only view', function (): void {
    $site = Site::factory()->create();
    $item = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $item, 'own');
    ItemForm::actAs(test()->createUser(), $site, [['publish', 'Page']]);
    $before = ItemForm::storedWords($item);

    $builder = ItemForm::open($page);

    if (ItemForm::isOpen($builder)) {
        $builder->set(ItemForm::words($builder) . '.title', 'Changed')->callMountedAction();
    }

    expect(ItemForm::storedWords($item))->toBe($before);
});

it('does not change an item without a site that another site shows on a page of its own', function (): void {
    $site = Site::factory()->create();
    $section = ItemForm::section(null);
    $page = ItemForm::pageShowing($site, $section, 'own');
    ItemForm::pageShowing(Site::factory()->create(), $section, 'theirs');
    ItemForm::actAs(test()->createUser(), $site, [['publish', 'Page'], ['update', 'Section']]);
    $before = ItemForm::storedWords($section);

    $builder = ItemForm::open($page);
    $builder->set(ItemForm::words($builder) . '.title', 'Changed')->callMountedAction()->assertForbidden();

    expect(ItemForm::storedWords($section))->toBe($before);
});

it("checks another site's page rows whichever name they give the item's type", function (): void {
    $site = Site::factory()->create();
    $section = ItemForm::section(null);
    $page = ItemForm::pageShowing($site, $section, 'own');
    $theirs = ItemForm::pageShowing(Site::factory()->create(), $section, 'theirs');
    WidgetAsset::query()->where('pageable_id', $theirs->getKey())->update(['asset_type' => $section::class]);
    ItemForm::actAs(test()->createUser(), $site, [['publish', 'Page'], ['update', 'Section']]);
    $before = ItemForm::storedWords($section);

    $builder = ItemForm::open($page);
    $builder->set(ItemForm::words($builder) . '.title', 'Changed')->callMountedAction()->assertForbidden();

    expect(ItemForm::storedWords($section))->toBe($before);
});

it('still lets a person who may update an item change it on their own pages', function (bool $hasSite): void {
    $site = Site::factory()->create();
    $section = ItemForm::section($hasSite ? $site : null);
    $page = ItemForm::pageShowing($site, $section, 'own');
    ItemForm::pageShowing($hasSite ? Site::factory()->create() : $site, $section, 'also');
    ItemForm::actAs(test()->createUser(), $site, [['publish', 'Page'], ['update', 'Section']]);

    $builder = ItemForm::open($page);
    $builder->set(ItemForm::words($builder) . '.title', 'Changed')->callMountedAction()->assertHasNoErrors();

    expect(ItemForm::isOpen($builder))->toBeFalse()
        ->and(ItemForm::title($section))->toBe('Changed');
})->with(['of their site' => [true], 'with no site, only on their site' => [false]]);

it('changes only an item stored on this widget', function (array $sent): void {
    $site = Site::factory()->create();
    $shown = ItemForm::section($site);
    $notShown = ItemForm::section($site);
    $page = ItemForm::pageShowing($site, $shown, 'own');
    $elsewhere = ItemForm::pageShowing($site, $notShown, 'elsewhere');
    ItemForm::actAs(test()->createUser(), $site, [['publish', 'Page'], ['update', 'Section']]);
    $before = ItemForm::storedWords($notShown);
    $row = WidgetAsset::query()->where('pageable_id', $elsewhere->getKey())->firstOrFail();

    // The browser cannot write the items, so they come in the way kept changes do.
    $builder = ItemForm::builder($page);
    $kept = [
        'asset_type' => 'section',
        'asset_id' => $notShown->getKey(),
        'order' => 1,
        'occurrence' => 1,
        'meta' => [],
        ...($sent['with_id'] ? ['id' => $row->getKey(), 'widget_id' => $row->widget_id] : []),
    ];
    Cache::put(sprintf('capell-layout-builder:unsaved-layout:%s:%s:%s', auth()->id(), $page->layout_id, $page->id), [
        'base' => $builder->get('expectedLayoutUpdatedAt'),
        'containers' => $builder->get('containers'),
        'assets' => ['main' => [[$kept]]],
        'originalAssets' => [],
        'restoreOnOpen' => false,
    ]);
    $builder->call('restoreUnsavedLayoutDraft');
    expect($builder->get('assets.main.0.0.asset_id'))->toBe($notShown->getKey());

    try {
        $builder->mountAction('editWidgetAsset', ['containerKey' => 'main', 'widgetIndex' => 0, 'index' => 0, 'type' => 'section']);

        if (ItemForm::isOpen($builder)) {
            $builder->set(ItemForm::words($builder) . '.title', 'Changed')->callMountedAction();
        }
    } catch (Exception) {
        // Refused before the form opened.
    }

    expect(ItemForm::storedWords($notShown))->toBe($before);
})->with(['by its key' => [['with_id' => false]], "by another widget's row" => [['with_id' => true]]]);
