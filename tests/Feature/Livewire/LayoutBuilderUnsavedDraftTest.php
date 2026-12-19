<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
    config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
});

function unsavedDraftLayout(): Layout
{
    foreach (['hero', 'quote'] as $key) {
        $widget = Widget::factory()->create(['key' => $key]);
        Translation::factory()->translatable($widget)->create();
    }

    return Layout::factory()->create(['containers' => [
        'main' => ['widgets' => [
            ['widget_key' => 'hero', 'occurrence' => 1],
            ['widget_key' => 'quote', 'occurrence' => 1],
        ]],
    ]]);
}

it('offers unsaved changes back after the session is gone, and restores them', function (): void {
    // Bug caught: someone rearranges a page, their session expires or they close the tab, and the work is gone.
    $layout = unsavedDraftLayout();
    $user = auth()->user();

    Livewire::test(LayoutBuilder::class, ['layout' => $layout])->call('removeWidget', 'main', 0);
    Session::flush();
    throw_unless($user instanceof User, RuntimeException::class, 'Expected the signed-in admin.');
    test()->actingAs($user);

    $reopened = Livewire::test(LayoutBuilder::class, ['layout' => $layout->refresh()])
        ->assertSet('unsavedLayoutDraftAvailable', true)
        ->assertSee(__('capell-layout-builder::button.restore_unsaved_changes'));

    expect($reopened->get('containers.main.widgets'))->toHaveCount(2);

    $reopened->call('restoreUnsavedLayoutDraft')
        ->assertSet('layoutModified', true)
        ->assertSet('unsavedLayoutDraftAvailable', false);

    expect(array_column($reopened->get('containers.main.widgets'), 'widget_key'))->toBe(['quote'])
        ->and(data_get($layout->refresh()->containers, 'main.widgets'))->toHaveCount(2);
});

it('does not offer changes made on a layout that someone has saved since', function (): void {
    // Bug caught: restoring a week-old draft silently undoes a colleague's saved work.
    $layout = unsavedDraftLayout();

    Livewire::test(LayoutBuilder::class, ['layout' => $layout])->call('removeWidget', 'main', 0);
    $layout->forceFill(['updated_at' => now()->addHour()])->saveQuietly();

    Livewire::test(LayoutBuilder::class, ['layout' => $layout->refresh()])
        ->assertSet('unsavedLayoutDraftAvailable', false);
});

it('stops offering the changes once they are saved or discarded', function (string $finish): void {
    // Bug caught: the notice comes back on every visit after the work was already saved or thrown away.
    $layout = unsavedDraftLayout();

    $editor = Livewire::test(LayoutBuilder::class, ['layout' => $layout])->call('removeWidget', 'main', 0);

    if ($finish === 'save') {
        $editor->call('saveLayout');
    } else {
        Livewire::test(LayoutBuilder::class, ['layout' => $layout])->call('discardUnsavedLayoutDraft');
    }

    Livewire::test(LayoutBuilder::class, ['layout' => $layout->refresh()])
        ->assertSet('unsavedLayoutDraftAvailable', false);
})->with(['save', 'discard']);

it('keeps each widget\'s page assets when a restored reorder is saved', function (): void {
    // Bug caught: removed assets are found by position, so a restored reorder compared with the stored order deletes every moved widget's assets.
    $layout = unsavedDraftLayout();
    $page = Page::factory()->create(['layout_id' => $layout->getKey()]);
    $assets = Widget::query()->whereIn('key', ['hero', 'quote'])->get()->map(
        fn (Widget $widget): mixed => WidgetAsset::factory()->widget($widget)->page($page, 'main', 1)->create()->getKey(),
    );
    $parameters = fn (): array => ['layout' => $layout->refresh(), 'page' => $page->refresh()];

    Livewire::test(LayoutBuilder::class, $parameters())->call('moveWidgetUp', 'main', 1);

    $reopened = Livewire::test(LayoutBuilder::class, $parameters())
        ->call('restoreUnsavedLayoutDraft');

    expect(array_column($reopened->get('containers.main.widgets'), 'widget_key'))->toBe(['quote', 'hero']);

    $reopened->call('saveLayout')->assertHasNoErrors();

    expect(array_column((array) data_get($layout->refresh()->containers, 'main.widgets'), 'widget_key'))->toBe(['quote', 'hero'])
        ->and(WidgetAsset::query()->whereKey($assets->all())->count())->toBe(2);
});
