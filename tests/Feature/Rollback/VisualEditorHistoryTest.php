<?php

declare(strict_types=1);

use Capell\Admin\Filament\RelationManagers\EventSourcedHistoryRelationManager;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Enums\LayoutEnum;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\Actions\BuildRollbackPreviewAction;
use Capell\Core\EventSourcing\Rollback\RollbackIssueData;
use Capell\Core\EventSourcing\Rollback\RollbackPreviewData;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Creator\LayoutCreator;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\CapellLayoutManager;
use Capell\LayoutBuilder\Support\Creator\WidgetCreator;
use Capell\LayoutBuilder\Support\Rollback\LayoutContentChanges;
use Capell\LayoutBuilder\Support\Rollback\LayoutContentPageStateContributor;
use Capell\LayoutBuilder\Tests\Support\PutsEditorDraftLive;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\get;

uses(CreatesAdminUser::class, TestingFrontend::class);

beforeEach(function (): void {
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
    Storage::fake('public');
    test()->actingAsAdmin();
});

afterEach(fn () => CapellLayoutManager::clearContainerWidgets());

/**
 * A published page with a layout of its own: a picture with words on it, and the page's text below.
 *
 * @return array{page: Page, layout: Layout, banner: Widget, reviews: Widget}
 */
function editorHistoryFixture(): array
{
    $language = Language::factory()->english()->create();
    $site = Site::factory()->language($language)->withTranslations([$language], siteDomainData: ['domain' => 'localhost', 'path' => null])->create();
    $widgets = resolve(WidgetCreator::class);
    $widgets->pageContentWidget();

    $banner = $widgets->defaultWidget();
    $reviews = $widgets->apCtaSectionWidget();
    $banner->update(['name' => 'Welcome']);
    $reviews->update(['name' => 'Customer reviews']);

    foreach (['Come and see us' => $banner, 'What people say' => $reviews] as $title => $widget) {
        $widget->translations()->delete();
        Translation::factory()->translatable($widget)->language($language)->create(['title' => $title, 'content' => '<p>Every day from nine.</p>', 'meta' => []]);
    }

    $banner->addMedia(UploadedFile::fake()->image('harbour.jpg', 40, 40))->toMediaCollection('image', 'public');
    $layout = resolve(LayoutCreator::class)->create(LayoutEnum::Default);
    $layout->forceFill(['name' => 'Home', 'site_id' => $site->getKey(), 'default' => false, 'containers' => [
        'main' => ['widgets' => [
            ['widget_key' => $banner->key, 'occurrence' => 1],
            ['widget_key' => 'page-content', 'occurrence' => 1],
        ]],
    ]])->save();

    return ['page' => editorHistoryPage($layout, $language, 'First page', 'first'), 'layout' => $layout->refresh(), 'banner' => $banner->refresh(), 'reviews' => $reviews->refresh()];
}

function editorHistoryPage(Layout $layout, Language $language, string $title, string $slug): Page
{
    return Page::factory()->site(Site::query()->findOrFail($layout->site_id))->layout($layout)->withTranslations(
        [$language],
        data: ['title' => $title, 'content' => '<p>Words of ' . $title . '</p>'],
        slug: $slug,
    )->create(['visible_from' => now()->subDay(), 'visible_until' => null]);
}

function editorHistoryEditor(Page $page): Testable
{
    return Livewire::test(LayoutBuilder::class, [
        'siteId' => $page->site_id,
        'layoutId' => $page->refresh()->layout_id,
        'pageId' => $page->getKey(),
        'pageClass' => Page::class,
        'fullScreen' => true,
    ]);
}

/** What a visitor gets, without the parts that differ between any two requests. */
function editorHistoryPublicPage(Page $page): string
{
    app()->forgetScopedInstances();
    Facade::clearResolvedInstances();
    CapellLayoutManager::clearContainerWidgets();
    $url = PageUrl::query()->where('pageable_id', $page->getKey())->where('pageable_type', $page->getMorphClass())->firstOrFail();
    $html = (string) get($url->fullUrl() . '?without_html_cache=1')->assertOk()->getContent();
    preg_match('/<body\b.*<\/body>/s', $html, $body);

    return (string) preg_replace(['/\bnonce="[^"]*"/', '/name="_token" value="[^"]*"/', '/<script\b.*?<\/script>/s'], '', $body[0] ?? '');
}

