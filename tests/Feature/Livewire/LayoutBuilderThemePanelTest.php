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
use Capell\Core\Support\Install\ThemePackageCandidates;
use Capell\Core\ThemeStudio\Assets\ThemeTokenValidator;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Data\ThemePresetData;
use Capell\Core\ThemeStudio\Settings\ThemeStudioSettings;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Capell\Frontend\Support\State\FrontendState;
use Capell\Frontend\Support\Themes\ThemeTokenHeadCloseHook;
use Capell\LayoutBuilder\Contracts\ThemePreviewCssContributor;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Support\Themes\EditorThemeProfile;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

/**
 * A page whose theme preset sets its own colours, as every first-party theme does.
 *
 * @param  array<string, mixed>  $frontend
 * @return array{0: Layout, 1: Page, 2: Site}
 */
function themedPageFixtures(string $key = 'rail-theme', array $frontend = []): array
{
    $registry = resolve(ThemeRegistry::class);

    if (! $registry->has($key)) {
        $registry->register(new ThemeDefinitionData(
            key: $key,
            name: 'Rail theme',
            description: 'Theme for the rail test.',
            package: 'capell-app/rail-theme',
            previewImage: '/rail.webp',
            tags: [],
            bestFit: [],
            presets: [new ThemePresetData('default', 'Default', 'Default.', '/rail.webp', values: [
                'primaryColor' => '#1c1917',
                'neutralColor' => '#6b7280',
                'surfaceColor' => '#fafaf9',
                'foregroundColor' => '#1c1917',
                'radius' => 'md',
            ])],
            frontend: $frontend,
        ));
    }

    $theme = Theme::factory()->create(['key' => $key]);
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

it('opens on the colours Foundation keeps on the theme record, and takes one off the record when it is reset', function (): void {
    // Bug caught: the rail showed the preset's background, and a reset left the old one on the record, where visitors kept seeing it.
    test()->actingAsAdmin();
    [$layout, $page, $site] = themedPageFixtures(ThemePackageCandidates::FOUNDATION_KEY);
    $theme = Theme::query()->findOrFail($site->theme_id);
    $theme->meta = ['editor' => [
        'brand' => ['accentColor' => '#aa3311', 'logo' => 'kept'],
        'surface' => ['surfaceColor' => '#fdf6ec'],
        'footer' => ['copy' => 'Kept'],
    ]];
    $theme->save();

    $own = resolve(EditorThemeProfile::class)->values(resolve(EditorThemeProfile::class)->current((clone $theme)->forceFill(['meta' => []]), $site));

    themeRail($layout, $page)
        ->assertSet('themeData.surfaceColor', '#fdf6ec')
        ->assertSet('themeData.accentColor', '#aa3311')
        ->set('themeData.surfaceColor', $own['surfaceColor'])
        ->call('saveTheme')
        ->assertHasNoErrors()
        ->assertNotified(__('capell-layout-builder::message.theme_saved'));

    expect($theme->refresh()->getMeta('editor'))->toBe(['brand' => ['logo' => 'kept'], 'surface' => [], 'footer' => ['copy' => 'Kept']])
        ->and(resolve(ThemeStudioSettings::class)->themeOverrides)->toBe([ThemePackageCandidates::FOUNDATION_KEY => ['accentColor' => '#aa3311']]);
});

it('keeps a colour of the theme record that equals the preset when something else is saved', function (): void {
    // Bug caught: it was dropped as the preset's own, and the page turned to the colour in Foundation's settings.
    test()->actingAsAdmin();
    [$layout, $page, $site] = themedPageFixtures(ThemePackageCandidates::FOUNDATION_KEY);
    $theme = Theme::query()->findOrFail($site->theme_id);
    $themes = resolve(EditorThemeProfile::class);
    $own = $themes->values($themes->current((clone $theme)->forceFill(['meta' => []]), $site))['foregroundColor'];
    $theme->meta = ['editor' => ['surface' => ['foregroundColor' => $own]]];
    $theme->save();

    themeRail($layout, $page)
        ->set('themeData.radius', 'xl')
        ->call('saveTheme')
        ->assertHasNoErrors();

    expect(resolve(ThemeStudioSettings::class)->themeOverrides[ThemePackageCandidates::FOUNDATION_KEY])
        ->toEqual(['foregroundColor' => $own, 'radius' => 'xl']);
});

it('keeps the accent that follows a primary colour on the theme record when the branding of the site has another', function (): void {
    // Bug caught: only the primary colour moved, so the buttons and links of every site with this theme lost theirs.
    test()->actingAsAdmin();
    [$layout, $page, $site] = themedPageFixtures(ThemePackageCandidates::FOUNDATION_KEY);
    $theme = Theme::query()->findOrFail($site->theme_id);
    $theme->meta = ['editor' => ['brand' => ['primaryColor' => '#0b3d2e']]];
    $theme->save();

    $site->meta = ['branding' => ['theme_key' => ThemePackageCandidates::FOUNDATION_KEY, 'colors' => ['accent' => '#7c2d12']]];
    $site->save();

    themeRail($layout, $page)
        ->assertSet('themeData.accentColor', '#7c2d12')
        ->set('themeData.radius', 'xl')
        ->call('saveTheme')
        ->assertHasNoErrors();

    expect(resolve(ThemeStudioSettings::class)->themeOverrides[ThemePackageCandidates::FOUNDATION_KEY])
        ->toEqual(['primaryColor' => '#0b3d2e', 'accentColor' => '#0b3d2e', 'radius' => 'xl'])
        ->and($theme->refresh()->getMeta('editor'))->toBe(['brand' => []]);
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

it('saves a cream background, and makes the grey nobody touched strong enough to read on it', function (): void {
    // Bug caught: a cream background was refused because of a grey the editor had never touched, in words about contrast ratios.
    test()->actingAsAdmin();
    [$layout, $page] = themedPageFixtures();

    $component = themeRail($layout, $page)
        ->set('themeData.surfaceColor', '#f5ecd7')
        ->call('saveTheme')
        ->assertNotified(Notification::make()
            ->success()
            ->title(__('capell-layout-builder::message.theme_saved'))
            ->body(__('capell-layout-builder::message.theme_grey_made_readable', ['colour' => __('capell-admin::form.theme_studio_neutral_color')])));

    $saved = resolve(ThemeStudioSettings::class)->themeOverrides['rail-theme'];

    expect($saved)->toHaveKeys(['surfaceColor', 'neutralColor'])
        ->and($saved['neutralColor'])->not->toBe('#6b7280')
        ->and(new ThemeTokenValidator()->contrastIssues($saved['neutralColor'], '#f5ecd7'))->toBe([])
        // The panel and the canvas show the grey that was saved.
        ->and($component->get('themeData.neutralColor'))->toBe($saved['neutralColor'])
        ->and(themeRailCss($component))->toContain('--theme-neutral: ' . $saved['neutralColor'] . ';');
});

it('saves something else on a site whose own colours are hard to read, and only warns about them', function (string $key, string $colour, string $label): void {
    // Bug caught: colours stored before the panel checked them kept somebody from saving the corners, or were changed unasked.
    test()->actingAsAdmin();
    [$layout, $page, $site] = themedPageFixtures();
    $settings = resolve(ThemeStudioSettings::class);
    $settings->themeOverrides = ['rail-theme' => [$key => $colour]];
    $settings->save();

    $component = themeRail($layout, $page)
        ->set('themeData.radius', 'xl')
        ->call('saveTheme')
        ->assertNotified(Notification::make()
            ->title(__('capell-layout-builder::message.theme_saved'))
            ->warning()
            ->body(__('capell-layout-builder::message.theme_colour_unreadable', ['colour' => __('capell-admin::form.' . $label)])));

    expect(resolve(ThemeStudioSettings::class)->themeOverrides['rail-theme'])->toEqualCanonicalizing([$key => $colour, 'radius' => 'xl']);

    // A colour chosen now is still refused.
    $component->set('themeData.accentColor', '#fafaf7')
        ->call('saveTheme')
        ->assertNotified(__('capell-layout-builder::message.theme_not_saved'));

    expect(resolve(ThemeStudioSettings::class)->themeOverrides['rail-theme'])->not->toHaveKey('accentColor');
})->with([
    'the text' => ['foregroundColor', '#f0f0f0', 'theme_studio_foreground_color'],
    'the grey' => ['neutralColor', '#eeeeee', 'theme_studio_neutral_color'],
]);

it('names the colour that is hard to read, also a grey somebody chose', function (string $key, string $colour): void {
    // Bug caught: the refusal spoke of a contrast pair and a ratio, and did not say which of the five colours to change.
    test()->actingAsAdmin();
    [$layout, $page] = themedPageFixtures();

    themeRail($layout, $page)
        ->set('themeData.' . $key, '#e7e5e4')
        ->call('saveTheme')
        ->assertNotified(Notification::make()
            ->danger()
            ->title(__('capell-layout-builder::message.theme_not_saved'))
            ->body(__('capell-layout-builder::message.theme_colour_unreadable', ['colour' => __('capell-admin::form.' . $colour)])));

    expect(resolve(ThemeStudioSettings::class)->themeOverrides)->toBe([]);
})->with([
    'the main colour' => ['primaryColor', 'theme_studio_primary_color'],
    'the grey' => ['neutralColor', 'theme_studio_neutral_color'],
]);

it('sends the canvas what the theme itself writes from unsaved colours', function (): void {
    // Bug caught: Foundation draws from variables of its own, so its page did not change until the colours were saved.
    test()->actingAsAdmin();
    [$layout, $page] = themedPageFixtures();
    app()->instance('tests.preview-css', new class implements ThemePreviewCssContributor
    {
        public function themePreviewCss(Theme $theme, ?Site $site, array $values): string
        {
            return '.own { content: "' . $theme->key . ' ' . json_encode($values, JSON_THROW_ON_ERROR) . '"; }';
        }
    });
    app()->tag('tests.preview-css', ThemePreviewCssContributor::TAG);

    $own = static function (Testable $component): string {
        preg_match('/data-theme-own-preview-css="([^"]*)"/', $component->html(), $matches);

        return html_entity_decode($matches[1] ?? 'missing', ENT_QUOTES);
    };

    $component = themeRail($layout, $page)->set('themeData.primaryColor', '#0b3d2e');

    // Only what a save would store: the rest still follows the theme's preset.
    expect($own($component))->toContain('.own { content: "rail-theme {"primaryColor":"#0b3d2e"}"; }');

    $component->call('closeThemeRail');

    expect($own($component))->toBe('');
});

it('leaves out a colour that no part of the theme uses, and keeps what is stored for it', function (): void {
    // Bug caught: Primary colour could be changed and saved, and nothing on the site changed.
    test()->actingAsAdmin();
    [$layout, $page] = themedPageFixtures('accent-only', ['colourUses' => ['primaryColor' => false]]);
    $settings = resolve(ThemeStudioSettings::class);
    // Too pale to read on the page: nobody can change it here, so it stops nobody.
    $settings->themeOverrides = ['accent-only' => ['primaryColor' => '#fafaf0']];
    $settings->save();

    themeRail($layout, $page)
        ->assertDontSeeHtml('id="themeForm.primaryColor"')
        ->assertSeeHtml('id="themeForm.accentColor"')
        ->set('themeData.accentColor', '#7c2d12')
        ->set('themeData.surfaceColor', '#ffffff')
        ->call('saveTheme')
        ->assertNotified(__('capell-layout-builder::message.theme_saved'));

    app()->forgetInstance(ThemeStudioSettings::class);
    expect(resolve(ThemeStudioSettings::class)->themeOverrides['accent-only'])->toMatchArray(['primaryColor' => '#fafaf0', 'accentColor' => '#7c2d12']);
});

it('says what a colour is for where the theme says so', function (): void {
    test()->actingAsAdmin();
    [$layout, $page] = themedPageFixtures('says-its-uses', ['colourUses' => ['primaryColor' => 'Colours the dark bands.']]);

    themeRail($layout, $page)->assertSeeHtml('id="themeForm.primaryColor"')->assertSee('Colours the dark bands.');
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

it('does not undo colours that somebody else saved after the panel was opened', function (): void {
    // Bug caught: the panel saves every colour it was filled with, so a newer one of somebody else went back to the old.
    test()->actingAsAdmin();
    [$layout, $page, $site] = themedPageFixtures();
    $theme = Theme::query()->findOrFail($site->theme_id);
    $component = themeRail($layout, $page)->set('themeData.primaryColor', '#0b3d2e');
    $themes = resolve(EditorThemeProfile::class);
    $themes->save($themes->current($theme, $site)->merge(['accentColor' => '#7c2d12']), $theme, $site);

    $component->call('saveTheme')
        ->assertNotified(__('capell-layout-builder::message.theme_not_saved'))
        ->assertSet('themeData.primaryColor', '#0b3d2e');

    expect(resolve(ThemeStudioSettings::class)->themeOverrides)->toBe(['rail-theme' => ['accentColor' => '#7c2d12']]);

    // Opened again it has the newer colour, and saves beside it.
    $component->call('closeThemeRail')
        ->callAction('themeSettings')
        ->assertSet('themeData.accentColor', '#7c2d12')
        ->set('themeData.primaryColor', '#0b3d2e')
        ->call('saveTheme');

    expect(resolve(ThemeStudioSettings::class)->themeOverrides['rail-theme'])->toEqual(['primaryColor' => '#0b3d2e', 'accentColor' => '#7c2d12']);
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
