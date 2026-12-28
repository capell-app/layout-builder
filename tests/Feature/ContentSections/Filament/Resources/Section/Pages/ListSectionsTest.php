<?php

declare(strict_types=1);

use Capell\ContentSections\Enums\LayoutTypeEnum;
use Capell\ContentSections\Filament\Resources\Sections\Pages\ListSections;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertSoftDeleted;
use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)
    ->group('section');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

test('can list sections', function (): void {
    $sections = Section::factory()->count(5)->create();

    livewire(ListSections::class)
        ->assertSuccessful()
        ->assertCountTableRecords(5)
        ->assertCanSeeTableRecords($sections);
});

test('renders section ancestor labels from eager loaded relations', function (): void {
    $parent = Section::factory()->create(['name' => 'Parent section']);
    Section::factory()->count(3)->parent($parent)->create();
    $queries = [];

    DB::listen(static function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    livewire(ListSections::class)
        ->assertSuccessful()
        ->assertSee('Parent section');

    $ancestorQueries = collect($queries)
        ->filter(fn (string $query): bool => str_contains($query, '_lft') && str_contains($query, '_rgt'))
        ->values();

    expect($ancestorQueries->count())->toBeLessThanOrEqual(2);
});

test('can search sections', function (): void {
    $sections = Section::factory()
        ->sequence(fn (Sequence $sequence): array => ['name' => sprintf('Language(%d)', $sequence->index)])
        ->count(3)
        ->create();

    $name = $sections->random()->name;

    livewire(ListSections::class)
        ->assertSuccessful()
        ->assertCountTableRecords(3)
        ->searchTable($name)
        ->assertCountTableRecords($sections->where('name', $name)->count())
        ->assertCanSeeTableRecords($sections->where('name', $name))
        ->assertCanNotSeeTableRecords($sections->where('name', '!=', $name));
});

test('shows each section by its readable title, with its name and linked page as secondary details', function (): void {
    $language = Language::factory()->create();
    $page = Page::factory()->withTranslations()->create(['name' => 'About us']);
    $titled = Section::factory()
        ->withTranslations($language, ['title' => '<b>About</b> hero banner'])
        ->create([
            'name' => 'about-hero',
            'meta' => ['linked_pageable_id' => $page->getKey(), 'linked_pageable_type' => $page->getMorphClass()],
        ]);
    $untitled = Section::factory()->create(['name' => 'footer-strip']);

    $html = livewire(ListSections::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$titled, $untitled])
        ->html();

    $text = trim((string) preg_replace('/\s+/', ' ', strip_tags($html)));
    $titlePosition = mb_strpos($text, 'About hero banner');
    $namePosition = mb_strpos($text, 'about-hero');

    expect($titlePosition)->toBeInt()
        ->and($namePosition)->toBeInt()
        ->and($titlePosition < $namePosition)->toBeTrue()
        ->and($html)->toContain('data-capell-section-page-chip')
        ->and($text)->toContain('About us')
        ->and($text)->toContain('footer-strip')
        ->and($html)->not->toContain('<b>About');
});

test('can sort sections', function (): void {
    $sections = Section::factory()->count(5)->create();

    livewire(ListSections::class)
        ->assertSuccessful()
        ->assertCountTableRecords(5)
        ->sortTable('name')
        ->assertCanSeeTableRecords($sections->sortBy('name'), inOrder: true);
});

test('can replicate sections', function (): void {
    $section = Section::factory()->create();

    livewire(ListSections::class)
        ->assertSuccessful()
        ->assertCountTableRecords(1);

    $replica = $section->replicate();
    $replica->name = $section->name . ' (copy)';
    $replica->save();

    livewire(ListSections::class)
        ->assertSuccessful()
        ->assertCountTableRecords(2);

    assertDatabaseHas('sections', [
        'name' => $section->name . ' (copy)',
    ]);
});

test('can delete section', function (): void {
    $section = Section::factory()->create();

    livewire(ListSections::class)
        ->assertSuccessful()
        ->assertCountTableRecords(1);

    $section->delete();

    livewire(ListSections::class)
        ->assertSuccessful()
        ->assertCountTableRecords(0);

    assertSoftDeleted($section, ['id' => $section->id]);
});

