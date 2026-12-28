<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\RenderedHtml;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('labels header and footer containers as shown on every page and no others', function (): void {
    test()->actingAsAdmin();

    $layout = Layout::factory()->create(['containers' => [
        'top' => ['widgets' => [], 'meta' => ['area' => 'header']],
        'main' => ['widgets' => []],
        'bottom' => ['widgets' => [], 'meta' => ['area' => 'footer']],
    ]]);

    $rendered = new RenderedHtml(Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->call('showAdvancedLayout')->html());
    $panel = '//aside[contains(@class, "layout-builder-visual-panel-tree")]';
    $marker = '//*[@data-layout-builder-every-page-marker]';

    expect($rendered->count($panel . $marker))->toBe(2)
        ->and($rendered->count($panel . '//*[@data-layout-builder-tree-item="top"]' . $marker))->toBe(1)
        ->and($rendered->count($panel . '//*[@data-layout-builder-tree-item="bottom"]' . $marker))->toBe(1)
        ->and($rendered->count($panel . '//*[@data-layout-builder-tree-item="main"]' . $marker))->toBe(0)
        // An icon with the words as its name and tooltip: the words beside the name broke "Header" in two. It is reached by
        // keyboard, so it stands beside the row's button and not in it.
        ->and($rendered->count($panel . '//section/button[@data-layout-builder-every-page-marker][@aria-label="Shown on every page"][@x-tooltip][not(@tabindex)][normalize-space()=""]'))->toBe(2)
        ->and($rendered->count($panel . '//*[contains(@class, "layout-builder-tree-row-main")]/span[@title="Top"]'))->toBe(1)
        ->and($rendered->count($panel . '//*[@data-layout-builder-tree-page-count]'))->toBe(0);
});

it('shows how many pages share the layout once more than one does', function (): void {
    test()->actingAsAdmin();

    $layout = Layout::factory()->create(['containers' => ['main' => ['widgets' => []]]]);
    Page::factory()->count(3)->create(['layout_id' => $layout->getKey()]);

    $rendered = new RenderedHtml(Livewire::test(LayoutBuilder::class, ['layout' => $layout])
        ->call('showAdvancedLayout')->html());

    expect($rendered->element('//aside[contains(@class, "layout-builder-visual-panel-tree")]//*[@data-layout-builder-tree-page-count]')->textContent)
        ->toContain('Shared by 3 pages');
});
