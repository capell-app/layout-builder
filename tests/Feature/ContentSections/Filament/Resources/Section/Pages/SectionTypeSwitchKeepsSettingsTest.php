<?php

declare(strict_types=1);

use Capell\ContentSections\Actions\EnsureSectionBlueprintForKeyAction;
use Capell\ContentSections\Filament\Resources\Sections\Pages\EditSection;
use Capell\ContentSections\Filament\Resources\Sections\Pages\ListSections;
use Capell\ContentSections\Models\Section;
use Capell\ContentSections\Support\SectionPublicLayoutWidgetPayloadContributor;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Creator\TypeCreator;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)
    ->group('content');

beforeEach(function (): void {
    test()->actingAsAdmin();

    $this->language = Language::factory()->create();
    $this->site = Site::factory()->state(['language_id' => $this->language->getKey()])->withTranslations(collect([$this->language]))->create();
    (new TypeCreator)->create('section');
});

function switchSectionType(string $key): Blueprint
{
    return $key === 'default'
        ? Blueprint::query()->where('type', 'section')->where('key', 'default')->sole()
        : EnsureSectionBlueprintForKeyAction::run($key);
}

function switchSectionWindow(string $type): Testable
{
    return livewire(ListSections::class)
        ->mountAction('create')
        ->set('mountedActions.0.data.name', 'Fish')
        ->set('mountedActions.0.data.blueprint_id', switchSectionType($type)->getKey());
}

/** @param  array<string, mixed>  $meta */
function switchedLiveSection(string $type, Language $language, ?string $content, array $meta = []): Section
{
    $section = Section::factory()->blueprint(switchSectionType($type))->create([
        'name' => 'Internal name', 'meta' => $meta, 'visible_from' => now()->subDay(), 'visible_until' => null,
    ]);
    $section->translations()->create(['language_id' => $language->getKey(), 'title' => 'Internal title', 'content' => $content]);

    return $section;
}

function switchedSectionAsVisitor(Section $section, Language $language): string
{
    $section->load('blueprint')->setRelation('translation', $section->translations()->first());
    $asset = (new WidgetAsset)->setRelation('asset', $section);
    $widget = (new Widget)->setRelation('assets', collect([$asset]));

    return (string) resolve(SectionPublicLayoutWidgetPayloadContributor::class)->html($widget, new Page, $language, 'main', 1);
}

it('changes a new section between types that use one name for a number and a list', function (string $from): void {
    $window = switchSectionWindow($from);

    // There, back, and there again: the value put aside must still be where the next change looks for it.
    foreach (['comparison', $from, 'comparison'] as $to) {
        $window->set('mountedActions.0.data.blueprint_id', switchSectionType($to)->getKey());
    }

    $window->assertSuccessful()
        ->callMountedAction()
        ->assertHasNoErrors();

    expect(data_get(Section::query()->sole()->meta, 'columns'))->toBe([]);
})->with(['features', 'logos', 'stats', 'team']);

it('keeps a list that the other type could not show, for when the first type is chosen again', function (): void {
    $window = switchSectionWindow('comparison')
        ->set('mountedActions.0.data.meta.columns', ['a1b2' => ['heading' => 'Basic']])
        ->set('mountedActions.0.data.blueprint_id', switchSectionType('features')->getKey());

    expect((string) $window->get('mountedActions.0.data.meta.columns'))->toBe('3');

    $window->set('mountedActions.0.data.blueprint_id', switchSectionType('comparison')->getKey())
        ->callMountedAction()
        ->assertHasNoErrors();

    expect(data_get(Section::query()->sole()->meta, 'columns.0.heading'))->toBe('Basic');
});

it('opens an existing section after its type was changed from a number of columns to a list', function (): void {
    $section = switchedLiveSection('features', $this->language, '<p>Fresh fish</p>', ['columns' => '3']);

    livewire(EditSection::class, ['record' => $section->getRouteKey()])
        ->set('data.blueprint_id', switchSectionType('comparison')->getKey())
        ->call('save')
        ->assertHasNoFormErrors();

    livewire(EditSection::class, ['record' => $section->getRouteKey()])->assertSuccessful();
});

it('keeps the picture and the site chosen before the type', function (string $to, bool $hasPicture): void {
    Storage::fake('public');

    switchSectionWindow('default')
        ->set('mountedActions.0.data.site_id', $this->site->getKey())
        ->set('mountedActions.0.data.image', [UploadedFile::fake()->image('boat.jpg')])
        ->set('mountedActions.0.data.blueprint_id', switchSectionType($to)->getKey())
        ->callMountedAction()
        ->assertHasNoErrors();

    expect(Section::query()->sole()->site_id)->toBe($this->site->getKey())
        ->and(DB::table('media')->count())->toBe($hasPicture ? 1 : 0);
})->with([['hero', true], ['testimonial', true], ['call_to_action', true], ['accordion', false]]);

it('does not show visitors the title of a divider without text', function (): void {
    expect(switchedSectionAsVisitor(switchedLiveSection('divider', $this->language, null), $this->language))
        ->toContain('section-divider')
        ->not->toContain('Internal');
});

it('shows no empty button for a hero link without words', function (): void {
    $section = switchedLiveSection('hero', $this->language, '<p>Fresh fish</p>', ['actions' => [['type' => 'link', 'url' => 'https://example.com', 'label' => null]]]);

    expect(switchedSectionAsVisitor($section, $this->language))
        ->toContain('Fresh fish')
        ->not->toContain('https://example.com');
});

it('takes an existing section to a comparison and back without an error or a lost column', function (string $type): void {
    $columns = [['heading' => 'Basic plan', 'description' => 'For one boat']];
    $section = switchedLiveSection('comparison', $this->language, '<p>Fresh fish</p>', ['columns' => $columns]);
    $change = function (string $to) use ($section): void {
        livewire(EditSection::class, ['record' => $section->getRouteKey()])
            ->assertSuccessful()
            ->set('data.blueprint_id', switchSectionType($to)->getKey())
            ->call('save')
            ->assertHasNoFormErrors();
    };

    $change($type);

    expect(switchedSectionAsVisitor($section->refresh(), $this->language))->toContain('Fresh fish');

    // Opened and saved again as the other type, then taken back.
    $change($type);
    $change('comparison');

    livewire(EditSection::class, ['record' => $section->getRouteKey()])->assertSuccessful()->call('save')->assertHasNoFormErrors();

    expect(switchedSectionAsVisitor($section->refresh(), $this->language))->toContain('Basic plan')->toContain('For one boat');
})->with(['features', 'logos', 'stats', 'team']);

it('keeps the words of a testimonial apart where its text has paragraphs or a list', function (): void {
    $section = switchedLiveSection('testimonial', $this->language, '<p>Fresh fish</p><ul><li>Cod</li><li>Plaice</li></ul>');

    expect(switchedSectionAsVisitor($section, $this->language))->toContain("Fresh fish\nCod\nPlaice");
});
