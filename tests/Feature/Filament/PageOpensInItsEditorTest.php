<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\ResolvePageEditorProviderAction;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Support\Pages\NarrowScreen;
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

function opensInVisualEditor(Page $page): bool
{
    $url = ResolvePageEditorProviderAction::run($page)['url'];
    expect($url)->toBeIn([VisualEditorPage::urlFor($page), EditPage::getUrl(['record' => $page])]);

    return $url === VisualEditorPage::urlFor($page);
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

it('opens a page in the editor that holds its words', function (array $areas, ?string $content, ?string $hero, bool $visualEditor): void {
    $this->actingAsAdmin();

    expect(opensInVisualEditor(pageWithSections($areas, $content, $hero)))->toBe($visualEditor);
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

it('opens a home page with a section in the visual editor, also when the page holds words', function (): void {
    $this->actingAsAdmin();
    $home = Blueprint::query()->firstWhere('key', 'home') ?? Blueprint::factory()->page()->create(['key' => 'home']);
    $attributes = ['blueprint_id' => $home->getKey()];

    expect(opensInVisualEditor(pageWithSections(['main' => ['banner', 'page-content']], '<p>Welcome</p>', '<p>Vans</p>', $attributes)))->toBeTrue()
        ->and(opensInVisualEditor(pageWithSections(['main' => ['page-content']], '<p>Welcome</p>', null, $attributes)))->toBeFalse();
});

it('opens the form for somebody who may not change the layout, for a page in the bin and on a phone', function (): void {
    $page = pageWithSections(['main' => ['banner', 'page-content']]);

    $this->actingAsAdmin();
    expect(opensInVisualEditor($page))->toBeTrue();

    request()->cookies->set(NarrowScreen::COOKIE, '1');
    expect(opensInVisualEditor($page))->toBeFalse();
    request()->cookies->remove(NarrowScreen::COOKIE);

    $page->delete();
    expect(opensInVisualEditor($page))->toBeFalse();
    $page->restore();

    signInWithOnly($page, 'View:Page', 'Update:Page', 'EditLayout:Page');
    expect(PageResource::canEdit($page))->toBeTrue()
        ->and(VisualEditorPage::offersEditorFor($page))->toBeFalse()
        ->and(opensInVisualEditor($page))->toBeFalse();
});

it('links both kinds of page from the list without asking the database for each row', function (): void {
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
        ->assertSee('href="' . VisualEditorPage::urlFor($sections), escape: false)
        ->assertSee('href="' . EditPage::getUrl(['record' => $text]), escape: false)
        ->assertDontSee(VisualEditorPage::urlFor($text), escape: false);

    $queries();
    $short = $queries();

    for ($more = 0; $more < 4; $more++) {
        pageWithSections(['main' => ['banner', 'page-content']]);
        pageWithSections(['main' => ['banner', 'page-content']], '<p>Open on Sundays</p>');
    }

    expect($queries())->toBe($short);
});

it('says on the form where the words are, with the empty boxes closed and written ones open', function (?string $content, ?string $hero, ?bool $closed): void {
    $this->actingAsAdmin();
    $page = pageWithSections(['main' => ['banner', 'prices']], $content, $hero);
    $form = livewire(EditPage::class, ['record' => $page->getRouteKey()])->assertOk();
    $instance = $form->instance();
    throw_unless($instance instanceof EditPage, RuntimeException::class, 'Expected the page form.');
    $boxes = collect($instance->getSchema('form')?->getFlatComponents() ?? [])
        ->first(fn (mixed $component): bool => $component instanceof Section && $component->getHeading() === __('capell-layout-builder::message.page_words_in_sections'));
    throw_unless($boxes instanceof Section, RuntimeException::class, 'The form does not say where the words are.');

    expect($boxes->isCollapsed())->toBe($closed)
        ->and(array_keys($boxes->getChildSchema()?->getFlatFields() ?? []))->toContain('content', 'meta.hero');
    $form->assertSeeHtml('href="' . VisualEditorPage::urlFor($page) . '"');
})->with([
    'both are empty' => [null, null, true],
    'only empty paragraphs' => ['<p></p>', '<p></p>', true],
    'words in Content' => ['<p>Open on Sundays</p>', null, false],
    'words in Hero text' => [null, '<p>Vans for hire</p>', false],
]);
