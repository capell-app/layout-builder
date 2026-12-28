<?php

declare(strict_types=1);

use Capell\Admin\Data\Activity\ActivityRevertSelectionData;
use Capell\Admin\Support\Activity\DefaultActivityRevertHandler;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Actions\BulkChanges\ApplyLayoutBulkChangeRunAction;
use Capell\LayoutBuilder\Actions\BulkChanges\PreviewLayoutBulkChangeAction;
use Capell\LayoutBuilder\Actions\BulkChanges\RevertLayoutBulkChangeRunAction;
use Capell\LayoutBuilder\Data\LayoutBulkChangeCriteriaData;
use Capell\LayoutBuilder\Data\LayoutBulkWidgetOperationData;
use Capell\LayoutBuilder\Enums\LayoutBulkWidgetOperationType;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\CapellLayoutManager;
use Capell\LayoutBuilder\Support\Creator\WidgetCreator;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\get;

require_once dirname(__DIR__, 5) . '/tests/Packages/Support/ThemeLayoutNativeSupport.php';

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
    CapellLayoutManager::clearContainerWidgets();
});

afterEach(function (): void {
    CapellLayoutManager::clearContainerWidgets();
});

/**
 * Two published pages on one layout, whose main area has the same widget twice. On each page the first widget holds
 * that page's "Alpha" and the second its "Bravo".
 *
 * @return array{edited: Page, other: Page, layout: Layout, widget: Widget}
 */
function followingItemsFixture(): array
{
    layoutNativeThemeCreatePage('default', 'Shared layout');
    $edited = Page::query()->where('meta->theme_demo->surface', 'homepage')->firstOrFail();
    $layout = $edited->layout ?? throw new LogicException('Expected a layout.');
    $site = Site::query()->findOrFail($edited->site_id);
    $language = Language::query()->findOrFail($site->language_id);
    $other = Page::factory()->site($site)->layout($layout)->withTranslations($language, ['title' => 'The other page', 'slug' => 'the-other-page'])->create(['name' => 'The other page', 'visible_from' => now()->subDay(), 'visible_until' => null]);
    $widget = resolve(WidgetCreator::class)->assetsWidget();
    $placement = static fn (int $occurrence): array => ['widget_key' => $widget->key, 'occurrence' => $occurrence];
    $layout->forceFill(['containers' => ['main' => ['widgets' => [$placement(1), $placement(2)]], 'aside' => ['widgets' => []]]])->save();

    foreach (['Edited' => $edited, 'Other' => $other] as $whose => $page) {
        foreach (['Alpha' => 1, 'Bravo' => 2] as $name => $occurrence) {
            followingItemsItem($widget, $page, $language, sprintf('%s %s', $whose, $name), 'main', $occurrence);
        }
    }

    return ['edited' => $edited->refresh(), 'other' => $other->refresh(), 'layout' => $layout->refresh(), 'widget' => $widget];
}

/** @param array<string, mixed> $section */
function followingItemsItem(Widget $widget, Page $page, Language $language, string $title, string $area, int $occurrence, int $workspace = 0, array $section = []): WidgetAsset
{
    $item = Section::factory()->create(['name' => $title, 'site_id' => null, 'visible_until' => null, ...$section]);
    $item->translations()->delete();
    $item->translations()->create(['language_id' => $language->getKey(), 'title' => $title, 'content' => '<p>Words</p>']);

    return WidgetAsset::factory()->widget($widget)->create([
        'asset_type' => $item->getMorphClass(), 'asset_id' => $item->getKey(), 'occurrence' => $occurrence, 'order' => 1, 'workspace_id' => $workspace,
        'container' => $area, 'pageable_id' => $page->getKey(), 'pageable_type' => $page->getMorphClass(),
    ]);
}

/** @return list<string> the items a signed-out visitor finds on the page, from top to bottom */
function followingItemsVisitorSees(Page $page): array
{
    auth()->logout();
    CapellLayoutManager::clearContainerWidgets();
    $url = $page->refresh()->pageUrl->full_url ?? throw new LogicException('Expected a public page.');
    $html = (string) get($url)->assertOk()->getContent();
    expect($html)->not->toContain('editor_origin');
    preg_match_all('/<h[1-6][^>]*>\s*(?:<[^>]+>\s*)*(?:Edited|Other) (Alpha|Bravo|Charlie)/', $html, $found);

    return $found[1];
}

function followingItemsEditor(Layout $layout, ?Page $page): Testable
{
    test()->actingAsAdmin();

    return Livewire::test(LayoutBuilder::class, $page instanceof Page ? ['layout' => $layout->refresh(), 'page' => $page->refresh()] : ['layout' => $layout->refresh()]);
}

