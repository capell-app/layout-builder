<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    $this->actingAsAdmin();
});

it('sums up the page layout in one line instead of embedding the layout builder', function (): void {
    $layout = Layout::factory()->createOne(['name' => 'Landing layout']);
    $page = Page::factory()->withTranslations()->createOne(['layout_id' => $layout->getKey()]);
    Page::factory()->createOne(['layout_id' => $layout->getKey()]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeText('Uses layout Landing layout (shared with 1 other page)')
        ->assertSeeText(__('capell-layout-builder::button.edit_layout'))
        ->assertSeeHtml('clonePageLayout')
        ->assertDontSeeHtml('data-layout-builder-surface="visual-editor"');
});

it('offers no clone when no other page shares the layout', function (): void {
    $layout = Layout::factory()->createOne(['name' => 'Solo layout']);
    $page = Page::factory()->withTranslations()->createOne(['layout_id' => $layout->getKey()]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeText('Uses layout Solo layout')
        ->assertDontSeeText('shared with')
        // A hidden action is not rendered, so its name never reaches the page.
        ->assertDontSeeHtml('clonePageLayout');
});

it('clones a shared layout and points the page at the copy', function (): void {
    $layout = Layout::factory()->createOne(['name' => 'Shared layout']);
    $page = Page::factory()->withTranslations()->createOne(['layout_id' => $layout->getKey()]);
    Page::factory()->createOne(['layout_id' => $layout->getKey()]);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction(TestAction::make('clonePageLayout')->schemaComponent('page-layout-actions', schema: 'form'))
        ->assertHasNoErrors();

    $copyId = $editor->get('data.layout_id');

    expect($copyId)->not->toBe($layout->getKey())
        ->and(Layout::query()->whereKey($copyId)->exists())->toBeTrue();

    $editor->call('save')->assertHasNoFormErrors();

    expect($page->refresh()->layout_id)->toBe((int) $copyId)
        ->and($layout->pages()->count())->toBe(1);
});

it('lets a page editor open the widgets of this page in the builder from the summary line', function (): void {
    $layout = Layout::factory()->createOne(['name' => 'Landing layout']);
    $page = Page::factory()->withTranslations()->createOne(['layout_id' => $layout->getKey()]);
    Page::factory()->createOne(['layout_id' => $layout->getKey()]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertDontSeeHtml('data-layout-builder-surface="visual-editor"')
        ->assertActionVisible(TestAction::make('clonePageLayout')->schemaComponent('page-layout-actions', schema: 'form'))
        ->callAction(TestAction::make('editPageWidgets')->schemaComponent('page-layout-actions', schema: 'form'))
        ->assertSchemaStateSet(['layout_builder_open' => true])
        ->assertSeeHtml('capell-layout-builder::filament.layout-builder')
        // The open builder stays on this layout, so cloning is withheld until the page reloads.
        ->assertDontSeeHtml('clonePageLayout');
});