/** @return list<string> the widgets of a layout as it is stored, in order */
function editorHistorySections(Layout $layout): array
{
    $containers = $layout->refresh()->getRawOriginal('containers');

    return LayoutContentPageStateContributor::widgetKeysIn(is_string($containers) ? $containers : null);
}

function editorHistoryHeadline(Widget|Page $record): ?string
{
    $title = $record->translations()->sole()->getAttribute('title');

    return is_string($title) ? $title : null;
}

/** @return list<string> what the window says before a restore */
function editorHistoryWarnings(RollbackPreviewData $preview): array
{
    return array_values(array_map(static fn (RollbackIssueData $issue): string => $issue->message, $preview->warnings()));
}

/** @return list<string|null> what History says about each version, oldest first */
function editorHistoryLabels(Page $page): array
{
    return array_values(PageRevision::query()->where('page_uuid', $page->uuid)->orderBy('version')->get()->map(static fn (PageRevision $revision): ?string => $revision->label)->all());
}

function editorHistoryVersion(Page $page): PageRevision
{
    return PageRevision::query()->where('page_uuid', $page->uuid)->orderByDesc('version')->firstOrFail();
}

it('undoes what was changed in the visual editor, and puts it back', function (Closure $change, string $label): void {
    // Bug caught: History had no entry for the change, and the page could not be put back as it was.
    $fixture = editorHistoryFixture();
    ['page' => $page] = $fixture;
    $page->refresh()->load(['translations', 'pageUrls'])->save();
    $before = editorHistoryVersion($page);
    $seenBefore = editorHistoryPublicPage($page);

    $change($fixture);
    PutsEditorDraftLive::of($page);

    $after = editorHistoryVersion($page);
    $seenAfter = editorHistoryPublicPage($page);

    expect($after->label)->toBe($label)
        ->and($after->source)->toBe('publish')
        ->and($after->version)->toBe($before->version + 1)
        ->and($seenAfter)->not->toBe($seenBefore);

    ApplyRollbackAction::run($page->refresh(), $before->version);
    expect(editorHistoryPublicPage($page))->toBe($seenBefore);

    ApplyRollbackAction::run($page->refresh(), $after->version);
    expect(editorHistoryPublicPage($page))->toBe($seenAfter)
        // Everything there was is still an entry, and nothing had to be kept twice.
        ->and(editorHistoryVersion($page)->version)->toBe($after->version + 2);
})->with([
    'headline' => [
        function (array $fixture): void {
            editorHistoryEditor($fixture['page'])->call('saveCanvasWidgetHeading', 'main', 0, $fixture['banner']->getKey(), 'Open all summer')->assertReturned(true);
        },
        'Headline changed',
    ],
    'section' => [
        function (array $fixture): void {
            editorHistoryEditor($fixture['page'])->call('addWidgetsToContainer', 'main', [$fixture['reviews']->getKey()])->call('saveLayout')->assertHasNoErrors();
        },
        'Customer reviews added',
    ],
    'photo' => [
        function (array $fixture): void {
            $editor = editorHistoryEditor($fixture['page'])->call('openInspectorWidget', 'main', 0);
            // As the browser does it: the old picture is taken out of the field, and the new one gets a key of its own.
            $editor->set('inspectorWidgetData.image', [])
                ->set('inspectorWidgetData.image.' . Str::uuid(), UploadedFile::fake()->image('beach.jpg', 60, 60))
                ->call('saveInspector', false, true)
                ->assertHasNoErrors();
        },
        'Photo replaced',
    ],
]);

it('names the pages that share a layout, and does not restore it from one of them', function (): void {
    // Bug caught: going back on one page changed what the others show.
    ['page' => $page, 'layout' => $layout, 'banner' => $banner] = editorHistoryFixture();
    $other = editorHistoryPage($layout, Language::query()->sole(), 'Second page', 'second');
    $page->refresh()->load(['translations', 'pageUrls'])->save();
    $before = editorHistoryVersion($page);

    editorHistoryEditor($page)->call('saveCanvasWidgetHeading', 'main', 0, $banner->getKey(), 'Open all summer')->assertReturned(true);
    PutsEditorDraftLive::of($page);

    $shared = editorHistoryVersion($page);
    $seen = editorHistoryPublicPage($other);
    expect($shared->label)->toBe('Headline changed. Shared by 2 pages. Restoring from here is not possible yet.')
        ->and($seen)->toContain('Open all summer');

    // The page's own words still go back, and the window says what stays.
    $page->refresh()->translations()->sole()->update(['title' => 'Later words']);
    $page->load(['translations', 'pageUrls'])->save();
    test()->actingAsAdmin();
    $preview = BuildRollbackPreviewAction::run($page->refresh(), $before->version);

    expect(BuildRollbackPreviewAction::run($page, $shared->version)->isBlocked())->toBeTrue()
        ->and($preview->isBlocked())->toBeFalse()
        ->and(editorHistoryWarnings($preview))->toContain('2 pages use this layout, so its sections stay as they are now.');
    Livewire::test(EventSourcedHistoryRelationManager::class, ['ownerRecord' => $page, 'pageClass' => EditPage::class])
        ->assertActionVisible(TestAction::make('rollback')->table($before))
        ->assertActionHidden(TestAction::make('rollback')->table($shared));

    ApplyRollbackAction::run($page, $before->version);

    expect(editorHistoryPublicPage($other))->toBe($seen)
        ->and(editorHistoryHeadline($page->refresh()))->toBe('First page')
        ->and(editorHistoryHeadline($banner))->toBe('Open all summer');
});

