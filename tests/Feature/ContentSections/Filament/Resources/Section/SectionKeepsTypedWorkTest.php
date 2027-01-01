<?php

declare(strict_types=1);

use Capell\ContentSections\Filament\Resources\Sections\Pages\CreateSection;
use Capell\ContentSections\Filament\Resources\Sections\Pages\EditSection;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Notifications\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('content');

beforeEach(function (): void {
    test()->actingAsAdmin();
    Site::factory()->withTranslations()->create();
    $this->section = Section::factory()->create(['name' => 'Stored name']);
});

function sectionEditor(Section $section): Testable
{
    return Livewire::test(EditSection::class, ['record' => $section->getRouteKey()]);
}

/** @return array{work: EditorScratchDraft|null, time: string|null, since: string|null, kept: string|null, problem: string|null} */
function typedWorkOn(Testable $screen): array
{
    $editor = $screen->instance();
    assert($editor instanceof EditSection || $editor instanceof CreateSection);

    return $editor->typedWorkNotice();
}

function leaveSectionWords(Section $section, string $name = 'Half typed'): EditorScratchDraft
{
    sectionEditor($section)->set('data.name', $name)->call('keepTypedWork');

    return EditorScratchDraft::query()->sole();
}

it('brings the words back after an interrupted visit, to their author alone', function (): void {
    $author = auth()->user();
    $work = leaveSectionWords($this->section);

    test()->actingAsAdmin();
    $other = sectionEditor($this->section);
    expect(typedWorkOn($other)['work'])->toBeNull();
    $other->call('continueTypedWork', $work->id, $work->revision)
        ->assertSet('data.name', 'Stored name');

    test()->actingAs($author);
    $back = sectionEditor($this->section);
    expect(typedWorkOn($back)['work']?->id)->toBe($work->id);
    $back->call('continueTypedWork', $work->id, $work->revision)
        ->assertSet('data.name', 'Half typed');
});

it('forgets the words once they are saved', function (): void {
    leaveSectionWords($this->section);
    $work = EditorScratchDraft::query()->sole();

    sectionEditor($this->section)
        ->call('continueTypedWork', $work->id, $work->revision)
        ->call('save')->assertHasNoFormErrors();

    expect(EditorScratchDraft::query()->count())->toBe(0)
        ->and($this->section->refresh()->name)->toBe('Half typed');
});

it('keeps the words when a save is refused', function (): void {
    sectionEditor($this->section)
        ->set('data.name', '')->call('keepTypedWork')
        ->call('save')->assertHasFormErrors(['name']);

    expect(EditorScratchDraft::query()->count())->toBe(1);
});

it('forgets the words once they are saved as a draft', function (): void {
    sectionEditor($this->section)
        ->set('data.name', 'For a draft')->call('keepTypedWork')
        ->callAction('saveAsDraft')->assertHasNoFormErrors();

    expect(Section::query()->withoutGlobalScopes()->where('name', 'For a draft')->where('workspace_id', '>', 0)->exists())->toBeTrue()
        ->and(EditorScratchDraft::query()->count())->toBe(0);
});

it('keeps the words when saving a draft is refused because a colleague saved first', function (): void {
    $editor = sectionEditor($this->section)->set('data.name', 'For a draft')->call('keepTypedWork');
    $this->travel(5)->minutes();
    $this->section->update(['name' => 'Theirs']);

    $editor->callAction('saveAsDraft');

    expect(EditorScratchDraft::query()->count())->toBe(1)
        ->and($this->section->refresh()->name)->toBe('Theirs');
});

it('says that a colleague has saved since, and leaves their version on the screen', function (): void {
    leaveSectionWords($this->section);
    $this->travel(5)->minutes();
    $this->section->update(['name' => 'Theirs']);

    $back = sectionEditor($this->section)->assertSet('data.name', 'Theirs');

    expect(typedWorkOn($back)['since'])->toContain('saved this since');
});

it('keeps the words of a section that is not made yet, until it is made', function (): void {
    $site = Site::query()->sole();
    Livewire::test(CreateSection::class)->set('data.name', 'A new section')->call('keepTypedWork');
    $work = EditorScratchDraft::query()->sole();
    $blueprint = Section::factory()->create()->blueprint_id;

    $back = Livewire::test(CreateSection::class);
    expect(typedWorkOn($back)['work']?->id)->toBe($work->id);
    $back->call('continueTypedWork', $work->id, $work->revision)
        ->assertSet('data.name', 'A new section')
        ->fillForm(['blueprint_id' => $blueprint, 'site_id' => $site->getKey()])
        ->call('create')->assertHasNoFormErrors();

    expect(EditorScratchDraft::query()->count())->toBe(0);
});

it('asks before continued words replace what a colleague saved, and saves them on a yes', function (string $save): void {
    leaveSectionWords($this->section, 'Mine');
    $work = EditorScratchDraft::query()->sole();
    $this->travel(5)->minutes();
    $this->section->update(['name' => 'Theirs']);
    $screen = sectionEditor($this->section)->call('continueTypedWork', $work->id, $work->revision);

    $save === 'save' ? $screen->call('save') : $screen->callAction($save);

    // Closing the question does nothing more, so theirs is what is stored, and the words are still there.
    Notification::assertNotified();
    expect($this->section->refresh()->name)->toBe('Theirs')
        ->and(Section::query()->withoutGlobalScopes()->where('name', 'Mine')->exists())->toBeFalse()
        ->and(EditorScratchDraft::query()->count())->toBe(1);

    $editor = $screen->instance();
    assert($editor instanceof EditSection);
    $screen->assertSet('data.name', 'Mine')->dispatch('capell-save-over-newer-kept', form: $editor->getId());

    expect(Section::query()->withoutGlobalScopes()->where('name', 'Mine')->exists())->toBeTrue()
        ->and($this->section->refresh()->name)->toBe($save === 'save' ? 'Mine' : 'Theirs')
        ->and(EditorScratchDraft::query()->count())->toBe(0);
})->with(['save', 'saveAsDraft']);
