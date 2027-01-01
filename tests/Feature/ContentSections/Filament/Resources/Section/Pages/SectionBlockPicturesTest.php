<?php

declare(strict_types=1);

use Capell\ContentSections\Actions\ReplicateContentAction;
use Capell\ContentSections\Filament\Resources\Sections\Pages\EditSection;
use Capell\ContentSections\Models\Section;
use Capell\ContentSections\Support\SectionPublicLayoutWidgetPayloadContributor;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Creator\TypeCreator;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)
    ->group('content');

beforeEach(function (): void {
    test()->actingAsAdmin();
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $this->languages = Language::factory()->count(2)->create();
    Site::factory()->state(['language_id' => $this->languages->first()->getKey()])->withTranslations($this->languages)->create();

    (new TypeCreator)->create('section');
});

/** @param  iterable<Language>  $languages */
function sectionOfTwoBlocks(iterable $languages): Section
{
    $section = Section::factory()
        ->blueprint(Blueprint::query()->where('type', 'section')->where('key', 'builder')->sole())
        ->create(['visible_from' => now()->subDay(), 'visible_until' => null]);

    foreach ($languages as $language) {
        $section->translations()->create([
            'language_id' => $language->getKey(),
            'title' => 'Fish',
            'content' => [
                ['type' => 'content', 'data' => ['content' => '<p>First words</p>']],
                ['type' => 'content', 'data' => ['content' => '<p>Second words</p>']],
            ],
        ]);
    }

    return $section;
}

/** Chooses a picture in every block of every language, named after its place. */
function choosePicturesInBlocks(Testable $editor): void
{
    foreach ($editor->get('data.translations') as $key => $translation) {
        foreach (array_keys(array_values($translation['content'])) as $place) {
            $block = array_keys($translation['content'])[$place];

            $editor->set(
                sprintf('data.translations.%s.content.%s.data.media', $key, $block),
                [UploadedFile::fake()->image(sprintf('language-%s-block-%s.jpg', $translation['language_id'], $place), 40, 30)],
            );
        }
    }
}

function sectionVisitorHtml(Section $section, Language $language): string
{
    $section = Section::query()->whereKey($section->getKey())->sole();
    $section->load('blueprint');
    $section->setRelation('translation', $section->translations()->where('language_id', $language->getKey())->sole());

    $widget = (new Widget)->setRelation('assets', collect([(new WidgetAsset)->setRelation('asset', $section)]));

    return (string) resolve(SectionPublicLayoutWidgetPayloadContributor::class)->html($widget, new Page, $language, 'main', 1);
}

it('shows each content block its own picture, in its place, in every language', function (): void {
    $section = sectionOfTwoBlocks($this->languages);
    $editor = livewire(EditSection::class, ['record' => $section->getRouteKey()]);

    choosePicturesInBlocks($editor);
    $editor->call('save')->assertHasNoFormErrors();

    foreach ($this->languages as $language) {
        $html = sectionVisitorHtml($section, $language);
        $own = fn (int $place): string => sprintf('<img[^>]*src="[^"]*language-%s-block-%s[^"]*"[^>]*>', $language->getKey(), $place);
        $name = static fn (int $place): string => sprintf('language-%s-block-%s', $language->getKey(), $place);

        preg_match_all('/<img[^>]*>/', $html, $pictures);
        $translation = $section->translations()->where('language_id', $language->getKey())->sole();
        $stored = Media::query()->whereMorphedTo('model', $translation)->get()->keyBy('name');

        expect($pictures[0])->toHaveCount(2)
            ->and($pictures[0][0])->toContain(pathinfo((string) $stored->get($name(0))?->file_name, PATHINFO_FILENAME))->toContain('width="40"')->toContain('height="30"')
            ->and($pictures[0][1])->toContain(pathinfo((string) $stored->get($name(1))?->file_name, PATHINFO_FILENAME))
            ->and(strpos($html, $pictures[0][0]))->toBeLessThan((int) strpos($html, 'First words'))
            ->and(strpos($html, 'First words'))->toBeLessThan((int) strpos($html, $pictures[0][1]))
            ->and(strpos($html, $pictures[0][1]))->toBeLessThan((int) strpos($html, 'Second words'))
            ->and($html)->not->toContain('instance_id');
    }
});