it("keeps every page's items in their widget when the editor changes the layout they share", function (bool $onPage, array $calls, array $expected): void {
    // Bug caught: the other page lost its items, or showed them in the wrong widget, as soon as someone moved a widget here.
    ['edited' => $edited, 'other' => $other, 'layout' => $layout] = followingItemsFixture();
    expect(followingItemsVisitorSees($other))->toBe(['Alpha', 'Bravo']);

    $editor = followingItemsEditor($layout, $onPage ? $edited : null);

    foreach ($calls as $call) {
        assert(is_array($call) && is_string($call[0]));
        $editor->call(...$call);
    }

    $editor->call('saveLayout')->assertHasNoErrors();

    expect(followingItemsVisitorSees($other))->toBe($expected)
        ->and(json_encode($layout->refresh()->containers, JSON_THROW_ON_ERROR))->not->toContain('editor_');

    if (! $onPage) {
        expect(followingItemsVisitorSees($edited))->toBe($expected);
    }
})->with(['visual editor' => true, 'Layouts screen' => false])->with([
    'moved within the area' => [[['moveWidgetDown', 'main', 0]], ['Bravo', 'Alpha']],
    'moved to another area' => [[['moveWidgetToContainer', 'main', 0, 'aside']], ['Bravo', 'Alpha']],
    'area renamed' => [[['saveContainer', ['key' => 'top', 'meta' => []], 'main']], ['Alpha', 'Bravo']],
    'widget duplicated' => [[['duplicateWidget', 'main', 0]], ['Alpha', 'Bravo']],
    'area duplicated' => [[['duplicateContainer', 'main']], ['Alpha', 'Bravo']],
    'first of two alike removed' => [[['removeWidget', 'main', 0]], ['Bravo']],
    'second of two alike removed' => [[['removeWidget', 'main', 1]], ['Alpha']],
]);

/**
 * @param  array<string, list<int>>  $areas  the numbers of the widgets in each area
 * @return array<string, array{widgets: list<array<string, int|string>>}>
 */
function followingItemsAreas(Widget $widget, array $areas): array
{
    return array_map(static fn (array $numbers): array => [
        'widgets' => array_map(static fn (int $number): array => ['widget_key' => $widget->key, 'occurrence' => $number], $numbers),
    ], $areas);
}

it("keeps every page's items in their widget when other code saves the layout", function (array $areas, array $expected): void {
    ['edited' => $edited, 'other' => $other, 'layout' => $layout, 'widget' => $widget] = followingItemsFixture();

    $layout->update(['containers' => followingItemsAreas($widget, $areas)]);

    expect(followingItemsVisitorSees($other))->toBe($expected)->and(followingItemsVisitorSees($edited))->toBe($expected);
})->with([
    'moved to another area' => [['main' => [2], 'aside' => [1]], ['Bravo', 'Alpha']],
    'area renamed' => [['top' => [1, 2], 'aside' => []], ['Alpha', 'Bravo']],
    'third one added' => [['main' => [1, 2, 3], 'aside' => []], ['Alpha', 'Bravo']],
    'first removed' => [['main' => [2], 'aside' => []], ['Bravo']],
]);

it('takes the items along in a bulk change, and back when it is reverted', function (string $type, array $expected): void {
    ['other' => $other, 'layout' => $layout, 'widget' => $widget] = followingItemsFixture();
    $run = PreviewLayoutBulkChangeAction::run(
        LayoutBulkChangeCriteriaData::fromPayload(['active_only' => true, 'layout_keys' => [$layout->key]]),
        LayoutBulkWidgetOperationData::fromPayload([
            'type' => $type, 'source_widget_key' => $widget->key, 'source_container_key' => 'main', 'target_container_key' => 'aside',
            'placement' => 'bottom', 'occurrence_mode' => 'first', 'remove_widget_asset_mode' => 'warn',
        ]),
    );

    ApplyLayoutBulkChangeRunAction::run($run);
    expect(followingItemsVisitorSees($other))->toBe($expected);

    RevertLayoutBulkChangeRunAction::run($run->refresh());
    expect(followingItemsVisitorSees($other))->toBe(['Alpha', 'Bravo']);
})->with([
    'widget moved' => [LayoutBulkWidgetOperationType::MoveWidgetToContainer->value, ['Bravo', 'Alpha']],
    'widget removed' => [LayoutBulkWidgetOperationType::RemoveWidget->value, ['Bravo']],
]);

