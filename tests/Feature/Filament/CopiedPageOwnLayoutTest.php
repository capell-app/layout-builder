<?php

declare(strict_types=1);

use Capell\Admin\Actions\Users\SeedRolePresetRolesAction;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Actions\Page\ReplicatePageAction as HeaderCopyAction;
use Capell\Admin\Filament\Actions\Table\ReplicatePageAction as RowCopyAction;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Actions\GrantLayoutBuilderDefaultRolePermissionsAction;
use Capell\LayoutBuilder\Filament\Extenders\LayoutBuilderPageCopyFormExtender;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Loader\LayoutLoader;
use Capell\LayoutBuilder\Support\WidgetNameOnPage;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

use function Pest\Laravel\get;

use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpFoundation\Response;

uses(CreatesAdminUser::class, TestingFrontend::class);

beforeEach(function (): void {
    Storage::fake('public');
    test()->actingAsAdmin();
});

/**
 * Two live pages on one layout, as a theme brings it: an opening with a headline in two languages, a background and an
 * item of the page's own with a picture; the page's text; a menu; and an area linked to a saved layout.
 *
 * @return array{page: Page, other: Page, layout: Layout, hero: Widget, item: WidgetAsset}
 */
function copiedPageFixture(): array
{
    $english = Language::factory()->english()->createOne(['default' => true]);
    $french = Language::factory()->french()->createOne(['default' => false]);
    $site = Site::factory()->language($english)->withTranslations([$english, $french], siteDomainData: ['domain' => 'localhost', 'scheme' => 'http', 'path' => null])->createOne();

    $hero = Widget::factory()->createOne(['key' => 'spring-hero', 'meta' => ['background_color' => 'red']]);
    Translation::factory()->translatable($hero)->language($english)->createOne(['title' => 'Fresh fish daily']);
    Translation::factory()->translatable($hero)->language($french)->createOne(['title' => 'Poisson frais']);
    $hero->addMedia(UploadedFile::fake()->image('sea.jpg'))->toMediaCollection('background_image', 'public');
    Widget::factory()->createOne(['key' => 'page-content']);
    Widget::factory()->createOne(['key' => 'site-menu', 'component' => 'capell.widget.navigation']);
    $hours = Widget::factory()->createOne(['key' => 'opening-hours']);
    Translation::factory()->translatable($hours)->language($english)->createOne(['title' => 'Open daily']);

    $layout = Layout::factory()->site($site)->default()->createOne(['name' => 'Theme layout', 'containers' => [
        'top' => ['widgets' => [
            ['widget_key' => 'site-menu', 'occurrence' => 1],
            ['widget_key' => 'spring-hero', 'occurrence' => 2, 'meta' => ['margin' => ['lg']]],
        ]],
        'main' => ['widgets' => [['widget_key' => 'page-content', 'occurrence' => 1]]],
        'hours' => [
            'meta' => ['preset' => ['preset_id' => 5, 'preset_item_id' => 'hours', 'key' => 'hours', 'locked' => true]],
            'widgets' => [['widget_key' => 'opening-hours', 'occurrence' => 1]],
        ],
    ]]);
    $layout->addMedia(UploadedFile::fake()->image('waves.jpg'))->toMediaCollection('top-background', 'public');

    $make = static fn (string $name): Page => Page::factory()->site($site)->layout($layout)->withTranslations(
        [$english, $french],
        data: ['title' => $name, 'content' => '<p>Words of ' . $name . '</p>'],
        slug: strtolower($name),
    )->createOne(['name' => $name, 'visible_from' => now()->subDay(), 'visible_until' => null]);
    $page = $make('Prices');
    $other = $make('Contact');
    $item = WidgetAsset::factory()->widget($hero)->page($page, 'top', 2)->createOne(['asset_type' => $page->getMorphClass(), 'asset_id' => $other->getKey()]);
    $item->addMedia(UploadedFile::fake()->image('boat.jpg'))->toMediaCollection('hero_image_desktop', 'public');

    return ['page' => $page, 'other' => $other, 'layout' => $layout->refresh(), 'hero' => $hero->refresh(), 'item' => $item->refresh()];
}

/** @param  array<string, mixed>  $choices */
function copyPageInAdmin(Page $page, array $choices = [], bool $header = false): Page
{
    $component = $header ? Livewire::test(EditPage::class, ['record' => $page->getKey()]) : Livewire::test(ListPages::class);
    $component->mountAction($header ? HeaderCopyAction::class : TestAction::make(RowCopyAction::class)->table($page));

    if ($choices !== []) {
        $component->setActionData($choices);
    }

    $component->callMountedAction()->assertHasNoActionErrors();

    return Page::query()->latest('id')->firstOrFail();
}

