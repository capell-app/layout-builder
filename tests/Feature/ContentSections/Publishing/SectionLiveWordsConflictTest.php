<?php

declare(strict_types=1);

use Capell\ContentSections\Actions\EnsureSectionBlueprintForKeyAction;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Language;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Exceptions\LiveEditConflictException;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rebaser;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    config()->set('capell.publishing-studio.release_windows.enabled', false);
});

/** @return array{section: Section, language: Language, workspace: Workspace} */
function sectionWithDraftWords(string $draftWords = 'Draft words'): array
{
    $language = Language::factory()->create();
    $section = Section::factory()
        ->blueprint(EnsureSectionBlueprintForKeyAction::run('logos'))
        ->withTranslations($language, ['title' => 'First words', 'content' => '<p>First words</p>'])
        ->create(['name' => 'Shared section', 'visible_until' => null]);
    $saved = SaveRecordDraftAction::run($section, ['name' => 'Shared section'], User::factory()->create(), null, static function (Section $draft) use ($draftWords): void {
        $draft->translations()->withoutGlobalScopes()->get()->each(static fn (Translation $translation): bool => $translation->update(['title' => $draftWords]));
    });
    $saved->workspace->update(['status' => WorkspaceStatusEnum::Approved]);

    return ['section' => $section, 'language' => $language, 'workspace' => Workspace::query()->findOrFail($saved->workspace->id)];
}

function changeLiveWords(Section $section, string $words): void
{
    Translation::query()->withoutGlobalScopes()
        ->where('translatable_type', $section->getMorphClass())
        ->where('translatable_id', $section->id)
        ->firstOrFail()
        ->update(['title' => $words]);
}

function liveSectionWords(Section $section): mixed
{
    $liveId = Section::query()->withoutGlobalScopes()->where('uuid', $section->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->value('id');

    return DB::table((new Translation)->getTable())->where('translatable_type', $section->getMorphClass())->where('translatable_id', $liveId)->whereNull('deleted_at')->orderBy('id')->pluck('title')->all();
}

/** Drafts started before words were recorded have a baseline for the section and none for its words. */
function forgetRecordedWords(Workspace $workspace): void
{
    DB::table('workspace_fork_revisions')->where('workspace_id', $workspace->id)->where('draftable_type', Translation::class)->delete();
}

it('refuses to publish over live words changed after the draft was started', function (bool $workspacesOn): void {
    ['section' => $section, 'workspace' => $workspace] = sectionWithDraftWords();
    PublishingStudioSettings::fake(['workspaces_enabled' => $workspacesOn, 'approvals' => null]);

    changeLiveWords($section, 'Live correction');

    expect((new Rebaser)->analyse($workspace)->conflicts())->toBe([Section::class => [$section->uuid]])
        ->and(fn (): mixed => (new Publisher)->publish($workspace, bypassWindow: true))->toThrow(LiveEditConflictException::class)
        ->and(liveSectionWords($section))->toBe(['Live correction']);
})->with(['workspaces on' => true, 'workspaces off' => false]);

it('publishes when live words have not changed, or say what the draft says', function (?string $liveWords): void {
    ['section' => $section, 'workspace' => $workspace] = sectionWithDraftWords();

    if ($liveWords !== null) {
        changeLiveWords($section, $liveWords);
    } else {
        DB::table((new Translation)->getTable())->update(['updated_at' => now()->addHour()]);
    }

    (new Publisher)->publish($workspace, bypassWindow: true);

    expect(liveSectionWords($section))->toBe(['Draft words']);
})->with(['saved again without a change' => null, 'the same words' => 'Draft words']);

it('counts a language added to the live section since, because publishing would leave it behind', function (): void {
    ['section' => $section, 'workspace' => $workspace] = sectionWithDraftWords();
    Translation::factory()->translatable($section)->language(Language::factory()->create())->create(['title' => 'Neue Worte']);

    expect((new Rebaser)->analyse($workspace)->conflicts())->toBe([Section::class => [$section->uuid]]);
});

it('counts live words removed since, because publishing would bring them back', function (): void {
    ['section' => $section, 'workspace' => $workspace] = sectionWithDraftWords();
    $section->translations()->get()->each->delete();

    expect((new Rebaser)->analyse($workspace)->conflicts())->toBe([Section::class => [$section->uuid]]);
});

it('replaces exactly the live words a person agreed to replace', function (): void {
    ['section' => $section, 'workspace' => $workspace] = sectionWithDraftWords();
    changeLiveWords($section, 'Live correction');
    $rebaser = new Rebaser;
    $agreed = $rebaser->liveState($rebaser->analyse($workspace));
    changeLiveWords($section, 'Second correction');

    expect(fn (): mixed => (new Publisher)->publish($workspace, bypassWindow: true, replaceLiveState: $agreed))->toThrow(LiveEditConflictException::class)
        ->and(liveSectionWords($section))->toBe(['Second correction']);

    $agreed = $rebaser->liveState($rebaser->analyse($workspace));
    (new Publisher)->publish($workspace->refresh(), bypassWindow: true, replaceLiveState: $agreed);

    expect(liveSectionWords($section))->toBe(['Draft words']);
});

it('judges a draft started before words were recorded by when live words were last saved', function (): void {
    ['section' => $section, 'workspace' => $workspace] = sectionWithDraftWords();
    forgetRecordedWords($workspace);

    expect((new Rebaser)->analyse($workspace)->hasConflicts())->toBeFalse();

    $this->travel(1)->hours();
    changeLiveWords($section, 'Live correction');

    $rebaser = new Rebaser;
    $report = $rebaser->analyse($workspace);

    expect($report->conflicts())->toBe([Section::class => [$section->uuid]]);

    (new Publisher)->publish($workspace, bypassWindow: true, replaceLiveState: $rebaser->liveState($report));

    expect(liveSectionWords($section))->toBe(['Draft words']);
});

it('does not accept live changes made before an older draft is saved again', function (): void {
    ['section' => $section, 'workspace' => $workspace] = sectionWithDraftWords();
    forgetRecordedWords($workspace);
    $this->travel(1)->hours();
    changeLiveWords($section, 'Live correction');

    SaveRecordDraftAction::run($section->refresh(), ['name' => 'Saved again'], User::factory()->create(), $workspace);

    expect((new Rebaser)->analyse($workspace)->conflicts())->toBe([Section::class => [$section->uuid]]);
});

it('stops asking once the workspace version is kept', function (): void {
    ['section' => $section, 'workspace' => $workspace] = sectionWithDraftWords();
    changeLiveWords($section, 'Live correction');
    $rebaser = new Rebaser;

    $rebaser->resolve($workspace, [Section::class => [$section->uuid => 'keep-mine']]);

    expect($rebaser->analyse($workspace)->hasConflicts())->toBeFalse();

    changeLiveWords($section, 'Second correction');

    expect($rebaser->analyse($workspace)->hasConflicts())->toBeTrue();
});
