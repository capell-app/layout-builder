<?php

declare(strict_types=1);

use Capell\ContentSections\Actions\CreateHeroContentBlueprintAction;
use Capell\ContentSections\Actions\EnsureSectionBlueprintForKeyAction;
use Capell\ContentSections\Actions\RegisterDefaultSectionsAction;
use Capell\ContentSections\Enums\ActionLinkEnum;
use Capell\ContentSections\Filament\Components\Forms\AssetsRepeater;
use Capell\ContentSections\Filament\Resources\Sections\Pages\EditSection;
use Capell\ContentSections\Filament\Resources\Sections\Pages\ListSections;
use Capell\ContentSections\Models\Section;
use Capell\ContentSections\Support\SectionPublicLayoutWidgetPayloadContributor;
use Capell\ContentSections\Support\SectionRegistry;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Creator\TypeCreator;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)
    ->group('content');

/** The window's form as it stands now. */
function sectionWindow(Testable $window): Schema
{
    $list = $window->instance();
    assert($list instanceof ListSections);
    $schema = $list->getSchema('mountedActionSchema0');
    assert($schema instanceof Schema);

    return $schema;
}

/**
 * Writes words into every text field the form shows, adding one entry to each list.
 *
 * @return list<string> The words written
 */
function writeInEveryField(Testable $window, Schema $schema): array
{
    $written = [];

    foreach ($schema->getComponents(withActions: false) as $component) {
        // Words for a link to a related page are only offered once a page is chosen.
        if ($component instanceof TextInput && Str::endsWith((string) $component->getStatePath(), '.link_text')) {
            continue;
        }

        // Pickers of existing things take no words.
        if ($component instanceof AssetsRepeater || ($component instanceof Repeater && $component->getName() === 'related')) {
            continue;
        }

        if ($component instanceof Repeater) {
            $path = (string) $component->getStatePath();
            $rows = data_get($window->instance(), $path);

            if (! is_array($rows) || $rows === []) {
                $window->set($path, [(string) Str::uuid() => []]);
                $component = sectionWindow($window)->getComponentByStatePath($path, withAbsoluteStatePath: true);
            }

            // A link asks for its kind first, and only then shows where it goes.
            if ($component?->getName() === 'actions') {
                assert($component instanceof Repeater);

                foreach (array_keys($component->getItems()) as $key) {
                    $window->set("{$path}.{$key}.type", ActionLinkEnum::Link->value);
                }

                $component = sectionWindow($window)->getComponentByStatePath($path, withAbsoluteStatePath: true);
            }

            assert($component instanceof Repeater);

            foreach ($component->getItems() as $item) {
                array_push($written, ...writeInEveryField($window, $item));
            }

            continue;
        }

        if ($component instanceof TextInput || $component instanceof Textarea || $component instanceof RichEditor) {
            if ($component->getName() !== 'name' || Str::contains((string) $component->getStatePath(), '.meta.')) {
                $words = 'Word' . Str::random(10);
                $window->set($component->getStatePath(), $words);
                $written[] = $words;
            }

            continue;
        }

        if ($component instanceof Field) {
            continue;
        }

        if (! $component instanceof Component) {
            continue;
        }

        foreach ($component->getChildSchemas() as $child) {
            array_push($written, ...writeInEveryField($window, $child));
        }
    }

    return $written;
}

