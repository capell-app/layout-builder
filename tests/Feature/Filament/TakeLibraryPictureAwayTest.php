<?php

declare(strict_types=1);

use Capell\Admin\Filament\Configurators\Pages\LandingPageConfigurator;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\ContentSections\Filament\Configurators\Sections\DefaultSectionConfigurator;
use Capell\ContentSections\Filament\Resources\Sections\Pages\EditSection;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\EditWidget;
use Capell\LayoutBuilder\Models\Widget;
use Capell\PublishingStudio\Support\WorkspaceSchema;
use Capell\Tests\Fixtures\ShortRecordForm;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\Model;
use Livewire\Livewire;

require_once dirname(__DIR__, 5) . '/tests/Packages/Support/LibraryPictureSupport.php';

uses(CreatesAdminUser::class);

// The section tests boot Publishing Studio, which remembers its tables for the rest of the run. There are none here.
// Outcome: an editor can take a picture away and save on a site without Publishing Studio's tables.
beforeEach(function (): void {
    new ReflectionProperty(WorkspaceSchema::class, 'tableExists')->setValue(null, []);
    new ReflectionProperty(WorkspaceSchema::class, 'columnExists')->setValue(null, []);
});

it('takes a library picture away from visitors when the editor takes it away and saves', function (Closure $record, string $place, string $relation, string $screen, array $asked = [], ?string $change = null): void {
    $this->actingAsAdmin();
    $picture = pictureFromLibrary('harbour');
    pickPicturesWithTheLibraryPicker();
    $record = $record(['kept' => 'yes', $place => $picture]);
    throw_unless($record instanceof Model, RuntimeException::class);
    expect($record->refresh()->{$relation}?->getKey())->toBe($picture);

    $form = Livewire::test($screen, $screen === ShortRecordForm::class ? ['record' => $record, ...$asked] : ['record' => $record->getRouteKey()]);
    // The form shows the stored picture, so there is something to take away.
    expect(data_get(array_values((array) $form->get('data.meta.' . $place)), '0.id'))->toBe($picture);

    $change === null ? $form->set('data.meta.' . $place, []) : $form->set($change, 'none');
    $form->call('save')->assertHasNoErrors();

    $stored = $record->newQueryWithoutScopes()->whereKey($record->getKey())->sole();
    expect($stored->{$relation})->toBeNull()
        ->and(data_get($stored->getAttribute('meta'), 'kept'))->toBe('yes');
})->with([
    'picture of a widget' => [static fn (array $meta) => Widget::factory()->create(['meta' => $meta]), 'image_id', 'image', EditWidget::class],
    'background of a widget' => [static fn (array $meta) => Widget::factory()->create(['meta' => $meta]), 'background_image_id', 'backgroundImage', EditWidget::class],
    'background of a widget set to none' => [static fn (array $meta) => Widget::factory()->create(['meta' => $meta]), 'background_image_id', 'backgroundImage', EditWidget::class, [], 'data.background_mode'],
    'picture of a section' => [static fn (array $meta) => Section::factory()->create(['meta' => $meta]), 'image_id', 'image', EditSection::class],
    'short form of a section' => [static fn (array $meta) => Section::factory()->create(['meta' => $meta]), 'image_id', 'image', ShortRecordForm::class, ['configurator' => DefaultSectionConfigurator::class]],
    'picture of a page' => [static fn (array $meta) => Page::factory()->withTranslations()->create(['meta' => ['image_source' => ['type' => 'media'], ...$meta]]), 'image_id', 'image', EditPage::class],
    'short form of a landing page' => [static fn (array $meta) => Page::factory()->withTranslations()->create(['meta' => $meta]), 'image_id', 'image', ShortRecordForm::class, ['configurator' => LandingPageConfigurator::class]],
    'logo of a site' => [static fn (array $meta) => Site::factory()->withTranslations()->create(['meta' => $meta]), 'logo_id', 'logo', EditSite::class],
    'logo of a site for dark backgrounds' => [static fn (array $meta) => Site::factory()->withTranslations()->create(['meta' => $meta]), 'logo_inverted_id', 'logoInverted', EditSite::class],
    'picture of a site for shared links' => [static fn (array $meta) => Site::factory()->withTranslations()->create(['meta' => $meta]), 'image_id', 'image', EditSite::class],
]);
