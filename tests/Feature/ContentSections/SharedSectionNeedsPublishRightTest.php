<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\ContentSections\Actions\BuildSectionRevisionSnapshotAction;
use Capell\ContentSections\Actions\RestoreSectionRevisionAction;
use Capell\ContentSections\Filament\Resources\Sections\Pages\EditSection;
use Capell\ContentSections\Filament\Resources\Sections\Pages\ListSections;
use Capell\ContentSections\Filament\Resources\Sections\RelationManagers\SectionAssetsRelationManager;
use Capell\ContentSections\Filament\Resources\Sections\Widgets\SectionAlertsWidget;
use Capell\ContentSections\Models\Section;
use Capell\ContentSections\Support\SectionReview;
use Capell\ContentSections\Support\SectionRevisions;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\LayoutBuilder\Exceptions\LayoutNeedsPublishRightException;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderItemForm as ItemForm;
use Capell\LayoutBuilder\Tests\Fixtures\PersonOnSite;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

/*
 * A section is stored once and drawn on every page that shows it, so its own screen asks for the right to publish those
 * pages, as the builder does. The people here have the right to update sections, which is not that right.
 */

const CHANGES_SECTIONS = [['view_any', 'Section'], ['view', 'Section'], ['create', 'Section'], ['update', 'Section'], ['replicate', 'Section'], ['delete', 'Section'], ['delete_any', 'Section'], ['restore', 'Section'], ['force_delete', 'Section']];

const SECTION_SENTENCE = 'Published pages show this section, so only someone who can publish them can change it.';

beforeEach(function (): void {
    ItemForm::useSitePermissions();
    Permission::findOrCreate(CapellPermission::PublishPage->name());
});

afterEach(fn () => ItemForm::forgetSitePermissions());

/** @return array{site: Site, section: Section, page: Page} */
function sectionOnPage(bool $isLive = true): array
{
    $site = Site::factory()->language(Language::factory()->english()->create())->create();
    $section = ItemForm::section($site, ['name' => 'Opening hours', 'visible_from' => now()->subDay(), 'visible_until' => null]);
    AssetAttachment::factory()->related($section)->create();

    // The screen takes words only in the languages of the section's site.
    foreach ($section->translations()->pluck('language_id') as $languageId) {
        SiteDomain::factory()->create(['site_id' => $site->getKey(), 'language_id' => $languageId]);
    }

    return ['site' => $site, 'section' => $section->refresh(), 'page' => showOnPage($site, $section, $isLive)];
}

function showOnPage(Site $site, Section $section, bool $isLive = true): Page
{
    $page = ItemForm::pageShowing($site, $section, 'widget-' . $section->id);
    $page->forceFill(['visible_from' => $isLive ? now()->subDay() : PublishSentinel::draftValue(), 'visible_until' => null])->saveQuietly();

    return $page;
}

function signInToSections(Site $site, RoleTemplate $template): User
{
    return PersonOnSite::signIn(test()->createUser(), $site, $template, CHANGES_SECTIONS);
}

function sectionScreen(Section $section): Testable
{
    return Livewire::test(EditSection::class, ['record' => $section->getRouteKey()]);
}

function typeTitle(Testable $screen, string $title): Testable
{
    // The form also offers the site's other languages, which have no words yet.
    $key = array_find_key((array) $screen->get('data.translations'), static fn (mixed $words): bool => data_get($words, 'title') !== null);
    throw_if($key === null, RuntimeException::class, 'The screen holds no words.');

    return $screen->set('data.translations.' . $key . '.title', $title);
}

/** @return array<string, mixed> */
function whatVisitorsGetOf(Section $section): array
{
    $stored = Section::query()->withoutGlobalScopes()->whereKey($section->id)->first();

    return [
        'is there' => $stored instanceof Section && ! $stored->trashed(),
        'state' => $stored?->publishVisibilityState(),
        'name' => $stored?->name,
        'meta' => $stored?->meta,
        'words' => array_map(static fn (array $words): array => [$words['title'], $words['content'], $words['deleted_at']], ItemForm::storedWords($section)),
        'attached' => AssetAttachment::query()->where('related_type', $section->getMorphClass())->where('related_id', (string) $section->id)->pluck('asset_id')->all(),
    ];
}

