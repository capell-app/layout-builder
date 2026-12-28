<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\ResolvePageEditorProviderAction;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Capell\LayoutBuilder\Models\Widget;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\Review\AnchorStagedPageContentAction;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

afterEach(function (): void {
    WorkspaceContext::clear();
});

it('offers no visual editor on a copy that waits in a workspace, and says how to change its widgets', function (): void {
    $this->actingAsAdmin();
    $site = Site::factory()->withTranslations()->create();
    Widget::factory()->create(['key' => 'waiting-hero', 'name' => 'Spring hero']);
    $layout = Layout::factory()->site($site)->create(['containers' => ['main' => ['widgets' => [['widget_key' => 'waiting-hero', 'occurrence' => 1]]]]]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations($site->language)->create();
    $line = __('capell-layout-builder::message.page_waits_in_workspace');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeHtml('data-layout-builder-action="change-in-visual-editor"')
        ->assertDontSeeText($line);

    $workspace = Workspace::factory()->create();
    $copy = (new CopyOnWriteAction)->cloneForEdit($page->refresh(), $workspace);
    throw_unless($copy instanceof Page, RuntimeException::class);
    AnchorStagedPageContentAction::run($page, $copy, $workspace);

    Livewire::test(EditPage::class, ['record' => $copy->getRouteKey()])
        ->assertSuccessful()
        ->assertSeeText($line)
        ->assertDontSeeHtml('data-layout-builder-action="change-in-visual-editor"')
        ->assertDontSeeHtml(VisualEditorPage::getUrl(['record' => $copy]));

    expect(ResolvePageEditorProviderAction::run($copy)['url'])->toBe(EditPage::getUrl(['record' => $copy]))
        ->and(VisualEditorPage::offersEditorFor($page->refresh()))->toBeTrue();

    // Also not by its address, while the workspace itself is open.
    WorkspaceContext::runWith($workspace, fn () => Livewire::test(VisualEditorPage::class, ['record' => $copy->getRouteKey()])->assertForbidden());
});
