<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\ResolvePageEditorProviderAction;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Capell\LayoutBuilder\Models\Widget;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Schemas\Components\Section;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    foreach ([
        'page-content' => WidgetComponentEnum::PageContent->value,
        'page-slot' => WidgetComponentEnum::PageSlot->value,
        'trail' => WidgetComponentEnum::PageBreadcrumbs->value,
        'latest' => WidgetComponentEnum::PageLatest->value,
        'site-footer' => 'capell.widget.foundation.footer',
        'banner' => 'capell.widget.foundation.hero',
        'prices' => 'capell.widget.foundation.features',
    ] as $key => $component) {
        Widget::factory()->create(['key' => $key, 'component' => $component]);
    }

    Widget::factory()->create(['key' => 'switched-off', 'component' => 'capell.widget.foundation.features', 'status' => false]);
});

/**
 * @param  array<string, list<string>>  $areas  an area whose name starts with "hidden " is switched off
 * @param  array<string, mixed>  $attributes
 */
function pageWithSections(array $areas, ?string $content = null, ?string $hero = null, array $attributes = []): Page
{
    $language = Language::query()->first() ?? Language::factory()->english()->create();
    $site = Site::query()->first() ?? Site::factory()->language($language)->withTranslations($language)->create();
    $containers = [];

    foreach ($areas as $area => $widgets) {
        $name = Str::after($area, 'hidden ');
        $containers[$name] = [
            'meta' => ['area' => $name, 'hidden' => $name !== $area],
            'widgets' => array_map(static fn (string $key): array => ['widget_key' => $key], $widgets),
        ];
    }

    $layout = Layout::factory()->site($site)->create(['containers' => $containers]);

    return Page::factory()->site($site)
        ->withTranslations($language, ['title' => 'Our vans', 'content' => $content, 'meta' => ['hero' => $hero]])
        ->create(['layout_id' => $layout->getKey(), ...$attributes])
        ->refresh();
}

/** Whether the page form says that this page's words are in the visual editor, and the person may open it. */
function wordsAreInVisualEditor(Page $page): bool
{
    return resolve(ResolvePageEditorProviderAction::class)->wordsEditor($page)?->url !== null;
}

/** Signs in somebody whose role on the page's site holds these permissions and no others. */
function signInWithOnly(Page $page, string ...$permissions): void
{
    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;

    $role = Role::findOrCreate('page-only-editor', 'web');
    $role->givePermissionTo($permissions);

    $site = $page->site;
    throw_unless($site instanceof Site, RuntimeException::class, 'Expected the page to have a site.');

    $editor = User::factory()->create();
    $editor->assignRoleForSite($site, $role);

    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site);

    test()->actingAs($editor);
}

it('knows which editor holds the words of a page', function (array $areas, ?string $content, ?string $hero, bool $visualEditor): void {
    $this->actingAsAdmin();

    expect(wordsAreInVisualEditor(pageWithSections($areas, $content, $hero)))->toBe($visualEditor);
})->with([
    'sections around an empty page text' => [['main' => ['banner', 'page-content', 'prices']], '<p></p>', null, true],
    'sections, and the page text is placed nowhere' => [['main' => ['banner', 'prices']], '<p>Nobody sees this</p>', null, true],
    'an article under a banner' => [['main' => ['banner', 'page-content', 'prices']], '<p>Open on Sundays</p>', null, false],
    'only hero text of its own' => [['main' => ['banner', 'page-content']], null, '<p>Vans for hire</p>', false],
    'a plain text page' => [['main' => ['page-content']], '<p>Open on Sundays</p>', null, false],
    'a new page with nothing in it yet' => [['main' => ['trail', 'page-content', 'page-slot', 'site-footer'], 'sidebar' => ['latest']], null, null, false],
    'a section in the sidebar only' => [['main' => ['page-content'], 'sidebar' => ['prices']], null, null, false],
    'a section nobody sees' => [['main' => ['page-content', 'switched-off'], 'hidden extra' => ['banner']], null, null, false],
    'a layout without widgets' => [['main' => []], null, null, false],
]);

