<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Media\AdminMediaFieldFactory;
use Capell\Admin\Enums\CapellPermission;
use Capell\ContentSections\Models\Section;
use Capell\Core\Actions\ContentLocks\AcquireContentLockAction;
use Capell\Core\Actions\PageDrafts\SavePageDraftAction;
use Capell\Core\Enums\LayoutEnum;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Creator\LayoutCreator;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\CapellLayoutManager;
use Capell\LayoutBuilder\Support\Creator\WidgetCreator;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftPart;
use Capell\LayoutBuilder\Tests\Fixtures\PersonOnSite;
use Capell\LayoutBuilder\Tests\Support\PutsEditorDraftLive;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\RenderedDocument;
use Filament\Forms\Components\TextInput;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

/*
 * People who may edit a page's content can change its words, pictures and links in the visual editor. Arranging the page and
 * its look keep asking for the right to edit layouts, and a page of another site stays closed.
 */

beforeEach(function (): void {
    Storage::fake('public');
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    Permission::findOrCreate(CapellPermission::PublishPage->name());
    test()->actingAsAdmin();
});

afterEach(fn () => CapellLayoutManager::clearContainerWidgets());

/**
 * Two sites, and on the first a live page whose layout belongs to no site, as those of a new install do.
 *
 * @return array{page: Page, layout: Layout, banner: Widget, list: Widget, section: Section, site: Site, other: Site}
 */
function wordsPage(): array
{
    $language = Language::factory()->english()->create();
    $site = Site::factory()->language($language)->withTranslations([$language])->create();
    $other = Site::factory()->language($language)->withTranslations([$language])->create();
    $widgets = resolve(WidgetCreator::class);
    $banner = $widgets->defaultWidget();
    $list = $widgets->apCtaSectionWidget();

    foreach (['Come and see us' => $banner, 'What people say' => $list] as $title => $widget) {
        $widget->translations()->delete();
        Translation::factory()->translatable($widget)->language($language)->create(['title' => $title, 'content' => '<p>Every day.</p>', 'meta' => []]);
    }

    $banner->forceFill(['meta' => ['color' => 'primary', 'actions' => [['type' => 'link', 'url' => '/visit', 'label' => 'Visit']]]])->save();
    $layout = resolve(LayoutCreator::class)->create(LayoutEnum::Default);
    $layout->forceFill(['site_id' => null, 'containers' => ['main' => ['widgets' => [
        ['widget_key' => $banner->key, 'occurrence' => 1],
        ['widget_key' => $list->key, 'occurrence' => 1],
    ]]]])->save();
    $page = wordsPageOn($site, $layout, $language);
    $section = Section::factory()->site($site)->create(['name' => 'Opening hours']);
    Translation::factory()->translatable($section)->language($language)->create(['title' => 'Open from nine', 'content' => '<p>Until five.</p>']);
    wordsItem($page, $list, $section);

    return ['page' => $page, 'layout' => $layout->refresh(), 'banner' => $banner->refresh(), 'list' => $list->refresh(), 'section' => $section, 'site' => $site, 'other' => $other];
}

function wordsPageOn(Site $site, Layout $layout, Language $language): Page
{
    return Page::factory()->site($site)->layout($layout)
        ->withTranslations([$language], data: ['title' => 'Harbour', 'content' => '<p>Words</p>'], slug: 'harbour-' . $site->id)
        ->create(['visible_from' => now()->subDay(), 'visible_until' => null])->refresh();
}

function wordsItem(Page $page, Widget $list, Section $section): WidgetAsset
{
    return WidgetAsset::factory()->create([
        'widget_id' => $list->getKey(), 'pageable_type' => $page->getMorphClass(), 'pageable_id' => $page->getKey(),
        'container' => 'main', 'occurrence' => 1, 'asset_type' => $section->getMorphClass(), 'asset_id' => $section->getKey(), 'workspace_id' => 0,
    ]);
}

