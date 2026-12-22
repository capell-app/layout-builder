<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Core\Actions\ContentLocks\AcquireContentLockAction;
use Capell\Core\Data\Rendering\RenderHookContext;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Data\ThemePresetData;
use Capell\Core\ThemeStudio\Settings\ThemeStudioSettings;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Capell\Frontend\Support\State\FrontendState;
use Capell\Frontend\Support\Themes\ThemeTokenHeadCloseHook;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

/**
 * A page whose theme preset sets its own colours, as every first-party theme does.
 *
 * @return array{0: Layout, 1: Page, 2: Site}
 */
function themedPageFixtures(): array
{
    $registry = resolve(ThemeRegistry::class);

    if (! $registry->has('rail-theme')) {
        $registry->register(new ThemeDefinitionData(
            key: 'rail-theme',
            name: 'Rail theme',
            description: 'Theme for the rail test.',
            package: 'capell-app/rail-theme',
            previewImage: '/rail.webp',
            tags: [],
            bestFit: [],
            presets: [new ThemePresetData('default', 'Default', 'Default.', '/rail.webp', values: [
                'primaryColor' => '#1c1917',
                'surfaceColor' => '#fafaf9',
                'foregroundColor' => '#1c1917',
                'radius' => 'md',
            ])],
        ));
    }

    $theme = Theme::factory()->create(['key' => 'rail-theme']);
    $site = Site::factory()->create(['theme_id' => $theme->getKey()]);
    $layout = Layout::factory()->create(['containers' => ['main' => ['widgets' => []]]]);
    $page = Page::factory()->create(['site_id' => $site->id, 'layout_id' => $layout->id]);

    return [$layout, $page, $site];
}

function themeRail(Layout $layout, Page $page): Testable
{
    return Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page])->callAction('themeSettings');
}

function themeRailCss(Testable $component): string
{
    preg_match('/data-theme-preview-css="([^"]*)"/', $component->html(), $matches);

    return html_entity_decode($matches[1] ?? '');
}

/** The primary colour in the CSS the public page's head writes for this site. */
function publicPrimaryColour(Site $site): string
{
    app()->forgetInstance(ThemeStudioSettings::class);
    $site = Site::query()->findOrFail($site->id);
    $theme = Theme::query()->findOrFail($site->theme_id);

    $html = resolve(FrontendState::class)->preserving(function () use ($site, $theme): string {
        resolve(FrontendState::class)->reset()->withSite($site)->withTheme($theme);

        return resolve(ThemeTokenHeadCloseHook::class)->render(new RenderHookContext('head-close', null));
    });
    preg_match('/--theme-primary: ([^;]+);/', $html, $matches);

    return $matches[1] ?? '';
}

it('opens on the colours the page shows and saves ones the page then uses', function (): void {
    // Bug caught: a preset's own colour outranks the saved one, so Save succeeds and the site never changes.
    test()->actingAsAdmin();
    [$layout, $page, $site] = themedPageFixtures();

    themeRail($layout, $page)
        ->assertSet('themeData.primaryColor', '#1c1917')
        ->set('themeData.primaryColor', '#0b3d2e')
        ->call('saveTheme')
        ->assertHasNoErrors()
        ->assertNotified(__('capell-layout-builder::message.theme_saved'));

    expect(publicPrimaryColour($site))->toBe('#0b3d2e')
        ->and(resolve(ThemeStudioSettings::class)->themeOverrides)->toBe(['rail-theme' => ['primaryColor' => '#0b3d2e']]);
});

it('stores nothing for a colour put back to the preset', function (): void {
    // Bug caught: a colour once changed stays pinned, so the site stops following its preset.
    test()->actingAsAdmin();
    [$layout, $page, $site] = themedPageFixtures();

    themeRail($layout, $page)
        ->set('themeData.primaryColor', '#0b3d2e')
        ->call('saveTheme')
        ->set('themeData.primaryColor', '#1c1917')
        ->call('saveTheme');

    expect(publicPrimaryColour($site))->toBe('#1c1917')
        ->and(resolve(ThemeStudioSettings::class)->themeOverrides)->toBe([]);
});

it('sends unsaved values to the canvas and takes them back when the rail closes', function (): void {
    // Bug caught: the canvas keeps the saved colours while the rail shows new ones, or keeps abandoned ones after closing.
    test()->actingAsAdmin();
    [$layout, $page, $site] = themedPageFixtures();

    $component = themeRail($layout, $page)
        ->set('themeData.primaryColor', '#0b3d2e')
        ->set('themeData.radius', 'xl');

    expect(themeRailCss($component))->toContain('--theme-primary: #0b3d2e;')->toContain('--theme-radius-value: 1rem;')
        ->and(publicPrimaryColour($site))->toBe('#1c1917');

    $component->call('closeThemeRail');

    expect(themeRailCss($component))->toBe('');
});

