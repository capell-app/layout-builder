<?php

declare(strict_types=1);

use Capell\ContentSections\Actions\CreateHeroContentBlueprintAction;
use Capell\ContentSections\Actions\EnsureSectionBlueprintForKeyAction;
use Capell\ContentSections\Actions\RegisterDefaultSectionsAction;
use Capell\ContentSections\Filament\Resources\Sections\Pages\CreateSection;
use Capell\ContentSections\Filament\Resources\Sections\Pages\EditSection;
use Capell\ContentSections\Models\Section;
use Capell\ContentSections\Support\SectionRegistry;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Support\Creator\TypeCreator;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Select;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)
    ->group('content');

beforeEach(function (): void {
    test()->actingAsAdmin();

    $this->languages = Language::factory()->count(2)->create();
    Site::factory()->state(['language_id' => $this->languages->first()->getKey()])->withTranslations($this->languages)->create();
});

/**
 * Every section type an installation creates, by name.
 *
 * @return array<string, Blueprint>
 */
function installedSectionTypes(): array
{
    $creator = new TypeCreator;
    $creator->create('section');
    CreateHeroContentBlueprintAction::run();

    $registry = resolve(SectionRegistry::class);
    RegisterDefaultSectionsAction::run($registry);

    foreach ($registry->all() as $definition) {
        EnsureSectionBlueprintForKeyAction::run($definition->key);
    }

    return Blueprint::query()->where('type', 'section')->get()->keyBy('key')->all();
}

/**
 * A create screen with a name, and the words typed in every language.
 *
 * @param  iterable<Language>  $languages
 */
function sectionBeingWritten(iterable $languages, string $words): Testable
{
    $translations = [];

    foreach ($languages as $language) {
        $translations[(string) Str::uuid()] = ['language_id' => $language->getKey(), 'title' => 'Fish', 'content' => $words === '' ? '' : $words . ' ' . $language->id];
    }

    return livewire(CreateSection::class)
        ->set('data.translations', [])
        ->fillForm(['name' => 'Fish', 'translations' => $translations]);
}

/** @return array<int, mixed> */
function storedSectionTexts(Section $section): array
{
    return Translation::query()
        ->where('translatable_type', $section->getMorphClass())
        ->where('translatable_id', $section->getKey())
        ->orderBy('language_id')
        ->get()
        ->pluck('content', 'language_id')
        ->all();
}

it('saves, reopens and saves again a new section of every installed type', function (): void {
    $types = installedSectionTypes();

    expect($types)->toHaveKeys(['default', 'builder', 'hero', 'divider']);

    foreach ($types as $key => $type) {
        Section::query()->forceDelete();

        sectionBeingWritten($this->languages, 'Fresh fish')
            ->set('data.blueprint_id', $type->getKey())
            ->assertSuccessful()
            ->call('create')
            ->assertHasNoFormErrors();

        $section = Section::query()->sole();
        $stored = storedSectionTexts($section);

        livewire(EditSection::class, ['record' => $section->getRouteKey()])
            ->assertSuccessful()
            ->call('save')
            ->assertHasNoFormErrors();

        expect(storedSectionTexts($section->refresh()))->toEqual($stored, $key)
            ->and($section->blueprint_id)->toBe($type->getKey(), $key);

        $text = json_encode($stored);

        // Some types have no field for one long text, so there are no typed words to keep there.
        if ($text !== false && str_contains($text, 'Fresh')) {
            foreach ($this->languages as $language) {
                expect($text)->toContain('Fresh fish ' . $language->getKey());
            }
        }
    }
});