it('keeps and shows to visitors everything written and chosen in the new section window, for every type', function (): void {
    test()->actingAsAdmin();
    Storage::fake('public');
    $language = Language::factory()->create();
    Site::factory()->state(['language_id' => $language->getKey()])->withTranslations(collect([$language]))->create();

    (new TypeCreator)->create('section');
    CreateHeroContentBlueprintAction::run();
    $registry = resolve(SectionRegistry::class);
    RegisterDefaultSectionsAction::run($registry);

    foreach ($registry->all() as $definition) {
        EnsureSectionBlueprintForKeyAction::run($definition->key);
    }

    $problems = [];

    foreach (Blueprint::query()->where('type', 'section')->get() as $type) {
        Section::query()->forceDelete();

        try {
            $window = livewire(ListSections::class)
                ->mountAction('create')
                ->set('mountedActions.0.data.name', 'Fish')
                ->set('mountedActions.0.data.blueprint_id', $type->getKey());

            $written = writeInEveryField($window, sectionWindow($window));
            $hasPicture = chooseSectionPicture($window, sectionWindow($window));

            $window->callMountedAction()->assertHasNoErrors();

            $section = Section::query()->sole();

            livewire(EditSection::class, ['record' => $section->getRouteKey()])
                ->assertSuccessful()
                ->call('save')
                ->assertHasNoFormErrors();

            $section = Section::query()->sole()->load('blueprint');
            $translation = $section->translations()->first();
            $section->setRelation('translation', $translation);

            $stored = json_encode([$section->meta, $translation?->getAttributes()]);
            $asset = (new WidgetAsset)->setRelation('asset', $section);
            $widget = (new Widget)->setRelation('assets', collect([$asset]));
            $shown = (string) resolve(SectionPublicLayoutWidgetPayloadContributor::class)
                ->html($widget, new Page, $language, 'main', 1);

            $picture = $section->getFirstMedia('image');

            // The picture of a content block is kept with the text of its language.
            $blockPicture = $translation?->getFirstMedia('media');

            if ($hasPicture && $section->media()->count() === 0 && $blockPicture === null) {
                $problems[] = "{$type->key}: picture not stored";
            } elseif ($picture !== null && ! str_contains($shown, 'src="' . $picture->getUrl() . '"')) {
                $problems[] = "{$type->key}: picture not shown";
            } elseif ($blockPicture !== null && ! str_contains($shown, '<img')) {
                $problems[] = "{$type->key}: picture of a block not shown";
            } elseif ($picture === null && $blockPicture === null && str_contains($shown, '<img')) {
                $problems[] = "{$type->key}: a picture nobody chose";
            }

            foreach ($written as $index => $words) {
                if (! str_contains((string) $stored, $words)) {
                    $problems[] = "{$type->key}: field {$index} not stored";
                } elseif (! str_contains($shown, $words)) {
                    $problems[] = "{$type->key}: field {$index} not shown " . $words . ' ' . json_encode($section->meta);
                }
            }
        } catch (Throwable $throwable) {
            $problems[] = $type->key . ': ' . Str::limit($throwable->getMessage(), 250);
        }
    }

    expect($problems)->toBe([]);
});

/** Chooses a picture where the form offers one. */
function chooseSectionPicture(Testable $window, Schema $schema): bool
{
    foreach ($schema->getFlatFields() as $field) {
        if ($field instanceof BaseFileUpload) {
            $window->set((string) $field->getStatePath(), [UploadedFile::fake()->image('boat.jpg')]);

            return true;
        }
    }

    return false;
}

/** What a visitor gets of the only section there is. */
function onlySectionAsShown(Language $language): string
{
    $section = Section::query()->sole()->load('blueprint');
    $section->setRelation('translation', $section->translations()->first());

    $widget = (new Widget)->setRelation('assets', collect([(new WidgetAsset)->setRelation('asset', $section)]));

    return (string) resolve(SectionPublicLayoutWidgetPayloadContributor::class)->html($widget, new Page, $language, 'main', 1);
}

/**
 * What of the words, the picture and the site is no longer there, or nothing.
 *
 * @param  list<string>  $written
 *
 * @phpstan-impure
 */
function sectionLosses(array $written, Language $language, int $siteId, bool $hasPicture): string
{
    $words = lostSectionWords($written, $language);
    $pictures = DB::table('media')->count();

    if ($words === [] && Section::query()->sole()->site_id === $siteId && $pictures === ($hasPicture ? 1 : 0)) {
        return '';
    }

    return 'lost ' . implode(' ', $words) . ", pictures {$pictures}";
}

