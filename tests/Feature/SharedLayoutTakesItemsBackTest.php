<?php

declare(strict_types=1);

use Capell\Admin\Data\Activity\ActivityRevertSelectionData;
use Capell\Admin\Support\Activity\DefaultActivityRevertHandler;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
});

/**
 * Two pages on one layout, whose main area has as many of the same widget as asked for. Each page has one item in each.
 *
 * @return array{layout: Layout, widget: Widget, edited: Page, other: Page}
 */
function takesBackFixture(int $widgets = 1): array
{
    $widget = Widget::factory()->create(['key' => 'items', 'admin' => ['asset_types' => ['page']]]);
    $layout = Layout::factory()->site(Site::factory()->create())->create(['containers' => takesBackAreas(['main' => range(1, $widgets), 'aside' => []])]);
    $page = static fn (string $name): Page => Page::factory()->create(['site_id' => $layout->site_id, 'layout_id' => $layout->getKey(), 'name' => $name]);
    $pages = ['edited' => $page('edited'), 'other' => $page('other')];

    foreach ($pages as $owner) {
        foreach (range(1, $widgets) as $number) {
            takesBackItem($owner, $number, $owner->name . $number);
        }
    }

    return ['layout' => $layout, 'widget' => $widget, ...$pages];
}

/**
 * @param  array<string, list<int>>  $areas
 * @return array<string, array{widgets: list<array{widget_key: string, occurrence: int}>}>
 */
function takesBackAreas(array $areas): array
{
    return array_map(static fn (array $numbers): array => ['widgets' => array_map(static fn (int $number): array => ['widget_key' => 'items', 'occurrence' => $number], $numbers)], $areas);
}

function takesBackItem(Page $page, int $number, string $name, bool $shared = false): WidgetAsset
{
    $item = Page::factory()->create(['site_id' => $page->site_id, 'name' => $name]);
    $row = WidgetAsset::factory()->widget(Widget::query()->where('key', 'items')->sole());

    return ($shared ? $row : $row->page($page, 'main', $number))->create(['asset_type' => $item->getMorphClass(), 'asset_id' => $item->getKey(), 'occurrence' => $number, 'meta' => ['note' => 'Kept']]);
}

/** @param Page|null $page none for the Layouts screen */
function takesBackEditor(Layout $layout, ?Page $page): Testable
{
    // The same person throughout, who holds the page's editing lock.
    auth()->check() || test()->actingAsAdmin();

    return Livewire::test(LayoutBuilder::class, array_filter(['layout' => $layout->refresh(), 'page' => $page?->refresh()]));
}

/** @return list<string> what the page shows, from the first widget to the last: its own items, or else the shared ones */
function takesBackShows(Page $page): array
{
    $shown = [];

    foreach (Layout::query()->findOrFail($page->layout_id)->containers ?? [] as $area => $container) {
        assert(is_array($container) && is_array($container['widgets']));

        foreach ($container['widgets'] as $placement) {
            assert(is_array($placement));
            $rows = WidgetAsset::query()->with('asset')->where('occurrence', $placement['occurrence'])->whereRelation('widget', 'key', $placement['widget_key'])->orderBy('id')->get();
            $own = $rows->where('container', $area)->where('pageable_id', $page->getKey());

            foreach ($own->isEmpty() ? $rows->whereNull('pageable_id') : $own as $row) {
                $name = $row->asset?->getAttribute('name');
                $shown[] = is_string($name) ? $name : '?';
            }
        }
    }

    return $shown;
}

dataset('page editor and Layouts screen', ['page editor' => true, 'Layouts screen' => false]);
dataset('one save or two', ['one save' => false, 'two saves' => true]);