/** Runs a change the way the browser would and lets a refusal pass: what is stored afterwards is what counts. */
function tryOnSection(Closure $change): void
{
    try {
        $change();
    } catch (Throwable $throwable) {
        // A refusal that is not one of these is a fault in the test.
        expect($throwable::class . ' ' . $throwable->getMessage())->toMatch('/Authorization|Forbidden|403|ExpectationFailed|not visible|mountedActions|hidden|publish/i');
    }
}

dataset('ways to change a section on its own screen', [
    'saving the form' => [static fn (Section $section): Testable => typeTitle(sectionScreen($section), 'Changed')->set('data.name', 'Changed')->call('save')],
    'taking it off the site' => [static fn (Section $section): Testable => sectionScreen($section)->callAction('unpublish')],
    'deleting it' => [static fn (Section $section): Testable => sectionScreen($section)->callAction('delete')],
    'deleting it in the list' => [static fn (Section $section): Testable => Livewire::test(ListSections::class)->callTableAction('delete', $section)],
    'deleting it with others in the list' => [static fn (Section $section): Testable => Livewire::test(ListSections::class)->callTableBulkAction('delete', [$section->id])],
    'its publish panel' => [static fn (Section $section): Testable => Livewire::test(PublishStatusPanel::class, ['recordClass' => Section::class, 'recordId' => $section->id])->callAction('unpublish')],
    'removing what is attached to it' => [static fn (Section $section): Testable => Livewire::test(SectionAssetsRelationManager::class, ['ownerRecord' => $section, 'pageClass' => EditSection::class])
        ->selectTableRecords($section->assets()->pluck('id')->all())->callAction(TestAction::make('delete')->table()->bulk())],
]);

it('does not let somebody who may not publish change a section a published page shows', function (Closure $change, bool $drafts): void {
    PublishingStudioSettings::fake(['workspaces_enabled' => $drafts, 'approvals' => null]);
    ['site' => $site, 'section' => $section] = sectionOnPage();
    signInToSections($site, RoleTemplate::Author);
    $before = whatVisitorsGetOf($section);

    tryOnSection(static fn (): mixed => $change($section));

    expect(whatVisitorsGetOf($section))->toBe($before);
})->with('ways to change a section on its own screen')->with(['with drafts' => [true], 'without' => [false]]);

it('leaves all of it open to people who may publish', function (Closure $change, RoleTemplate $role): void {
    PublishingStudioSettings::fake(['workspaces_enabled' => false, 'approvals' => null]);
    ['site' => $site, 'section' => $section] = sectionOnPage();
    signInToSections($site, $role);
    $before = whatVisitorsGetOf($section);

    $change($section);

    expect(whatVisitorsGetOf($section))->not->toBe($before);
})->with('ways to change a section on its own screen')->with(['editor' => [RoleTemplate::Editor], 'administrator' => [RoleTemplate::Administrator]]);

it('leaves a section only drafts show open to somebody who may not publish', function (Closure $change): void {
    PublishingStudioSettings::fake(['workspaces_enabled' => false, 'approvals' => null]);
    ['site' => $site, 'section' => $section] = sectionOnPage(isLive: false);
    signInToSections($site, RoleTemplate::Author);
    $before = whatVisitorsGetOf($section);

    $change($section);

    expect(whatVisitorsGetOf($section))->not->toBe($before);
})->with('ways to change a section on its own screen');

it('changes nothing for a site that has no right to publish', function (): void {
    PublishingStudioSettings::fake(['workspaces_enabled' => false, 'approvals' => null]);
    ['site' => $site, 'section' => $section] = sectionOnPage();
    signInToSections($site, RoleTemplate::Author);
    Permission::query()->where('name', CapellPermission::PublishPage->name())->delete();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    typeTitle(sectionScreen($section), 'Changed')->assertSee(__('capell-layout-builder::sections.button.save_and_publish'))->call('save')->assertHasNoErrors();

    expect(ItemForm::title($section))->toBe('Changed');
});

