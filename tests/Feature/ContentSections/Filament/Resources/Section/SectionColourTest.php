<?php

declare(strict_types=1);

use Capell\ContentSections\Filament\Resources\Sections\Pages\EditSection;
use Capell\ContentSections\Models\Section;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)->group('content');

it('saves a section unchanged whatever colour it was made with', function (string $colour): void {
    test()->actingAsAdmin();
    $section = Section::factory()->create(['meta' => ['color' => $colour]]);

    livewire(EditSection::class, ['record' => $section->getRouteKey()])
        ->assertSuccessful()
        ->call('save')
        ->assertHasNoFormErrors();

    expect($section->refresh()->getMeta('color'))->toBe($colour);
})->with([
    'light, as the installed Blog section has' => 'light',
    'dark' => 'dark',
    'a named colour' => 'primary',
    'a hex colour' => '#aa3366',
]);