it('gives a widget that is removed and added back its items on every page', function (bool $onPage, bool $twoSaves, int $removed): void {
    // Bug caught: the widget came back blank on every other page, and nothing on the screen said so.
    ['layout' => $layout, 'widget' => $widget, 'edited' => $edited, 'other' => $other] = takesBackFixture(2);
    $page = $onPage ? $edited : null;
    $rows = WidgetAsset::query()->orderBy('id')->get()->map->only(['id', 'asset_id', 'order', 'meta'])->all();
    $editor = takesBackEditor($layout, $page)->call('removeWidget', 'main', $removed);

    if ($twoSaves) {
        $editor->call('saveLayout')->assertHasNoErrors();
        expect(takesBackShows($other))->toBe([$removed === 0 ? 'other2' : 'other1']);
        $editor = takesBackEditor($layout, $page);
    }

    $editor->call('addWidgetsToContainer', 'main', [$widget->getKey()]);

    if ($onPage) {
        // The person sees what the widget takes back before saving.
        expect($editor->get('assets.main.1'))->toHaveCount(1);
    }

    $editor->call('saveLayout')->assertHasNoErrors();

    $expected = static fn (string $name): array => $removed === 0 ? [$name . '2', $name . '1'] : [$name . '1', $name . '2'];
    expect(takesBackShows($other))->toBe($expected('other'))
        ->and(takesBackShows($edited))->toBe($expected('edited'))
        ->and(WidgetAsset::query()->orderBy('id')->get()->map->only(['id', 'asset_id', 'order', 'meta'])->all())->toBe($rows);

    // It can be done again, and what is stored is what the editor shows.
    takesBackEditor($layout, $page)->call('removeWidget', 'main', 1)->call('saveLayout')->call('addWidgetsToContainer', 'main', [$widget->getKey()])->call('saveLayout')->assertHasNoErrors();
    expect(takesBackShows($other))->toBe($expected('other'))->and(takesBackShows($edited))->toBe($expected('edited'));
})->with('page editor and Layouts screen')->with('one save or two')->with(['first of two' => 0, 'second of two' => 1]);

it('gives the items back when other code removes the widget and adds it again', function (bool $twoSaves): void {
    ['layout' => $layout, 'edited' => $edited, 'other' => $other] = takesBackFixture();
    $renumbered = ['main' => ['widgets' => [['widget_key' => 'items', 'occurrence' => 4, 'meta' => ['colour' => 'red']]]]];

    if ($twoSaves) {
        $layout->update(['containers' => takesBackAreas(['main' => []])]);
        expect(takesBackShows($other))->toBe([]);
    }

    $layout->refresh()->update(['containers' => $renumbered]);

    expect(takesBackShows($other))->toBe(['other1'])->and(takesBackShows($edited))->toBe(['edited1']);
})->with('one save or two');

it('gives the items back to a widget that is pasted where it was cut', function (): void {
    ['layout' => $layout, 'edited' => $edited, 'other' => $other] = takesBackFixture();

    takesBackEditor($layout, $edited)->call('copyLayoutWidget', 'main', 0)->call('removeWidget', 'main', 0)->call('pasteLayoutFragment', 'main')->call('saveLayout')->assertHasNoErrors();

    expect(takesBackShows($other))->toBe(['other1'])->and(takesBackShows($edited))->toBe(['edited1']);
});

it('gives the items back when the area is removed and made again', function (): void {
    ['layout' => $layout, 'widget' => $widget, 'edited' => $edited, 'other' => $other] = takesBackFixture();

    takesBackEditor($layout, $edited)->call('removeContainer', 'main')->call('saveLayout')->assertHasNoErrors();
    expect(takesBackShows($other))->toBe([]);
    takesBackEditor($layout, $edited)->call('saveContainer', ['key' => 'main', 'meta' => []])->call('addWidgetsToContainer', 'main', [$widget->getKey()])->call('saveLayout')->assertHasNoErrors();

    expect(takesBackShows($other))->toBe(['other1'])->and(takesBackShows($edited))->toBe(['edited1']);
});

it('gives the shared items back too', function (bool $twoSaves): void {
    ['layout' => $layout, 'widget' => $widget, 'edited' => $edited, 'other' => $other] = takesBackFixture();
    WidgetAsset::query()->delete();
    takesBackItem($edited, 1, 'shared', shared: true);

    $editor = takesBackEditor($layout, $edited)->call('removeWidget', 'main', 0);
    $twoSaves && $editor->call('saveLayout')->assertHasNoErrors();
    $editor->call('addWidgetsToContainer', 'main', [$widget->getKey()])->call('saveLayout')->assertHasNoErrors();

    expect(takesBackShows($other))->toBe(['shared'])->and(takesBackShows($edited))->toBe(['shared']);
})->with('one save or two');

