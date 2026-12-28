<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Tests\Fixtures;

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\Tests\Fixtures\Models\User;
use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** Items shown on pages, and people with only the named permissions on one site, for the item form's tests. */
final class LayoutBuilderItemForm
{
    public const string OTHER_LANGUAGE_TITLE = 'Live title in another language';

    /** Someone who may change pages and layouts of their site and look at its sections. */
    private const array BASE_GRANTS = [['view', 'Page'], ['update', 'Page'], ['update', 'Layout'], ['view', 'Section']];

    public static function useSitePermissions(): void
    {
        config(['permission.teams' => true]);
        config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
        resolve(PermissionRegistrar::class)->teams = true;
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public static function forgetSitePermissions(): void
    {
        auth()->logout();
        resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
        resolve(PermissionRegistrar::class)->teams = false;
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['permission.teams' => false]);
    }

    /** @param array<string, mixed> $attributes */
    public static function section(?Site $site, array $attributes = []): Section
    {
        $section = Section::factory()->create(['site_id' => $site?->getKey(), ...$attributes]);
        throw_unless($section instanceof Section, RuntimeException::class, 'Expected a section.');
        $section->translations()->delete();
        Translation::factory()->translatable($section)->create([
            'title' => 'Live title',
            'content' => '<p>Live text</p>',
            'meta' => ['summary' => 'Live summary', 'kept' => 'Set elsewhere'],
        ]);

        return $section;
    }

    public static function linkedPage(Site $site): Page
    {
        $page = Page::factory()->create(['site_id' => $site->getKey(), 'name' => 'Linked page']);
        throw_unless($page instanceof Page, RuntimeException::class, 'Expected a page.');
        $page->translations()->delete();
        Translation::factory()->translatable($page)->create(['title' => 'Live title']);

        return $page;
    }

    /** A page that shows the item through a row of its own, so no other page has it. */
    public static function pageShowing(Site $site, Model $item, string $key): Page
    {
        $widget = Widget::factory()->create(['key' => $key, 'name' => $key]);
        Translation::factory()->translatable($widget)->create(['title' => $key]);
        $layout = Layout::factory()->site($site)->create(['containers' => ['main' => ['widgets' => [['widget_key' => $key, 'occurrence' => 1]]]]]);
        $page = Page::factory()->create(['site_id' => $site->getKey(), 'layout_id' => $layout->getKey()]);
        throw_unless($page instanceof Page, RuntimeException::class, 'Expected a page.');

        WidgetAsset::factory()->widget($widget)->occurrence(1)->create([
            'asset_type' => $item->getMorphClass(),
            'asset_id' => $item->getKey(),
            'order' => 1,
            'container' => 'main',
            'pageable_id' => $page->getKey(),
            'pageable_type' => $page->getMorphClass(),
        ]);

        return $page;
    }

    /** @param list<array{string, string}> $grants */
    public static function actAs(mixed $user, Site $site, array $grants): User
    {
        throw_unless($user instanceof User, RuntimeException::class, 'Expected a user.');

        $permissions = Utils::getConfig()->permissions;
        $names = array_map(
            static fn (array $grant): string => FilamentShield::defaultPermissionKeyBuilder(affix: $grant[0], separator: $permissions->separator, subject: $grant[1], case: $permissions->case),
            [...self::BASE_GRANTS, ...$grants],
        );

        foreach ($names as $name) {
            Permission::findOrCreate($name);
        }

        $role = Role::findOrCreate('item-form-editor');
        $role->syncPermissions($names);

        $user->assignRoleForSite($site, $role->name);
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
        resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);

        auth()->login($user);

        return $user;
    }

    public static function builder(Page $page): Testable
    {
        return Livewire::test(LayoutBuilder::class, [
            'layoutId' => $page->layout_id,
            'siteId' => $page->site_id,
            'pageId' => $page->getKey(),
            'pageClass' => Page::class,
        ]);
    }

    public static function open(Page $page, string $type = 'section'): Testable
    {
        return self::builder($page)
            ->mountAction('editWidgetAsset', ['containerKey' => 'main', 'widgetIndex' => 0, 'index' => 0, 'type' => $type]);
    }

    public static function isOpen(Testable $builder): bool
    {
        return $builder->get('mountedActions') !== [];
    }

    public static function submitLabel(Testable $builder): mixed
    {
        return self::openAction($builder)?->getModalSubmitActionLabel();
    }

    /** The line under the open form's heading. */
    public static function description(Testable $builder): string
    {
        $description = self::openAction($builder)?->getModalDescription();

        return is_string($description) ? $description : '';
    }

    /** The state path of the form's words, leaving out those in the item's other language. */
    public static function words(Testable $builder): string
    {
        $key = array_find_key(
            (array) $builder->get('mountedActions.0.data.asset.translations'),
            static fn (mixed $words): bool => ! in_array(data_get($words, 'title'), [null, self::OTHER_LANGUAGE_TITLE], true),
        );
        throw_if($key === null, RuntimeException::class, 'The form holds no words.');

        return 'mountedActions.0.data.asset.translations.' . $key;
    }

    /**
     * Every stored column of the item's words, as the database holds them.
     *
     * @return list<array<string, mixed>>
     */
    public static function storedWords(Model $item): array
    {
        return array_values(DB::table('translations')
            ->where('translatable_type', $item->getMorphClass())
            ->where('translatable_id', $item->getKey())
            ->orderBy('id')
            ->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all());
    }

    public static function title(Model $item): mixed
    {
        return self::storedWords($item)[0]['title'] ?? null;
    }

    public static function meta(Model $item): mixed
    {
        $meta = self::storedWords($item)[0]['meta'] ?? null;

        return is_string($meta) ? json_decode($meta, true) : null;
    }

    /** @return list<Section> */
    public static function drafts(Section $section): array
    {
        return array_values(Section::query()->withoutGlobalScopes()->where('uuid', $section->uuid)->where('workspace_id', '>', 0)->orderBy('id')->get()->all());
    }

    private static function openAction(Testable $builder): ?Action
    {
        $component = $builder->instance();
        throw_unless($component instanceof LayoutBuilder, RuntimeException::class, 'Expected the layout builder.');

        return $component->getMountedAction();
    }
}