it('shows its fields each time it is opened and sends a typed colour without waiting for the picker to close, then closes it', function (): void {
    // Bug caught: the second opening shows an empty rail, a typed colour stays off the canvas until the picker closes, and the open picker covers Save theme so the click picks a colour.
    test()->actingAsAdmin();
    [$layout, $page] = themedPageFixtures();

    $component = themeRail($layout, $page)
        ->assertSeeHtml('id="themeForm.primaryColor"')
        // Once the typed colour is sent the picker closes, so it never sits over Save theme.
        ->assertSeeHtml('x-on:input.debounce.500ms="commitState(); $refs.panel.close()"')
        ->call('closeThemeRail')
        ->assertDontSeeHtml('id="themeForm.primaryColor"')
        ->callAction('themeSettings')
        ->assertSeeHtml('id="themeForm.primaryColor"');

    expect($component->get('themeData.primaryColor'))->toBe('#1c1917');
});

it('keeps a half-typed colour out of the canvas', function (): void {
    // Bug caught: typing a colour flashes the canvas to an unrelated default, or lets CSS through.
    test()->actingAsAdmin();
    [$layout, $page] = themedPageFixtures();

    $component = themeRail($layout, $page)->set('themeData.primaryColor', '#0b;} body{display:none');

    expect(themeRailCss($component))->toContain('--theme-primary: #1c1917;')->not->toContain('display');

    $component->call('saveTheme')->assertHasErrors('themeData.primaryColor');
});

it('refuses colours that cannot be read and keeps them in the rail', function (): void {
    // Bug caught: unreadable text is saved for every visitor, or the editor's choices vanish with the refusal.
    test()->actingAsAdmin();
    [$layout, $page, $site] = themedPageFixtures();

    themeRail($layout, $page)
        ->set('themeData.primaryColor', '#fafaf8')
        ->call('saveTheme')
        ->assertNotified(__('capell-layout-builder::message.theme_not_saved'))
        ->assertSet('themeRailOpen', true)
        ->assertSet('themeData.primaryColor', '#fafaf8');

    expect(publicPrimaryColour($site))->toBe('#1c1917');
});

it('does not offer a value that the site or the theme record decides', function (): void {
    // Bug caught: the rail saves a colour that the site's branding or the Themes screen then overrides.
    test()->actingAsAdmin();
    [$layout, $page, $site] = themedPageFixtures();
    $theme = Theme::query()->findOrFail($site->theme_id);
    $theme->meta = ['editor' => ['tokens' => ['radius' => 'lg']]];
    $theme->save();

    $site->meta = ['branding' => ['theme_key' => 'rail-theme', 'colors' => ['primary' => '#7c2d12']]];
    $site->save();

    themeRail($layout, $page)
        ->assertSet('themeData.radius', 'lg')
        ->assertSet('themeData.primaryColor', '#7c2d12')
        ->assertFormFieldIsDisabled('radius', 'themeForm')
        ->assertFormFieldIsDisabled('primaryColor', 'themeForm')
        ->assertFormFieldIsEnabled('accentColor', 'themeForm')
        ->assertSee(__('capell-layout-builder::message.theme_set_on_themes_screen'))
        ->assertSee(__('capell-layout-builder::message.theme_set_in_site_branding'))
        ->set('themeData.primaryColor', '#0b3d2e')
        ->call('saveTheme');

    expect(publicPrimaryColour($site))->toBe('#7c2d12')
        ->and(resolve(ThemeStudioSettings::class)->themeOverrides)->toBe([]);
});

it('saves the shared defaults when the layout has no page', function (): void {
    // Bug caught: a layout opened on its own has no theme to save against, so Save loses the colours or the keys not shown.
    test()->actingAsAdmin();
    $before = resolve(ThemeStudioSettings::class)->brandProfile;

    Livewire::test(LayoutBuilder::class, ['layout' => Layout::factory()->create(['containers' => ['main' => ['widgets' => []]]])])
        ->callAction('themeSettings')
        ->set('themeData.primaryColor', '#0b3d2e')
        ->call('saveTheme')
        ->assertHasNoErrors();

    app()->forgetInstance(ThemeStudioSettings::class);
    $after = resolve(ThemeStudioSettings::class)->brandProfile;

    expect($after['primaryColor'])->toBe('#0b3d2e')
        ->and($after['headingFont'])->toBe($before['headingFont']);
});

it('does not save the theme while someone else holds the page', function (): void {
    // Bug caught: an editor shut out by the page lock can still recolour the site they were told is read-only.
    test()->actingAsAdmin();
    [$layout, $page, $site] = themedPageFixtures();

    $component = themeRail($layout, $page)->set('themeData.primaryColor', '#0b3d2e');

    /** @var User $other */
    $other = test()->createUser();
    ContentLock::query()->delete();
    AcquireContentLockAction::run($page, $other);

    $component->call('saveTheme')->assertNotified(__('capell-layout-builder::message.theme_not_saved'));

    expect(publicPrimaryColour($site))->toBe('#1c1917');

    Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page])->assertActionDisabled('themeSettings');
});

it('does not offer or save the theme for someone who cannot open Settings', function (): void {
    // Bug caught: anyone who can edit a page could recolour the whole site.
    $user = test()->createUser();
    test()->actingAs($user);

    expect(SettingsPage::canAccess())->toBeFalse();

    $component = resolve(LayoutBuilder::class);

    expect($component->themeSettingsAction()->isVisible())->toBeFalse()
        ->and(fn () => $component->openThemeRail())->toThrow(AuthorizationException::class)
        ->and(fn () => $component->saveTheme())->toThrow(AuthorizationException::class);
});