it('gives shared items back to the second of two alike widgets', function (): void {
    ['layout' => $layout, 'widget' => $widget, 'edited' => $edited, 'other' => $other] = takesBackFixture(2);
    WidgetAsset::query()->where('occurrence', 2)->delete();
    takesBackItem($edited, 2, 'shared', shared: true);
    // Another layout shows the shared item too, so it cannot move to a new number.
    $elsewhere = Layout::factory()->create(['site_id' => $layout->site_id, 'containers' => takesBackAreas(['main' => [2]])]);
    $there = Page::factory()->create(['site_id' => $layout->site_id, 'layout_id' => $elsewhere->getKey()]);

    takesBackEditor($layout, $edited)->call('removeWidget', 'main', 1)->call('addWidgetsToContainer', 'main', [$widget->getKey()])->call('saveLayout')->assertHasNoErrors();

    expect(takesBackShows($other))->toBe(['other1', 'shared'])->and(takesBackShows($edited))->toBe(['edited1', 'shared'])->and(takesBackShows($there))->toBe(['shared']);
});

it('keeps the items of a page that takes this layout with the same save', function (): void {
    ['layout' => $layout, 'widget' => $widget, 'edited' => $edited] = takesBackFixture();
    $edited->update(['layout_id' => Layout::factory()->create(['site_id' => $layout->site_id, 'containers' => $layout->containers])->getKey()]);

    takesBackEditor($layout, $edited)->call('removeWidget', 'main', 0)->call('saveLayout')->assertHasNoErrors();
    expect($edited->refresh()->layout_id)->toBe($layout->getKey());
    takesBackEditor($layout, $edited)->call('addWidgetsToContainer', 'main', [$widget->getKey()])->call('saveLayout')->assertHasNoErrors();

    expect(takesBackShows($edited))->toBe(['edited1']);
});

it('starts a widget empty when it is not certain what it had', function (bool $onPage, bool $twoSaves, string $case): void {
    // Bug this guards against: items turn up in a widget they never belonged to.
    ['layout' => $layout, 'widget' => $widget, 'edited' => $edited, 'other' => $other] = takesBackFixture(2);
    $page = $onPage ? $edited : null;
    $kind = Widget::factory()->create(['key' => 'gallery', 'admin' => ['asset_types' => ['page']]]);
    $editor = takesBackEditor($layout, $page)->call('removeWidget', 'main', 1);
    $case === 'two were removed' && $editor->call('removeWidget', 'main', 0);

    if ($twoSaves) {
        $editor->call('saveLayout')->assertHasNoErrors();
        $editor = takesBackEditor($layout, $page);
    }

    [$area, $added] = match ($case) {
        'two were removed' => ['main', $widget],
        'another kind' => ['main', $kind],
        default => ['aside', $widget],
    };
    $editor->call('addWidgetsToContainer', $area, [$added->getKey()])->call('saveLayout')->assertHasNoErrors();

    $left = static fn (string $name): array => $case === 'two were removed' ? [] : [$name . '1'];
    expect(takesBackShows($other))->toBe($left('other'))->and(takesBackShows($edited))->toBe($left('edited'))
        ->and(WidgetAsset::query()->count())->toBe(4);
})->with('page editor and Layouts screen')->with('one save or two')->with(['two were removed', 'another kind', 'another area']);

it('starts a widget empty when other code adds two where one was removed', function (): void {
    ['layout' => $layout, 'other' => $other] = takesBackFixture();
    $layout->update(['containers' => takesBackAreas(['main' => []])]);
    $layout->update(['containers' => takesBackAreas(['main' => [1, 2]])]);

    expect(takesBackShows($other))->toBe([])->and(WidgetAsset::query()->count())->toBe(2);
});

it('gives the items to the widget added first, and none to the next', function (bool $onPage, bool $twoSaves): void {
    ['layout' => $layout, 'widget' => $widget, 'edited' => $edited, 'other' => $other] = takesBackFixture();
    $add = ['addWidgetsToContainer', 'main', [$widget->getKey()]];

    $editor = takesBackEditor($layout, $onPage ? $edited : null)->call('removeWidget', 'main', 0);
    $twoSaves && $editor->call('saveLayout')->assertHasNoErrors();
    $editor->call(...$add)->call(...$add)->call('duplicateWidget', 'main', 1)->call('saveLayout')->assertHasNoErrors();

    expect(data_get($layout->refresh()->containers, 'main.widgets'))->toHaveCount(3)
        ->and(takesBackShows($other))->toBe(['other1'])->and(takesBackShows($edited))->toBe(['edited1']);
})->with('page editor and Layouts screen')->with('one save or two');

