<?php

declare(strict_types=1);

use Capell\ContentSections\Actions\EnsureSectionBlueprintForKeyAction;
use Capell\ContentSections\Models\Section;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Frontend\Data\PublicRenderDataCacheDependencyData;
use Capell\Frontend\Support\Cache\PublicRenderDataCacheDependencyRegistry;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Models\StaleCachedUrl;
use Capell\HtmlCache\Providers\HtmlCacheServiceProvider;
use Capell\HtmlCache\Support\ModelServing\ModelEventRegistrar;
use Capell\HtmlCache\Support\ModelServing\RetrievedModelStore;
use Capell\LayoutBuilder\Actions\BuildPublicLayoutGraphAction;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Exceptions\LiveEditConflictException;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rebaser;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\Support\RecordTree;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\travelTo;

/**
 * @phpstan-type SectionPage array{page: Page, layout: Layout, language: Language, url: string}
 */
beforeEach(function (): void {
    config()->set('capell.publishing-studio.release_windows.enabled', false);
    // The model tracker reads keys of every retrieved model, including partially selected ones.
    Model::preventAccessingMissingAttributes(false);
});

afterEach(function (): void {
    Model::preventAccessingMissingAttributes();
});

/** @param list<Language> $languages */
function sharedSection(array $languages, string $words = 'First words'): Section
{
    return Section::factory()
        ->blueprint(EnsureSectionBlueprintForKeyAction::run('logos'))
        ->withTranslations($languages, ['title' => $words, 'content' => '<p>' . $words . '</p>'])
        ->create(['name' => 'Shared section', 'visible_until' => null]);
}

/** @return array{page: Page, layout: Layout, language: Language, url: string} */
function pageShowingSection(?Section $section, Site $site, Language $language, string $path): array
{
    $widget = Widget::factory()->create(['key' => 'widget-' . $path]);
    $layout = Layout::factory()->site($site)->create(['containers' => ['main' => ['widgets' => [['widget_key' => $widget->key, 'occurrence' => 1]]]]]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($language)->create();

    if ($section instanceof Section) {
        WidgetAsset::factory()->widget($widget)->asset($section)->create(['order' => 1]);
    }

    return ['page' => $page, 'layout' => $layout, 'language' => $language, 'url' => 'https://' . $path . '.example/' . $path];
}

/** @param array{page: Page, layout: Layout, language: Language, url: string} $shown */
function visitorSees(array $shown): string
{
    // Every visit is a new request: the layout loader remembers widgets for one request only.
    app()->forgetScopedInstances();

    return BuildPublicLayoutGraphAction::run($shown['layout']->fresh() ?? $shown['layout'], $shown['page']->fresh() ?? $shown['page'], $shown['language'], includeHtml: true)->containers[0]->widgets[0]->html ?? '';
}

/**
 * Renders the page and records which models it showed, as the Html Cache middleware does when it stores one.
 *
 * @param  array{page: Page, layout: Layout, language: Language, url: string}  $shown
 */
function storePageForVisitors(array $shown): void
{
    // Recorded without a request, so by time: for five seconds after a save, a page that shows the record is not kept.
    travelTo(now()->addSeconds(10));
    resolve(RetrievedModelStore::class)->flushToUrl('');
    visitorSees($shown);
    resolve(RetrievedModelStore::class)->flushToUrl($shown['url']);
}

/** An approved draft of the section that says these words. */
function draftSectionWords(Section $live, string $words): Workspace
{
    $draft = SaveRecordDraftAction::run($live, ['name' => $words], User::factory()->create(), null, static function (Section $draft) use ($words): void {
        $draft->translations()->withoutGlobalScopes()->get()->each(
            static fn (Translation $translation): bool => $translation->update(['title' => $words, 'content' => '<p>' . $words . '</p>']),
        );
    });
    $draft->workspace->update(['status' => WorkspaceStatusEnum::Approved]);

    return Workspace::query()->findOrFail($draft->workspace->id);
}

/** Publishes as a person who read what changed on live and agreed to replace it. */
function publishAfterAgreeing(Workspace $workspace): Version
{
    $rebaser = new Rebaser;

    return resolve(Publisher::class)->publish(
        $workspace,
        User::factory()->create(),
        bypassWindow: true,
        replaceLiveState: $rebaser->liveState($rebaser->analyse($workspace)),
    );
}

function liveSection(Section $section): Section
{
    return Section::query()->withoutGlobalScopes()->where('uuid', $section->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->firstOrFail();
}

function publishSectionWords(Section $live, string $words): Section
{
    resolve(Publisher::class)->publish(draftSectionWords($live, $words), bypassWindow: true);

    return liveSection($live);
}

/**
 * The copies of a section, by name, that Core's page cache was told about while this ran, with all their words.
 *
 * @return list<string>
 */
function copiesCoreWasToldAbout(Closure $change): array
{
    $registry = resolve(PublicRenderDataCacheDependencyRegistry::class);
    $copies = Section::query()->withoutGlobalScopes()->orderBy('id')->get()->mapWithKeys(static fn (Section $section): array => [
        $section->name => [$section, ...Translation::query()->withoutGlobalScopes()->whereMorphedTo('translatable', $section)->get()->all()],
    ]);
    $copies->flatten()->each(static fn (Model $row) => $registry->register(PublicRenderDataCacheDependencyData::forModel($row), 'page-showing-it'));

    $change();

    // Core drops what it noted about a record once it has cleared the pages built from it.
    return array_values($copies->filter(
        static fn (array $rows): bool => count($rows) > 1 && array_filter($rows, static fn (Model $row): bool => $registry->rulesFor($row) !== []) === [],
    )->keys()->all());
}

it('keeps a section on every page that shows it, with the newest words, however often it is published', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->create(['language_id' => $language->id]);
    $section = sharedSection([$language]);
    $pages = [
        pageShowingSection($section, $site, $language, 'one'),
        pageShowingSection($section, $site, $language, 'two'),
    ];

    foreach ($pages as $page) {
        expect(visitorSees($page))->toContain('First words');
    }

    foreach (['Second words', 'Third words', 'Fourth words'] as $words) {
        $section = publishSectionWords($section, $words);

        foreach ($pages as $page) {
            expect(visitorSees($page))->toContain($words);
        }
    }

    expect(WidgetAsset::query()->where('asset_type', $section->getMorphClass())->pluck('asset_id')->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)->unique()->all())->toBe([$section->id]);
});

