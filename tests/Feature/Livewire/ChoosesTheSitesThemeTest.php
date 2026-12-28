<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Themes\ThemeChangeNoteProvider;
use Capell\Admin\Data\Themes\ThemeChangeNoteData;
use Capell\Core\Actions\ContentLocks\AcquireContentLockAction;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Data\ThemePresetData;
use Capell\Core\ThemeStudio\Settings\ThemeStudioSettings;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();

    foreach (['panel-now' => 'Harbour', 'panel-next' => 'Meadow', 'panel-off' => 'Switched off', 'panel-new' => 'Never used'] as $key => $name) {
        resolve(ThemeRegistry::class)->register(new ThemeDefinitionData(
            key: $key,
            name: $name,
            description: 'Theme for the panel test.',
            package: 'capell-app/' . $key,
            previewImage: '/theme.webp',
            tags: [],
            bestFit: [],
            presets: [new ThemePresetData('default', 'Default', 'Default.', '/theme.webp', values: ['primaryColor' => '#1c1917'])],
        ));
    }

    Theme::factory()->createOne(['key' => 'panel-next', 'name' => 'Meadow', 'status' => true]);
    Theme::factory()->createOne(['key' => 'panel-off', 'name' => 'Switched off', 'status' => false]);
});

/** @return array{0: Testable, 1: Page, 2: Site} */
function editorWithThemePanel(bool $fullScreen = true): array
{
    $theme = Theme::factory()->createOne(['key' => 'panel-now', 'name' => 'Harbour', 'status' => true]);
    $site = Site::factory()->createOne(['theme_id' => $theme->id]);
    $layout = Layout::factory()->createOne(['containers' => ['main' => ['widgets' => []]]]);
    $page = Page::factory()->createOne(['site_id' => $site->id, 'layout_id' => $layout->id]);
    $component = Livewire::test(LayoutBuilder::class, ['layout' => $layout, 'page' => $page, 'fullScreen' => $fullScreen])->callAction('themeSettings');

    return [$component, $page, $site];
}

function themeKeyOfTheSite(Site $site): ?string
{
    return Site::query()->findOrFail($site->id)->theme?->key;
}

it('gives the whole site another theme from the panel and opens the editor again', function (string $key): void {
    [$component, $page, $site] = editorWithThemePanel();

    $component
        ->assertSee(__('capell-layout-builder::message.theme_in_use', ['theme' => 'Harbour']))
        ->assertActionVisible('changeSiteTheme')
        ->callAction('changeSiteTheme', ['theme' => $key])
        ->assertHasNoActionErrors()
        ->assertNotified(__('capell-layout-builder::message.theme_changed'))
        ->assertRedirect(VisualEditorPage::urlFor($page));

    expect(themeKeyOfTheSite($site))->toBe($key);
})->with(['a theme another site uses' => 'panel-next', 'an installed theme nobody used yet' => 'panel-new']);

it('offers the other themes only, and none that is switched off', function (): void {
    [$component, , $site] = editorWithThemePanel();
    $editor = $component->instance();
    assert($editor instanceof LayoutBuilder);

    expect($editor->themesToChooseFrom)->toMatchArray(['panel-next' => 'Meadow', 'panel-new' => 'Never used'])
        ->not->toHaveKeys(['panel-now'])
        ->not->toHaveKeys(['panel-off']);

    // A request made by hand gets no further.
    $component->callAction('changeSiteTheme', ['theme' => 'panel-off']);

    expect(themeKeyOfTheSite($site))->toBe('panel-now');
});

it('says before the change what will look different', function (): void {
    // Bug caught: the editor learned which sections lose their look only from the finished page.
    [$component, , $site] = editorWithThemePanel();
    app()->instance('tests.change-notes', new class implements ThemeChangeNoteProvider
    {
        public function themeChangeNotes(string $themeKey, array $siteIds): array
        {
            return [new ThemeChangeNoteData(title: 'Simpler in ' . $themeKey . ' on site ' . implode(',', $siteIds), lines: ['Prices, on 3 pages', 'All <words> stay.'])];
        }
    });
    app()->tag('tests.change-notes', ThemeChangeNoteProvider::TAG);

    $component->mountAction('changeSiteTheme')
        ->assertMountedActionModalDontSee('Simpler in')
        ->set('mountedActions.0.data.theme', 'panel-next')
        ->assertMountedActionModalSeeHtml('Simpler in panel-next on site ' . $site->id . '<br>Prices, on 3 pages<br>All &lt;words&gt; stay.');

    expect(themeKeyOfTheSite($site))->toBe('panel-now');
});

it('asks to save first, so that no unsaved colour is lost with the old theme', function (): void {
    [$component, , $site] = editorWithThemePanel();

    $component->set('themeData.primaryColor', '#0b3d2e')
        ->callAction('changeSiteTheme', ['theme' => 'panel-next'])
        ->assertNoRedirect()
        ->assertSet('themeData.primaryColor', '#0b3d2e');

    expect(themeKeyOfTheSite($site))->toBe('panel-now');
});

it('does not save the colours of the old theme in the theme that somebody gave the site meanwhile', function (): void {
    // Bug caught: the panel holds every colour of the old theme, so Save theme painted the new one with them for all visitors.
    [$component, , $site] = editorWithThemePanel();
    $site->update(['theme_id' => Theme::query()->where('key', 'panel-next')->sole()->id]);

    $component->set('themeData.primaryColor', '#0b3d2e')
        ->call('saveTheme')
        ->assertNotified(__('capell-layout-builder::message.theme_not_saved'))
        ->assertSet('themeData.primaryColor', '#0b3d2e');

    expect(resolve(ThemeStudioSettings::class)->themeOverrides)->toBe([]);
});

it('does not change the theme while somebody else holds the page', function (): void {
    [$component, $page, $site] = editorWithThemePanel();
    /** @var User $other */
    $other = test()->createUser();
    ContentLock::query()->delete();
    AcquireContentLockAction::run($page, $other);

    // The lock came after this editor was drawn, so its button is still there to press.
    $component->call('mountAction', 'changeSiteTheme')
        ->set('mountedActions.0.data.theme', 'panel-next')
        ->call('callMountedAction')
        ->assertNoRedirect();

    expect(themeKeyOfTheSite($site))->toBe('panel-now');
});

it('leaves the choice out of the builder inside the page form', function (): void {
    [$component] = editorWithThemePanel(fullScreen: false);

    $component->assertActionHidden('changeSiteTheme');
});
