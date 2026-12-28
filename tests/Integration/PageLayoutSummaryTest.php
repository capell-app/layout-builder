<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    $this->actingAsAdmin();
});

it('leaves the name and count of the layout to its select, and offers a clone while other pages share it', function (): void {
    // A shared layout (no site), so this page's site may use it.
    $layout = Layout::factory()->createOne(['name' => 'Landing layout', 'site_id' => null]);
    $page = Page::factory()->withTranslations()->createOne(['layout_id' => $layout->getKey()]);
    Page::factory()->createOne(['layout_id' => $layout->getKey()]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertDontSeeText('Uses layout')
        ->assertDontSeeHtml('editPageLayout')
        ->assertSeeHtml('clonePageLayout')
        ->assertDontSeeHtml('capell-layout-builder::filament.layout-builder');
});

it('offers no clone when no other page shares the layout', function (): void {
    $layout = Layout::factory()->createOne(['name' => 'Solo layout']);
    $page = Page::factory()->withTranslations()->createOne(['layout_id' => $layout->getKey()]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSuccessful()
        // A hidden action is not rendered, so its name never reaches the page.
        ->assertDontSeeHtml('clonePageLayout');
});

it('clones a shared layout and points the page at the copy', function (): void {
    $layout = Layout::factory()->createOne(['name' => 'Shared layout', 'site_id' => null]);
    $page = Page::factory()->withTranslations()->createOne(['layout_id' => $layout->getKey()]);
    Page::factory()->createOne(['layout_id' => $layout->getKey()]);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeHtml('data-layout-builder-action="change-in-visual-editor"')
        ->callAction(TestAction::make('clonePageLayout')->schemaComponent('page-layout-actions', schema: 'form'))
        ->assertHasNoErrors();

    $copyId = $editor->get('data.layout_id');

    expect($copyId)->not->toBe($layout->getKey())
        ->and(Layout::query()->whereKey($copyId)->exists())->toBeTrue()
        ->and(__('capell-layout-builder::message.clone_layout_for_page_confirmation'))->toContain('Save the page');

    // The list of items and the editor show the saved layout, so they wait for the save.
    $editor->assertDontSeeHtml('data-layout-builder-action="change-in-visual-editor"')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->layout_id)->toBe((int) $copyId)
        ->and($layout->pages()->count())->toBe(1);
});

it('keeps what was typed in the open form when the layout of the page changes in it', function (Closure $changeLayout): void {
    $layout = Layout::factory()->createOne(['name' => 'Shared layout', 'site_id' => null]);
    $page = Page::factory()->withTranslations()->createOne(['layout_id' => $layout->getKey(), 'name' => 'Old name']);
    Page::factory()->createOne(['layout_id' => $layout->getKey()]);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $title = 'data.translations.' . array_key_first($editor->get('data.translations')) . '.title';

    $editor->set('data.name', 'Typed name')->set($title, 'Typed title');
    $changeLayout($editor);
    $chosen = $editor->get('data.layout_id');

    $editor->assertSet('data.name', 'Typed name')
        ->assertSet($title, 'Typed title')
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertSet('newerOwnSaveAt', null);

    $page->refresh();

    expect((int) $chosen)->not->toBe($layout->getKey())
        ->and($page->layout_id)->toBe((int) $chosen)
        ->and($page->name)->toBe('Typed name')
        ->and($page->translations()->first()?->title)->toBe('Typed title');
})->with([
    'cloned for this page' => [static fn (Testable $editor): Testable => $editor
        ->callAction(TestAction::make('clonePageLayout')->schemaComponent('page-layout-actions', schema: 'form'))],
    'another layout chosen' => [static fn (Testable $editor): Testable => $editor
        ->set('data.layout_id', Layout::factory()->createOne(['name' => 'Other layout', 'site_id' => null])->getKey())],
]);
