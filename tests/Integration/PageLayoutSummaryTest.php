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

it("sums up the page layout in one line and lists this page's containers under it, without the builder", function (): void {
    // A shared layout (no site), so this page's site may use it.
    $layout = Layout::factory()->createOne(['name' => 'Landing layout', 'site_id' => null]);
    $page = Page::factory()->withTranslations()->createOne(['layout_id' => $layout->getKey()]);
    Page::factory()->createOne(['layout_id' => $layout->getKey()]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeText('Uses layout Landing layout (shared with 1 other page)')
        ->assertSeeText(__('capell-layout-builder::button.edit_layout'))
        ->assertSeeHtml('clonePageLayout')
        ->assertSeeHtml('data-layout-builder-surface="page-outline"')
        ->assertDontSeeHtml('capell-layout-builder::filament.layout-builder');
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
    $layout = Layout::factory()->createOne(['name' => 'Shared layout', 'site_id' => null]);
    $page = Page::factory()->withTranslations()->createOne(['layout_id' => $layout->getKey()]);
    Page::factory()->createOne(['layout_id' => $layout->getKey()]);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeHtml('data-layout-builder-surface="page-outline"')
        ->callAction(TestAction::make('clonePageLayout')->schemaComponent('page-layout-actions', schema: 'form'))
        ->assertHasNoErrors();

    $copyId = $editor->get('data.layout_id');

    expect($copyId)->not->toBe($layout->getKey())
        ->and(Layout::query()->whereKey($copyId)->exists())->toBeTrue()
        ->and(__('capell-layout-builder::message.clone_layout_for_page_confirmation'))->toContain('Save the page');

    // The outline and the editor show the saved layout, so they wait for the save.
    $editor->assertDontSeeHtml('data-layout-builder-surface="page-outline"')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->layout_id)->toBe((int) $copyId)
        ->and($layout->pages()->count())->toBe(1);
});
