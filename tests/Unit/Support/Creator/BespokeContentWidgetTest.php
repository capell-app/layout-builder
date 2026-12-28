<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Creator\WidgetCreator;
use Illuminate\Support\Facades\DB;

it('refreshes a row that nobody has changed, however the database orders its settings, and keeps its type', function (): void {
    $creator = resolve(WidgetCreator::class);
    $widget = $creator->bespokeContentWidget('demo-hero', 'Hero', 'capell.widget.page-content', ['heading' => 'First', 'items' => [['label' => 'One', 'url' => '/one']]]);
    $type = Widget::factory()->create()->blueprint_id;
    // MySQL sorts the keys of a JSON object when it stores it.
    DB::table($widget->getTable())->where('id', $widget->id)->update([
        'meta' => json_encode(['items' => [['url' => '/one', 'label' => 'One']], 'heading' => 'First'], JSON_THROW_ON_ERROR),
        'blueprint_id' => $type,
    ]);

    expect($creator->hasEditedBespokeWidget('demo-hero'))->toBeFalse()
        ->and($creator->bespokeContentWidget('demo-hero', 'Hero', 'capell.widget.page-content', ['heading' => 'Second'])->refresh())
        ->id->toBe($widget->id)
        ->meta->toBe(['heading' => 'Second'])
        ->blueprint_id->toBe($type);
});

it('leaves a row alone when somebody changed it or nobody knows what was written', function (array $change): void {
    $creator = resolve(WidgetCreator::class);
    $widget = $creator->bespokeContentWidget('demo-hero', 'Hero', 'capell.widget.page-content', ['items' => [['label' => 'One'], ['label' => 'Two']]]);
    $widget->update($change);
    $before = $widget->refresh()->getAttributes();

    expect($creator->hasEditedBespokeWidget('demo-hero'))->toBeTrue()
        ->and($creator->bespokeContentWidget('demo-hero', 'Newer', 'capell.widget.page-content', ['items' => []])->refresh()->getAttributes())->toBe($before);
})->with([
    'words' => [['meta' => ['items' => [['label' => 'Our own'], ['label' => 'Two']]]]],
    'another order' => [['meta' => ['items' => [['label' => 'Two'], ['label' => 'One']]]]],
    'the name' => [['name' => 'Our own name']],
    'switched off' => [['status' => false]],
    'a date' => [['visible_until' => '2030-01-01 00:00:00']],
    'no record' => [['admin' => null]],
]);

it('leaves a row alone when somebody only changed its heading', function (): void {
    $creator = resolve(WidgetCreator::class);
    $widget = $creator->bespokeContentWidget('demo-hero', 'Hero', 'capell.widget.page-content');
    $widget->translations()->create(['language_id' => Language::factory()->create()->getKey(), 'title' => 'Our own heading']);

    expect($creator->hasEditedBespokeWidget('demo-hero'))->toBeTrue()
        ->and($creator->bespokeContentWidget('demo-hero', 'Newer', 'capell.widget.page-content')->name)->toBe('Hero');
});

it('gives each site a key of its own, from which nobody can work out the number of the site', function (): void {
    $sites = Site::factory()->count(2)->create();
    $sameNumber = Site::query()->oldest('id')->firstOrFail();
    $sameNumber->uuid = '6f0f4d7a-9b0e-4d57-8a3b-1c2d3e4f5a6b';
    $keys = $sites->map(static fn (Site $site): string => WidgetCreator::keyForSite('demo-hero-1', $site));

    expect($keys->unique())->toHaveCount(2)
        ->and($keys->first())->toMatch('/^demo-hero-1-[0-9a-f]{8}$/')->toBe(WidgetCreator::keyForSite('demo-hero-1', $sites->firstOrFail()))
        ->not->toBe(WidgetCreator::keyForSite('demo-hero-1', $sameNumber));
});
