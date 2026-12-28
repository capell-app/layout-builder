<?php

declare(strict_types=1);

use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\MediaReviewGuard;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;

uses(CreatesAdminUser::class);

/*
 * A picture inside a section or a widget's item is seen on the pages it is placed on, so it follows their review.
 */

beforeEach(function (): void {
    $this->site = Site::factory()->withTranslations()->createOne();
    // Only somebody without the publish right is asked about here.
    Gate::before(static fn (User $user, string $ability): ?bool => $ability === 'publish' ? false : null);
});

function pageShowing(Site $site, Section $section, bool $isLive): WidgetAsset
{
    return placedOn(Page::factory()->site($site)->withTranslations()->createOne(['visible_from' => $isLive ? now()->subDay() : PublishSentinel::draftValue()]), $section);
}

function placedOn(Page $page, Section $section): WidgetAsset
{
    return WidgetAsset::factory()->for(Widget::factory(), 'widget')->createOne([
        'asset_type' => $section->getMorphClass(), 'asset_id' => $section->getKey(),
        'pageable_type' => $page->getMorphClass(), 'pageable_id' => $page->getKey(),
    ]);
}

function needsReviewNow(Section|WidgetAsset $owner): bool
{
    $media = Media::factory()->model($owner)->createOne();
    $person = test()->createUser();
    throw_unless($person instanceof User, RuntimeException::class, 'Expected the fixture user.');
    test()->actingAs($person);

    try {
        $media->update(['name' => 'A new name']);
        $refused = false;
    } catch (AuthorizationException) {
        $refused = true;
    }

    expect(MediaReviewGuard::requiresReview($person, $media))->toBe($refused);
    auth()->logout();

    return $refused;
}

it('asks for review of a picture in a section on a live page, and not of one only drafts show', function (): void {
    [$live, $draft, $shared, $nowhere, $itselfADraft] = array_map(
        fn (array $attributes): Section => Section::factory()->createOne(['site_id' => $this->site->getKey(), 'visible_until' => null, ...$attributes]),
        [[], [], [], [], ['visible_from' => PublishSentinel::draftValue()]],
    );
    pageShowing($this->site, $live, true);
    pageShowing($this->site, $draft, false);
    pageShowing($this->site, $shared, false);
    pageShowing($this->site, $shared, true);
    pageShowing($this->site, $itselfADraft, true);

    expect(needsReviewNow($live))->toBeTrue()
        ->and(needsReviewNow($shared))->toBeTrue()
        ->and(needsReviewNow($draft))->toBeFalse()
        ->and(needsReviewNow($nowhere))->toBeFalse()
        ->and(needsReviewNow($itselfADraft))->toBeFalse();
});

it("asks for review of the picture of a widget's own item on a live page or a shared widget", function (): void {
    $section = Section::factory()->createOne(['site_id' => $this->site->getKey()]);
    $everywhere = WidgetAsset::factory()->for(Widget::factory(), 'widget')->createOne(['asset_type' => $section->getMorphClass(), 'asset_id' => $section->getKey(), 'pageable_type' => null, 'pageable_id' => null]);

    expect(needsReviewNow(pageShowing($this->site, $section, true)))->toBeTrue()
        ->and(needsReviewNow(pageShowing($this->site, $section, false)))->toBeFalse()
        ->and(needsReviewNow($everywhere))->toBeTrue();
});

it('asks for no review of a picture that only the draft of a live page has', function (): void {
    // Bug caught: somebody who may edit and not publish chose a picture for a section in the visual editor, and got an error page.
    $section = Section::factory()->createOne(['site_id' => $this->site->getKey(), 'visible_until' => null]);
    $item = pageShowing($this->site, $section, true);
    $page = Page::query()->findOrFail($item->pageable_id);
    $draft = resolve(EditorDraftWorld::class);

    $draft->enter($page, (int) $page->layout_id, null);
    $inDraft = [needsReviewNow($section), needsReviewNow($item)];
    $draft->abandon();

    expect($inDraft)->toBe([false, false])
        ->and(needsReviewNow($section))->toBeTrue()
        ->and(needsReviewNow($item))->toBeTrue();
});