it('says why, closes the form and offers a copy where there are no drafts', function (): void {
    PublishingStudioSettings::fake(['workspaces_enabled' => false, 'approvals' => null]);
    ['site' => $site, 'section' => $section] = sectionOnPage();
    signInToSections($site, RoleTemplate::Author);
    $before = whatVisitorsGetOf($section);

    Livewire::test(SectionAlertsWidget::class, ['record' => $section])->assertSee(SECTION_SENTENCE);
    sectionScreen($section)
        ->assertFormFieldIsDisabled('name')
        ->assertDontSee(__('capell-layout-builder::sections.button.save_and_publish'))
        ->assertActionHidden('unpublish')
        ->assertActionHidden('saveAsDraft')
        ->call('save')
        ->assertNotified(SECTION_SENTENCE)
        ->callAction('replicate', ['name' => 'Hours of my own'])
        ->assertHasNoActionErrors();

    $copy = Section::query()->whereKeyNot($section->id)->firstOrFail();
    Livewire::test(SectionAlertsWidget::class, ['record' => $copy])->assertDontSee(SECTION_SENTENCE);
    typeTitle(sectionScreen($copy), 'My own words')->call('save')->assertHasNoErrors();

    expect(ItemForm::title($copy))->toBe('My own words')
        ->and(whatVisitorsGetOf($section))->toBe($before);
});

it('says why and takes the change as a draft where there are drafts', function (): void {
    ['site' => $site, 'section' => $section] = sectionOnPage();
    signInToSections($site, RoleTemplate::Author);
    $before = whatVisitorsGetOf($section);

    Livewire::test(SectionAlertsWidget::class, ['record' => $section])->assertSee(SECTION_SENTENCE);
    $screen = sectionScreen($section)
        ->assertFormFieldIsEnabled('name')
        ->assertDontSee(__('capell-layout-builder::sections.button.save_and_publish'));
    typeTitle($screen, 'For review')->callAction('saveAsDraft')->assertHasNoErrors();

    $drafts = ItemForm::drafts($section);
    expect($drafts)->toHaveCount(1)
        ->and(ItemForm::title($drafts[0]))->toBe('For review')
        ->and(whatVisitorsGetOf($section))->toBe($before);

    Livewire::test(SectionAlertsWidget::class, ['record' => $drafts[0]])->assertDontSee(SECTION_SENTENCE);
    typeTitle(sectionScreen($drafts[0]), 'Better')->call('save')->assertHasNoErrors();

    expect(ItemForm::title($drafts[0]))->toBe('Better')
        ->and(whatVisitorsGetOf($section))->toBe($before);

    // The next change belongs in that draft, so the live section is only there to read.
    sectionScreen($section)->assertFormFieldIsDisabled('name')->assertActionVisible('openDraft');
});

it('shows an editor the screen as it was', function (): void {
    ['site' => $site, 'section' => $section] = sectionOnPage();
    signInToSections($site, RoleTemplate::Editor);

    Livewire::test(SectionAlertsWidget::class, ['record' => $section])->assertDontSee(SECTION_SENTENCE);
    sectionScreen($section)
        ->assertFormFieldIsEnabled('name')
        ->assertSee(__('capell-layout-builder::sections.button.save_and_publish'))
        ->assertActionVisible('unpublish');
});