it('keeps a section on its pages with the right words through a whole life of publishing', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->create(['language_id' => $language->id]);
    $section = sharedSection([$language]);
    $pages = [
        pageShowingSection($section, $site, $language, 'one'),
        pageShowingSection($section, $site, $language, 'two'),
    ];
    $everyPageShows = static function (string $words) use ($pages): void {
        foreach ($pages as $page) {
            expect(visitorSees($page))->toContain($words);
        }
    };

    $second = resolve(Publisher::class)->publish(draftSectionWords($section, 'Second words'), User::factory()->create(), bypassWindow: true);
    $everyPageShows('Second words');

    $thirdDraft = draftSectionWords(liveSection($section), 'Third words');

    $otherDraft = SaveRecordDraftAction::run(Page::factory()->site($site)->withTranslations($language)->create(), ['name' => 'Unrelated'], User::factory()->create());
    $otherDraft->workspace->update(['status' => WorkspaceStatusEnum::Approved]);

    resolve(Publisher::class)->publish(Workspace::query()->findOrFail($otherDraft->workspace->id), bypassWindow: true, bypassChecks: true);
    $everyPageShows('Second words');

    $third = resolve(Publisher::class)->publish($thirdDraft, User::factory()->create(), bypassWindow: true);
    $everyPageShows('Third words');

    new Rollback()->rollbackTo($second->refresh());
    $everyPageShows('Second words');

    new Rollback()->rollbackTo($third->refresh());
    $everyPageShows('Third words');

    publishSectionWords(liveSection($section), 'Fourth words');
    $everyPageShows('Fourth words');
});

it('waits for its turn in the tree before it touches a section, for a draft, a release and a roll back', function (): void {
    // Bug caught: a draft held the live section and then waited for its turn, while whoever had the turn waited for that section.
    $section = sharedSection([Language::factory()->create()]);
    /** @var ArrayObject<int, string> $statements */
    $statements = new ArrayObject;
    DB::listen(static function (QueryExecuted $query) use ($statements): void {
        $statements->append($query->sql);
    });
    $turnCameFirst = static function () use ($statements): bool {
        $turn = array_find_key($statements->getArrayCopy(), static fn (string $sql): bool => str_contains($sql, 'site_domain_claim_locks'));
        $write = array_find_key($statements->getArrayCopy(), static fn (string $sql): bool => preg_match('/^(insert into|update) ["`]sections["`]/i', $sql) === 1);

        return $turn !== null && $write !== null && $turn < $write;
    };

    $statements->exchangeArray([]);
    RecordTree::waitForTurn(Section::class);
    expect(implode(' ', $statements->getArrayCopy()))->toContain('site_domain_claim_locks');

    $draft = draftSectionWords($section, 'Second words');
    $statements->exchangeArray([]);
    $second = resolve(Publisher::class)->publish($draft, bypassWindow: true);
    expect($turnCameFirst())->toBeTrue();

    publishSectionWords(liveSection($section), 'Third words');
    $statements->exchangeArray([]);
    new Rollback()->rollbackTo($second->refresh());
    expect($turnCameFirst())->toBeTrue();
});