it('shows the items of a removed widget again when it is added back, and when the layout is put back', function (): void {
    // Bug caught: the widget that was added back stayed blank on every other page.
    ['other' => $other, 'layout' => $layout, 'widget' => $widget] = followingItemsFixture();
    $before = $layout->containers;

    followingItemsEditor($layout, null)->call('removeWidget', 'main', 1)->call('saveLayout')->assertHasNoErrors();
    expect(followingItemsVisitorSees($other))->toBe(['Alpha']);

    followingItemsEditor($layout, null)->call('addWidgetsToContainer', 'main', [$widget->getKey()])->call('saveLayout')->assertHasNoErrors();
    expect(followingItemsVisitorSees($other))->toBe(['Alpha', 'Bravo']);

    followingItemsEditor($layout, null)->call('removeWidget', 'main', 1)->call('saveLayout')->assertHasNoErrors();
    $layout->refresh()->update(['containers' => $before]);
    expect(followingItemsVisitorSees($other))->toBe(['Alpha', 'Bravo']);
});

it('shows the items of a removed widget again when the change is reverted from the activity log', function (): void {
    ['edited' => $edited, 'other' => $other, 'layout' => $layout] = followingItemsFixture();

    followingItemsEditor($layout, null)->call('removeWidget', 'main', 1)->call('saveLayout')->assertHasNoErrors();
    expect(followingItemsVisitorSees($other))->toBe(['Alpha']);

    test()->actingAsAdmin();
    Gate::before(static fn (): bool => true);
    $activity = $layout->activities()->where('event', 'updated')->latest('id')->value('id');
    assert(is_int($activity));
    $result = (new DefaultActivityRevertHandler)->revert(ActivityRevertSelectionData::fromActivity($activity, ['containers'], [], null, null, null, null, null, null));

    expect($result->successful)->toBeTrue()
        ->and(followingItemsVisitorSees($other))->toBe(['Alpha', 'Bravo'])
        ->and(followingItemsVisitorSees($edited))->toBe(['Alpha', 'Bravo']);
});

it('moves an item along that visitors may not see yet, and shows it only when it is due', function (bool $due): void {
    ['other' => $other, 'layout' => $layout, 'widget' => $widget] = followingItemsFixture();
    $language = Language::query()->findOrFail(Site::query()->findOrFail($other->site_id)->language_id);
    $row = followingItemsItem($widget, $other, $language, 'Other Charlie', 'main', 1, section: ['visible_from' => now()->addDay()]);

    followingItemsEditor($layout, null)->call('moveWidgetToContainer', 'main', 0, 'aside')->call('saveLayout')->assertHasNoErrors();

    if ($due) {
        Section::query()->whereKey($row->asset_id)->update(['visible_from' => now()->subMinute()]);
    }

    expect($row->refresh()->container)->toBe('aside')
        ->and(followingItemsVisitorSees($other))->toEqualCanonicalizing($due ? ['Bravo', 'Alpha', 'Charlie'] : ['Bravo', 'Alpha']);
})->with(['not yet due' => false, 'due' => true]);

it('keeps a shared item out of the widget that is left when its own is removed', function (): void {
    ['other' => $other, 'layout' => $layout] = followingItemsFixture();
    WidgetAsset::query()->where('occurrence', 2)->delete();
    WidgetAsset::query()->where('occurrence', 1)->whereNot('pageable_id', $other->getKey())->delete();
    WidgetAsset::query()->update(['container' => null, 'pageable_id' => null, 'pageable_type' => null]);
    Layout::factory()->create(['site_id' => $layout->site_id, 'containers' => $layout->containers]);
    expect(followingItemsVisitorSees($other))->toBe(['Alpha']);

    followingItemsEditor($layout, null)->call('removeWidget', 'main', 0)->call('saveLayout')->assertHasNoErrors();

    expect(followingItemsVisitorSees($other))->toBe([]);
});

it('shows every language its items in the moved widget', function (): void {
    ['other' => $other, 'layout' => $layout, 'widget' => $widget] = followingItemsFixture();
    $row = WidgetAsset::query()->where('pageable_id', $other->getKey())->where('occurrence', 1)->sole();
    $item = Section::query()->findOrFail($row->asset_id);
    $item->translations()->create(['language_id' => Language::factory()->create(['code' => 'de'])->getKey(), 'title' => 'Andere Alpha', 'content' => '<p>Text</p>']);

    followingItemsEditor($layout, null)->call('moveWidgetToContainer', 'main', 0, 'aside')->call('saveLayout')->assertHasNoErrors();

    // Items are stored once for all languages, so there is one row to move and its words come along.
    expect($row->refresh()->container)->toBe('aside')
        ->and($item->translations()->count())->toBe(2)
        ->and(followingItemsVisitorSees($other))->toBe(['Bravo', 'Alpha']);
});
