<?php

declare(strict_types=1);

use Capell\ContentSections\Filament\Components\Forms\ContentSelect;
use Capell\ContentSections\Filament\Resources\Sections\SectionResource;
use Capell\ContentSections\Filament\Resources\Sections\Tables\SectionsTable;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\SchemaStateHarness;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;

uses(CreatesAdminUser::class)->group('section');

beforeEach(function (): void {
    test()->actingAsAdmin();

    $this->site = Site::factory()->create(['name' => 'Shop <b>one</b>', 'default' => false]);
    $this->parent = Section::factory()->site($this->site)->create(['name' => 'Fish <b>& chips</b>']);
    $this->section = Section::factory()->site($this->site)->parent($this->parent)->create(['name' => 'Salt <b>& vinegar</b>']);
    // The parent list holds sections that have sections of their own.
    Section::factory()->site($this->site)->parent($this->section)->create(['name' => 'Sauce']);
    $this->path = 'Shop <b>one</b> » Fish <b>& chips</b> » Salt <b>& vinegar</b>';
});

function shownAsText(mixed $html): string
{
    assert(is_string($html) || $html instanceof Htmlable);
    $shown = $html instanceof Htmlable ? $html->toHtml() : $html;
    expect($shown)->not->toContain('<b>');

    return html_entity_decode($shown, ENT_QUOTES | ENT_HTML5);
}

it('shows names as typed in the section picker', function (): void {
    $select = ContentSelect::make('section_id');
    Schema::make(new SchemaStateHarness)->statePath('data')->components([$select])->fill(['section_id' => $this->section->getKey()]);

    expect(shownAsText($select->getOptions()[$this->section->getKey()]))->toBe($this->path)
        ->and(shownAsText($select->getOptionLabel()))->toBe('Salt <b>& vinegar</b>');
});

it('shows names as typed in the parent list of the sections table', function (): void {
    $table = new class extends SectionsTable
    {
        /** @return array<mixed> */
        public static function options(): array
        {
            return self::parentSectionOptions(siteId: null, languageId: null);
        }
    };

    expect(shownAsText($table::options()[$this->section->getKey()]))->toBe($this->path);
});

it('shows names as typed in the search results', function (): void {
    $details = SectionResource::getGlobalSearchResultDetails($this->section->load(['site', 'ancestors', 'translation']));

    expect(shownAsText($details[__('capell-admin::generic.breadcrumbs')]))->toBe('Shop <b>one</b> » Fish <b>& chips</b>');
});
