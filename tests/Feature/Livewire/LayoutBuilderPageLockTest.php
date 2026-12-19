<?php

declare(strict_types=1);

use Capell\Core\Actions\ContentLocks\AcquireContentLockAction;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('saves a page layout only for whoever holds the page', function (bool $heldBySomeoneElse, string $method): void {
    // Bug caught: an editor shut out by the page lock still rewrites the layout with a direct Livewire call.
    test()->actingAsAdmin();
    Widget::factory()->create(['key' => 'lock-banner']);
    $containers = ['main' => ['widgets' => [['widget_key' => 'lock-banner', 'occurrence' => 1]]]];
    $layout = Layout::factory()->create(['containers' => $containers]);
    $page = Page::factory()->create(['site_id' => Site::factory()->create()->id, 'layout_id' => $layout->id]);

    AcquireContentLockAction::run($page, $heldBySomeoneElse ? test()->createUser() : auth()->user());

    $component = Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page])
        ->set('containers.main.meta', ['note' => 'changed'])
        ->set('layoutModified', true);

    $before = $layout->fresh()->containers;

    $component->call($method);

    if ($heldBySomeoneElse) {
        $component->assertHasErrors('layoutConflict');
        expect($layout->fresh()->containers)->toBe($before);
    } else {
        $component->assertHasNoErrors();
    }
})->with([
    'someone else holds it, Save' => [true, 'saveLayout'],
    'someone else holds it, page save' => [true, 'saveLayoutAfterRecordSaved'],
    'the editor holds it' => [false, 'saveLayout'],
]);

/**
 * @return array<string, mixed>
 */
function lockConfigurationOf(Testable $component): array
{
    $builder = $component->instance();
    assert($builder instanceof LayoutBuilder);

    return $builder->pageLockConfiguration ?? [];
}

/**
 * @param  array<string, mixed>  $configuration
 */
function lockUrl(array $configuration, string $key): string
{
    $url = $configuration[$key] ?? null;
    assert(is_string($url));

    return $url;
}

/**
 * @return array{0: Layout, 1: Page}
 */
function lockedPageFixtures(): array
{
    $layout = Layout::factory()->create();
    $page = Page::factory()->create(['site_id' => Site::factory()->create()->id, 'layout_id' => $layout->id]);

    return [$layout, $page];
}

it('makes the editor read-only and names the holder while someone else has the page', function (): void {
    // Bug caught: the editor opens over a page someone else is editing, with a Save button and a canvas that accept edits that can never be saved.
    test()->actingAsAdmin();
    [$layout, $page] = lockedPageFixtures();
    /** @var User $other */
    $other = test()->createUser();
    AcquireContentLockAction::run($page, $other);

    $component = Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page])
        ->assertSeeHtml('data-capell-content-lock-heartbeat')
        ->assertSeeHtml('data-layout-builder-lock-scope')
        ->assertSee($other->name)
        ->assertActionDisabled('saveLayout');

    expect(lockConfigurationOf($component)['initialConflict'])->toBeTrue()
        ->and(ContentLock::query()->where('user_id', auth()->id())->count())->toBe(0);
});

it('takes the lock for the editor and renews it through the page-lock heartbeat', function (): void {
    // Bug caught: an editor who opens the page and never saves loses the lock after 15 minutes and their draft with it.
    test()->actingAsAdmin();
    [$layout, $page] = lockedPageFixtures();

    $component = Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page])
        ->assertSeeHtml('data-capell-content-lock-heartbeat')
        ->assertActionEnabled('saveLayout');

    $lock = ContentLock::query()->where('user_id', auth()->id())->firstOrFail();
    $lock->forceFill(['expires_at' => now()->addMinute()])->save();

    $configuration = lockConfigurationOf($component);
    $this->postJson(lockUrl($configuration, 'heartbeatUrl'))->assertOk();

    expect($configuration['initialConflict'])->toBeFalse()
        ->and(ContentLock::query()->findOrFail($lock->id)->expires_at->greaterThan(now()->addMinutes(10)))->toBeTrue();

    $this->postJson(lockUrl($configuration, 'releaseUrl'))->assertOk();

    expect(ContentLock::query()->count())->toBe(0);
});

it('lets the editor take over a held page and treats an expired lock as free', function (): void {
    // Bug caught: an abandoned lock keeps the page read-only, or there is no way to take it from a holder who has walked away.
    test()->actingAsAdmin();
    [$layout, $page] = lockedPageFixtures();
    /** @var User $other */
    $other = test()->createUser();
    AcquireContentLockAction::run($page, $other);

    Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page])
        ->assertActionVisible('take-over-content-lock')
        ->callAction('take-over-content-lock')
        ->assertActionEnabled('saveLayout');

    expect(ContentLock::query()->where('user_id', auth()->id())->exists())->toBeTrue();

    ContentLock::query()->update(['user_id' => $other->id, 'expires_at' => now()->subMinute()]);

    Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page])
        ->assertActionEnabled('saveLayout');

    expect(ContentLock::query()->where('user_id', auth()->id())->exists())->toBeTrue();
});