it('leaves a section alone that another layout shows too', function (): void {
    ['page' => $page, 'layout' => $layout, 'banner' => $banner, 'reviews' => $reviews] = editorHistoryFixture();
    $page->refresh()->load(['translations', 'pageUrls'])->save();
    $before = editorHistoryVersion($page);
    editorHistoryEditor($page)->call('addWidgetsToContainer', 'main', [$reviews->getKey()])->call('saveLayout')->assertHasNoErrors();
    PutsEditorDraftLive::of($page);
    $added = editorHistoryVersion($page);
    $copy = $layout->refresh()->replicate()->forceFill(['key' => 'landing', 'containers' => ['main' => ['widgets' => [['widget_key' => $banner->key, 'occurrence' => 1]]]]]);
    $copy->save();
    editorHistoryEditor($page)->call('saveCanvasWidgetHeading', 'main', 0, $banner->getKey(), 'Open all summer')->assertReturned(true);
    PutsEditorDraftLive::of($page);

    expect(editorHistoryVersion($page)->label)->toBe('Headline changed. Another layout uses it too. Restoring from here is not possible yet.')
        ->and($added->label)->toBe('Customer reviews added');

    ApplyRollbackAction::run($page->refresh(), $before->version);

    expect(editorHistoryHeadline($banner))->toBe('Open all summer')
        ->and(editorHistorySections($layout))->toBe([$banner->key, 'page-content'])
        ->and(editorHistorySections($copy))->toBe([$banner->key]);
});

it('restores a version from before the sections were kept as it did, and leaves the layout alone', function (): void {
    ['page' => $page, 'layout' => $layout, 'banner' => $banner, 'reviews' => $reviews] = editorHistoryFixture();
    $page->refresh()->load(['translations', 'pageUrls'])->save();
    $old = editorHistoryVersion($page);

    foreach (StoredEvent::query()->toBase()->get(['id', 'event_properties']) as $event) {
        $properties = (array) json_decode((string) $event->event_properties, true);
        Arr::forget($properties, 'state.layoutContent');
        DB::table((new StoredEvent)->getTable())->where('id', $event->id)->update(['event_properties' => json_encode($properties)]);
    }

    expect(StoredEvent::query()->toBase()->where('event_properties', 'like', '%layoutContent%')->exists())->toBeFalse();
    $page->translations()->sole()->update(['title' => 'Later words']);
    // The first change after the update: what was there before it is kept first.
    editorHistoryEditor($page)
        ->call('addWidgetsToContainer', 'main', [$reviews->getKey()])->call('saveLayout')->assertHasNoErrors();
    PutsEditorDraftLive::of($page);
    editorHistoryEditor($page)->call('saveCanvasWidgetHeading', 'main', 0, $banner->getKey(), 'Open all summer')->assertReturned(true);
    PutsEditorDraftLive::of($page);
    $containers = $layout->refresh()->getRawOriginal('containers');

    expect(editorHistoryLabels($page))->toBe([null, null, 'Customer reviews added', 'Headline changed']);

    $preview = ApplyRollbackAction::run($page->refresh(), $old->version);

    expect(editorHistoryHeadline($page->refresh()))->toBe('First page')
        ->and($preview->warnings())->toBe([])
        ->and($layout->refresh()->getRawOriginal('containers'))->toBe($containers)
        ->and(editorHistoryHeadline($banner))->toBe('Open all summer');
});