/** Signs in somebody with a default role as it is installed, on these sites. */
function wordsPerson(RoleTemplate $role, Site ...$sites): User
{
    ContentLock::query()->delete();
    $person = test()->createUser();
    assert($person instanceof User);

    foreach (array_reverse($sites) as $site) {
        // An upgrade or an install gives the Administrator what a package ships for the other two.
        $person = PersonOnSite::signIn($person, $site, $role, $role === RoleTemplate::Administrator ? [['view_any', 'Layout'], ['view', 'Layout'], ['edit_content', 'Layout']] : []);
    }

    return $person;
}

function wordsEditor(Page $page, bool $fullScreen = true): Testable
{
    app()->forgetScopedInstances();
    CapellLayoutManager::clearContainerWidgets();

    return Livewire::test(LayoutBuilder::class, [
        'siteId' => $page->site_id, 'layoutId' => $page->layout_id, 'pageId' => $page->getKey(), 'pageClass' => Page::class, 'fullScreen' => $fullScreen,
    ]);
}

function wordsTitle(Section|Widget $owner): mixed
{
    return Translation::query()->whereMorphedTo('translatable', $owner)->sole()->title;
}

/**
 * Everything somebody can change here, by what it is.
 *
 * @param  array{page: Page, layout: Layout, banner: Widget, list: Widget, section: Section, site: Site, other: Site}  $fixture
 */
function wordsChange(string $what, array $fixture): Testable
{
    ['page' => $page, 'banner' => $banner, 'section' => $section] = $fixture;
    $editor = wordsEditor($page);
    $words = 'translations.record-' . $banner->translations()->sole()->id . '.title';
    $settings = static fn (): Testable => $editor->call('saveInspector', false, true);

    if (! str_contains($what, 'canvas') && (str_contains($what, 'widget') || str_contains($what, 'section'))) {
        $editor->call('openInspectorWidget', 'main', $what === 'words of a section' ? 1 : 0);
    }

    // Without the right there is no field to type in.
    if (str_ends_with($what, 'of a widget') && $editor->get('inspectorWidgetData') === null) {
        return $settings();
    }

    return match ($what) {
        'words of a widget' => [$editor->set('inspectorWidgetData.' . $words, 'Open all summer'), $settings()][1],
        'words on the canvas' => $editor->call('saveCanvasWidgetHeading', 'main', 0, $banner->getKey(), 'Open all summer'),
        'picture of a widget' => [$editor->set('inspectorWidgetData.image', [])->set('inspectorWidgetData.image.' . Str::uuid(), UploadedFile::fake()->image('beach.jpg', 60, 60)), $settings()][1],
        'link of a widget' => [$editor->set('inspectorWidgetData.meta.actions.' . array_key_first((array) $editor->get('inspectorWidgetData.meta.actions')) . '.url', '/tickets'), $settings()][1],
        'words of a section' => $editor->get('inspectorWordsData') === null ? $editor->call('saveInspector', true, false) : $editor
            ->set('inspectorWordsData.asset.translations.record-' . $section->translations()->sole()->id . '.title', 'Open from ten')
            ->call('saveInspector', true, false),
        'move' => $editor->call('moveWidgetDown', 'main', 0),
        'remove' => $editor->call('removeWidget', 'main', 0),
        'add' => $editor->call('duplicateWidget', 'main', 0),
        'hide' => $editor->call('toggleWidgetHidden', 'main', 0),
        default => throw new LogicException($what),
    };
}

/** @return Generator<string, array{RoleTemplate, bool, string, bool, bool}> role, both sites, what, may it, does it go live */
function wordsRights(): Generator
{
    foreach (RoleTemplate::cases() as $role) {
        foreach ([false, true] as $onBothSites) {
            foreach (['words of a widget', 'words on the canvas', 'picture of a widget', 'link of a widget', 'words of a section'] as $what) {
                yield $role->value . ' on ' . ($onBothSites ? 'all sites' : 'one site') . ': ' . $what => [$role, $onBothSites, $what, true, $role !== RoleTemplate::Author];
            }

            foreach (['move', 'remove', 'add', 'hide'] as $what) {
                yield $role->value . ' on ' . ($onBothSites ? 'all sites' : 'one site') . ': ' . $what => [$role, $onBothSites, $what, false, false];
            }
        }
    }
}