test('can group delete sections', function (): void {
    $sections = Section::factory()->count(5)->create();

    livewire(ListSections::class)
        ->assertSuccessful()
        ->assertCountTableRecords(5);

    $sections->each->delete();

    foreach ($sections as $section) {
        assertSoftDeleted($section, ['id' => $section->id]);
    }
});

test('can select all records', function (): void {
    livewire(ListSections::class)
        ->assertSuccessful()
        ->call('getAllSelectableTableRecordKeys')
        ->assertSuccessful();
});

test('can create section', function (): void {
    Blueprint::factory()->type(LayoutTypeEnum::Section)->create();

    $newData = Section::factory()->make();

    livewire(ListSections::class)
        ->assertSuccessful()
        ->assertCountTableRecords(0);

    Section::query()->create([
        'name' => $newData->name,
        'blueprint_id' => Blueprint::query()->where('type', LayoutTypeEnum::Section)->value('id'),
    ]);

    assertDatabaseHas(Section::class, [
        'name' => $newData->name,
    ]);
});

test('can filter by parent', function (): void {
    $parent = Section::factory()->create();
    $children = Section::factory()->count(3)->parent($parent)->create();

    livewire(ListSections::class)
        ->assertSuccessful()
        ->assertCountTableRecords(4)
        ->filterTable('filter', ['parent_id' => $parent->id])
        ->assertCountTableRecords(3)
        ->assertCanSeeTableRecords($children);
});

test('can filter by blueprint', function (): void {
    $blueprint = Blueprint::factory()->type(LayoutTypeEnum::Section)->create();
    $sections = Section::factory()->count(3)->blueprint($blueprint)->create();

    livewire(ListSections::class)
        ->assertSuccessful()
        ->assertCountTableRecords(3)
        ->filterTable('blueprint_id', $blueprint->id)
        ->assertCountTableRecords(3)
        ->assertCanSeeTableRecords($sections);
});

test('can filter by site', function (): void {
    $site = Site::factory()->create();
    $sections = Section::factory()->count(3)->site($site)->create();

    livewire(ListSections::class)
        ->assertSuccessful()
        ->assertCountTableRecords(3)
        ->filterTable('site_id', $site->id)
        ->assertCountTableRecords(3)
        ->assertCanSeeTableRecords($sections);
});

test('can filter by language', function (): void {
    $language = Language::factory()->create();
    Section::factory()->create();
    $sections = Section::factory()->count(3)->withTranslations($language)->create();

    livewire(ListSections::class)
        ->assertSuccessful()
        ->assertCountTableRecords(4)
        ->filterTable('filter', ['language_id' => $language->id])
        ->assertCountTableRecords(3)
        ->assertCanSeeTableRecords($sections);
});

test('can filter by publish status', function (string $status, int $expectedCount): void {
    $publishedContents = Section::factory()->count(2)->published()->create();
    $pendingContents = Section::factory()->count(3)->pending()->create();
    $expiredContents = Section::factory()->count(4)->expired()->create();

    livewire(ListSections::class)
        ->assertSuccessful()
        ->assertCountTableRecords(9)
        ->filterTable('publish_status', $status)
        ->assertCountTableRecords($expectedCount)
        ->assertCanSeeTableRecords(match ($status) {
            'published' => $publishedContents,
            'unpublished' => $pendingContents,
            'expired' => $expiredContents,
            default => [],
        })
        ->assertCanNotSeeTableRecords(match ($status) {
            'published' => [...$pendingContents->all(), ...$expiredContents->all()],
            'unpublished' => [...$publishedContents->all(), ...$expiredContents->all()],
            'expired' => [...$publishedContents->all(), ...$pendingContents->all()],
            default => [],
        });
})
    ->with([
        'published' => ['published', 2],
        'unpublished' => ['unpublished', 3],
        'expired' => ['expired', 4],
    ]);

test('sorts sections by the name of their parent', function (): void {
    $zebra = Section::factory()->create(['name' => 'Zebra']);
    $apple = Section::factory()->create(['name' => 'Apple']);
    $underZebra = Section::factory()->parent($zebra)->create(['name' => 'First']);
    $underApple = Section::factory()->parent($apple)->create(['name' => 'Second']);

    livewire(ListSections::class)
        ->toggleAllTableColumns()
        ->sortTable('parent.name')
        ->assertCanSeeTableRecords([$underApple, $underZebra], inOrder: true)
        ->sortTable('parent.name', 'desc')
        ->assertCanSeeTableRecords([$underZebra, $underApple], inOrder: true);
});