function placedKey(Page $page, string $place): string
{
    $key = data_get($page->fresh()?->layout?->containers, $place . '.widget_key');

    return is_string($key) ? $key : '';
}

function ownHeroOf(Page $copy): Widget
{
    return Widget::query()->where('key', placedKey($copy, 'top.widgets.1'))->sole();
}

/**
 * What a visitor gets with a new request.
 *
 * @return TestResponse<Response>
 */
function visitPage(string $address): TestResponse
{
    app()->forgetInstance(LayoutLoader::class);

    return get($address);
}

/** @return array<string, array<array-key, array<array-key, mixed>>> every row, as it is stored */
function storedRows(): array
{
    $rows = [];

    foreach ([Page::class, Layout::class, Widget::class, WidgetAsset::class, Translation::class, Media::class] as $model) {
        $rows[$model] = (new $model)->newQueryWithoutScopes()->toBase()->orderBy('id')->get()
            ->keyBy('id')->map(static fn (object $row): array => (array) $row)->all();
    }

    return $rows;
}

/** @param  array<string, array<array-key, array<array-key, mixed>>>  $before */
function expectRowsUntouched(array $before): void
{
    $now = storedRows();

    foreach ($before as $model => $rows) {
        // The place in the tree of pages moves when a page is added beside it.
        $plain = static fn (array $row): array => array_diff_key($row, ['_lft' => true, '_rgt' => true]);
        expect(array_map($plain, array_intersect_key($now[$model], $rows)))->toEqual(array_map($plain, $rows), $model);
    }
}

it('gives a copied page its own layout, texts, pictures and items, and leaves the original as it was', function (bool $header): void {
    ['page' => $page, 'layout' => $layout, 'hero' => $hero] = copiedPageFixture();
    $before = storedRows();

    $copy = copyPageInAdmin($page, header: $header);

    expectRowsUntouched($before);
    expect($copy->layout_id)->not->toBe($layout->id);
    $own = ownHeroOf($copy);
    $item = $own->assets()->sole();

    expect($copy->layout?->default)->toBeFalse()
        ->and(Layout::query()->count())->toBe(2)
        ->and($copy->layout?->getFirstMedia('top-background')?->file_name)->toBe('waves.jpg')
        ->and($own->id)->not->toBe($hero->id)
        ->and($own->designKey())->toBe('spring-hero')
        ->and($own->meta)->toBe(['background_color' => 'red'])
        ->and(data_get($copy->layout?->containers, 'top.widgets.1.meta'))->toBe(['margin' => ['lg']])
        ->and($own->translations()->orderBy('id')->pluck('title')->all())->toBe(['Fresh fish daily', 'Poisson frais'])
        ->and($own->getFirstMedia('background_image')?->file_name)->toBe('sea.jpg')
        ->and([$item->pageable_id, $item->container, $item->occurrence])->toBe([$copy->id, 'top', 1])
        ->and($item->getFirstMedia('hero_image_desktop')?->file_name)->toBe('boat.jpg')
        ->and(WidgetAsset::query()->where('pageable_id', $copy->id)->count())->toBe(1);
})->with(['from the page' => true, 'from the list' => false]);

it('keeps what is meant to be the same everywhere shared', function (): void {
    ['page' => $page] = copiedPageFixture();

    $copy = copyPageInAdmin($page);

    expect($copy->layout_id)->not->toBe($page->layout_id)
        ->and(placedKey($copy, 'top.widgets.0'))->toBe('site-menu')
        ->and(placedKey($copy, 'main.widgets.0'))->toBe('page-content')
        ->and(placedKey($copy, 'hours.widgets.0'))->toBe('opening-hours');
});

it('gives a menu or footer its own copy once it holds words in its settings', function (string $component): void {
    ['page' => $page] = copiedPageFixture();
    Widget::query()->where('key', 'site-menu')->sole()->update(['component' => $component, 'meta' => ['brand' => 'Harbour fish']]);

    $own = Widget::query()->where('key', placedKey(copyPageInAdmin($page), 'top.widgets.0'))->sole();

    expect($own->key)->not->toBe('site-menu')->and($own->getMeta('brand'))->toBe('Harbour fish');
})->with(['capell.widget.navigation', 'capell.widget.foundation.footer']);

it('keeps the picture of one page when that of the other is replaced', function (bool $onTheCopy): void {
    ['page' => $page, 'hero' => $hero] = copiedPageFixture();
    $own = ownHeroOf(copyPageInAdmin($page));
    [$changed, $kept] = $onTheCopy ? [$own, $hero] : [$hero, $own];

    $changed->addMedia(UploadedFile::fake()->image('harbour.jpg'))->toMediaCollection('background_image', 'public');

    $picture = $kept->refresh()->getFirstMedia('background_image');
    assert($picture instanceof Media);
    expect($picture->file_name)->toBe('sea.jpg')
        ->and($changed->refresh()->getFirstMedia('background_image')?->file_name)->toBe('harbour.jpg');
    Storage::disk('public')->assertExists($picture->getPathRelativeToRoot());
})->with(['on the copy' => true, 'on the original' => false]);

