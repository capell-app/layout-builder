<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\ContentSections\Filament\Resources\Sections\Pages\ListSections;
use Capell\ContentSections\Models\Section;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\ListWidgets;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\ContentRights\OtherSites;
use Capell\LayoutBuilder\Support\LayoutOfOnePage;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderItemForm as ItemForm;
use Capell\LayoutBuilder\Tests\Fixtures\PersonOnSite;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FilamentNotificationTestSupport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

const CHANGES_TO_SHARED_RECORDS = ['update', 'delete', 'restore', 'forceDelete'];

const CHANGES_WIDGETS_AND_SECTIONS = [
    ['view_any', 'Widget'], ['view', 'Widget'], ['update', 'Widget'], ['delete', 'Widget'], ['delete_any', 'Widget'], ['restore', 'Widget'], ['force_delete', 'Widget'],
    ['view_any', 'Section'], ['view', 'Section'], ['update', 'Section'], ['delete', 'Section'], ['delete_any', 'Section'], ['restore', 'Section'], ['restore_any', 'Section'], ['force_delete', 'Section'], ['force_delete_any', 'Section'],
];

beforeEach(function (): void {
    ItemForm::useSitePermissions();
    Permission::findOrCreate(CapellPermission::PublishPage->name());
});

afterEach(fn () => ItemForm::forgetSitePermissions());

/** The ways a page of a site shows a section that has no row of its own there. */
dataset('ways to show a section', [
    'an item of a widget' => [static function (Section $section, Site $site): void {
        sharedByAWidget($section, $site);
    }],
    'a section that lists it' => [static function (Section $section, Site $site): void {
        ItemForm::pageShowing($site, ItemForm::section(null, ['meta' => ['related' => [$section->getKey()]]]), 'listing');
    }],
    'a section that lists it in words, two steps away' => [static function (Section $section, Site $site): void {
        $between = ItemForm::section(null, ['meta' => ['related' => [(string) $section->id]]]);
        sharedByAWidget(ItemForm::section(null, ['meta' => ['related' => [(string) $between->id]]]), $site);
    }],
    'a section of the site that lists it' => [static function (Section $section, Site $site): void {
        ItemForm::section($site, ['meta' => ['related' => [$section->getKey()]]]);
    }],
    'a page it is attached to' => [static function (Section $section, Site $site): void {
        attachedTo($section, Page::factory()->site($site)->create());
    }],
    'a section it is attached to' => [static function (Section $section, Site $site): void {
        $holder = ItemForm::section(null);
        attachedTo($section, $holder);
        ItemForm::pageShowing($site, $holder, 'holder');
    }],
]);

function sharedByAWidget(Section $section, Site $site): void
{
    $key = 'shared-' . $section->id;
    $widget = Widget::factory()->create(['key' => $key]);
    $layout = Layout::factory()->create(['site_id' => null, 'containers' => ['main' => ['widgets' => [['widget_key' => $key, 'occurrence' => 1]]]]]);
    Page::factory()->site($site)->layout($layout)->create();
    WidgetAsset::factory()->widget($widget)->occurrence(1)->create([
        'asset_type' => $section->getMorphClass(), 'asset_id' => $section->getKey(), 'container' => 'main', 'pageable_id' => null, 'pageable_type' => null,
    ]);
}

function attachedTo(Section $section, Page|Section $holder): void
{
    AssetAttachment::query()->create([
        'asset_type' => $section->getMorphClass(), 'asset_id' => $section->getKey(), 'related_type' => $holder->getMorphClass(), 'related_id' => $holder->getKey(), 'order' => 1,
    ]);
}

/** Somebody with a role on the open site, and with another one on a second site if that is given. */
function designerOn(Site $site, ?Site $second = null, RoleTemplate $there = RoleTemplate::Editor): User
{
    $person = PersonOnSite::signIn(test()->createUser(), $site, RoleTemplate::Editor, CHANGES_WIDGETS_AND_SECTIONS);

    if ($second instanceof Site) {
        if ($there !== RoleTemplate::Editor) {
            PersonOnSite::signIn(test()->createUser(), $second, $there);
        }

        $person->assignRoleForSite($second, PersonOnSite::roleName($there));
        resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);
        test()->actingAs($person = User::query()->findOrFail($person->id));
    }

    return $person;
}

/** @return list<string> what this person may do with the record */
function changesOpenTo(User $person, Section|Widget $record): array
{
    return array_values(array_filter(CHANGES_TO_SHARED_RECORDS, static fn (string $ability): bool => Gate::forUser($person)->allows($ability, $record)));
}

