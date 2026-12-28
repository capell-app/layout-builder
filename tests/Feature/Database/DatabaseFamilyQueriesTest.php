<?php

declare(strict_types=1);

use Capell\ContentSections\Enums\AssetEnum;
use Capell\ContentSections\Filament\Components\Forms\ContentSelect;
use Capell\ContentSections\Filament\Resources\Sections\Pages\ListSections;
use Capell\ContentSections\Filament\Resources\Sections\Tables\SectionsTable;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\TableName;
use Capell\LayoutBuilder\Actions\BuildLayoutHealthWorkQueueAction;
use Capell\LayoutBuilder\Actions\SaveLayoutPresetAction;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Tables\WidgetAssetsTable;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Loader\LayoutLoader;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

/*
 * Queries that one database accepts and another refuses, or answers differently. Every other test runs on SQLite, which
 * accepts all of them, so scripts/verify-postgresql.sh runs this file on PostgreSQL too.
 */
uses(CreatesAdminUser::class);

/**
 * A page whose one widget shows, by title: Apple page, Mango section, Zebra page. It once showed a page that is gone.
 *
 * @return array{page: Page, layout: Layout, widget: Widget, language: Language}
 */
function databaseFamilyPage(): array
{
    $language = Language::factory()->createOne();
    $site = Site::factory()->language($language)->withTranslations($language)->createOne();
    $layout = Layout::factory()->site($site)->createOne([
        'containers' => ['main' => ['widgets' => [['widget_key' => 'picked-items', 'occurrence' => 1]]]],
    ]);
    $listed = static fn (string $title): Page => Page::factory()->site($site)->withTranslations($language, ['title' => $title])->createOne(['name' => $title]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($language)->createOne(['name' => 'Shown page']);
    $widget = Widget::factory()->createOne(['key' => 'picked-items']);
    $section = Section::factory()->withTranslations($language, ['title' => 'Mango'])->createOne(['name' => 'Mango']);
    $gone = $listed('Gone');

    foreach ([$listed('Zebra'), $section, $gone, $listed('Apple')] as $item) {
        WidgetAsset::factory()->widget($widget)->asset($item)->occurrence(1)->createOne(['order' => 1]);
    }

    $gone->deleteQuietly();

    return ['page' => $page, 'layout' => $layout, 'widget' => $widget, 'language' => $language];
}

it('shows a visitor the items of a widget by title, without one that is gone', function (): void {
    ['page' => $page, 'layout' => $layout, 'language' => $language] = databaseFamilyPage();

    $widget = resolve(LayoutLoader::class)->getLayoutWidget($layout, 'picked-items', $language, $page, 'main', 1);

    expect($widget?->assets->map(static fn (WidgetAsset $item): mixed => $item->asset?->getAttribute('name'))->all())
        ->toBe(['Apple', 'Mango', 'Zebra']);
});

it('sorts an item whose key is not a number with the rest', function (): void {
    ['widget' => $widget, 'language' => $language] = databaseFamilyPage();
    WidgetAsset::query()->whereRelation('widget', 'id', $widget->getKey())->where('asset_type', AssetEnum::Section->value)
        ->update(['asset_id' => '0197a7f0-0000-7000-8000-000000000001']);

    expect(WidgetAsset::query()->alphabetical($language)->pluck('asset_id'))->toHaveCount(4)->toContain('0197a7f0-0000-7000-8000-000000000001');
});

it('opens the visual editor of a page whose widget has items', function (): void {
    $this->actingAsAdmin();
    ['page' => $page, 'layout' => $layout] = databaseFamilyPage();

    get(VisualEditorPage::getUrl(['record' => $page]))->assertOk();

    $assets = Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page, 'fullScreen' => true])
        ->assertOk()
        ->get('assets');

    expect($assets['main'][0] ?? [])->toHaveCount(3);
});

it('finds a page to switch to whatever the case of the typed name', function (): void {
    $this->actingAsAdmin();
    ['page' => $page, 'layout' => $layout] = databaseFamilyPage();
    $target = Page::factory()->site($page->site)->layout($layout)->createOne(['name' => 'Spring 100% Workshop']);

    $builder = Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page, 'fullScreen' => true])->instance();
    assert($builder instanceof LayoutBuilder);
    $found = fn (string $search): array => (fn (): array => $this->switchablePages($search))->call($builder);

    expect($found('spring 100% w'))->toBe([$target->getKey() => 'Spring 100% Workshop'])
        ->and($found('spring 1000'))->toBe([]);
});

