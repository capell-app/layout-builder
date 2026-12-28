<?php

declare(strict_types=1);

use Capell\Admin\Filament\Components\Forms\Editor\ContentBuilder;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Widgets\UnavailableContentWidgetState;
use Capell\BlockLibrary\Tests\Fixtures\PageContentForm;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Builder\Block;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class);

function pageContentField(): ContentBuilder
{
    $builder = Schema::make(new PageContentForm)->statePath('data')->components([ContentBuilder::make('content')])->getComponents()[0];
    throw_unless($builder instanceof ContentBuilder, LogicException::class);

    return $builder;
}

/** @return list<string> */
function offeredBlocks(ContentBuilder $builder): array
{
    return array_values(array_map(static fn (Block $block): string => $block->getName(), $builder->getBlockPickerBlocks()));
}

it('offers the blocks that visitors can see and no others', function (): void {
    $builder = pageContentField();
    $builder->rawState([]);

    expect(offeredBlocks($builder))->toContain('content', 'faq')
        ->not->toContain('cards')->not->toContain(UnavailableContentWidgetState::PLACEHOLDER_TYPE)
        // The fields stay, for the pages that already hold one.
        ->and($builder->hasBlock('cards'))->toBeTrue();
});

it('opens the list of blocks whatever the page holds', function (mixed $content): void {
    $builder = pageContentField();
    $builder->rawState($content);

    expect(offeredBlocks($builder))->toContain('content', 'faq');
})->with([
    'nothing' => [null],
    'words that are not blocks' => ['<p>Words</p>'],
    'a damaged block' => [[['data' => ['title' => 'No type']], 'not a block', ['type' => 'faq', 'data' => []]]],
]);

it('says in the editor that visitors do not get a block, and saves the block as it was', function (): void {
    test()->actingAsAdmin();
    $blocks = [
        ['type' => 'cards', 'data' => ['items' => [['title' => 'Oak table', 'content' => '<p>Seats six</p>', 'alignment' => 'left']]]],
        ['type' => 'faq', 'data' => ['title' => 'Questions', 'questions' => [['question' => 'Do you deliver?', 'answer' => 'Yes']]]],
        // The editor already says that this one is no longer installed.
        ['type' => 'gone-with-its-package', 'data' => ['words' => 'Typed last year']],
    ];
    $site = Site::factory()->withTranslations(siteDomainData: ['domain' => 'localhost', 'scheme' => 'http', 'path' => null])->create(['default' => true]);
    $page = Page::factory()->site($site)->withTranslations(data: ['title' => 'Workshop', 'content' => json_encode($blocks, JSON_THROW_ON_ERROR)])->create();
    $page->forceFill(['content_structure_override' => ContentStructure::Blocks->value])->save();
    $notice = static fn (string $block): string => __('capell-layout-builder::message.block_not_shown', ['block' => $block]);

    livewire(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeText($notice('Cards'))
        ->assertDontSeeText($notice('FAQ'))
        ->assertSeeText(__('capell-admin::widget.unavailable_help'))
        ->assertDontSeeText($notice(__('capell-admin::widget.unavailable')))
        ->fillForm(['name' => 'Saved again'])
        ->call('save')
        ->assertHasNoFormErrors();

    $saved = json_decode((string) $page->translation()->firstOrFail()->getRawOriginal('content'), true);
    expect(data_get($saved, '*.type'))->toBe(['cards', 'faq', 'gone-with-its-package'])
        ->and(data_get($saved, '0.data.items.0'))->toMatchArray(['title' => 'Oak table', 'content' => '<p>Seats six</p>'])
        // The editor keeps a list of display settings with every block. The note adds nothing of its own.
        ->and(array_diff(array_keys(Arr::wrap(data_get($saved, '0.data'))), ['items', '__capell']))->toBe([]);
});