it('shows a picture stored before blocks were named in every block, below the words where chosen', function (): void {
    $section = sectionOfTwoBlocks($this->languages);
    $language = $this->languages->first();
    /** @var Translation $translation */
    $translation = $section->translations()->where('language_id', $language->getKey())->sole();
    $content = (array) $translation->content;
    data_set($content, '1.data.mediaOrdering', 'after');
    $translation->forceFill(['content' => $content])->save();
    $translation->addMedia(UploadedFile::fake()->image('before.jpg', 2400, 1200))
        ->withResponsiveImages()
        ->toMediaCollection('media', 'public');

    $html = sectionVisitorHtml($section, $language);
    preg_match_all('/<img[^>]*>/', $html, $pictures, PREG_OFFSET_CAPTURE);

    expect($pictures[0])->toHaveCount(2)
        ->and($pictures[0][0][1])->toBeLessThan((int) strpos($html, 'First words'))
        ->and($pictures[0][1][1])->toBeGreaterThan((int) strpos($html, 'Second words'))
        // A phone is not sent the upload itself.
        ->and($pictures[0][0][0])->toContain('srcset=')->toContain('responsive-images');
});

it('keeps the pictures of the blocks on a copy of the section', function (): void {
    $section = sectionOfTwoBlocks($this->languages);
    $editor = livewire(EditSection::class, ['record' => $section->getRouteKey()]);
    choosePicturesInBlocks($editor);
    $editor->call('save')->assertHasNoFormErrors();

    $copy = ReplicateContentAction::run($section, ['name' => 'Fish again']);

    foreach ($this->languages as $language) {
        preg_match_all('/<img[^>]*>/', sectionVisitorHtml($copy, $language), $pictures);

        expect($pictures[0])->toHaveCount(2)
            ->and($pictures[0][0])->toContain('/storage/')
            ->and($pictures[0][0])->not->toBe($pictures[0][1]);
    }

    // Each has files of its own: deleting the original's must not take the copy's.
    expect(Media::query()->count())->toBe(8);
});

it('puts the picture beside the words or above and below them, as chosen', function (?string $alignment, ?string $position, string $side, bool $wordsFirst): void {
    $section = sectionOfTwoBlocks($this->languages);
    $language = $this->languages->first();
    /** @var Translation $translation */
    $translation = $section->translations()->where('language_id', $language->getKey())->sole();
    $content = (array) $translation->content;
    data_set($content, '0.data.mediaAlign', $alignment);
    data_set($content, '0.data.mediaOrdering', $position);
    $translation->forceFill(['content' => $content])->save();
    $translation->addMedia(UploadedFile::fake()->image('boat.jpg', 40, 30))->toMediaCollection('media', 'public');

    $html = sectionVisitorHtml($section, $language);

    preg_match('/<div class="capell-block([^"]*)">(.*?)First words/s', $html, $block);

    expect($block)->not->toBeEmpty()
        ->and(trim($block[1] ?? ''))->toBe($side)
        ->and(! str_contains($block[2] ?? '', '<img'))->toBe($wordsFirst)
        // Nothing of the way the place is marked while the words are cleaned is left.
        ->and($html)->not->toContain('capell-block-mark');
})->with([
    'nothing chosen' => [null, null, '', false],
    'before' => [null, 'before', '', false],
    'after' => [null, 'after', '', true],
    'top wins over after' => ['top', 'after', 'capell-block-top', false],
    'bottom' => ['bottom', 'before', 'capell-block-bottom', true],
    'left' => ['left', 'before', 'capell-block-left', false],
    'right' => ['right', 'before', 'capell-block-right', false],
    'right, below on a phone' => ['right', 'after', 'capell-block-right', true],
]);