it('counts each way a published page can show a section', function (Closure $place): void {
    $site = Site::factory()->language(Language::factory()->english()->create())->create();
    $section = ItemForm::section($site, ['visible_from' => now()->subDay(), 'visible_until' => null]);
    $page = $place($site, $section);
    $author = signInToSections($site, RoleTemplate::Author);

    expect(Gate::forUser($author)->allows('delete', $section))->toBeFalse()
        ->and(SectionReview::isNeeded($author, $section))->toBeTrue()
        ->and(Gate::forUser($author)->allows('publish', $section))->toBeFalse()
        ->and(Gate::forUser($author)->allows('update', $section))->toBeTrue();

    $page->forceFill(['visible_from' => PublishSentinel::draftValue()])->saveQuietly();

    expect(SectionReview::isNeeded($author, $section))->toBeFalse()
        ->and(Gate::forUser($author)->allows('publish', $section))->toBeTrue()
        ->and(Gate::forUser($author)->allows('delete', $section))->toBeTrue();
})->with([
    'placed on the page' => [static fn (Site $site, Section $section): Page => showOnPage($site, $section)],
    'on a page that is scheduled' => [static function (Site $site, Section $section): Page {
        $page = showOnPage($site, $section);
        $page->forceFill(['visible_from' => now()->addWeek()])->saveQuietly();

        return $page;
    }],
    'shared by a widget on its layout' => [static function (Site $site, Section $section): Page {
        $page = showOnPage($site, $section);
        WidgetAsset::query()->where('asset_id', $section->id)->firstOrFail()->forceFill(['pageable_type' => null, 'pageable_id' => null, 'container' => null])->saveQuietly();

        return $page;
    }],
    'attached to the page' => [static function (Site $site, Section $section): Page {
        $page = showOnPage($site, ItemForm::section($site));
        AssetAttachment::factory()->related($page)->create(['asset_type' => $section->getMorphClass(), 'asset_id' => (string) $section->id]);

        return $page;
    }],
    'attached to a section on the page' => [static function (Site $site, Section $section): Page {
        $outer = ItemForm::section($site, ['visible_from' => now()->subDay(), 'visible_until' => null]);
        AssetAttachment::factory()->related($outer)->create(['asset_type' => $section->getMorphClass(), 'asset_id' => (string) $section->id]);
        // Two sections attached to each other must not be asked about for ever.
        AssetAttachment::factory()->related($section)->create(['asset_type' => $outer->getMorphClass(), 'asset_id' => (string) $outer->id]);

        return showOnPage($site, $outer);
    }],
    'named under Related contents of a section on the page' => [static function (Site $site, Section $section): Page {
        $outer = ItemForm::section($site, ['visible_from' => now()->subDay(), 'visible_until' => null]);
        $outer->forceFill(['meta->related' => [$section->id]])->saveQuietly();
        // Two sections that name each other must not be asked about for ever.
        $section->forceFill(['meta->related' => [(string) $outer->id]])->saveQuietly();

        return showOnPage($site, $outer);
    }],
]);

it('refuses the change wherever it is stored from', function (Closure $write): void {
    ['site' => $site, 'section' => $section] = sectionOnPage();
    signInToSections($site, RoleTemplate::Author);
    $before = whatVisitorsGetOf($section);

    expect(static fn (): mixed => $write($section->fresh()))->toThrow(LayoutNeedsPublishRightException::class, SECTION_SENTENCE)
        ->and(whatVisitorsGetOf($section))->toBe($before);

    signInToSections($site, RoleTemplate::Editor);
    $write($section->fresh());

    expect(whatVisitorsGetOf($section))->not->toBe($before);
})->with([
    'its settings' => [static fn (Section $section): bool => $section->update(['meta' => ['style' => 'dark']])],
    'its dates' => [static fn (Section $section): bool => $section->update(['visible_until' => now()->subHour()])],
    'deleted' => [static fn (Section $section): ?bool => $section->delete()],
    'its words' => [static fn (Section $section): bool => $section->translations()->firstOrFail()->update(['title' => 'Changed'])],
    'its words deleted' => [static fn (Section $section): ?bool => $section->translations()->firstOrFail()->delete()],
    'words in another language' => [static fn (Section $section): Translation => Translation::factory()->translatable($section)->for(Language::factory())->create(['title' => 'Neu'])],
    'something attached to it' => [static fn (Section $section): AssetAttachment => AssetAttachment::factory()->related($section)->create(['asset_id' => Page::query()->withoutGlobalScopes()->latest('id')->value('id')])],
    'something attached taken away' => [static fn (Section $section): ?bool => $section->assets()->firstOrFail()->delete()],
]);

it('does not let them move its words to another record', function (): void {
    ['site' => $site, 'section' => $section] = sectionOnPage();
    signInToSections($site, RoleTemplate::Author);
    $words = $section->translations()->firstOrFail();

    expect(static fn (): bool => $words->forceFill(['translatable_id' => $section->id + 1000])->save())
        ->toThrow(LayoutNeedsPublishRightException::class, SECTION_SENTENCE)
        ->and($words->fresh()?->getAttribute('translatable_id'))->toEqual($section->id);
});

it('lets them change a section visitors do not see, and not put it on a published page', function (): void {
    ['site' => $site, 'section' => $section] = sectionOnPage();
    $section->forceFill(['visible_from' => PublishSentinel::draftValue()])->saveQuietly();
    $author = signInToSections($site, RoleTemplate::Author);

    expect($section->update(['name' => 'Another name']))->toBeTrue()
        ->and($section->translations()->firstOrFail()->update(['title' => 'Changed']))->toBeTrue()
        ->and(Gate::forUser($author)->allows('publish', $section))->toBeFalse()
        ->and(static fn (): bool => $section->update(['visible_from' => now()->subMinute()]))->toThrow(LayoutNeedsPublishRightException::class)
        ->and($section->fresh()?->isDraftSentinel())->toBeTrue();
});