/**
 * The words that are no longer stored or shown.
 *
 * @param  list<string>  $written
 * @return list<string>
 *
 * @phpstan-impure
 */
function lostSectionWords(array $written, Language $language): array
{
    $section = Section::query()->sole();
    $stored = (string) json_encode([$section->meta, $section->translations()->first()?->getAttributes()]);
    $shown = onlySectionAsShown($language);

    return array_values(array_filter($written, static fn (string $words): bool => ! str_contains($stored, $words) || ! str_contains($shown, $words)));
}

it('loses no words, picture or site through any change from one type to another', function (): void {
    test()->actingAsAdmin();
    Storage::fake('public');
    $language = Language::factory()->create();
    $site = Site::factory()->state(['language_id' => $language->getKey()])->withTranslations(collect([$language]))->create();

    (new TypeCreator)->create('section');
    CreateHeroContentBlueprintAction::run();
    $registry = resolve(SectionRegistry::class);
    RegisterDefaultSectionsAction::run($registry);

    foreach ($registry->all() as $definition) {
        EnsureSectionBlueprintForKeyAction::run($definition->key);
    }

    $types = Blueprint::query()->where('type', 'section')->get()->keyBy('id');
    $problems = [];

    foreach ($types as $from) {
        Section::query()->forceDelete();
        DB::table('media')->delete();
        $change = "{$from->key}";

        try {
            // While the section is new: everything written, then every other type and back again.
            $window = livewire(ListSections::class)
                ->mountAction('create')
                ->set('mountedActions.0.data.name', 'Fish')
                ->set('mountedActions.0.data.blueprint_id', $from->getKey());
            $written = writeInEveryField($window, sectionWindow($window));
            $window->set('mountedActions.0.data.site_id', $site->getKey());
            $hasPicture = chooseSectionPicture($window, sectionWindow($window));

            foreach ($types->except([$from->id]) as $to) {
                $change = "new {$from->key} to {$to->key} and back";
                $window->set('mountedActions.0.data.blueprint_id', $to->getKey())
                    ->set('mountedActions.0.data.blueprint_id', $from->getKey());
            }

            $change = "new {$from->key}";
            $window->callMountedAction()->assertHasNoErrors();

            $lost = sectionLosses($written, $language, (int) $site->getKey(), $hasPicture);

            if ($lost !== '') {
                $problems[] = "{$change}: {$lost}";

                continue;
            }

            if (str_contains((string) json_encode(Section::query()->sole()->meta), '_of_another_type')) {
                $problems[] = "{$change}: kept-aside values were saved";
            }

            // Once it exists: every type it is offered, saved, opened and taken back.
            $section = Section::query()->sole();
            $editor = livewire(EditSection::class, ['record' => $section->getRouteKey()]);
            $editorPage = $editor->instance();
            assert($editorPage instanceof EditSection);
            $select = $editorPage->getSchema('form')?->getComponentByStatePath('data.blueprint_id', withAbsoluteStatePath: true);
            assert($select instanceof Select);
            $offered = array_diff(array_map(intval(...), array_keys($select->getOptions())), [(int) $from->id]);

            foreach ($offered as $toId) {
                foreach ([$toId, (int) $from->id] as $typeId) {
                    $change = "saved {$from->key} " . ($typeId === $toId ? 'to' : 'back from') . " {$types->get($toId)?->key}";

                    livewire(EditSection::class, ['record' => $section->getRouteKey()])
                        ->set('data.blueprint_id', $typeId)
                        ->call('save')
                        ->assertHasNoFormErrors();

                    // A visitor is served the page whatever type it has at the moment.
                    onlySectionAsShown($language);
                }

                $lost = sectionLosses($written, $language, (int) $site->getKey(), $hasPicture);

                if ($lost !== '') {
                    $problems[] = "{$change}: {$lost}";

                    break;
                }
            }
        } catch (Throwable $throwable) {
            $problems[] = $change . ': ' . Str::limit($throwable->getMessage(), 250);
        }
    }

    expect($problems)->toBe([]);
});