it('does not let the browser ask whether a page is held', function (): void {
    // Bug caught: lock state exposed as a callable Livewire method.
    test()->actingAsAdmin();
    [$layout, $page] = lockedPageFixtures();

    expect(fn () => Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page])->call('pageIsHeldBySomeoneElse'))
        ->toThrow(Exception::class);
});

it('refuses undo and redo, and ignores their shortcuts, while someone else holds the page', function (): void {
    // Bug caught: Cmd+Z still rewinds the canvas of a locked editor, so edits appear that can never be saved.
    test()->actingAsAdmin();
    [$layout, $page] = lockedPageFixtures();
    /** @var User $other */
    $other = test()->createUser();
    AcquireContentLockAction::run($page, $other);

    $component = Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page]);

    expect($component->html())->toContain('[data-layout-builder-lock-scope][data-capell-content-lock-read-only]');

    $component->call('undoLayoutMutation')->assertForbidden();
    Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page])->call('redoLayoutMutation')->assertForbidden();
});

it('tells the editor why a save failed instead of failing silently', function (string $method, bool $afterPageSave): void {
    // Bug caught: a refused save only filled the error bag, which no view shows, so the editor saw nothing happen.
    test()->actingAsAdmin();
    Widget::factory()->create(['key' => 'lock-banner']);
    $layout = Layout::factory()->create(['containers' => ['main' => ['widgets' => [['widget_key' => 'lock-banner', 'occurrence' => 1]]]]]);
    $page = Page::factory()->create(['site_id' => Site::factory()->create()->id, 'layout_id' => $layout->id]);

    AcquireContentLockAction::run($page, test()->createUser());

    Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page])
        ->set('containers.main.meta', ['note' => 'changed'])
        ->set('layoutModified', true)
        ->call($method, $afterPageSave)
        ->assertNotified(
            $afterPageSave
                ? __('capell-layout-builder::message.layout_not_saved_with_page')
                : __('capell-layout-builder::message.layout_save_failed_title'),
        );
})->with([
    'Save' => ['saveLayout', false],
    'page save' => ['saveLayoutAfterRecordSaved', true],
]);

it('keeps the page switcher usable for an editor locked out of the page', function (): void {
    // Bug caught: the read-only lock makes the whole top bar inert, so a locked-out editor cannot even go to another page.
    test()->actingAsAdmin();
    [$layout, $page] = lockedPageFixtures();
    Page::factory()->create(['site_id' => $page->site_id, 'layout_id' => $layout->id]);
    /** @var User $other */
    $other = test()->createUser();
    AcquireContentLockAction::run($page, $other);

    $html = Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page, 'fullScreen' => true])->html();

    expect($html)->toMatch('/data-capell-content-lock-exempt[^>]*>.*switchPage/s');
});

/**
 * @return array{0: Layout, 1: Page}
 */
function reorderablePage(): array
{
    Widget::factory()->create(['key' => 'order-first']);
    Widget::factory()->create(['key' => 'order-second']);
    $layout = Layout::factory()->create(['containers' => [
        'intro' => ['widgets' => [['widget_key' => 'order-first', 'occurrence' => 1], ['widget_key' => 'order-second', 'occurrence' => 1]]],
        'offers' => ['widgets' => []],
    ]]);

    return [$layout, Page::factory()->create(['site_id' => Site::factory()->create()->id, 'layout_id' => $layout->id])];
}

it('saves the order sections and widgets are dragged into', function (): void {
    // Bug caught: the canvas shows the new order but Save writes the old one.
    test()->actingAsAdmin();
    [$layout, $page] = reorderablePage();

    Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page])
        ->call('reorderContainers', 'intro', 1)
        ->call('reorderWidgets', 'intro', 'intro.0', 1)
        ->call('saveLayout')
        ->assertHasNoErrors();

    $containers = $layout->refresh()->containers ?? [];

    expect(array_keys($containers))->toBe(['offers', 'intro'])
        ->and(data_get($containers, 'intro.widgets.*.widget_key'))->toBe(['order-second', 'order-first']);
});

it('moves nothing and says why when someone took the page after the canvas was drawn', function (string $method, array $arguments): void {
    // Bug caught: a drag on a page someone else holds rearranges the canvas into an order that can never be saved.
    test()->actingAsAdmin();
    [$layout, $page] = reorderablePage();

    $component = Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page])
        ->call('showAdvancedLayout')
        ->assertSeeHtml('"isReorderLocked":false');
    $before = $component->get('containers');

    ContentLock::query()->delete();
    AcquireContentLockAction::run($page, test()->createUser());

    $component->call($method, ...$arguments)
        ->assertNotified(__('capell-layout-builder::message.layout_reorder_refused_title'))
        ->assertSet('layoutModified', false)
        ->assertSeeHtml('"isReorderLocked":true');

    expect($component->get('containers'))->toBe($before);
})->with([
    'section dragged' => ['reorderContainers', ['intro', 1]],
    'section moved from a menu' => ['moveContainerDown', ['intro']],
    'widget dragged' => ['reorderWidgets', ['intro', 'intro.0', 1]],
    'widget moved down' => ['moveWidgetDown', ['intro', 0]],
    'widget moved up' => ['moveWidgetUp', ['intro', 1]],
]);