it('shows visitors nothing of a change to the other page, in either direction', function (): void {
    ['page' => $page, 'hero' => $hero] = copiedPageFixture();
    $copy = copyPageInAdmin($page);
    auth()->logout();
    visitPage('/prices-2')->assertNotFound();
    $copy->update(['visible_from' => now()->subHour()]);
    visitPage('/prices-2')->assertOk()->assertSee('Fresh fish daily');

    ownHeroOf($copy)->translations()->orderBy('id')->firstOrFail()->update(['title' => 'Only on the copy']);
    visitPage('/prices')->assertOk()->assertSee('Fresh fish daily')->assertDontSee('Only on the copy');
    visitPage('/prices-2')->assertOk()->assertSee('Only on the copy');

    $hero->translations()->orderBy('id')->firstOrFail()->update(['title' => 'Only on the first']);
    visitPage('/prices-2')->assertOk()->assertDontSee('Only on the first');
    visitPage('/prices')->assertOk()->assertSee('Only on the first');
});

it('leaves one page whole when the other is deleted for good', function (string $deleted): void {
    ['page' => $page, 'layout' => $layout, 'hero' => $hero] = copiedPageFixture();
    $copy = copyPageInAdmin($page);
    $own = ownHeroOf($copy);
    $ownLayout = Layout::query()->findOrFail($copy->layout_id);
    [$goes, $goingLayout, $goingWidget, $stays, $kept] = $deleted === 'the original'
        ? [$page, $layout, $hero, $copy, $own]
        : [$copy, $ownLayout, $own, $page, $hero];

    $goes->forceDelete();
    $goingWidget->forceDelete();
    // The other page that still uses the shared layout is not part of this.
    Page::query()->where('layout_id', $goingLayout->id)->update(['layout_id' => $stays->layout_id]);
    $goingLayout->delete();

    $item = $kept->assets()->where('pageable_id', $stays->id)->sole();
    $pictures = [$kept->getFirstMedia('background_image'), $item->getFirstMedia('hero_image_desktop'), $stays->refresh()->layout?->getFirstMedia('top-background')];

    expect($kept->translations()->count())->toBe(2);

    foreach ($pictures as $picture) {
        assert($picture instanceof Media);
        Storage::disk('public')->assertExists($picture->getPathRelativeToRoot());
    }
})->with(['the original', 'the copy']);

it("shares the layout and the texts when that is chosen, with the pictures of the page's own items", function (): void {
    ['page' => $page, 'layout' => $layout, 'hero' => $hero] = copiedPageFixture();
    $widgets = Widget::query()->count();

    $copy = copyPageInAdmin($page, [LayoutBuilderPageCopyFormExtender::FIELD => false]);

    $item = $hero->assets()->where('pageable_id', $copy->id)->sole();
    expect($copy->layout_id)->toBe($layout->id)
        ->and(Widget::query()->count())->toBe($widgets)
        ->and(Layout::query()->count())->toBe(1)
        ->and($item->getFirstMedia('hero_image_desktop')?->file_name)->toBe('boat.jpg');
});

it('uses another layout chosen in the window as it is', function (): void {
    ['page' => $page] = copiedPageFixture();
    $chosen = Layout::factory()->createOne(['site_id' => $page->site_id, 'name' => 'Chosen']);

    Livewire::test(ListPages::class)
        ->mountAction(TestAction::make(RowCopyAction::class)->table($page))
        ->assertFormFieldVisible(LayoutBuilderPageCopyFormExtender::FIELD)
        ->setActionData(['layout_id' => $chosen->id])
        ->assertFormFieldHidden(LayoutBuilderPageCopyFormExtender::FIELD)
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(Page::query()->latest('id')->firstOrFail()->layout_id)->toBe($chosen->id)->and(Layout::query()->count())->toBe(2);
});

function actAsDefaultRole(RolePreset $preset, Page $page): void
{
    foreach (resolve(RoleTemplatePermissions::class)->permissionsFor($preset->template()) as $name) {
        Permission::findOrCreate($name, 'web');
    }

    SeedRolePresetRolesAction::run();
    GrantLayoutBuilderDefaultRolePermissionsAction::run();
    /** @var User $person */
    $person = test()->createUser();
    $person->assignRoleForSite(Site::query()->findOrFail($page->site_id), $preset->roleName());

    test()->actingAs($person);
    expect($person->can('create', Layout::class))->toBeFalse();
}

