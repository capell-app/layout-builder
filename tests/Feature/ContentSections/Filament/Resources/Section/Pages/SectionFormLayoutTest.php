<?php

declare(strict_types=1);

use Capell\ContentSections\Database\Factories\ContentBlueprintFactory;
use Capell\ContentSections\Filament\Resources\Sections\Pages\CreateSection;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\DateTimePicker;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)
    ->group('content');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/**
 * @return list<Component>
 */
function sectionFormLayoutComponents(Schema $schema): array
{
    $components = [];

    foreach ($schema->getComponents(withHidden: false) as $component) {
        if (! $component instanceof Component) {
            continue;
        }

        $components[] = $component;

        foreach ($component->getChildSchemas() as $childSchema) {
            array_push($components, ...sectionFormLayoutComponents($childSchema));
        }
    }

    return $components;
}

function sectionFormLayoutSchema(Testable $page): Schema
{
    $instance = $page->assertSuccessful()->instance();
    throw_unless($instance instanceof CreateSection, RuntimeException::class, 'Expected the Create Section page.');
    $form = $instance->getSchema('form');
    throw_unless($form instanceof Schema, RuntimeException::class, 'Expected the section form schema.');

    return $form;
}

test('create section shows the shared Publish panel with a one-line date hint', function (): void {
    (new ContentBlueprintFactory)->default()->create();

    $page = livewire(CreateSection::class)
        ->assertSuccessful()
        ->assertSee(__('capell-layout-builder::sections.form.publish_on_hint'))
        ->assertDontSee(__('capell-admin::generic.visible_from_create_info'));

    $publish = collect(sectionFormLayoutComponents(sectionFormLayoutSchema($page)))
        ->first(fn (Component $component): bool => $component instanceof Section
            && $component->getHeading() === __('capell-admin::form.publish_setup'));

    expect($publish)->toBeInstanceOf(Section::class);
    throw_unless($publish instanceof Section, RuntimeException::class, 'Expected the Publish panel.');

    $dateFields = [];
    foreach ($publish->getChildSchemas() as $childSchema) {
        foreach (sectionFormLayoutComponents($childSchema) as $child) {
            if ($child instanceof DateTimePicker) {
                $dateFields[] = $child->getName();
            }
        }
    }

    expect($dateFields)->toBe(['visible_from']);
});