it('closes a section without a site that another site shows, however it gets there', function (Closure $show): void {
    [$own, $other] = [Site::factory()->create(), Site::factory()->create()];
    $theirs = ItemForm::section(null);
    $show($theirs, $other);
    $ours = ItemForm::section(null);
    $show($ours, $own);
    $person = designerOn($own);

    expect(changesOpenTo($person, $theirs))->toBe([])
        ->and(Gate::forUser($person)->allows('view', $theirs))->toBeTrue()
        ->and(changesOpenTo($person, $ours))->toBe(CHANGES_TO_SHARED_RECORDS);
})->with('ways to show a section');

it('asks for the right on each site that shows it, whichever of them is open', function (RoleTemplate $there, array $open): void {
    [$own, $other] = [Site::factory()->create(), Site::factory()->create()];
    $section = ItemForm::section(null);
    sharedByAWidget($section, $other);
    $person = designerOn($own, $other, $there);

    expect(changesOpenTo($person, $section))->toBe($open)
        ->and(changesOpenTo($person, Widget::query()->where('key', 'shared-' . $section->id)->firstOrFail()))->toBe($open);
})->with(['the same role on both' => [RoleTemplate::Editor, CHANGES_TO_SHARED_RECORDS], 'an author on the other one' => [RoleTemplate::Author, []]]);

it('leaves an owner and an install with one site as they were', function (bool $owner): void {
    $site = Site::factory()->create();
    $section = ItemForm::section(null);
    sharedByAWidget($section, $owner ? Site::factory()->create() : $site);

    if ($owner) {
        test()->actingAsAdmin();
        $person = User::query()->findOrFail(auth()->id());
    } else {
        Site::query()->whereKeyNot($site->getKey())->get()->each->forceDelete();
        $person = designerOn($site);
    }

    expect(changesOpenTo($person, $section))->toBe(CHANGES_TO_SHARED_RECORDS)
        ->and(changesOpenTo($person, Widget::query()->where('key', 'shared-' . $section->id)->firstOrFail()))->toBe(CHANGES_TO_SHARED_RECORDS);
})->with(['an owner' => [true], 'one site' => [false]]);

it('keeps a section together with one beneath it that another site has or shows', function (bool $isOfOwnSite, bool $belongsToOther): void {
    [$own, $other] = [Site::factory()->create(), Site::factory()->create()];
    $above = ItemForm::section($isOfOwnSite ? $own : null);
    $between = ItemForm::section(null, ['parent_id' => $above->getKey()]);
    $theirs = ItemForm::section($belongsToOther ? $other : null, ['parent_id' => $between->getKey()]);

    if (! $belongsToOther) {
        ItemForm::pageShowing($other, $theirs, 'theirs');
    }

    $free = ItemForm::section(null);
    ItemForm::section($own, ['parent_id' => $free->getKey()]);
    $person = designerOn($own);

    expect(changesOpenTo($person, $above))->toBe(['update'])
        ->and(changesOpenTo($person, $free))->toBe(CHANGES_TO_SHARED_RECORDS);

    Livewire::test(ListSections::class)->callTableBulkAction('delete', [$above->getKey(), $free->getKey()]);

    expect($theirs->fresh()?->trashed())->toBeFalse()
        ->and($free->fresh()?->trashed())->toBeTrue();
})->with([
    'shared, above one of the other site' => [false, true],
    'shared, above one the other site shows' => [false, false],
    'of their own site, above one the other site shows' => [true, false],
]);

it('asks about a draft of a section as about the live one', function (): void {
    [$own, $other] = [Site::factory()->create(), Site::factory()->create()];
    $live = ItemForm::section(null);
    sharedByAWidget($live, $other);
    $draft = ItemForm::section(null, ['uuid' => $live->uuid, 'workspace_id' => 7]);

    expect(changesOpenTo(designerOn($own), $draft))->toBe([]);
});

it('asks about a draft as about the live section, also when the draft was given a site', function (): void {
    [$own, $other] = [Site::factory()->create(), Site::factory()->create()];
    $live = ItemForm::section(null);
    sharedByAWidget($live, $other);
    $draft = ItemForm::section($own, ['uuid' => $live->uuid, 'workspace_id' => 7]);

    expect(changesOpenTo(designerOn($own), $draft))->toBe([]);
});

it('does not count a site that is deleted', function (): void {
    [$own, $deleted] = [Site::factory()->create(), Site::factory()->create()];
    $section = ItemForm::section(null);
    sharedByAWidget($section, $deleted);
    $deleted->delete();
    $person = designerOn($own);

    expect(changesOpenTo($person, $section))->toBe(CHANGES_TO_SHARED_RECORDS)
        ->and(changesOpenTo($person, Widget::query()->where('key', 'shared-' . $section->id)->firstOrFail()))->toBe(CHANGES_TO_SHARED_RECORDS);
});