it('opens the words, pictures and links of a page to a default role, and not its arrangement', function (RoleTemplate $role, bool $onBothSites, string $what, bool $isAllowed, bool $goesLive): void {
    // Bug caught: "This page has widgets that you cannot change here", to every default role on every page.
    $fixture = wordsPage();
    ['page' => $page, 'layout' => $layout, 'banner' => $banner, 'section' => $section, 'site' => $site, 'other' => $other] = $fixture;
    $live = static fn (): string => (string) json_encode([
        wordsTitle($banner), wordsTitle($section), $banner->refresh()->meta, $banner->getMedia('image')->pluck('file_name')->all(), $layout->refresh()->containers,
    ]);
    $before = $live();
    wordsPerson($role, ...($onBothSites ? [$site, $other] : [$site]));

    $editor = wordsChange($what, $fixture);
    $isAllowed ? $editor->assertOk()->assertHasNoErrors() : $editor->assertForbidden();
    expect($live())->toBe($before)
        ->and(PageDraft::of($page)?->part(EditorDraftPart::KEY) !== null)->toBe($isAllowed);

    if (! $isAllowed) {
        return;
    }

    if (! $goesLive) {
        wordsEditor($page)->assertActionHidden('publishPage');

        return;
    }

    PutsEditorDraftLive::of($page);
    expect($live())->not->toBe($before)
        ->and($banner->refresh()->meta['color'] ?? null)->toBe('primary');
})->with(wordsRights(...));

it('keeps what another site shows closed to somebody with one site', function (string $shared): void {
    ['page' => $page, 'layout' => $layout, 'banner' => $banner, 'list' => $list, 'section' => $section, 'site' => $site, 'other' => $other] = wordsPage();
    $fixture = ['page' => $page, 'layout' => $layout, 'banner' => $banner, 'list' => $list, 'section' => $section, 'site' => $site, 'other' => $other];
    $language = Language::query()->sole();
    $what = 'words of a widget';

    if ($shared === 'the layout, on a page of the other site') {
        wordsPageOn($other, $layout, $language);
    } elseif ($shared === 'the widget, on a layout of the other site') {
        Layout::factory()->site($other)->create(['containers' => ['main' => ['widgets' => [['widget_key' => $banner->key, 'occurrence' => 1]]]]]);
    } else {
        $what = 'words of a section';
        $theirLayout = Layout::factory()->site($other)->create(['containers' => ['main' => ['widgets' => []]]]);
        $theirPage = wordsPageOn($other, $theirLayout, $language);
        DB::table($section->getTable())->where('id', $section->id)->update(['site_id' => $shared === 'a section of the other site' ? $other->id : null]);

        match ($shared) {
            'a section without a site, on a page of the other site' => wordsItem($theirPage, $list, $section),
            'a section without a site, listed by one of the other site' => Section::factory()->site($other)->create(['meta' => ['related' => [$section->id]]]),
            default => null,
        };
    }

    $words = [wordsTitle($banner), wordsTitle($section)];
    $change = static fn (Section|Widget $owner): array => [$owner->translations()->sole()->id => ['was' => ['title' => wordsTitle($owner)], 'now' => ['title' => 'Changed']]];
    $draft = [EditorDraftPart::KEY => ['layout' => $layout->id, 'rows' => [Translation::class => $change($what === 'words of a section' ? $section : $banner)], 'headline' => []]];

    wordsPerson(RoleTemplate::Administrator, $site);
    wordsChange($what, $fixture);
    expect(PageDraft::of($page))->toBeNull();

    // Somebody with both sites put it in the draft: publishing asks again.
    test()->actingAsAdmin();
    SavePageDraftAction::run($page, auth()->user(), $draft, null);
    wordsPerson(RoleTemplate::Administrator, $site);

    expect(static fn () => PutsEditorDraftLive::of($page))->toThrow(AuthorizationException::class)
        ->and([wordsTitle($banner), wordsTitle($section)])->toBe($words);

    // Somebody who works on every site may.
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    test()->actingAsAdmin();
    PutsEditorDraftLive::of($page);
    expect([wordsTitle($banner), wordsTitle($section)])->toContain('Changed');
})->with([
    'the layout, on a page of the other site',
    'the widget, on a layout of the other site',
    'a section of the other site',
    'a section without a site, on a page of the other site',
    'a section without a site, listed by one of the other site',
]);

