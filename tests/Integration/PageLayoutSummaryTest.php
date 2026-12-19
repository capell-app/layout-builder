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

it("sums up the page layout in one line and opens this page's widgets in the builder under it", function (): void {
    $layout = Layout::factory()->createOne(['name' => 'Landing layout']);
    $page = Page::factory()->withTranslations()->createOne(['layout_id' => $layout->getKey()]);
    Page::factory()->createOne(['layout_id' => $layout->getKey()]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeText('Uses layout Landing layout (shared with 1 other page)')
        ->assertSeeText(__('capell-layout-builder::button.edit_layout'))
        ->assertSeeHtml('clonePageLayout')
        ->assertSeeHtml('capell-layout-builder::filament.layout-builder');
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

/** The layout the page editor's builder child is mounted on, read from its rendered snapshot. */
function mountedBuilderLayoutId(string $html): ?int
{
    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);

    foreach ($matches[1] as $encoded) {
        $snapshot = json_decode(html_entity_decode($encoded, ENT_QUOTES), true);

        if (is_array($snapshot) && data_get($snapshot, 'memo.name') === 'capell-layout-builder::filament.layout-builder') {
            $key = data_get($snapshot, 'data.layout.1.key');

            return is_numeric($key) ? (int) $key : null;
        }
    }

    return null;
}

it('mounts the builder again on the copy when the layout is cloned, and warns that unsaved widget changes are not copied', function (): void {
    config(['capell-layout-builder.layout_builder.lazy' => false]);
    // A shared layout (no site), so its copy is one this page's site may use.
    $layout = Layout::factory()->createOne(['name' => 'Landing layout', 'site_id' => null]);
    $page = Page::factory()->withTranslations()->createOne(['layout_id' => $layout->getKey()]);
    Page::factory()->createOne(['layout_id' => $layout->getKey()]);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    expect(mountedBuilderLayoutId($editor->html()))->toBe($layout->getKey())
        ->and(__('capell-layout-builder::message.clone_layout_for_page_confirmation'))->toContain('not copied');

    $editor->callAction(TestAction::make('clonePageLayout')->schemaComponent('page-layout-actions', schema: 'form'))
        ->assertHasNoErrors();

    $copyId = (int) $editor->get('data.layout_id');

    expect($copyId)->not->toBe($layout->getKey())
        ->and(mountedBuilderLayoutId($editor->html()))->toBe($copyId);
});