it('keeps the typed words when the kind of text changes on a new section', function (): void {
    $types = installedSectionTypes();

    $page = sectionBeingWritten($this->languages, 'Fresh fish')
        ->set('data.blueprint_id', $types['builder']->getKey())
        ->assertSuccessful();

    foreach ($page->get('data.translations') as $row) {
        expect(array_values($row['content']))->toHaveCount(1)
            ->and(array_values($row['content'])[0]['type'])->toBe('content')
            ->and(json_encode($row['content']))->toContain('Fresh fish ' . $row['language_id']);
    }

    $page->call('create')->assertHasNoFormErrors();

    foreach (storedSectionTexts(Section::query()->sole()) as $languageId => $content) {
        $blocks = is_string($content) ? json_decode($content, true) : $content;

        expect($blocks)->toBeList()
            ->and(data_get($blocks, '0.data.content'))->toBe('<p>Fresh fish ' . $languageId . '</p>');
    }

    Section::query()->forceDelete();

    sectionBeingWritten($this->languages, 'Fresh fish')
        ->set('data.blueprint_id', $types['builder']->getKey())
        ->set('data.blueprint_id', $types['default']->getKey())
        ->assertSuccessful()
        ->call('create')
        ->assertHasNoFormErrors();

    foreach (storedSectionTexts(Section::query()->sole()) as $languageId => $content) {
        expect($content)->toBe('<p>Fresh fish ' . $languageId . '</p>');
    }
});

it('can choose content blocks before any text is typed', function (): void {
    $types = installedSectionTypes();

    sectionBeingWritten($this->languages, '')
        ->set('data.blueprint_id', $types['builder']->getKey())
        ->assertSuccessful()
        ->call('create')
        ->assertHasNoFormErrors();
});

it('keeps the content blocks type when the other kind would lose a block', function (): void {
    $types = installedSectionTypes();

    $page = sectionBeingWritten($this->languages, 'Fresh fish')
        ->set('data.blueprint_id', $types['builder']->getKey());

    $rows = $page->get('data.translations');
    $key = array_key_first($rows);
    $blocks = [...$rows[$key]['content'], 'other' => ['type' => 'unknown_block', 'data' => ['words' => 'Keep me']]];

    $page->set("data.translations.{$key}.content", $blocks)
        ->set('data.blueprint_id', $types['default']->getKey())
        ->assertSuccessful()
        ->assertNotified(__('capell-layout-builder::sections.message.type_kept_for_blocks'));

    expect($page->get('data.blueprint_id'))->toBe($types['builder']->getKey())
        ->and(json_encode($page->get("data.translations.{$key}.content")))->toContain('Keep me')->toContain('Fresh fish');
});

it('opens an existing content blocks section on its blocks and keeps each one', function (): void {
    $types = installedSectionTypes();
    $blocks = [
        ['type' => 'content', 'data' => ['content' => '<p>Fresh fish</p>']],
        ['type' => 'unknown_block', 'data' => ['words' => 'Keep me']],
    ];
    $section = Section::factory()->blueprint($types['builder'])->create();
    $section->translations()->create(['language_id' => $this->languages->first()->getKey(), 'title' => 'Fish', 'content' => $blocks]);

    livewire(EditSection::class, ['record' => $section->getRouteKey()])
        ->assertSuccessful()
        ->call('save')
        ->assertHasNoFormErrors();

    $content = storedSectionTexts($section)[$this->languages->first()->getKey()];

    expect(json_encode($content))->toContain('Fresh fish')->toContain('unknown_block')->toContain('Keep me');
});

it('offers an existing section only types with the same kind of text, and says why', function (string $current, string $other, string $notice): void {
    $types = installedSectionTypes();
    $section = Section::factory()->blueprint($types[$current])->create();

    $page = livewire(EditSection::class, ['record' => $section->getRouteKey()])
        ->assertSee(__('capell-layout-builder::sections.form.' . $notice));

    $editor = $page->instance();
    assert($editor instanceof EditSection);
    $select = $editor->getSchema('form')?->getComponent('blueprint_id');

    throw_unless($select instanceof Select, RuntimeException::class, 'Expected a type field.');

    expect(array_keys($select->getOptions()))
        ->toContain($types[$current]->getKey())
        ->not->toContain($types[$other]->getKey());
})->with([
    'one text' => ['default', 'builder', 'type_blocks_not_offered'],
    'content blocks' => ['builder', 'default', 'type_text_not_offered'],
]);