it('never gives back an item that was lying where a widget arrived', function (): void {
    // Sites already hold such rows, from before items followed their widget. Nobody can tell what they belong to.
    ['layout' => $layout, 'widget' => $widget, 'edited' => $edited, 'other' => $other] = takesBackFixture();
    DB::table('layouts')->where('id', $layout->getKey())->update(['containers' => json_encode(takesBackAreas(['main' => []]))]);
    $add = ['addWidgetsToContainer', 'main', [$widget->getKey()]];

    takesBackEditor($layout, $edited)->call(...$add)->call('saveLayout')->assertHasNoErrors();
    expect(takesBackShows($other))->toBe([]);
    takesBackEditor($layout, $edited)->call('removeWidget', 'main', 0)->call('saveLayout')->call(...$add)->call('saveLayout')->assertHasNoErrors();

    expect(takesBackShows($other))->toBe([])->and(takesBackShows($edited))->toBe([])->and(WidgetAsset::query()->count())->toBe(2);
});

it('leaves a widget its new items when a revert changes only another widget', function (): void {
    ['layout' => $layout, 'other' => $other] = takesBackFixture(2);
    $before = $layout->containers;
    takesBackEditor($layout, null)->call('removeWidget', 'main', 1)->call('saveLayout')->assertHasNoErrors();
    // A copy starts empty on the other pages, in the place of the one that was removed.
    takesBackEditor($layout, null)->call('duplicateWidget', 'main', 0)->call('saveLayout')->assertHasNoErrors();
    takesBackItem($other, 2, 'new');
    $red = $layout->refresh()->containers;
    data_set($red, 'main.widgets.0.meta', ['colour' => 'red']);
    $layout->update(['containers' => $red]);

    $layout->update(['containers' => $before]);

    expect(takesBackShows($other))->toBe(['other1', 'new']);
});

it('leaves the items where they are when the new widget is added before the old one goes', function (): void {
    ['layout' => $layout, 'widget' => $widget, 'edited' => $edited, 'other' => $other] = takesBackFixture();

    takesBackEditor($layout, $edited)->call('addWidgetsToContainer', 'main', [$widget->getKey()])->call('removeWidget', 'main', 0)->call('saveLayout')->assertHasNoErrors();

    expect(takesBackShows($other))->toBe([])->and(takesBackShows($edited))->toBe([])->and(WidgetAsset::query()->count())->toBe(2);
});

it('brings the items back when the widget is added back and the change is reverted', function (bool $onPage, int $changes): void {
    ['layout' => $layout, 'widget' => $widget, 'edited' => $edited, 'other' => $other] = takesBackFixture(2);
    $layout->update(['containers' => ['main' => ['widgets' => [
        ['widget_key' => 'items', 'occurrence' => 1], ['widget_key' => 'items', 'occurrence' => 2, 'meta' => ['colour' => 'red']],
    ]]]]);
    $page = $onPage ? $edited : null;
    takesBackEditor($layout, $page)->call('removeWidget', 'main', 1)->call('saveLayout')->assertHasNoErrors();
    takesBackEditor($layout, $page)->call('addWidgetsToContainer', 'main', [$widget->getKey()])->call('saveLayout')->assertHasNoErrors();

    Gate::before(static fn (): bool => true);

    foreach ($layout->activities()->where('event', 'updated')->latest('id')->limit($changes)->pluck('id') as $activity) {
        assert(is_int($activity));
        expect((new DefaultActivityRevertHandler)->revert(ActivityRevertSelectionData::fromActivity($activity, ['containers'], [], null, null, null, null, null, null))->successful)->toBeTrue();
    }

    $expected = static fn (string $name): array => $changes === 1 ? [$name . '1'] : [$name . '1', $name . '2'];
    expect(takesBackShows($other))->toBe($expected('other'))->and(takesBackShows($edited))->toBe($expected('edited'));
})->with('page editor and Layouts screen')->with(['only the adding' => 1, 'the adding and the removing' => 2]);

it('keeps an item the person took off by hand away, and returns the rest', function (): void {
    ['layout' => $layout, 'widget' => $widget, 'edited' => $edited] = takesBackFixture();
    $gone = takesBackItem($edited, 1, 'gone');

    takesBackEditor($layout, $edited)->set('selectedRecords.main.0', [$gone->asset_key])->call('removeSelectedAssets', 'main', 0)
        ->call('removeWidget', 'main', 0)->call('addWidgetsToContainer', 'main', [$widget->getKey()])->call('saveLayout')->assertHasNoErrors();

    expect(takesBackShows($edited))->toBe(['edited1'])->and($gone->fresh())->toBeNull();
});