it('lists the widget items that need attention', function (): void {
    $this->actingAsAdmin();
    ['widget' => $widget] = databaseFamilyPage();

    $kinds = BuildLayoutHealthWorkQueueAction::run(50)->countBy('kind');
    $filters = (new ReflectionMethod(WidgetAssetsTable::class, 'getTableFilters'))->invoke(null);
    assert(is_array($filters));
    $filter = array_find($filters, static fn (mixed $filter): bool => $filter instanceof SelectFilter && $filter->getName() === 'integrity');
    assert($filter instanceof SelectFilter);
    $matching = static fn (string $value): Builder => $filter->apply(WidgetAsset::query()->where('widget_id', $widget->getKey()), ['value' => $value]);

    expect($kinds->get('broken_widget_asset'))->toBe(1)
        ->and($kinds->get('unscoped_widget_asset'))->toBe(3)
        ->and($matching('broken_reference')->count())->toBe(1)
        ->and($matching('unscoped')->count())->toBe(3);
});

it('counts where a section is used, and finds the unused ones', function (): void {
    $this->actingAsAdmin();
    ['page' => $page, 'widget' => $widget] = databaseFamilyPage();
    $placed = Section::query()->where('name', 'Mango')->sole();
    WidgetAsset::factory()->widget($widget)->asset($placed)->page($page)->createOne();
    $attached = Section::factory()->createOne(['name' => 'Attached']);
    AssetAttachment::factory(['asset_type' => AssetEnum::Section->value, 'asset_id' => $attached->getKey()])
        ->related($page)->create();
    $unused = Section::factory()->createOne(['name' => 'Unused']);

    livewire(ListSections::class)
        ->assertTableColumnStateSet('used_in', 1, $placed)
        ->assertTableColumnStateSet('used_in', 1, $attached)
        ->assertTableColumnStateSet('used_in', 0, $unused)
        ->filterTable('unused')
        ->assertCanSeeTableRecords([$unused])
        ->assertCanNotSeeTableRecords([$placed, $attached]);
});

it('finds a section whatever the case of the typed name', function (): void {
    $this->actingAsAdmin();
    // No title: the hidden title column would find it as well, and in any case.
    $section = Section::factory()->createOne(['name' => 'Kumquat']);
    $other = Section::factory()->createOne(['name' => 'Other']);
    $select = (fn (string $search): Builder => (fn (): Builder => $this->getContentQuery(search: $search))->call(ContentSelect::make('content')));

    livewire(ListSections::class)
        ->searchTable('kUMQ')
        ->assertCanSeeTableRecords([$section])
        ->assertCanNotSeeTableRecords([$other]);

    $parents = (new ReflectionMethod(SectionsTable::class, 'applyParentSearchFilter'))->invoke(null, Section::query(), 'kUMQ');
    assert($parents instanceof Builder);

    expect($select('kUMQ')->pluck('name')->all())->toBe(['Kumquat'])
        ->and($parents->pluck('name')->all())->toBe(['Kumquat']);
});

it('says a preset name is taken when another save takes it first', function (): void {
    $site = Site::factory()->createOne();
    $layout = Layout::factory()->site($site)->createOne(['containers' => []]);
    $taken = false;

    // The other save lands between this one's look and its own insert.
    DB::listen(static function (QueryExecuted $query) use (&$taken, $site): void {
        if ($taken || ! str_starts_with($query->sql, 'select') || ! str_contains($query->sql, TableName::resolve('layout_presets'))) {
            return;
        }

        $taken = true;
        LayoutPreset::query()->create([
            'site_id' => $site->getKey(), 'key' => 'feature-intro', 'name' => 'Theirs', 'scope' => 'layout_only', 'snapshot' => ['containers' => []],
        ]);
    });

    expect(fn (): LayoutPreset => SaveLayoutPresetAction::run($layout, $site, 'Feature intro'))
        ->toThrow(LogicException::class, 'already exists')
        ->and($taken)->toBeTrue();
});

it('stores the key of a widget item without the blanks PostgreSQL adds', function (): void {
    databaseFamilyPage();
    $table = TableName::resolve('widget_assets');
    $key = (string) Page::query()->where('name', 'Apple')->sole()->id;

    // The schema change is rolled back with the test on PostgreSQL; the other databases have nothing to change.
    if (DB::connection()->getDriverName() === 'pgsql') {
        Schema::table($table, static fn (Blueprint $blueprint) => $blueprint->char('asset_id', 36)->change());
        expect(DB::table($table)->pluck('asset_id'))->not->toContain($key);
    }

    (require dirname(__DIR__, 3) . '/database/migrations/2026_12_23_000001_store_widget_asset_keys_without_padding_on_postgresql.php')->up();

    expect(DB::table($table)->pluck('asset_id'))->toContain($key)
        ->and(Schema::getColumnType($table, 'asset_id'))->not->toBe('bpchar')
        ->and(Schema::hasIndex($table, ['asset_type', 'asset_id']))->toBeTrue();
});