it('leads a default role from the page form to the visual editor', function (RoleTemplate $role): void {
    // Bug caught: the page form said that the words are in the visual editor and had no button to it.
    ['page' => $page, 'layout' => $layout, 'site' => $site, 'other' => $other] = wordsPage();
    $theirs = wordsPageOn($other, $layout, Language::query()->sole());
    wordsPerson($role, $site);

    expect(VisualEditorPage::offersEditorFor($page))->toBeTrue()
        ->and(VisualEditorPage::offersEditorFor($theirs))->toBeFalse();

    Role::findByName(PersonOnSite::roleName($role))->revokePermissionTo('EditContent:Layout');
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    expect(VisualEditorPage::offersEditorFor($page))->toBeFalse();
})->with(RoleTemplate::cases());

it('holds the page for somebody who changes only its words, and says so when a colleague has it', function (RoleTemplate $role): void {
    // Bug caught: two people typed on one page, and the second learnt of the first only when their words were refused.
    ['page' => $page, 'site' => $site] = wordsPage();
    $person = wordsPerson($role, $site);

    wordsEditor($page)->assertSeeHtml('data-capell-content-lock-heartbeat');
    expect(ContentLock::query()->sole()->user_id)->toBe($person->getKey());

    ContentLock::query()->delete();
    AcquireContentLockAction::run($page, test()->createUser());

    $builder = wordsEditor($page)->assertActionVisible('take-over-content-lock')->instance();
    assert($builder instanceof LayoutBuilder);
    expect($builder->pageLockConfiguration['initialConflict'] ?? null)->toBeTrue()
        ->and(ContentLock::query()->where('user_id', $person->getKey())->exists())->toBeFalse();
})->with(RoleTemplate::cases());

it('does not open a page of another site', function (RoleTemplate $role): void {
    ['layout' => $layout, 'site' => $site, 'other' => $other] = wordsPage();
    $theirs = wordsPageOn($other, $layout, Language::query()->sole());
    wordsPerson($role, $site);

    expect(static fn (): Testable => wordsEditor($theirs)->assertForbidden())->not->toThrow(Throwable::class);
})->with(RoleTemplate::cases());

it('takes nothing but content from somebody who may not arrange layouts, whatever the browser sends', function (): void {
    ['page' => $page, 'banner' => $banner, 'site' => $site] = wordsPage();
    $person = wordsPerson(RoleTemplate::Editor, $site);
    $before = $banner->only(['name', 'key', 'blueprint_id', 'status', 'visible_until']);

    wordsEditor($page)->call('openInspectorWidget', 'main', 0)
        ->set('inspectorWidgetData.meta.color', '')
        ->set('inspectorWidgetData.meta.background_mode', 'color')
        ->set('inspectorWidgetData.name', 'Mine')
        ->set('inspectorWidgetData.status', false)
        ->set('inspectorWidgetData.translations.record-' . $banner->translations()->sole()->id . '.title', 'Open all summer')
        ->call('saveInspector', false, true)->assertOk()->assertHasNoErrors();
    PutsEditorDraftLive::of($page, $person);

    expect(wordsTitle($banner))->toBe('Open all summer')
        ->and($banner->refresh()->only(array_keys($before)))->toEqual($before)
        ->and($banner->meta['color'] ?? null)->toBe('primary')
        ->and($banner->meta)->not->toHaveKey('background_mode');
});

it('keeps the picture that a default role chooses where the picker stores its number', function (RoleTemplate $role): void {
    // Bug caught: with Media Library the editor said "saved" and dropped the picture that was chosen.
    app()->bind(AdminMediaFieldFactory::class, static fn (): AdminMediaFieldFactory => new class implements AdminMediaFieldFactory
    {
        public function make(string $name): TextInput
        {
            return TextInput::make($name . '_id')->dehydrated(static fn (mixed $state): bool => filled($state));
        }
    });
    ['page' => $page, 'banner' => $banner, 'site' => $site] = wordsPage();
    $person = wordsPerson($role, $site);
    $choose = static function (?int $picture) use ($page, $person): void {
        wordsEditor($page)->call('openInspectorWidget', 'main', 0)
            ->set('inspectorWidgetData.meta.image_id', $picture)
            ->call('saveInspector', false, true)->assertOk()->assertHasNoErrors();
        PutsEditorDraftLive::of($page, $person);
    };

    $choose(41);
    expect($banner->refresh()->meta['image_id'] ?? null)->toEqual(41)
        ->and($banner->meta['color'] ?? null)->toBe('primary');

    $choose(null);
    expect($banner->refresh()->meta['image_id'] ?? null)->toBeNull();
})->with([RoleTemplate::Editor, RoleTemplate::Administrator]);

