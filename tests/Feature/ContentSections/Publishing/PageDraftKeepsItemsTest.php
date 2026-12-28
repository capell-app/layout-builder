<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\CapellLayoutManager;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\Rollback\EntityRollbackAction;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

require_once dirname(__DIR__, 3) . '/Support/ContentSections/PageDraftItems.php';

uses(CreatesAdminUser::class);

beforeEach(fn () => config()->set('capell-layout-builder.editor_mode.default', 'layout_first'));

afterEach(fn () => CapellLayoutManager::clearContainerWidgets());

it('shows every item once and in order after a page draft is published three times', function (): void {
    ['page' => $page] = pageDraftItemsFixture();
    expect(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta']);

    foreach (['first', 'second', 'third'] as $name) {
        pageDraftItemsPublish(pageDraftItemsDraft($page, $name));
        expect(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta'], $name);
    }
});

it('starts a page draft with the items of the page', function (): void {
    // Bug caught: the preview of a draft and its editor showed empty widgets.
    ['page' => $page, 'layout' => $layout] = pageDraftItemsFixture();

    $draft = pageDraftItemsDraft($page, 'draft');

    test()->actingAsAdmin();
    $editor = Livewire::test(LayoutBuilder::class, ['layout' => $layout->refresh(), 'page' => $draft]);

    expect(WidgetAsset::query()->where('pageable_id', $draft->id)->count())->toBe(4)
        ->and(WidgetAsset::query()->where('pageable_id', $page->id)->count())->toBe(4)
        ->and($editor->get('assets.main.0.1.asset_id'))->toEqual(pageDraftItemsRow($page, 'Bravo')->asset_id);
});

it('publishes what the editor changed in the draft, and leaves the live page alone until then', function (): void {
    $fixture = pageDraftItemsFixture();
    ['page' => $page, 'layout' => $layout] = $fixture;
    $draft = pageDraftItemsDraft($page, 'draft');
    $echo = pageDraftItemsPlace($fixture, $draft, 'Echo', 'main', 3);
    test()->actingAsAdmin();

    Livewire::test(LayoutBuilder::class, ['layout' => $layout->refresh(), 'page' => $draft])
        ->set('selectedRecords.main.0', [pageDraftItemsRow($draft, 'Alpha')->asset_key])
        ->call('removeSelectedAssets', 'main', 0)
        ->call('reorderAssets', 'main', 0, 1, 0)
        ->call('saveLayout')
        ->assertHasNoErrors();

    expect(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta']);
    pageDraftItemsPublish($draft);
    expect(pageDraftItemsSeen($page))->toBe(['Echo', 'Bravo', 'Charlie', 'Delta'])
        ->and($echo->refresh()->pageable_id)->toEqual($draft->id);
});

it('keeps what each release had when a page is rolled back and forward', function (): void {
    $fixture = pageDraftItemsFixture();
    ['page' => $page] = $fixture;
    $first = pageDraftItemsPublish(pageDraftItemsDraft($page, 'first'));
    $draft = pageDraftItemsDraft($page, 'second');
    pageDraftItemsRow($draft, 'Alpha')->delete();
    pageDraftItemsRow($draft, 'Bravo')->update(['order' => 5]);
    pageDraftItemsPlace($fixture, $draft, 'Echo', 'main', 3);
    $second = pageDraftItemsPublish($draft);
    expect(pageDraftItemsSeen($page))->toBe(['Echo', 'Bravo', 'Charlie', 'Delta']);

    foreach (['back' => [$first, ['Alpha', 'Bravo', 'Charlie', 'Delta']], 'forward' => [$second, ['Echo', 'Bravo', 'Charlie', 'Delta']]] as $step => [$version, $seen]) {
        resolve(Rollback::class)->rollbackTo($version->refresh());
        expect(pageDraftItemsSeen($page))->toBe($seen, $step);
    }
});

it('keeps the items of a page with a child page, in both its languages', function (): void {
    $fixture = pageDraftItemsFixture();
    ['page' => $page, 'language' => $language] = $fixture;
    $parent = pageDraftItemsPage($page, $language, 'Parent');
    $child = pageDraftItemsPage($page, $language, 'Child', $parent);
    $second = Language::factory()->create();
    pageDraftItemsPlace($fixture, $parent, 'Alpha', 'main', 1);
    pageDraftItemsPlace($fixture, $child, 'Bravo', 'main', 1);
    $words = $parent->translations()->sole()->replicate()->forceFill(['language_id' => $second->id, 'title' => 'Andere Seite']);
    $words->save();

    foreach (['first', 'second'] as $name) {
        pageDraftItemsPublish(pageDraftItemsDraft($parent, $name));
    }

    $live = pageDraftItemsLive($parent);

    expect(pageDraftItemsSeen($parent))->toBe(['Alpha'])
        ->and(pageDraftItemsSeen($child))->toBe(['Bravo'])
        ->and($child->refresh()->parent_id)->toBe($live->id)
        ->and($live->translations()->pluck('title')->sort()->values()->all())->toBe(['Andere Seite', 'Parent']);
});

it('replaces the live copy, with its items, when only one page is rolled back', function (): void {
    // Bug caught: the oldest copy was taken for the live one, so the page was live twice.
    ['page' => $page] = pageDraftItemsFixture();
    $first = pageDraftItemsPublish(pageDraftItemsDraft($page, 'first'));
    $restored = pageDraftItemsLive($page);
    pageDraftItemsPublish(pageDraftItemsDraft($page, 'second'));

    EntityRollbackAction::run(Page::class, (string) $page->uuid, $first->refresh());

    expect(pageDraftItemsLive($page)->id)->toBe($restored->id)
        ->and(pageDraftItemsSeen($page))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta']);
});
