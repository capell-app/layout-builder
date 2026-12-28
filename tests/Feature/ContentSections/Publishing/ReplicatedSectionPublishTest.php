<?php

declare(strict_types=1);

use Capell\ContentSections\Actions\EnsureSectionBlueprintForKeyAction;
use Capell\ContentSections\Actions\ReplicateContentAction;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rollback;
use Capell\Tests\Fixtures\Models\User;

beforeEach(fn () => config()->set('capell.publishing-studio.release_windows.enabled', false));

function sectionToReplicate(): Section
{
    return Section::factory()->blueprint(EnsureSectionBlueprintForKeyAction::run('logos'))->withTranslations(Language::factory()->create())->create(['name' => 'First']);
}

function publishReplicatedSectionDraft(Section $live, string $name): Version
{
    $draft = SaveRecordDraftAction::run($live, ['name' => $name], User::factory()->create());
    $draft->workspace->update(['status' => WorkspaceStatusEnum::Approved]);

    return resolve(Publisher::class)->publish(Workspace::query()->findOrFail($draft->workspace->id), bypassWindow: true, bypassChecks: true);
}

/** @return list<string> the names of the live sections placed in a widget */
function sectionsShownIn(Widget $widget): array
{
    return array_values(WidgetAsset::query()->where('widget_id', $widget->id)->orderBy('id')->get()
        ->map(static fn (WidgetAsset $placed): string => Section::query()->withoutGlobalScopes()->where('workspace_id', 0)->whereNull('deleted_at')->find($placed->asset_id)->name ?? 'nothing')->all());
}

it('gives a copied section an identity of its own', function (): void {
    $section = sectionToReplicate();
    $copy = ReplicateContentAction::run($section, ['name' => 'Copy']);

    expect($copy->uuid)->not->toBeEmpty()->not->toBe($section->uuid);
});

it('leaves a copy, and the page showing it, alone when the original is published', function (bool $deleteCopy): void {
    $section = sectionToReplicate();
    $copy = ReplicateContentAction::run($section, ['name' => 'Copy']);
    [$originalPlace, $copyPlace] = Widget::factory()->count(2)->create()->all();
    WidgetAsset::factory()->widget($originalPlace)->asset($section)->create();
    WidgetAsset::factory()->widget($copyPlace)->asset($copy)->create();

    if ($deleteCopy) {
        $copy->delete();
    }

    publishReplicatedSectionDraft($section, 'Second');

    expect(sectionsShownIn($originalPlace))->toBe(['Second'])
        ->and(sectionsShownIn($copyPlace))->toBe($deleteCopy ? ['nothing'] : ['Copy']);
})->with(['a live copy' => [false], 'a deleted copy' => [true]]);

it('publishes a section placed beside its own copy on one page', function (): void {
    $section = sectionToReplicate();
    $copy = ReplicateContentAction::run($section, ['name' => 'Copy']);
    $page = Page::factory()->site(Site::factory()->create())->create();
    $widget = Widget::factory()->create();

    foreach ([$section, $copy] as $placed) {
        WidgetAsset::factory()->widget($widget)->asset($placed)->create(['pageable_type' => $page->getMorphClass(), 'pageable_id' => $page->id, 'container' => 'main']);
    }

    publishReplicatedSectionDraft($section, 'Second');

    expect(sectionsShownIn($widget))->toBe(['Second', 'Copy']);
});

it('removes the leftover row of a lost section that was added again by hand', function (): void {
    $section = sectionToReplicate();
    $widget = Widget::factory()->create();
    $page = Page::factory()->site(Site::factory()->create())->create();
    $place = ['pageable_type' => $page->getMorphClass(), 'pageable_id' => $page->id, 'container' => 'main'];
    $lost = WidgetAsset::factory()->widget($widget)->asset($section)->create($place);
    $first = publishReplicatedSectionDraft($section, 'Second');
    $second = Section::query()->where('uuid', $section->uuid)->sole();

    // What the fault left behind: the page points at the first copy, and someone added the section again.
    WidgetAsset::query()->whereKey($lost->id)->update(['asset_id' => (string) $section->id]);
    $again = WidgetAsset::factory()->widget($widget)->asset($second)->create($place);
    publishReplicatedSectionDraft($second, 'Third');

    expect(sectionsShownIn($widget))->toBe(['Third'])->and($lost->fresh())->toBeNull();

    $rolledBack = new Rollback()->rollbackTo($first->refresh());
    expect($rolledBack->rollback_of_version_id)->toBe($first->id)->and(sectionsShownIn($widget))->toBe(['Second']);

    $again->fresh()?->delete();
    publishReplicatedSectionDraft(Section::query()->where('uuid', $section->uuid)->sole(), 'Fourth');
    expect(sectionsShownIn($widget))->toBe([]);
});

it('leaves one live copy after rolling back and then forward', function (): void {
    $section = sectionToReplicate();
    $first = publishReplicatedSectionDraft($section, 'Second');
    $second = publishReplicatedSectionDraft(Section::query()->where('uuid', $section->uuid)->sole(), 'Third');

    new Rollback()->rollbackTo($first->refresh());
    expect(Section::query()->where('uuid', $section->uuid)->pluck('name')->all())->toBe(['Second']);

    new Rollback()->rollbackTo($second->refresh());
    expect(Section::query()->where('uuid', $section->uuid)->pluck('name')->all())->toBe(['Third']);
});