it('says that other sites use it', function (string $language, string $sentence): void {
    [$own, $other] = [Site::factory()->create(), Site::factory()->create()];
    $section = ItemForm::section(null);
    sharedByAWidget($section, $other);
    $free = ItemForm::section(null);
    $person = designerOn($own);
    app()->setLocale($language);

    expect(Gate::forUser($person)->inspect('update', $section)->message())->toBe($sentence)
        ->and(Gate::forUser($person)->inspect('update', Widget::query()->firstOrFail())->message())->toBe($sentence);

    Livewire::test(ListSections::class)->callTableBulkAction('delete', [$section->getKey(), $free->getKey()]);

    expect(json_encode(FilamentNotificationTestSupport::pull(), JSON_THROW_ON_ERROR))->toContain($sentence)
        ->and($section->fresh()?->trashed())->toBeFalse()
        ->and($free->fresh()?->trashed())->toBeTrue();
})->with([['en', 'Other sites use this too. Ask an administrator.'], ['de', 'Auch andere Websites verwenden das. Bitten Sie einen Administrator.']]);

it('asks once for a whole list, however many rows it has', function (string $list, string $factory): void {
    $queries = [];
    $asked = 0;
    DB::listen(static function () use (&$asked): void {
        $asked += in_array(OtherSites::class, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'class'), true) ? 1 : 0;
    });

    foreach ([5, 50] as $count) {
        app()->instance('request', Request::create('/'));
        DB::beginTransaction();
        [$own, $other] = [Site::factory()->create(), Site::factory()->create()];
        $rows = $factory::factory()->count($count)->create($factory === Section::class ? ['site_id' => null] : []);

        if ($factory === Section::class) {
            sharedByAWidget($rows->first(), $other);
        }

        designerOn($own);
        $asked = 0;
        Livewire::test($list)->set('tableRecordsPerPage', 50)->assertCanSeeTableRecords($rows);
        $queries[$count] = $asked;
        auth()->logout();
        DB::rollBack();
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    expect($queries[50])->toBe($queries[5])->and($queries[5])->toBeGreaterThan(0);
})->with(['widgets' => [ListWidgets::class, Widget::class], 'sections' => [ListSections::class, Section::class]]);

it('asks about a shared layout as the page’s own when the page gets another one', function (): void {
    $site = Site::factory()->create();
    $shared = Layout::factory()->create(['site_id' => null]);
    $ofSite = Layout::factory()->site($site)->create();
    $page = Page::factory()->site($site)->layout($shared)->create();

    expect(LayoutOfOnePage::asItsOwn($shared, $page)->site_id)->toBe($site->getKey())
        ->and($shared->site_id)->toBeNull()
        ->and(LayoutOfOnePage::asItsOwn($ofSite, $page))->toBe($ofSite);
});

it('lets somebody with one site give their page a layout of its own, and leaves the shared one as it is', function (): void {
    [$own, $other] = [Site::factory()->withTranslations()->create(), Site::factory()->create()];
    $containers = ['main' => ['widgets' => [['widget_key' => 'banner', 'occurrence' => 1]]]];
    Widget::factory()->create(['key' => 'banner']);
    $shared = Layout::factory()->create(['site_id' => null, 'containers' => $containers]);
    Page::factory()->site($other)->layout($shared)->create();
    $page = Page::factory()->site($own)->layout($shared)->withTranslations()->create();
    PersonOnSite::signIn(test()->createUser(), $own, RoleTemplate::Editor, [['view', 'Layout'], ['create', 'Layout'], ['update', 'Layout'], ['edit_layout', 'Page'], ['edit_layout', 'Layout']]);
    $builder = static fn (bool $fullScreen) => Livewire::test(LayoutBuilder::class, ['layoutId' => $shared->getKey(), 'siteId' => $own->getKey(), 'pageId' => $page->getKey(), 'pageClass' => Page::class, 'fullScreen' => $fullScreen]);

    $builder(false)->assertSee(__('capell-layout-builder::message.used_by_other_sites'));
    $builder(true)->callAction('useLayoutOnThisPageOnly')->assertHasNoErrors();

    expect($page->refresh()->layout_id)->not->toBe($shared->getKey())
        ->and($page->layout?->containers)->toHaveKey('main')
        ->and($shared->refresh()->containers)->toBe($containers)
        ->and(Page::query()->where('site_id', $other->getKey())->value('layout_id'))->toBe($shared->getKey());
})->skip(! class_exists('Capell\Core\Support\Permissions\SharedLayoutUse'), 'The installed Core does not close shared layouts yet.');
