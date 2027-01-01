<?php

declare(strict_types=1);

use Capell\ContentSections\Filament\Configurators\Sections\DefaultSectionConfigurator;
use Capell\ContentSections\Models\Section;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\EditWidget;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Fixtures\ShortRecordForm;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

require_once dirname(__DIR__, 8) . '/tests/Packages/Support/LibraryPictureSupport.php';

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    $this->actingAsAdmin();
    pickPicturesFromLibrary();
});

it('keeps the background picture that the editor takes from the library, and forgets it when there is to be none', function (): void {
    $picture = pictureFromLibrary('harbour');
    $widget = Widget::factory()->create(['meta' => ['type' => 'hero']]);

    Livewire::test(EditWidget::class, ['record' => $widget->getRouteKey()])
        ->set('data.background_mode', 'image')
        ->set('data.meta.background_image_id', pickedPicture($picture))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($widget->refresh()->meta)->toMatchArray(['background_image_id' => $picture, 'type' => 'hero']);

    Livewire::test(EditWidget::class, ['record' => $widget->getRouteKey()])
        // The form shows what is stored.
        ->assertSet('data.background_mode', 'image')
        ->set('data.background_mode', 'none')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($widget->refresh()->meta['background_image_id'] ?? null)->toBeNull();
});

it('keeps the picture chosen in the short form of a section, beside the settings that this form does not show', function (): void {
    $picture = pictureFromLibrary('boats');
    $section = Section::factory()->create(['meta' => ['variant' => 'wide']]);

    Livewire::test(ShortRecordForm::class, ['record' => $section, 'configurator' => DefaultSectionConfigurator::class])
        ->set('data.meta.image_id', pickedPicture($picture))
        ->call('save')
        ->assertHasNoErrors();

    expect($section->refresh()->meta)->toMatchArray(['image_id' => $picture, 'variant' => 'wide']);
});