it('does not publish the look or the order that somebody else left in the draft', function (string $class): void {
    ['page' => $page, 'layout' => $layout, 'banner' => $banner, 'site' => $site] = wordsPage();
    $picture = $banner->addMedia(UploadedFile::fake()->image('sky.jpg', 40, 40))->toMediaCollection('background_image', 'public');
    [$id, $column, $now] = match ($class) {
        Widget::class => [$banner->id, 'meta', json_encode([...$banner->meta ?? [], 'color' => 'secondary'])],
        Layout::class => [$layout->id, 'containers', json_encode(['main' => ['widgets' => []]])],
        default => [$picture->id, 'name', 'Clouds'],
    };
    $table = match ($class) {
        Widget::class => (new Widget)->getTable(),
        Layout::class => (new Layout)->getTable(),
        default => (new Media)->getTable(),
    };
    $was = DB::table($table)->where('id', $id)->value($column);
    SavePageDraftAction::run($page, auth()->user(), [EditorDraftPart::KEY => ['layout' => $layout->id, 'rows' => [$class => [$id => ['was' => [$column => $was], 'now' => [$column => $now]]]], 'headline' => []]], null);
    wordsPerson(RoleTemplate::Editor, $site);

    expect(static fn () => PutsEditorDraftLive::of($page))->toThrow(AuthorizationException::class)
        ->and(DB::table($table)->where('id', $id)->value($column))->toBe($was);
})->with([Widget::class, Layout::class, Media::class]);

it('keeps the words closed where an owner took the right to edit content away', function (): void {
    $fixture = wordsPage();
    wordsPerson(RoleTemplate::Editor, $fixture['site']);
    Role::findByName(PersonOnSite::roleName(RoleTemplate::Editor))->revokePermissionTo('EditContent:Layout');
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    wordsChange('words of a widget', $fixture)->assertForbidden();
    expect(PageDraft::of($fixture['page']))->toBeNull();
});

it('saves no widget at once outside the visual editor by the right to edit content', function (): void {
    ['page' => $page, 'banner' => $banner, 'site' => $site] = wordsPage();
    wordsPerson(RoleTemplate::Editor, $site);

    wordsEditor($page, fullScreen: false)->call('saveCanvasWidgetHeading', 'main', 0, $banner->getKey(), 'Open all summer')->assertForbidden();
    expect(wordsTitle($banner))->toBe('Come and see us');
});

it('tells somebody without the button "Change only this one" whom to ask', function (RoleTemplate $role): void {
    // Bug caught: the note told an Editor and an Author to choose something that only people who arrange the page have.
    ['page' => $page, 'layout' => $layout, 'site' => $site] = wordsPage();
    Page::factory()->site($site)->layout($layout)->create();
    wordsPerson($role, $site);
    $button = __('capell-layout-builder::button.make_independent_widget_copy');

    $notes = static function (Testable $editor): string {
        $panel = new RenderedDocument($editor->call('openInspectorWidget', 'main', 0)->html())->elements('//*[@data-layout-builder-surface="inspector-fields-note"]');
        $builder = $editor->call('editInspectorWidgetFullScreen')->instance();
        assert($builder instanceof LayoutBuilder);
        $window = $builder->getMountedAction()?->getModalDescription();

        return ($panel[0] ?? null)?->textContent . ($window instanceof HtmlString ? strip_tags($window->toHtml()) : '');
    };

    expect($notes(wordsEditor($page)))->not->toContain($button)->toContain('ask an administrator');

    test()->actingAsAdmin();
    expect($notes(wordsEditor($page)))->toContain($button)->not->toContain('ask an administrator');
})->with([RoleTemplate::Editor, RoleTemplate::Author]);