it('leaves a section where it was moved to while its draft waited', function (): void {
    // Bug caught: the draft was made from the section as it was read before the wait, and publishing it moved the section back.
    $language = Language::factory()->create();
    [$section, $before, $after] = [sharedSection([$language]), sharedSection([$language]), sharedSection([$language])];
    $section->setParentId($before->id)->save();
    $opened = liveSection($section);
    DB::table('sections')->where('id', $section->id)->update(['parent_id' => $after->id]);

    publishSectionWords($opened, 'Second words');

    expect(liveSection($section)->parent_id)->toBe($after->id);
});

it('keeps a section on its pages when a release is rolled back', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->create(['language_id' => $language->id]);
    $section = sharedSection([$language]);
    $showing = pageShowingSection($section, $site, $language, 'rolled-back');
    $second = resolve(Publisher::class)->publish(draftSectionWords($section, 'Second words'), bypassWindow: true);
    publishSectionWords(liveSection($section), 'Third words');

    new Rollback()->rollbackTo($second->refresh());

    expect(visitorSees($showing))->toContain('Second words');
});

it('puts a section back on its pages when the live one was deleted and the person publishes the draft anyway', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->create(['language_id' => $language->id]);
    $section = sharedSection([$language]);
    $showing = pageShowingSection($section, $site, $language, 'deleted');
    $draft = draftSectionWords($section, 'Second words');
    $section->delete();

    expect(visitorSees($showing))->not->toContain('First words')
        ->and(fn (): mixed => resolve(Publisher::class)->publish($draft, bypassWindow: true))->toThrow(LiveEditConflictException::class);

    publishAfterAgreeing($draft);

    expect(visitorSees($showing))->toContain('Second words');
});

it('brings back a section an earlier publish lost, once in each place, and leaves other sections alone', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->create(['language_id' => $language->id]);
    $section = sharedSection([$language]);
    $other = sharedSection([$language], 'Other section');
    $lost = pageShowingSection($section, $site, $language, 'lost');
    $addedAgain = pageShowingSection($section, $site, $language, 'added-again');
    $elsewhere = pageShowingSection($other, $site, $language, 'elsewhere');
    $other->delete();
    $live = publishSectionWords($section, 'Second words');

    // What the fault left behind: both pages still point at the first copy, and someone added the section to one of them again.
    WidgetAsset::query()->where('asset_type', $section->getMorphClass())->where('asset_id', (string) $live->id)->update(['asset_id' => $section->id]);
    WidgetAsset::factory()->widget(Widget::query()->where('key', 'widget-added-again')->sole())->asset($live)->create(['order' => 2]);

    expect(visitorSees($lost))->not->toContain('Second words')
        ->and(substr_count(visitorSees($addedAgain), '<p>Second words</p>'))->toBe(1);

    publishSectionWords($live, 'Third words');

    expect(visitorSees($lost))->toContain('Third words')
        ->and(substr_count(visitorSees($addedAgain), '<p>Third words</p>'))->toBe(1)
        ->and(visitorSees($elsewhere))->not->toContain('Other section');
});

it("tells Core's page cache about the copy of a section that went and the one that came, with their words", function (): void {
    $language = Language::factory()->create();
    $section = sharedSection([$language]);
    sharedSection([$language], 'Other words')->update(['name' => 'Other section']);
    $release = static fn (Workspace $workspace): Version => resolve(Publisher::class)->publish($workspace, bypassWindow: true);
    $second = $release(draftSectionWords($section, 'Second words'));
    $draft = draftSectionWords(liveSection($section), 'Third words');

    expect(copiesCoreWasToldAbout(static fn (): Version => $release($draft)))->toBe(['Second words', 'Third words']);

    $third = Version::query()->where('is_live', true)->sole();

    expect(copiesCoreWasToldAbout(static fn (): Version => new Rollback()->rollbackTo($second->refresh())))->toBe(['Second words', 'Third words'])
        ->and(copiesCoreWasToldAbout(static fn (): Version => new Rollback()->rollbackTo($third->refresh())))->toBe(['Second words', 'Third words']);
});

it("tells Core's page cache about words of a section that were published on their own and are gone", function (): void {
    $section = sharedSection([Language::factory()->create()]);
    $words = Translation::query()->withoutGlobalScopes()->whereMorphedTo('translatable', $section)->sole();
    $registry = resolve(PublicRenderDataCacheDependencyRegistry::class);
    $registry->register(PublicRenderDataCacheDependencyData::forModel($words), 'page-showing-it');

    $workspace = Workspace::factory()->approved()->create();
    (new CopyOnWriteAction)->cloneForEdit($words->fill(['title' => 'Second words']), $workspace);

    resolve(Publisher::class)->publish($workspace, bypassWindow: true, bypassChecks: true);

    expect($words->fresh())->toBeNull()
        ->and($registry->rulesFor($words))->toBe([]);
});