it('says how many pages lose what the widget shows before it is removed', function (bool $onPage, string $case, ?int $count): void {
    ['layout' => $layout, 'widget' => $widget, 'edited' => $edited, 'other' => $other] = takesBackFixture();
    Page::factory()->create(['site_id' => $layout->site_id, 'layout_id' => $layout->getKey(), 'name' => 'nothing in the widget']);
    $rows = WidgetAsset::query()->where('pageable_id', $other->getKey());

    match ($case) {
        'only the edited page' => $rows->delete(),
        'shared items' => takesBackItem($edited, 1, 'shared', shared: true),
        // Such a widget shows on every page, but one that is not stored yet shows on none.
        'content of its own', 'not stored yet', 'added back' => $widget->update(['admin' => []]),
        'no longer exists' => $widget->delete(),
        default => null,
    };
    $editor = takesBackEditor($layout, $onPage ? $edited : null);
    $case === 'not stored yet' && $editor->call('addWidgetsToContainer', 'main', [$widget->getKey()]);
    $case === 'added back' && $editor->call('removeWidget', 'main', 0)->call('saveLayout')->call('addWidgetsToContainer', 'main', [$widget->getKey()]);
    $case === 'repeated' && $editor->call('duplicateWidget', 'main', 0);

    $question = __('capell-layout-builder::message.remove_widget_confirmation');
    // Without a page open, the edited one counts like any other.
    $count = $onPage || $count === null ? $count : $count + 1;
    $text = trans_choice('capell-layout-builder::message.' . ($onPage ? 'remove_widget_other_pages' : 'remove_widget_pages'), (int) $count);
    $editor->mountAction('removeWidget', ['containerKey' => 'main', 'widgetIndex' => $case === 'not stored yet' ? 1 : 0]);
    $builder = $editor->instance();
    assert($builder instanceof LayoutBuilder);
    expect($builder->getMountedAction()?->getModalDescription())->toBe($count === null || $count === 0 ? $question : $question . ' ' . $text);
})->with('page editor and Layouts screen')->with([
    'one other page' => ['', 1],
    'only the edited page' => ['only the edited page', 0],
    'shared items' => ['shared items', 2],
    'content of its own' => ['content of its own', 2],
    'not stored yet' => ['not stored yet', null],
    'repeated' => ['repeated', null],
    'added back' => ['added back', null],
    'no longer exists' => ['no longer exists', null],
]);

it('puts back only what a page showed last, whatever the tables are called', function (string $setting): void {
    // Bug caught: with a table prefix or alias, removing a widget failed with a database error and nothing was saved.
    $table = 'site_widget_assets';
    $names = array_map(static fn (string $name): string => Str::afterLast($name, '.'), Schema::getTableListing());
    $plain = array_combine($names, $names);
    unset($plain['widget_assets']);
    // A real rename would end the test's transaction on MariaDB.
    $setting === 'plain' || (DB::getDriverName() === 'sqlite' ? Schema::rename('widget_assets', $table) : DB::statement('create temporary table ' . $table . ' like widget_assets'));
    config()->set(match ($setting) {
        'prefix' => ['capell.database.table_prefix' => 'site_', 'capell.database.table_aliases' => $plain],
        'alias' => ['capell.database.table_aliases' => ['widget_assets' => $table]],
        default => [],
    });
    ['layout' => $layout, 'edited' => $edited, 'other' => $other] = takesBackFixture();
    $before = $layout->containers;
    $remove = static fn (): bool => $layout->refresh()->update(['containers' => takesBackAreas(['main' => []])]);

    DB::enableQueryLog();
    $remove();
    // An older set under the same name: the widget was there again, empty, and got another item.
    DB::table('layouts')->where('id', $layout->getKey())->update(['containers' => json_encode($before)]);
    takesBackItem($other, 1, 'newer');
    $remove();
    $layout->refresh()->update(['containers' => $before]);

    expect(takesBackShows($other))->toBe(['newer'])->and(takesBackShows($edited))->toBe(['edited1']);

    if ($setting !== 'plain') {
        expect(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $query): bool => preg_match('/["`]widget_assets["`]/', $query) === 1))->toBe([]);
    }
})->with(['prefix', 'alias', 'plain']);
