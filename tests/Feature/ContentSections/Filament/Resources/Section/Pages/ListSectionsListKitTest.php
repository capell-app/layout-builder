<?php

declare(strict_types=1);

use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\ContentSections\Enums\AssetEnum as SectionAssetEnum;
use Capell\ContentSections\Filament\Resources\Sections\Pages\ListSections;
use Capell\ContentSections\Filament\Resources\Sections\SectionResource;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Page;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\LayoutBuilder\Database\Factories\WidgetAssetFactory;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

uses(CreatesAdminUser::class)
    ->group('section');

beforeEach(function (): void {
    Cache::flush();
    Livewire::withoutLazyLoading();
    test()->actingAsAdmin();
});

/**
 * The tiles as a person sees them: label => [count, link].
 *
 * @return array<string, array{count: string, url: string}>
 */
function sectionListKitTiles(): array
{
    $html = Livewire::test(ListKitStatsWidget::class, ['resource' => SectionResource::class])->html();

    preg_match_all(
        '/<(?:a|div)\b([^>]*)>\s*<div class="fi-wi-stats-overview-stat-content">.*?fi-wi-stats-overview-stat-label">\s*(.*?)\s*<.*?fi-wi-stats-overview-stat-value">\s*(.*?)\s*</s',
        $html,
        $matches,
        PREG_SET_ORDER,
    );

    $tiles = [];

    foreach ($matches as $match) {
        preg_match('/href="([^"]*)"/', $match[1], $href);
        $tiles[html_entity_decode($match[2])] = ['count' => html_entity_decode($match[3]), 'url' => html_entity_decode($href[1] ?? '')];
    }

    return $tiles;
}

/** @return array<int|string, mixed> */
function sectionListKitTileQuery(string $label): array
{
    parse_str((string) parse_url(sectionListKitTiles()[$label]['url'] ?? '', PHP_URL_QUERY), $query);

    return $query;
}

/** @return array{draft: Section, unused: Section, attached: Section, placed: Section} */
function sectionListKitFixtures(): array
{
    $live = ['visible_from' => now()->subDay(), 'visible_until' => null];
    $sections = [
        'draft' => Section::factory()->create(['visible_from' => PublishSentinel::draftValue(), 'visible_until' => null]),
        'unused' => Section::factory()->create($live),
        'attached' => Section::factory()->create($live),
        'placed' => Section::factory()->create($live),
    ];

    AssetAttachment::factory([
        'asset_type' => SectionAssetEnum::Section->value,
        'asset_id' => $sections['attached']->getKey(),
    ])->related(Page::factory()->withTranslations()->create())->create();

    WidgetAssetFactory::new()
        ->asset($sections['placed'])
        ->page(Page::factory()->withTranslations()->create())
        ->create();

    Section::factory()->create($live)->delete();

    return $sections;
}

it('counts drafts and sections used nowhere, leaving out attached, placed and deleted sections', function (): void {
    sectionListKitFixtures();

    expect(array_map(static fn (array $tile): string => $tile['count'], sectionListKitTiles()))->toBe([
        __('capell-layout-builder::sections.table.all_sections') => '4',
        __('capell-layout-builder::sections.table.drafts') => '1',
        __('capell-layout-builder::sections.table.unused') => '2',
    ]);
});

it('lists only the sections used nowhere when the unused tile is followed', function (): void {
    $sections = sectionListKitFixtures();
    $query = sectionListKitTileQuery(__('capell-layout-builder::sections.table.unused'));

    expect($query)->toBe(['filters' => ['unused' => ['isActive' => '1']]]);

    Livewire::withQueryParams($query)
        ->test(ListSections::class)
        ->assertCanSeeTableRecords([$sections['draft'], $sections['unused']])
        ->assertCanNotSeeTableRecords([$sections['attached'], $sections['placed']]);
});

it('lists only draft sections when the drafts tile is followed', function (): void {
    $sections = sectionListKitFixtures();

    Livewire::withQueryParams(sectionListKitTileQuery(__('capell-layout-builder::sections.table.drafts')))
        ->test(ListSections::class)
        ->assertCanSeeTableRecords([$sections['draft']])
        ->assertCanNotSeeTableRecords([$sections['unused'], $sections['attached'], $sections['placed']]);
});

it('shows the tiles and keeps the children, contains and image columns out of the default list', function (): void {
    Section::factory()->create();

    Livewire::test(ListSections::class)
        ->assertSuccessful()
        ->assertSeeLivewire(ListKitStatsWidget::class) // @phpstan-ignore method.notFound
        ->assertCanRenderTableColumn('used_in')
        ->assertCanNotRenderTableColumn('children_count')
        ->assertCanNotRenderTableColumn('assets_count')
        ->assertCanNotRenderTableColumn('image');
});