it('asks about the sections beneath one that is deleted or put back', function (): void {
    ['site' => $site, 'section' => $child] = sectionOnPage();
    $parent = ItemForm::section($site, ['name' => 'Parent']);
    $child->refresh()->appendToNode($parent->refresh())->save();
    $author = signInToSections($site, RoleTemplate::Author);

    expect(static fn (): ?bool => $parent->fresh()?->delete())->toThrow(LayoutNeedsPublishRightException::class)
        ->and($parent->fresh()?->trashed())->toBeFalse()
        ->and($child->fresh()?->trashed())->toBeFalse();

    signInToSections($site, RoleTemplate::Editor);
    expect($parent->fresh()?->delete())->toBeTrue();
    $trashed = static fn (Section $section): Section => Section::withTrashed()->findOrFail($section->id);
    expect($trashed($child)->trashed())->toBeTrue();

    test()->actingAs($author);

    expect(Gate::forUser($author)->allows('restore', $trashed($child)))->toBeFalse()
        ->and(static fn (): bool => $trashed($child)->restore())->toThrow(LayoutNeedsPublishRightException::class)
        ->and(static fn (): bool => $trashed($parent)->restore())->toThrow(LayoutNeedsPublishRightException::class)
        ->and($trashed($parent)->trashed())->toBeTrue()
        ->and($trashed($child)->trashed())->toBeTrue();
});

it('asks about the sections beneath by their parents when the tree numbers are damaged', function (): void {
    // Bug caught: a section came back on a published page with its parent, and the person was not asked for the right.
    ['site' => $site, 'section' => $child] = sectionOnPage();
    $stranger = ItemForm::section($site, ['visible_from' => now()->subDay(), 'visible_until' => null]);
    showOnPage($site, $stranger);
    $parent = ItemForm::section($site, ['name' => 'Parent']);
    $child->refresh()->appendToNode($parent->refresh())->save();
    $place = static fn (Section $section, int $left, int $right): int => DB::table('sections')->where('id', $section->id)->update(['_lft' => $left, '_rgt' => $right]);
    $place($child, 90, 91);

    signInToSections($site, RoleTemplate::Editor);
    $parent->fresh()?->delete();
    $trashed = static fn (Section $section): Section => Section::withTrashed()->findOrFail($section->id);
    signInToSections($site, RoleTemplate::Author);

    expect(static fn (): bool => $trashed($parent)->restore())->toThrow(LayoutNeedsPublishRightException::class)
        ->and($trashed($parent)->trashed())->toBeTrue()
        ->and($trashed($child)->trashed())->toBeTrue();

    // One that only the numbers place beneath it is not asked about.
    $own = ItemForm::section($site, ['name' => 'My own']);
    $place($own, 200, 203);
    $place($stranger, 201, 202);

    expect($own->fresh()?->delete())->toBeTrue()
        ->and($trashed($stranger)->trashed())->toBeFalse();
});

it('does not let them put back an earlier version of it', function (): void {
    ['site' => $site, 'section' => $section] = sectionOnPage();
    $earlier = BuildSectionRevisionSnapshotAction::run($section);
    $section->translations()->firstOrFail()->update(['title' => 'Now']);
    $section->unsetRelation('translations');
    SectionRevisions::recordSaved($section, $earlier, BuildSectionRevisionSnapshotAction::run($section), null);
    $first = array_last(SectionRevisions::history($section))['id'] ?? throw new RuntimeException('Expected an earlier version.');
    signInToSections($site, RoleTemplate::Author);

    sectionScreen($section)->assertActionHidden('restoreRevision');

    expect(static fn (): Section => RestoreSectionRevisionAction::run($section, $first))->toThrow(LayoutNeedsPublishRightException::class)
        ->and(ItemForm::title($section))->toBe('Now');
});

it('leaves writes with nobody signed in alone', function (): void {
    ['section' => $section] = sectionOnPage();

    expect($section->update(['name' => 'From the console']))->toBeTrue()
        ->and($section->delete())->toBeTrue();
});