describe('stored pages', function (): void {
    beforeEach(function (): void {
        config()->set('capell-html-cache.model_event_registration_mode', 'sync');
        resolve(ModelEventRegistrar::class)->registerModels();
    });

    it('clears exactly the stored pages that show a published section, in every site and language', function (): void {
        $english = Language::factory()->create();
        $german = Language::factory()->create();
        $firstSite = Site::factory()->create(['language_id' => $english->id]);
        $secondSite = Site::factory()->create(['language_id' => $german->id]);
        $section = sharedSection([$english, $german]);
        $showing = [
            pageShowingSection($section, $firstSite, $english, 'english'),
            pageShowingSection($section, $firstSite, $german, 'german'),
            pageShowingSection($section, $secondSite, $german, 'second-site'),
        ];
        $untouched = pageShowingSection(sharedSection([$english], 'Other section'), $firstSite, $english, 'other');

        foreach ([1 => 'Second words', 2 => 'Third words'] as $words) {
            foreach ([...$showing, $untouched] as $page) {
                storePageForVisitors($page);
            }

            $section = publishSectionWords($section, $words);

            expect(CachedModelUrl::query()->whereIn('url', array_column($showing, 'url'))->pluck('url')->unique()->all())->toBe([])
                ->and(CachedModelUrl::query()->where('url', $untouched['url'])->exists())->toBeTrue();
        }
    });

    it('marks the stored pages stale instead when HTML Cache refreshes on a schedule', function (): void {
        config()->set('capell-html-cache.invalidation.mode', 'scheduled');
        $language = Language::factory()->create();
        $site = Site::factory()->create(['language_id' => $language->id]);
        $section = sharedSection([$language]);
        $showing = pageShowingSection($section, $site, $language, 'scheduled');
        $untouched = pageShowingSection(null, $site, $language, 'empty');
        storePageForVisitors($showing);
        storePageForVisitors($untouched);

        publishSectionWords($section, 'Second words');

        expect(StaleCachedUrl::query()->pluck('url')->unique()->values()->all())->toBe([$showing['url']])
            ->and(CachedModelUrl::query()->where('url', $showing['url'])->exists())->toBeTrue();
    });

    it('leaves stored pages alone when a publish is only rehearsed', function (): void {
        $language = Language::factory()->create();
        $site = Site::factory()->create(['language_id' => $language->id]);
        $section = sharedSection([$language]);
        $showing = pageShowingSection($section, $site, $language, 'rehearsed');
        storePageForVisitors($showing);

        $draft = SaveRecordDraftAction::run($section, ['name' => 'Rehearsed'], User::factory()->create());
        $draft->workspace->update(['status' => WorkspaceStatusEnum::Approved]);

        expect(resolve(Publisher::class)->dryRun(Workspace::query()->findOrFail($draft->workspace->id), bypassWindow: true)->wouldPublish)->toBeTrue()
            ->and(CachedModelUrl::query()->where('url', $showing['url'])->exists())->toBeTrue();
    });

    it('clears the stored pages a lost section comes back to', function (): void {
        $language = Language::factory()->create();
        $site = Site::factory()->create(['language_id' => $language->id]);
        $section = sharedSection([$language]);
        $showing = pageShowingSection($section, $site, $language, 'returning');
        $untouched = pageShowingSection(sharedSection([$language], 'Other section'), $site, $language, 'other');
        $draft = draftSectionWords($section, 'Second words');
        $section->delete();
        storePageForVisitors($showing);
        storePageForVisitors($untouched);

        expect(CachedModelUrl::query()->where('url', $showing['url'])->exists())->toBeTrue();

        publishAfterAgreeing($draft);

        expect(CachedModelUrl::query()->where('url', $showing['url'])->exists())->toBeFalse()
            ->and(CachedModelUrl::query()->where('url', $untouched['url'])->exists())->toBeTrue();
    });

    it('publishes a section when HTML Cache is not installed', function (): void {
        $language = Language::factory()->create();
        $site = Site::factory()->create(['language_id' => $language->id]);
        $section = sharedSection([$language]);
        $showing = pageShowingSection($section, $site, $language, 'no-cache');
        CapellCore::forcePackageInstalled(HtmlCacheServiceProvider::$packageName, false);

        publishSectionWords($section, 'Second words');

        expect(visitorSees($showing))->toContain('Second words');
    });
});
