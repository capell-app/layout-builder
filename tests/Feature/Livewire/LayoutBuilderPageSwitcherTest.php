<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\Model;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('opens only pages from the same site', function (bool $sameSite): void {
    // Bug caught: the switcher takes any posted id and opens another site's page.
    test()->actingAsAdmin();
    $site = Site::factory()->create();
    $layout = Layout::factory()->create();
    $page = Page::factory()->create(['site_id' => $site->id, 'layout_id' => $layout->id]);
    $target = Page::factory()->create([
        'site_id' => $sameSite ? $site->id : Site::factory()->create()->id,
        'layout_id' => $layout->id,
    ]);

    $component = Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page, 'fullScreen' => true])
        ->assertActionVisible('switchPage')
        ->callAction('switchPage', data: ['page' => $target->id]);

    $scripts = implode("\n", array_column($component->effects['xjs'] ?? [], 'expression'));

    // The leave-prompt flag and the navigation travel in one script, never as a separate redirect.
    $component->assertNoRedirect();

    if ($sameSite) {
        expect($scripts)->toContain('capellLayoutBuilderLeaveConfirmed = true')
            ->and($scripts)->toContain('window.location.href = ' . json_encode(VisualEditorPage::urlFor($target)));
    } else {
        expect($scripts)->not->toContain('capellLayoutBuilderLeaveConfirmed');
    }
})->with(['same site' => [true], 'another site' => [false]]);

it('refuses a page whose layout the editor cannot edit', function (): void {
    // Bug caught: a posted id for a page with the editor disabled still redirects into it.
    test()->actingAsAdmin();
    $site = Site::factory()->create();
    $layout = Layout::factory()->create();
    $locked = Layout::factory()->create();
    $locked->forceFill(['admin' => ['disable_layout_builder' => true]])->saveQuietly();
    $page = Page::factory()->create(['site_id' => $site->id, 'layout_id' => $layout->id]);
    $target = Page::factory()->create(['site_id' => $site->id, 'layout_id' => $locked->id]);

    Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page, 'fullScreen' => true])
        ->callAction('switchPage', data: ['page' => $target->id])
        ->assertNoRedirect();
});

it('says what happens to unsaved changes only when there are some', function (): void {
    // Bug caught: the modal claims changes are discarded when they are kept as a draft, or warns when there is nothing to lose.
    test()->actingAsAdmin();
    $layout = Layout::factory()->create();
    $page = Page::factory()->create(['layout_id' => $layout->id]);

    $component = Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page, 'fullScreen' => true]);
    $description = function () use ($component): ?string {
        $instance = $component->instance();
        assert($instance instanceof LayoutBuilder);

        return (fn () => $this->switchPageAction()->getModalDescription())->call($instance);
    };

    expect($description())->toBeNull();

    $component->set('layoutModified', true);

    expect($description())->toBe(__('capell-layout-builder::message.switch_page_unsaved'));

    expect(__('capell-layout-builder::message.switch_page_unsaved'))->not->toContain('discard');
});

/**
 * @return array<int, string>
 */
function switcherList(string $search, bool $strictLoading): array
{
    test()->actingAsAdmin();
    Model::preventLazyLoading($strictLoading);

    $site = Site::factory()->create();
    $layout = Layout::factory()->create();
    $locked = Layout::factory()->create();
    $locked->forceFill(['admin' => ['disable_layout_builder' => true]])->saveQuietly();
    $page = Page::factory()->create(['site_id' => $site->id, 'layout_id' => $layout->id]);
    Page::factory()->count(60)->create(['site_id' => $site->id, 'layout_id' => $locked->id, 'name' => 'A locked']);
    Page::factory()->create(['site_id' => $site->id, 'layout_id' => $layout->id, 'name' => 'Z open 100%']);
    Page::factory()->create(['site_id' => $site->id, 'layout_id' => $layout->id, 'name' => 'Z open other']);

    $instance = Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page, 'fullScreen' => true])->instance();
    assert($instance instanceof LayoutBuilder);

    return (fn () => $this->switchablePages($search))->call($instance);
}

it('still lists the openable pages when most pages are locked', function (): void {
    // Bug caught: the 50-row limit ran before the permission filter, so 60 locked pages hid every openable one.
    expect(switcherList('', false))->toHaveCount(2);
});

it('treats % in a search literally', function (): void {
    // Bug caught: an unescaped % matched every page name.
    expect(switcherList('%', false))->toHaveCount(1);
});

it('lists pages without loading each page relations one by one', function (): void {
    // Bug caught: the permission check lazy-loaded layout and blueprint for every listed page.
    expect(switcherList('', true))->toHaveCount(2);
});
