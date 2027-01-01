<?php

declare(strict_types=1);

use Capell\ContentSections\Filament\Components\Forms\ActionsRepeater as SectionActionsRepeater;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Enums\ActionLinkEnum;
use Capell\LayoutBuilder\Filament\Components\Forms\ActionsRepeater;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\SchemaStateHarness;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

it('clears incompatible destinations when an editor changes the widget action type', function (): void {
    $page = Page::factory()->create(['name' => 'Delivery terms']);
    $repeater = ActionsRepeater::make('actions');
    $schema = Schema::make(new SchemaStateHarness)->statePath('data')->components([$repeater]);
    $schema->fill(['actions' => [[
        'type' => ActionLinkEnum::Page->value,
        'pageable_type' => $page->getMorphClass(),
        'pageable_id' => $page->getKey(),
    ]]]);

    $key = array_key_first($repeater->getChildSchemas());
    assert(is_string($key));

    $item = $repeater->getChildSchema($key);
    $type = $item?->getComponent('type');
    expect($type)->toBeInstanceOf(ToggleButtons::class);
    assert($type instanceof ToggleButtons);
    $type->state(ActionLinkEnum::Link)->callAfterStateUpdated();

    expect(data_get($repeater->getRawState(), $key . '.pageable_id'))->toBeNull();

    $url = $item->getComponent('url', withHidden: true);
    assert($url instanceof TextInput);
    $url->state('https://example.com/delivery');

    $type->state(ActionLinkEnum::VideoPopup)->callAfterStateUpdated();
    expect(data_get($repeater->getRawState(), $key . '.url'))->toBeNull();

    $video = $item->getComponent('video_url', withHidden: true);
    assert($video instanceof TextInput);
    $video->state('https://example.com/video');

    $type->state(ActionLinkEnum::Page)->callAfterStateUpdated();
    expect(data_get($repeater->getRawState(), $key . '.video_url'))->toBeNull();
});

it('names the page that a button opens, from the pages a person may see', function (string $form): void {
    $site = Site::factory()->create();
    $page = Page::factory()->site($site)->create(['name' => 'Delivery terms']);
    $elsewhere = Page::factory()->create(['name' => 'Other site']);
    $role = Role::findOrCreate('site-editor');
    Permission::findOrCreate('View:Page');
    $role->givePermissionTo('View:Page');
    $person = test()->createUser();
    assert($person instanceof User);
    $person->assignRoleForSite($site, $role->name);
    test()->actingAs($person);
    $repeater = $form::make('actions');
    $row = static fn (string $type, mixed $id): array => ['type' => ActionLinkEnum::Page->value, 'pageable_type' => $type, 'pageable_id' => $id];
    Schema::make(new SchemaStateHarness)->statePath('data')->components([$repeater])->fill(['actions' => [
        $row($page->getMorphClass(), $page->getKey()),
        $row($page->getMorphClass(), $elsewhere->getKey()),
        $row(Site::class, $site->getKey()),
    ]]);

    $labels = array_map(static fn (int|string $key): string => (string) $repeater->getItemLabel((string) $key), array_keys($repeater->getChildSchemas()));

    expect($labels[0])->toContain('Delivery terms')
        ->and($labels[1])->not->toContain('Other site')
        ->and($labels[2])->not->toContain($site->name);
})->with([ActionsRepeater::class, SectionActionsRepeater::class]);
