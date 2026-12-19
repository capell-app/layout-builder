<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('opens a page in the one editor with no choice of editor', function (): void {
    // Bug caught: a page with content opens on a second editor behind a Content / Advanced layout choice.
    test()->actingAsAdmin();
    Widget::factory()->create(['key' => 'one-editor-banner']);
    $layout = Layout::factory()->create(['containers' => ['main' => ['widgets' => [['widget_key' => 'one-editor-banner', 'occurrence' => 1]]]]]);
    $page = Page::factory()->create(['site_id' => Site::factory()->create()->id, 'layout_id' => $layout->id]);

    Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page])
        ->assertSet('editorMode', 'layout_first')
        ->assertDontSeeHtml('data-layout-builder-surface="editor-mode"')
        ->assertDontSeeHtml('wire:click="showContentEditor"');
});