it('keeps the file of a replaced photo while a version shows it', function (): void {
    // Bug caught: the nightly purge deleted the file after a month, and the restored version had an empty frame.
    ['page' => $page, 'banner' => $banner] = editorHistoryFixture();
    $page->refresh()->load(['translations', 'pageUrls'])->save();
    $version = editorHistoryVersion($page);
    $first = Media::query()->where('model_type', $banner->getMorphClass())->sole();
    $banner->addMedia(UploadedFile::fake()->image('beach.jpg', 60, 60))->toMediaCollection('image', 'public');
    $never = $banner->addMedia(UploadedFile::fake()->image('never.jpg', 60, 60))->toMediaCollection('image', 'public');
    $never->delete();
    $this->travel(40)->days();

    test()->artisan('capell:purge-soft-deleted-media')->assertSuccessful();

    expect(Media::withTrashed()->where('model_type', $banner->getMorphClass())->pluck('id')->all())->toBe([$first->id]);

    ApplyRollbackAction::run($page->refresh(), $version->version);
    expect($banner->refresh()->getMedia('image')->pluck('id')->all())->toBe([$first->id])
        ->and(Storage::disk('public')->exists($first->getPathRelativeToRoot()))->toBeTrue();
});

// Outcome: whoever goes back to an earlier version is told which photo could not come back.
it("keeps today's photo when the earlier one was deleted for good, and says so", function (): void {
    ['page' => $page, 'banner' => $banner] = editorHistoryFixture();
    $page->refresh()->load(['translations', 'pageUrls'])->save();
    $version = editorHistoryVersion($page);
    $now = $banner->addMedia(UploadedFile::fake()->image('beach.jpg', 60, 60))->toMediaCollection('image', 'public');
    Media::onlyTrashed()->sole()->forceDelete();

    $preview = ApplyRollbackAction::run($page->refresh(), $version->version);

    expect($banner->refresh()->getMedia('image')->pluck('id')->all())->toBe([$now->id])
        ->and(editorHistoryWarnings($preview))->toBe(['The earlier picture of Welcome was deleted, so the picture stays as it is now.']);
});

it('says that a section is in the bin, where it can be restored, before a version without it comes back', function (): void {
    ['page' => $page, 'layout' => $layout, 'banner' => $banner] = editorHistoryFixture();
    $page->refresh()->load(['translations', 'pageUrls'])->save();
    $before = editorHistoryVersion($page);
    $layout->update(['containers' => ['main' => ['widgets' => [['widget_key' => 'page-content', 'occurrence' => 1]]]]]);
    PutsEditorDraftLive::of($page);
    $banner->delete();

    $inBin = implode(' ', editorHistoryWarnings(BuildRollbackPreviewAction::run($page->refresh(), $before->version)));
    $banner->forceDelete();
    $gone = implode(' ', editorHistoryWarnings(BuildRollbackPreviewAction::run($page->refresh(), $before->version)));

    expect($inBin)->toContain('Welcome')->toContain('bin')
        ->and($gone)->not->toContain('bin');
});

it('gives back the words of a language that was taken off a section, and takes off one that was added', function (): void {
    ['page' => $page, 'banner' => $banner] = editorHistoryFixture();
    $page->refresh()->load(['translations', 'pageUrls'])->save();
    $before = editorHistoryVersion($page);
    $banner->translations()->sole()->delete();
    Translation::factory()->translatable($banner)->language(Language::factory()->french()->create())->create(['title' => 'Bienvenue']);
    $page->refresh()->load(['translations', 'pageUrls'])->save();
    $after = editorHistoryVersion($page);

    ApplyRollbackAction::run($page->refresh(), $before->version);
    expect(editorHistoryHeadline($banner))->toBe('Come and see us');

    ApplyRollbackAction::run($page->refresh(), $after->version);
    expect(editorHistoryHeadline($banner))->toBe('Bienvenue');
});

it('asks for no section name when the sections of two versions are the same', function (): void {
    // Bug caught: History asked for the name of every section of every version it listed, changed or not.
    ['page' => $page] = editorHistoryFixture();
    $sections = resolve(LayoutContentPageStateContributor::class)->capture($page->refresh());
    $reader = resolve(LayoutContentChanges::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $read = $reader->changes($sections, $sections);
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();
    $table = (new Widget)->getTable();

    expect(Arr::get($sections, 'widgets'))->not->toBe([])
        ->and($read->changes)->toBe([])
        ->and($read->technical)->toBe([])
        ->and(array_values(array_filter($queries, static fn (mixed $sql): bool => is_string($sql) && str_contains($sql, $table))))->toBe([]);
});