it('gives the copy its own layout, texts and pictures when somebody makes it who may not create layouts', function (RolePreset $preset): void {
    ['page' => $page, 'layout' => $layout, 'hero' => $hero] = copiedPageFixture();
    $sea = $hero->getFirstMedia('background_image');
    assert($sea instanceof Media);
    Translation::factory()->translatable($sea)->language(Language::query()->where('code', 'en')->firstOrFail())->createOne(['title' => 'The sea']);
    actAsDefaultRole($preset, $page);
    $before = storedRows();

    Livewire::test(ListPages::class)
        ->mountAction(TestAction::make(RowCopyAction::class)->table($page))
        ->assertFormFieldVisible(LayoutBuilderPageCopyFormExtender::FIELD)
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expectRowsUntouched($before);
    $copy = Page::query()->latest('id')->firstOrFail();
    expect($copy->layout_id)->not->toBe($layout->id)
        ->and(ownHeroOf($copy)->id)->not->toBe($hero->id)
        ->and($copy->layout?->site_id)->toBe($layout->site_id)
        ->and($copy->layout?->getFirstMedia('top-background')?->file_name)->toBe('waves.jpg')
        ->and(ownHeroOf($copy)->assets()->sole()->getFirstMedia('hero_image_desktop')?->file_name)->toBe('boat.jpg');
    $picture = ownHeroOf($copy)->getFirstMedia('background_image');
    expect($picture?->file_name)->toBe('sea.jpg')
        ->and(Translation::query()->where(['translatable_type' => $sea->getMorphClass(), 'translatable_id' => $picture?->getKey()])->pluck('title')->all())->toBe(['The sea']);
})->with(['an editor' => RolePreset::Editor, 'an author' => RolePreset::Author]);

it('lets an author share the layout too, with the pictures of the items', function (): void {
    ['page' => $page, 'layout' => $layout, 'hero' => $hero] = copiedPageFixture();
    actAsDefaultRole(RolePreset::Author, $page);

    $copy = copyPageInAdmin($page, [LayoutBuilderPageCopyFormExtender::FIELD => false]);

    expect($copy->layout_id)->toBe($layout->id)
        ->and($hero->assets()->where('pageable_id', $copy->id)->sole()->getFirstMedia('hero_image_desktop')?->file_name)->toBe('boat.jpg');
});

it('names a copied widget after its page, also when the page was a copy itself', function (): void {
    ['page' => $page, 'hero' => $hero] = copiedPageFixture();
    $hero->update(['name' => 'Hero']);

    $second = copyPageInAdmin($page);
    $third = copyPageInAdmin($second);

    expect(ownHeroOf($second)->name)->toBe('Hero, Prices (2)')
        ->and(ownHeroOf($third)->name)->toBe('Hero, Prices (3)')
        ->and($hero->refresh()->name)->toBe('Hero');
});

it('cuts long names and keeps the number of the page', function (): void {
    $long = str_repeat('Größe ', 40);
    $name = static fn (string $widget, string $original, string $copy): string => WidgetNameOnPage::for(
        (new Widget)->forceFill(['name' => $widget]),
        (new Page)->forceFill(['name' => $original]),
        (new Page)->forceFill(['name' => $copy]),
    );
    $second = $name($long, $long, $long . ' (2)');

    expect(mb_strlen($second))->toBeLessThanOrEqual(170)
        ->and($second)->toStartWith('Größe Größe')->toEndWith('… (2)')
        ->and($name($second, $long . ' (2)', $long . ' (3)'))->toBe(str_replace('(2)', '(3)', $second));
});

it('leaves no page, layout, widget, item or file behind when it fails halfway', function (): void {
    ['page' => $page] = copiedPageFixture();
    $before = storedRows();
    $files = Storage::disk('public')->allFiles();
    // The widget and its background are copied by then, and its item is not finished.
    Event::listen('eloquent.created: ' . WidgetAsset::class, static function (WidgetAsset $item): void {
        throw_if($item->widget?->key !== 'spring-hero', RuntimeException::class, 'Stopped halfway.');
    });

    expect(static fn (): Page => copyPageInAdmin($page))->toThrow(RuntimeException::class, 'Stopped halfway.')
        ->and(storedRows())->toEqual($before)
        ->and(Storage::disk('public')->allFiles())->toBe($files);
});

it('says all of this in short sentences, in both languages', function (string $locale): void {
    foreach (['page_copy_own_layout_on', 'page_copy_own_layout_off', 'page_copy_shared_workspace'] as $key) {
        $text = (string) trans('capell-layout-builder::generic.' . $key, [], $locale);

        expect(mb_strlen($text))->toBeLessThanOrEqual(120)->and($text)->not->toContain('::');
    }
})->with(['en', 'de']);