it('counts a home page with a section as made of sections, also when the page holds words', function (): void {
    $this->actingAsAdmin();
    $home = Blueprint::query()->firstWhere('key', 'home') ?? Blueprint::factory()->page()->create(['key' => 'home']);
    $attributes = ['blueprint_id' => $home->getKey()];

    expect(wordsAreInVisualEditor(pageWithSections(['main' => ['banner', 'page-content']], '<p>Welcome</p>', '<p>Vans</p>', $attributes)))->toBeTrue()
        ->and(wordsAreInVisualEditor(pageWithSections(['main' => ['page-content']], '<p>Welcome</p>', null, $attributes)))->toBeFalse();
});

it('offers no visual editor to somebody who may not change the layout, and none for a page in the bin', function (): void {
    $page = pageWithSections(['main' => ['banner', 'page-content']]);

    $this->actingAsAdmin();
    expect(wordsAreInVisualEditor($page))->toBeTrue();

    $page->delete();
    expect(wordsAreInVisualEditor($page))->toBeFalse();
    $page->restore();

    signInWithOnly($page, 'View:Page', 'Update:Page', 'EditLayout:Page');
    expect(PageResource::canEdit($page))->toBeTrue()
        ->and(VisualEditorPage::offersEditorFor($page))->toBeFalse()
        ->and(wordsAreInVisualEditor($page))->toBeFalse();
});

it('leads from the list to the details of both kinds of page, with the visual editor beside them, without asking the database for each row', function (): void {
    $this->actingAsAdmin();
    $sections = pageWithSections(['main' => ['banner', 'page-content']]);
    $text = pageWithSections(['main' => ['banner', 'page-content']], '<p>Open on Sundays</p>');
    $queries = static function (): int {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        livewire(ListPages::class)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    get(ListPages::getUrl())->assertOk()
        ->assertSee('href="' . EditPage::getUrl(['record' => $sections]), escape: false)
        ->assertSee('href="' . EditPage::getUrl(['record' => $text]), escape: false)
        ->assertSee('href="' . VisualEditorPage::urlFor($sections), escape: false)
        ->assertSee('href="' . VisualEditorPage::urlFor($text), escape: false);

    $queries();
    $short = $queries();

    for ($more = 0; $more < 4; $more++) {
        pageWithSections(['main' => ['banner', 'page-content']]);
        pageWithSections(['main' => ['banner', 'page-content']], '<p>Open on Sundays</p>');
    }

    expect($queries())->toBe($short);
});

it('keeps the text of a page made of sections in one fold, closed while it is empty', function (?string $content, ?string $hero, ?bool $closed): void {
    $this->actingAsAdmin();
    $page = pageWithSections(['main' => ['banner', 'prices']], $content, $hero);
    $form = livewire(EditPage::class, ['record' => $page->getRouteKey()])->assertOk();
    $instance = $form->instance();
    throw_unless($instance instanceof EditPage, RuntimeException::class, 'Expected the page form.');
    $boxes = collect($instance->getSchema('form')?->getFlatComponents() ?? [])
        ->first(fn (mixed $component): bool => $component instanceof Section && $component->getHeading() === __('capell-layout-builder::generic.page_text'));
    throw_unless($boxes instanceof Section, RuntimeException::class, 'The form has no fold for the text.');

    expect($boxes->isCollapsed())->toBe($closed)
        ->and(array_keys($boxes->getChildSchema()?->getFlatFields() ?? []))->toContain('content', 'meta.hero');
    // The editor stands in the form, so no button there sends anybody to it. The one way is in the menu of the page.
    $form->assertActionHasUrl('visualEditor', VisualEditorPage::urlFor($page));
    expect(substr_count($form->html(), 'href="' . VisualEditorPage::urlFor($page) . '"'))->toBe(1);
})->with([
    'both are empty' => [null, null, true],
    'only empty paragraphs' => ['<p></p>', '<p></p>', true],
    'words in Content' => ['<p>Open on Sundays</p>', null, false],
    'words in Hero text' => [null, '<p>Vans for hire</p>', false],
]);
