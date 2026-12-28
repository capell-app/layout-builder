<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Themes\ThemeChangeNoteProvider;
use Capell\Admin\Data\Themes\ThemeChangeNoteData;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Themes\PagesUnderAnotherTheme;
use Capell\LayoutBuilder\Support\Widgets\WidgetPickerCopyRegistry;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();

    foreach (['business' => 'Business', 'blog' => 'Blog'] as $key => $name) {
        resolve(ThemeRegistry::class)->register(definition: new ThemeDefinitionData(
            key: $key,
            name: $name,
            description: '',
            package: 'vendor/theme-' . $key,
            previewImage: '',
            tags: [],
            bestFit: [],
            presets: [],
            assets: [],
        ));
    }

    resolve(WidgetPickerCopyRegistry::class)->register('capell.widget.business.prices', 'Prices', 'What it costs.');
});

/**
 * @param  list<string>  $widgetKeys
 * @param  array<string, mixed>  $meta
 */
function pagesWithLayout(Site $site, int $pages, string $name, array $widgetKeys = [], ?Theme $theme = null, array $meta = []): Layout
{
    $layout = Layout::factory()->createOne([
        'name' => $name,
        'site_id' => $site->getKey(),
        'theme_id' => $theme?->getKey(),
        'meta' => $meta,
        'containers' => ['main' => ['widgets' => array_map(static fn (string $key): array => ['widget_key' => $key, 'occurrence' => 1], $widgetKeys)]],
    ]);
    Page::factory()->count($pages)->site($site)->create(['layout_id' => $layout->getKey()]);

    return $layout;
}

/** @return list<ThemeChangeNoteData> */
function notesOfLayoutBuilder(string $themeKey, Site ...$sites): array
{
    return resolve(PagesUnderAnotherTheme::class)->themeChangeNotes($themeKey, array_map(static fn (Site $site): int => $site->id, array_values($sites)));
}

it('tells the Themes screen which sections will look simpler, and on how many pages', function (): void {
    $business = Theme::factory()->createOne(['key' => 'business', 'name' => 'Business']);
    $site = Site::factory()->theme($business)->createOne();
    Widget::factory()->createOne(['key' => 'prices-home', 'component' => 'capell.widget.business.prices']);
    Widget::factory()->createOne(['key' => 'prices-jobs', 'component' => 'capell.widget.business.prices']);
    Widget::factory()->createOne(['key' => 'team', 'name' => 'Our team', 'component' => 'capell.widget.business.team']);
    Widget::factory()->createOne(['key' => 'words', 'name' => 'Words', 'component' => 'capell.widget.page-content']);
    // The same section twice on a page is one page.
    pagesWithLayout($site, 2, 'Home', ['prices-home', 'prices-jobs', 'team', 'words']);
    pagesWithLayout($site, 1, 'Jobs', ['prices-jobs']);
    pagesWithLayout(Site::factory()->theme($business)->createOne(), 5, 'Of another site', ['team']);

    $notes = notesOfLayoutBuilder('blog', $site);

    expect(collect(app()->tagged(ThemeChangeNoteProvider::TAG))->contains(static fn (object $provider): bool => $provider instanceof PagesUnderAnotherTheme))->toBeTrue()
        ->and($notes)->toHaveCount(1)
        ->and($notes[0]->remains)->toBeFalse()
        ->and($notes[0]->title)->toBe('2 kinds of section will look simpler in Blog')
        ->and(array_slice($notes[0]->lines, 0, 2))->toBe(['Prices, on 3 pages', 'Our team, on 2 pages'])
        ->and(notesOfLayoutBuilder('business', $site))->toBe([]);
});

it('says which pages keep a theme that somebody chose, before the change and after it', function (): void {
    $business = Theme::factory()->createOne(['key' => 'business', 'name' => 'Business']);
    $blog = Theme::factory()->createOne(['key' => 'blog', 'name' => 'Blog']);
    $site = Site::factory()->theme($business)->createOne();
    Widget::factory()->createOne(['key' => 'team', 'name' => 'Our team', 'component' => 'capell.widget.business.team']);
    pagesWithLayout($site, 2, 'Winter sale', ['team'], $business);
    pagesWithLayout($site, 1, 'News', theme: $blog);
    $demo = pagesWithLayout($site, 1, 'Sample', ['team'], $business, ['theme_demo' => ['theme_key' => 'business']]);

    [$simpler, $kept] = notesOfLayoutBuilder('blog', $site);

    // A section on a page that keeps its theme stays as it is; the page of the demo changes with its site.
    expect($simpler->lines[0])->toBe('Our team, on one page')
        ->and($kept->remains)->toBeTrue()
        ->and($kept->title)->toBe('2 pages keep a theme of their own')
        ->and($kept->lines[0])->toBe('2 pages with the layout “Winter sale” stay in Business');

    $site->forceFill(['theme_id' => $blog->getKey()])->save();

    expect($demo->refresh()->theme_id)->toBeNull()
        ->and(notesOfLayoutBuilder('blog', $site))->toHaveCount(1)
        ->and(notesOfLayoutBuilder('blog', $site)[0]->title)->toBe('2 pages keep a theme of their own');
});

it('counts sections on the websites that get another theme, not on one that has it already', function (): void {
    $business = Theme::factory()->createOne(['key' => 'business', 'name' => 'Business']);
    $blog = Theme::factory()->createOne(['key' => 'blog', 'name' => 'Blog']);
    $changing = Site::factory()->theme($business)->createOne();
    $inBlogAlready = Site::factory()->theme($blog)->createOne();
    Widget::factory()->createOne(['key' => 'team', 'name' => 'Our team', 'component' => 'capell.widget.business.team']);
    pagesWithLayout($changing, 2, 'Home', ['team']);
    pagesWithLayout($inBlogAlready, 5, 'Old home', ['team']);

    $notes = notesOfLayoutBuilder('blog', $changing, $inBlogAlready);

    expect($notes)->toHaveCount(1)
        ->and($notes[0]->lines[0])->toBe('Our team, on 2 pages');
});

it('names a page that an earlier change of theme left behind', function (): void {
    $business = Theme::factory()->createOne(['key' => 'business', 'name' => 'Business']);
    $site = Site::factory()->theme(Theme::factory()->createOne(['key' => 'blog', 'name' => 'Blog']))->createOne();
    pagesWithLayout($site, 1, 'Sample', theme: $business, meta: ['theme_demo' => ['theme_key' => 'business']]);

    expect(notesOfLayoutBuilder('blog', $site)[0]->lines[0])->toBe('One page with the layout “Sample” stays in Business');
});

it('has the same texts in English and German', function (): void {
    $texts = static fn (string $locale): array => require dirname(__DIR__, 3) . '/resources/lang/' . $locale . '/theme_change.php';
    $placeholders = static fn (string $text): array => str($text)->matchAll('/:[a-z]+/')->sort()->values()->all();

    expect(array_keys($texts('de')))->toBe(array_keys($texts('en')))
        ->and(array_map($placeholders, $texts('de')))->toBe(array_map($placeholders, $texts('en')));
});
