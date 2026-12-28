<?php

declare(strict_types=1);

use Capell\ContentSections\Database\Factories\ContentBlueprintFactory;
use Capell\ContentSections\Filament\Resources\Sections\Pages\CreateSection;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Str;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)
    ->group('content');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

test('required fields are required', function (): void {
    (new ContentBlueprintFactory)->create();

    livewire(CreateSection::class)
        ->assertSuccessful()
        ->fillForm([
            'name' => '',
        ])
        ->call('create')
        ->assertHasFormErrors([
            'name' => 'required',
        ]);
});

it('can create', function (string $type): void {
    $newData = Section::factory()->make();
    $blueprint = $newData->getBlueprint();

    if ($type === 'with deleted site') {
        Site::factory()->deleted()->create();
    }

    livewire(CreateSection::class)
        ->assertSuccessful()
        ->fillForm([
            'blueprint_id' => $blueprint->getKey(),
            'name' => $newData->name,
        ])
        ->assertSchemaStateSet([
            'name' => $newData->name,
            'blueprint_id' => $blueprint->getKey(),
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    assertDatabaseHas(Section::class, [
        'name' => $newData->name,
    ]);
})
    ->with(['default', 'with deleted site']);

test('create with translations', function (string $mode): void {
    $languages = Language::factory()->count(3)->create(['name' => "Cote d'Ivoire"]);
    $site = Site::factory()->state(['language_id' => $languages->first()->id])->withTranslations($languages)->create();

    $blueprint = (new ContentBlueprintFactory)->default()->create();
    assert($blueprint instanceof Blueprint);

    $newData = Section::factory()
        ->blueprint($blueprint)
        ->parent(Section::factory()->create())
        ->make();

    if ($mode === 'with deleted site') {
        Site::factory()->deleted()->create();
    }

    livewire(CreateSection::class)
        ->assertSuccessful()
        ->set('data.translations', [])
        ->fillForm([
            'blueprint_id' => $blueprint->getKey(),
            'name' => $newData->name,
            'parent_id' => $newData->parent?->id,
            'translations' => $site->languages
                ->mapWithKeys(
                    fn (Language $language): array => [
                        (string) Str::uuid() => [
                            'language_id' => $language->getKey(),
                            'title' => $newData->name . ' - ' . $language->name,
                            'content' => $newData->name . ' - ' . $language->name,
                        ],
                    ],
                )
                ->all(),
        ])
        ->assertSchemaStateSet([
            'name' => $newData->name,
            'blueprint_id' => $blueprint->getKey(),
            'parent_id' => $newData->parent?->id,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    assertDatabaseHas(Section::class, [
        'name' => $newData->name,
        'parent_id' => $newData->parent?->id,
        'blueprint_id' => $blueprint->getKey(),
    ]);

    $site->languages->each(
        fn (Language $language) => assertDatabaseHas(Translation::class, [
            'language_id' => $language->getKey(),
            'title' => $newData->name . ' - ' . $language->name,
            'content' => '<p>' . htmlspecialchars($newData->name . ' - ' . $language->name, ENT_QUOTES, 'UTF-8') . '</p>',
            'translatable_type' => 'section',
        ]),
    );
})
    ->with(['default', 'with deleted site']);

test('can search parent results', function (): void {
    $parent = Section::factory()->withTranslations()->create();

    $livewire = livewire(CreateSection::class);
    $instance = $livewire->instance();
    $configurator = $instance->getSchema($instance->getDefaultTestingSchemaName());
    $component = $configurator->getComponent('parent_id');

    $livewire->call('callSchemaComponentMethod', $component->getKey(), $parent->name)
        ->assertSuccessful();
});

test('text sent by a browser is stored the way the editor writes it', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->state(['language_id' => $language->id])->withTranslations(collect([$language]))->create();
    $blueprint = (new ContentBlueprintFactory)->default()->create();
    assert($blueprint instanceof Blueprint);
    $key = (string) Str::uuid();

    livewire(CreateSection::class)
        ->set('data.translations', [])
        ->fillForm([
            'blueprint_id' => $blueprint->getKey(),
            'name' => 'Typed section',
            'translations' => [$key => ['language_id' => $language->getKey(), 'title' => 'Typed section', 'content' => 'Before']],
        ])
        ->set("data.translations.{$key}.content", 'Fish & chips<script>alert(1)</script><img src="x" onerror="alert(1)">')
        ->call('create')
        ->assertHasNoFormErrors();

    $content = Translation::query()->where('translatable_type', 'section')->where('title', 'Typed section')->sole()->content;

    expect($content)->toStartWith('<p>')->toContain('Fish &amp; chips')->not->toContain('<script')->not->toContain('onerror');
});
