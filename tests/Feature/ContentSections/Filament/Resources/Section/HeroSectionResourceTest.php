<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Tests\Feature\ContentSections\Filament\Resources\Section;

use Capell\ContentSections\Actions\CreateHeroContentBlueprintAction;
use Capell\ContentSections\Enums\ActionLinkEnum;
use Capell\ContentSections\Enums\SectionConfiguratorEnum;
use Capell\ContentSections\Filament\Resources\Sections\Pages\EditSection;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Page;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)
    ->group('content');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('edits the hero content via Filament', function (): void {
    $blueprint = CreateHeroContentBlueprintAction::run();
    $section = Section::factory()->blueprint($blueprint)
        ->state([
            'name' => 'Hero Content',
        ])
        ->create();

    livewire(EditSection::class, [
        'record' => $section->getRouteKey(),
    ])
        ->assertSuccessful()
        ->fillForm([
            'name' => 'Updated Hero Content',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $section->refresh();

    expect($section)
        ->toBeInstanceOf(Section::class)
        ->name->toBe('Updated Hero Content');

    $blueprint = $section->blueprint;

    expect($blueprint->key)
        ->toBe('hero');

    expect($blueprint->admin['configurator'] ?? null)
        ->toBe(SectionConfiguratorEnum::Hero->name);
});

it('validates edit hero content', function (): void {
    $blueprint = CreateHeroContentBlueprintAction::run();
    $section = Section::factory()->blueprint($blueprint)
        ->state([
            'name' => 'Hero Content',
        ])
        ->create();

    livewire(EditSection::class, [
        'record' => $section->getRouteKey(),
    ])
        ->assertSuccessful()
        ->fillForm([
            'name' => '',
        ])
        ->call('save')
        ->assertHasFormErrors([
            'name' => 'required',
        ]);
});

it('saves hero action types labels and urls', function (): void {
    $blueprint = CreateHeroContentBlueprintAction::run();
    $section = Section::factory()->blueprint($blueprint)
        ->state([
            'name' => 'Hero Content',
        ])
        ->create();

    livewire(EditSection::class, [
        'record' => $section->getRouteKey(),
    ])
        ->assertSuccessful()
        ->fillForm([
            'meta' => [
                'actions' => [
                    [
                        'type' => ActionLinkEnum::Link->value,
                        'label' => 'Start a project',
                        'url' => 'https://capell.test/start',
                    ],
                    [
                        'type' => ActionLinkEnum::Link->value,
                        'label' => 'View examples',
                        'url' => '/examples',
                    ],
                ],
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $actionMeta = $section->refresh()->meta['actions'] ?? [];
    $actions = collect(is_array($actionMeta) ? $actionMeta : [])
        ->map(fn (array $action): array => [
            'type' => $action['type'] ?? null,
            'label' => $action['label'] ?? null,
            'url' => $action['url'] ?? null,
        ])
        ->all();

    expect($actions)
        ->toBe([
            [
                'type' => ActionLinkEnum::Link->value,
                'label' => 'Start a project',
                'url' => 'https://capell.test/start',
            ],
            [
                'type' => ActionLinkEnum::Link->value,
                'label' => 'View examples',
                'url' => '/examples',
            ],
        ]);
});

it('adds an item of the chosen type from the add menu', function (): void {
    // Bug caught: the menu sent no type with the click, and the screen answered with a server error.
    $section = Section::factory()->blueprint(CreateHeroContentBlueprintAction::run())->create();
    $screen = livewire(EditSection::class, ['record' => $section->getRouteKey()]);

    // Send what the rendered menu sends.
    preg_match_all('/mountAction\(\'add_asset\', JSON\.parse\(\'(.+?)\'\), JSON\.parse\(\'(.+?)\'\)\)/', html_entity_decode($screen->html(), ENT_QUOTES), $clicks);
    $plain = static fn (array $sent): array => str_replace('\u0022', '"', $sent);
    $choices = array_combine($plain($clicks[1]), $plain($clicks[2]));
    $context = (array) json_decode($choices['{"asset_type":"section"}'] ?? '', true);
    expect($choices)->toHaveKeys(['{"asset_type":"section"}', '{"asset_type":"page"}']);

    $screen->call('mountAction', 'add_asset', ['asset_type' => 'section'], $context)->assertHasNoErrors();
    $screen->call('mountAction', 'add_asset', ['asset_type' => 'page'], $context)->assertHasNoErrors();
    $items = (array) $screen->get('data.meta.assets');
    expect(array_column($items, 'asset_type'))->toBe(['section', 'page']);

    // Choosing the page draws the link to it.
    $page = Page::factory()->create(['name' => 'Chosen page']);
    $screen->set('data.meta.assets.' . array_key_last($items) . '.asset_id', $page->getKey())->assertHasNoErrors()->assertSee('Chosen page');
});
