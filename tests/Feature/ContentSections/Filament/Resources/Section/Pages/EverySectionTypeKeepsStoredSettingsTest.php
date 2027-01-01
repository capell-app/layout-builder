<?php

declare(strict_types=1);

use Capell\ContentSections\Enums\SectionConfiguratorEnum;
use Capell\ContentSections\Filament\Resources\Sections\Pages\EditSection;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)->group('content');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

function sectionOfTypeWithHiddenSettings(SectionConfiguratorEnum $type): Section
{
    $blueprint = Blueprint::factory()->type('section')->create(['key' => 'kept-' . strtolower($type->name), 'admin' => ['configurator' => $type->name]]);

    return Section::factory()->blueprint($blueprint)->create(['name' => 'Before', 'meta' => ['linked_pageable_type' => 'page', 'linked_pageable_id' => 7, 'variant' => 'wide']]);
}

it('keeps what is stored with a section of any type and not shown in its form', function (SectionConfiguratorEnum $type): void {
    $section = sectionOfTypeWithHiddenSettings($type);

    livewire(EditSection::class, ['record' => $section->getRouteKey()])
        ->fillForm(['name' => 'After'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($section->refresh()->name)->toBe('After')
        ->and($section->meta)->toMatchArray(['linked_pageable_type' => 'page', 'linked_pageable_id' => 7, 'variant' => 'wide']);
})->with(SectionConfiguratorEnum::cases());

it('takes the company of a testimonial away when the editor clears it', function (): void {
    $section = sectionOfTypeWithHiddenSettings(SectionConfiguratorEnum::Testimonial);
    $section->update(['meta' => ['variant' => 'wide', 'company' => 'Old company', 'position' => 'Director']]);

    livewire(EditSection::class, ['record' => $section->getRouteKey()])
        ->assertFormSet(['meta.company' => 'Old company'])
        ->fillForm(['meta.company' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($section->refresh()->meta['company'] ?? null)->toBeNull()
        ->and($section->meta)->toMatchArray(['position' => 'Director', 'variant' => 'wide']);
});

it('keeps what is stored with a testimonial or a page when it is edited in the window of the layout editor', function (string $type): void {
    $item = $type === 'page'
        ? Page::factory()->withTranslations()->create(['name' => 'Before', 'meta' => ['kept_by' => 'an extension']])
        : sectionOfTypeWithHiddenSettings(SectionConfiguratorEnum::Testimonial);
    $stored = $item->meta;
    $widget = Widget::factory()->create(['key' => 'featured']);
    WidgetAsset::factory()->widget($widget)->asset($item)->occurrence(1)->create(['order' => 1]);
    $layout = Layout::factory()->create(['containers' => ['main' => ['widgets' => [['widget_key' => $widget->key, 'occurrence' => 1]]]]]);

    livewire(LayoutBuilder::class, ['layout' => $layout])
        ->callAction('editWidgetAsset', data: ['asset' => ['name' => 'After']], arguments: ['containerKey' => 'main', 'widgetIndex' => 0, 'index' => 0, 'type' => $type])
        ->assertHasNoActionErrors();

    expect($item::query()->withoutGlobalScopes()->where('name', 'After')->sole()->meta)->toMatchArray($stored);
})->with(['section', 'page']);
