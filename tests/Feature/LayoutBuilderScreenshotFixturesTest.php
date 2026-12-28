<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Tests\Feature;

use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\ExtraWidgets\Tests\Support\ExtraWidgetProviders;
use Capell\Frontend\Actions\BuildPublicPageRenderDataAction;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\LayoutBuilder\Actions\SeedWidgetIntegrityScreenshotFixturesAction;
use Capell\LayoutBuilder\Actions\WidgetExtensions\RenderPublicWidgetExtensionAction;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Loader\LayoutLoader;
use Capell\LayoutBuilder\Tests\LayoutBuilderTestCase;
use Capell\ScreenshotFixtures\FixtureState;
use Capell\Tests\Fixtures\Models\User;
use Capell\WidgetAudioPlaylist\Data\AudioPlaylistInputData;
use Capell\WidgetBeforeAfter\Data\BeforeAfterInputData;
use Capell\WidgetContentReveal\Data\ContentRevealInputData;
use Capell\WidgetCountdown\Data\CountdownInputData;
use Capell\WidgetDataChart\Data\DataChartInputData;
use Capell\WidgetHotspots\Data\HotspotsInputData;
use Capell\WidgetLivePoll\Data\LivePollInputData;
use Capell\WidgetLivePoll\Models\Poll;
use Capell\WidgetLocationMap\Data\LocationMapInputData;
use Capell\WidgetSlideshow\Data\SlideshowInputData;
use Capell\WidgetYouTube\Data\YouTubeInputData;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Iterator;
use Livewire\Livewire;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Workbench\App\Actions\PrepareLayoutBuilderScreenshotAction;
use Workbench\App\Actions\PrepareWidgetScreenshotsAction;
use Workbench\App\Actions\SeedAdminScreenshotFixtureAction;
use Workbench\App\Console\Commands\SeedLayoutBuilderIntegrityScreenshotFixturesCommand;
use Workbench\App\Support\WidgetScreenshotFixtureRoutes;
use Workbench\App\Support\WidgetScreenshotFixtures;

final class LayoutBuilderScreenshotFixturesTest extends LayoutBuilderTestCase
{
    #[Override]
    protected function assertPostConditions(): void
    {
        parent::assertPostConditions();

        $this->assertTrue(DB::connection()->getPdo()->inTransaction(), 'Screenshot fixture preparation must preserve the test transaction.');
    }

    /** @return Iterator<string, array{bool}> */
    public static function publicLayoutVariants(): Iterator
    {
        yield 'main and sidebar' => [false];
        yield 'full width' => [true];
    }

    public function test_it_renders_safe_public_layout_builder_screenshot_fixtures(): void
    {
        // Livewire's auto-injected asset state is request-scoped, but the
        // Testbench lifecycle does not flush it between ordinary HTTP tests.
        // These routes intentionally render standalone public HTML.
        Livewire::flushState();

        $fixtures = [
            '/screenshot-fixtures/layout-builder/main-sidebar' => [
                'Main content with sidebar',
                'A composed page with supporting content',
                'On this page',
                'Strategy content block',
            ],
            '/screenshot-fixtures/layout-builder/full-width' => [
                'Full width content',
                'Full width sections for broad storytelling',
                'Feature grid',
                'Supporting editorial copy',
            ],
            '/screenshot-fixtures/layout-builder/preset-action' => [
                'Layout preset action',
                'Save this container as a preset',
                'Reusable layout patterns',
                'Fixture state',
            ],
            '/screenshot-fixtures/layout-builder/undo-redo-actions' => [
                'Undo and redo actions',
                'Recover from layout changes',
                'Undo mutation',
                'Redo mutation',
            ],
            '/screenshot-fixtures/layout-builder/bulk-change-criteria' => [
                'Bulk change criteria',
                'Scope the layouts to update',
                'Bulk layout operations',
                'Ready for review',
            ],
            '/screenshot-fixtures/layout-builder/bulk-change-review' => [
                'Bulk change review',
                'Review affected layouts before approval',
                'Safe review step',
                'Hash guarded',
            ],
        ];

        foreach ($fixtures as $path => $visibleContent) {
            $response = $this->get($path);

            $response->assertOk();

            foreach ($visibleContent as $content) {
                $response->assertSee($content, false);
            }

            $html = (string) $response->getContent();

            $this->assertStringNotContainsString('data-layout-builder-editor', $html);
            $this->assertStringNotContainsString('wire:', $html);
            $this->assertStringNotContainsString('signed', $html);
            $this->assertStringNotContainsString('filament', $html);
        }
    }

    public function test_it_rejects_unknown_layout_builder_screenshot_fixture_screens(): void
    {
        $this->get('/screenshot-fixtures/layout-builder/missing')->assertNotFound();
    }

    public function test_it_requires_a_session_before_resolving_the_native_editor_fixture(): void
    {
        $language = Language::factory()->create();
        Site::factory()->language($language)->withTranslations($language)->create();
        $counts = [Page::query()->count(), Layout::query()->count(), Widget::query()->count()];

        $this->get('/screenshot-fixtures/layout-builder-admin-editor')->assertRedirect('/admin/login');

        $this->assertSame($counts, [Page::query()->count(), Layout::query()->count(), Widget::query()->count()]);
    }

    public function test_it_redirects_to_the_dedicated_native_editor_without_mutating_records(): void
    {
        $language = Language::factory()->create();
        $site = Site::factory()->language($language)->withTranslations($language)->create();
        $page = Page::factory()->site($site)->withTranslations($language)->create([
            'uuid' => WidgetScreenshotFixtures::uuid('layout-builder-page'),
            'name' => 'Workshop programme',
        ]);
        $other = Page::factory()->site($site)->withTranslations($language)->create();
        $before = $other->refresh()->getRawOriginal();
        $counts = [Page::query()->count(), Layout::query()->count(), Widget::query()->count()];
        $admin = User::factory()->create()->assignRole('super_admin');

        $this->actingAs($admin)->get('/screenshot-fixtures/layout-builder-admin-editor')
            ->assertRedirect('/admin/pages/' . $page->getRouteKey() . '/visual-editor');

        $this->assertSame($counts, [Page::query()->count(), Layout::query()->count(), Widget::query()->count()]);
        $this->assertSame($before, $other->fresh()->getRawOriginal());
    }

    public function test_it_refuses_a_missing_native_editor_seed_without_creating_content(): void
    {
        $language = Language::factory()->create();
        Site::factory()->language($language)->withTranslations($language)->create();
        $counts = [Page::query()->count(), Layout::query()->count(), Widget::query()->count()];
        $admin = User::factory()->create()->assignRole('super_admin');

        $this->actingAs($admin)->get('/screenshot-fixtures/layout-builder-admin-editor')->assertNotFound();

        $this->assertSame($counts, [Page::query()->count(), Layout::query()->count(), Widget::query()->count()]);
    }

    #[DataProvider('publicLayoutVariants')]
    public function test_it_seeds_the_native_editor_idempotently_without_overwriting_another_page(bool $fullWidth): void
    {
        $language = Language::factory()->create();
        $site = Site::factory()->language($language)->withTranslations($language)->create();
        $other = Page::factory()->site($site)->withTranslations($language)->create();
        $before = $other->refresh()->getRawOriginal();

        $this->actingAs(User::factory()->create()->assignRole('super_admin'));
        $page = $this->seedNativeEditor($fullWidth);
        $counts = [Page::query()->count(), Layout::query()->count(), Widget::query()->count()];
        $again = $this->seedNativeEditor($fullWidth);

        $this->assertSame($page->getKey(), $again->getKey());
        $this->assertSame($counts, [Page::query()->count(), Layout::query()->count(), Widget::query()->count()]);
        $this->assertSame($before, $other->fresh()->getRawOriginal());
        $layout = $again->layout;
        $this->assertInstanceOf(Layout::class, $layout);
        $containers = $layout->containers;
        $this->assertIsArray($containers);
        $this->assertSame($fullWidth ? ['main'] : ['main', 'sidebar'], array_keys($containers));
    }

    #[DataProvider('publicLayoutVariants')]
    public function test_it_renders_the_native_layout_fixture_on_its_anonymous_public_route(bool $fullWidth): void
    {
        $language = Language::factory()->english()->create();
        $site = Site::factory()->language($language)->withTranslations($language)->create(['default' => true]);
        SiteDomain::factory()->site($site)->language($language)->create(['domain' => 'localhost', 'scheme' => 'http', 'path' => null]);
        $this->actingAs(User::factory()->create()->assignRole('super_admin'));
        $page = $this->seedNativeEditor($fullWidth);
        SetupPageUrlsAction::run($page);
        $this->app->make(Factory::class)->guard()->logout();

        $this->get($page->pageUrl()->firstOrFail()->full_url)
            ->assertOk()
            ->assertSee('Explore practical workshops and creative studio sessions.')
            ->assertSee('Find opening hours and plan your studio visit.')
            ->assertDontSee('wire:snapshot', false)
            ->assertDontSee('capell.layout-builder.widget.default', false);
    }

    public function test_it_loads_the_layout_widget_graph_once_per_public_page_request(): void
    {
        $language = Language::factory()->english()->create();
        $site = Site::factory()->language($language)->withTranslations($language)->create(['default' => true]);
        SiteDomain::factory()->site($site)->language($language)->create(['domain' => 'localhost', 'scheme' => 'http', 'path' => null]);
        $this->actingAs(User::factory()->create()->assignRole('super_admin'));
        $page = $this->seedNativeEditor();
        SetupPageUrlsAction::run($page);
        $this->app->make(Factory::class)->guard()->logout();

        $widgetGraphQueries = [];
        $assetQueries = [];
        $tableProbes = 0;
        DB::listen(function (QueryExecuted $query) use (&$widgetGraphQueries, &$assetQueries, &$tableProbes): void {
            $fromLayoutLoader = collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS))
                ->contains(fn (array $frame): bool => ($frame['class'] ?? null) === LayoutLoader::class);

            if (! $fromLayoutLoader) {
                return;
            }

            if (preg_match('/information_schema\.tables|sqlite_master/', $query->sql) === 1) {
                $tableProbes++;
            }

            if (str_contains($query->sql, 'from `widgets` where `key` in') || str_contains($query->sql, 'from "widgets" where "key" in')) {
                $widgetGraphQueries[] = $query->sql;
            }

            if (str_contains($query->sql, 'from `widget_assets` where `widget_id` in') || str_contains($query->sql, 'from "widget_assets" where "widget_id" in')) {
                $assetQueries[] = $query->sql;
            }
        });

        $this->get($page->pageUrl()->firstOrFail()->full_url)
            ->assertOk()
            ->assertSee('Explore practical workshops and creative studio sessions.');

        $this->assertCount(1, $widgetGraphQueries);
        $this->assertCount(1, $assetQueries);
        $this->assertSame(0, $tableProbes);
    }

    public function test_it_exposes_owned_fixture_copy_in_the_native_content_editor(): void
    {
        $language = Language::factory()->create();
        $site = Site::factory()->language($language)->withTranslations($language)->create();
        $admin = User::factory()->create()->assignRole('super_admin');
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        Filament::setServingStatus();
        $page = $this->seedNativeEditor();
        $layout = $page->layout;
        $this->assertInstanceOf(Layout::class, $layout);

        Livewire::test(LayoutBuilder::class, [
            'layout' => $layout,
            'site' => $site,
            'page' => $page,
        ])
            ->call('showContentEditor')
            ->assertSet('editorMode', 'content_first')
            ->assertSee('Explore practical workshops and creative studio sessions.')
            ->assertSee('Find opening hours and plan your studio visit.')
            ->assertDontSee(__('capell-layout-builder::message.content_inventory_empty'));
    }

    public function test_it_preserves_changed_fixture_widget_copy_instead_of_overwriting_it(): void
    {
        $language = Language::factory()->create();
        Site::factory()->language($language)->withTranslations($language)->create();
        $this->actingAs(User::factory()->create()->assignRole('super_admin'));
        $this->seedNativeEditor();
        $widget = Widget::query()->where('key', 'native-layout-editor-overview')->firstOrFail();
        $translation = $widget->translations()->firstOrFail();
        $translation->update(['title' => 'Preserve this changed workshop title']);

        $before = $translation->refresh()->getRawOriginal();

        try {
            $this->seedNativeEditor();
            $this->fail('Changed widget copy must not be replaced.');
        } catch (RuntimeException $runtimeException) {
            $this->assertStringContainsString('translation is occupied or changed', $runtimeException->getMessage());
        }

        $this->assertSame($before, $translation->refresh()->getRawOriginal());
    }

    #[DataProvider('publicLayoutVariants')]
    public function test_it_rejects_an_occupied_page_identity_without_partial_fixture_writes(bool $fullWidth): void
    {
        $language = Language::factory()->create();
        $site = Site::factory()->language($language)->withTranslations($language)->create();
        $other = Page::factory()->site($site)->withTranslations($language)->create([
            'uuid' => WidgetScreenshotFixtures::uuid($fullWidth ? 'layout-builder-full-width-page' : 'layout-builder-page'),
        ]);
        $before = $other->refresh()->getRawOriginal();
        $counts = [Page::query()->count(), Layout::query()->count(), Widget::query()->count()];

        $this->actingAs(User::factory()->create()->assignRole('super_admin'));
        try {
            $this->seedNativeEditor($fullWidth);
            $this->fail('An occupied fixture identity must be refused.');
        } catch (RuntimeException $runtimeException) {
            $this->assertStringContainsString('no creation receipt', $runtimeException->getMessage());
        }

        $this->assertSame($counts, [Page::query()->count(), Layout::query()->count(), Widget::query()->count()]);
        $this->assertSame($before, $other->fresh()->getRawOriginal());
    }

    public function test_it_refuses_editor_preparation_outside_the_disposable_environment(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('explicitly selected disposable application');

        resolve(PrepareLayoutBuilderScreenshotAction::class)->handle();
    }

    public function test_it_renders_the_real_visual_editor_inside_the_native_page_editor(): void
    {
        $language = Language::factory()->create();
        $site = Site::factory()
            ->language($language)
            ->withTranslations($language)
            ->create(['language_id' => $language->getKey()]);
        $admin = User::factory()->create()->assignRole('super_admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        Filament::setServingStatus();
        config()->set('capell-layout-builder.editor_mode.default', 'layout_first');
        config()->set('capell-layout-builder.layout_builder.lazy', false);
        $this->actingAs($admin);
        $page = $this->seedNativeEditor();
        $key = $page->getRouteKey();
        $this->assertTrue(is_string($key) || is_int($key));

        $this->actingAs($admin)
            ->get('/screenshot-fixtures/layout-builder-admin-editor')
            ->assertRedirect('/admin/pages/' . $key . '/visual-editor');

        // The page form lists the layout's containers and their widgets; the builder opens in the visual editor.
        $this->get('/admin/pages/' . $key . '/edit')
            ->assertOk()
            ->assertSee('data-layout-builder-surface="page-outline"', false)
            ->assertDontSee('data-layout-builder-surface="visual-editor"', false);

        $this->get('/admin/pages/' . $key . '/visual-editor')
            ->assertOk()
            ->assertSee('data-layout-builder-surface="visual-editor"', false);

        Livewire::test(VisualEditorPage::class, ['record' => $key])
            ->assertSeeHtml('data-layout-builder-surface="visual-editor"')
            ->assertSeeHtml('data-publish-menu')
            ->assertSeeHtml('data-layout-builder-action="preview-tablet"')
            ->assertSeeHtml('data-layout-builder-action="toggle-structure"')
            ->assertDontSeeHtml('class="layout-builder-visual-toolbar"')
            ->assertSeeHtml('data-layout-builder-tree-item="main"')
            ->assertSeeHtml('data-layout-builder-tree-item="sidebar"');

        $this->assertTrue($site->default);
    }

    public function test_it_seeds_widget_integrity_screenshot_data_idempotently_before_capture(): void
    {
        $this->seedIntegrityFixtures();

        $firstFixtureState = WidgetAsset::query()
            ->whereIn('container', [
                SeedWidgetIntegrityScreenshotFixturesAction::BROKEN_ASSET_CONTAINER,
                SeedWidgetIntegrityScreenshotFixturesAction::UNSCOPED_ASSET_CONTAINER,
            ])
            ->orderBy('container')
            ->get(['container', 'updated_at'])
            ->mapWithKeys(fn (WidgetAsset $asset): array => [$asset->container => $asset->updated_at?->toAtomString()])
            ->all();

        $this->seedIntegrityFixtures();

        $secondFixtureState = WidgetAsset::query()
            ->whereIn('container', [
                SeedWidgetIntegrityScreenshotFixturesAction::BROKEN_ASSET_CONTAINER,
                SeedWidgetIntegrityScreenshotFixturesAction::UNSCOPED_ASSET_CONTAINER,
            ])
            ->orderBy('container')
            ->get(['container', 'updated_at'])
            ->mapWithKeys(fn (WidgetAsset $asset): array => [$asset->container => $asset->updated_at?->toAtomString()])
            ->all();

        $this->assertSame($firstFixtureState, $secondFixtureState);
        $this->assertDatabaseCount('widgets', 2);
        $this->assertDatabaseCount('widget_assets', 2);
    }

    public function test_integrity_command_only_seeds_the_selected_native_entries(): void
    {
        $fixture = getenv('CAPELL_SCREENSHOT_FIXTURE');
        $path = getenv('CAPELL_SCREENSHOT_APP_PATH');
        $entries = getenv('CAPELL_SCREENSHOT_ENTRY_IDS');
        putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
        putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());
        $this->app->make(Kernel::class)->registerCommand(new SeedLayoutBuilderIntegrityScreenshotFixturesCommand);
        try {
            foreach (['["widgets-admin-index"]', '["sections-admin-index"]'] as $selection) {
                putenv('CAPELL_SCREENSHOT_ENTRY_IDS=' . $selection);
                $this->artisan('capell:layout-builder-seed-screenshot-integrity-fixtures')->assertSuccessful();
                $this->assertDatabaseCount('widgets', 0);
                $this->assertDatabaseCount('widget_assets', 0);
            }

            putenv('CAPELL_SCREENSHOT_ENTRY_IDS=["layout-builder-broken-unscoped-widget-assets"]');
            $this->artisan('capell:layout-builder-seed-screenshot-integrity-fixtures')->assertSuccessful();
            $this->assertDatabaseCount('widgets', 2);
            $this->assertDatabaseCount('widget_assets', 2);
        } finally {
            putenv($fixture === false ? 'CAPELL_SCREENSHOT_FIXTURE' : 'CAPELL_SCREENSHOT_FIXTURE=' . $fixture);
            putenv($path === false ? 'CAPELL_SCREENSHOT_APP_PATH' : 'CAPELL_SCREENSHOT_APP_PATH=' . $path);
            putenv($entries === false ? 'CAPELL_SCREENSHOT_ENTRY_IDS' : 'CAPELL_SCREENSHOT_ENTRY_IDS=' . $entries);
        }
    }

    public function test_it_does_not_register_screenshot_fixture_seeding_in_the_package_console(): void
    {
        $this->assertArrayNotHasKey('capell:layout-builder-seed-screenshot-integrity-fixtures', $this->app->make(Kernel::class)->all());
    }

    public function test_it_refuses_an_occupied_integrity_widget_without_partial_fixture_writes(): void
    {
        $widget = Widget::factory()->create([
            'key' => SeedWidgetIntegrityScreenshotFixturesAction::UNUSED_WIDGET_KEY,
            'name' => 'Owner managed workshop reminder',
            'status' => true,
        ]);
        $before = $widget->refresh()->getRawOriginal();
        $counts = [Widget::query()->count(), WidgetAsset::query()->count(), Blueprint::query()->count()];

        $failure = null;
        try {
            $this->seedIntegrityFixtures();
        } catch (RuntimeException $runtimeException) {
            $failure = $runtimeException;
        }

        $this->assertSame($before, $widget->refresh()->getRawOriginal());
        $this->assertSame($counts, [Widget::query()->count(), WidgetAsset::query()->count(), Blueprint::query()->count()]);
        $this->assertInstanceOf(RuntimeException::class, $failure);
        $this->assertStringContainsString('no creation receipt', $failure->getMessage());
    }

    public function test_it_refuses_an_occupied_integrity_asset_and_rolls_back_earlier_widget_updates(): void
    {
        $this->seedIntegrityFixtures();
        $widget = Widget::query()->where('key', SeedWidgetIntegrityScreenshotFixturesAction::UNUSED_WIDGET_KEY)->sole();
        $widget->update(['name' => 'Owner copy before failed preparation']);

        $asset = WidgetAsset::query()->where('container', SeedWidgetIntegrityScreenshotFixturesAction::BROKEN_ASSET_CONTAINER)->sole();
        $asset->update(['order' => 77]);
        DB::table(FixtureState::Table)->where('table_name', $asset->getTable())->delete();
        $before = [$widget->refresh()->getRawOriginal(), $asset->refresh()->getRawOriginal()];
        $counts = [Widget::query()->count(), WidgetAsset::query()->count(), Blueprint::query()->count()];

        $failure = null;
        try {
            $this->seedIntegrityFixtures();
        } catch (RuntimeException $runtimeException) {
            $failure = $runtimeException;
        }

        $this->assertSame($before, [$widget->refresh()->getRawOriginal(), $asset->refresh()->getRawOriginal()]);
        $this->assertSame($counts, [Widget::query()->count(), WidgetAsset::query()->count(), Blueprint::query()->count()]);
        $this->assertInstanceOf(RuntimeException::class, $failure);
        $this->assertStringContainsString('no creation receipt', $failure->getMessage());
    }

    public function test_it_protects_and_renders_widget_integrity_tables_without_mutating_capture_gets(): void
    {
        $usagePath = '/screenshot-fixtures/layout-builder-integrity/widget-usage';
        $assetsPath = '/screenshot-fixtures/layout-builder-integrity/widget-assets';

        $this->get($usagePath)->assertForbidden();
        $this->actingAs(User::factory()->create())->get($usagePath)->assertForbidden();

        $this->seedIntegrityFixtures();

        $beforeCapture = WidgetAsset::query()
            ->whereIn('container', [
                SeedWidgetIntegrityScreenshotFixturesAction::BROKEN_ASSET_CONTAINER,
                SeedWidgetIntegrityScreenshotFixturesAction::UNSCOPED_ASSET_CONTAINER,
            ])
            ->orderBy('container')
            ->get(['container', 'updated_at'])
            ->mapWithKeys(fn (WidgetAsset $asset): array => [$asset->container => $asset->updated_at?->toAtomString()])
            ->all();

        $admin = User::factory()->create()->assignRole('super_admin');

        $this->actingAs($admin)->get($usagePath)
            ->assertOk()
            ->assertSee('data-layout-builder-integrity-table="widgets"', false)
            ->assertSee('Summer opening notice', false)
            ->assertSee('Unused', false)
            ->assertDontSee('Edit', false);

        $this->actingAs($admin)->get($assetsPath)
            ->assertOk()
            ->assertSee('data-layout-builder-integrity-table="widget-assets"', false)
            ->assertSee('Broken asset', false)
            ->assertSee('Not placed', false)
            ->assertDontSee(__('capell-admin::button.add_asset'), false)
            ->assertDontSee('Edit', false);

        $afterCapture = WidgetAsset::query()
            ->whereIn('container', [
                SeedWidgetIntegrityScreenshotFixturesAction::BROKEN_ASSET_CONTAINER,
                SeedWidgetIntegrityScreenshotFixturesAction::UNSCOPED_ASSET_CONTAINER,
            ])
            ->orderBy('container')
            ->get(['container', 'updated_at'])
            ->mapWithKeys(fn (WidgetAsset $asset): array => [$asset->container => $asset->updated_at?->toAtomString()])
            ->all();

        $this->assertSame($beforeCapture, $afterCapture);

        $this->assertDatabaseHas('widgets', [
            'key' => SeedWidgetIntegrityScreenshotFixturesAction::UNUSED_WIDGET_KEY,
            'status' => false,
        ]);
        $this->assertDatabaseHas('widget_assets', [
            'container' => SeedWidgetIntegrityScreenshotFixturesAction::BROKEN_ASSET_CONTAINER,
            'asset_id' => 999999999,
        ]);
        $this->assertDatabaseHas('widget_assets', [
            'container' => SeedWidgetIntegrityScreenshotFixturesAction::UNSCOPED_ASSET_CONTAINER,
        ]);

        $this->actingAs($admin)->get('/screenshot-fixtures/layout-builder-integrity/missing')->assertNotFound();
        $this->get('/screenshot-fixtures/login')->assertNotFound();
    }

    public function test_widget_captures_require_seeded_records_and_use_the_real_product_routes(): void
    {
        $this->get('/screenshot-fixtures/widgets/countdown/editor')->assertRedirect('/admin/login');
        $this->get('/screenshot-fixtures/widgets/countdown/public')->assertNotFound();

        // The pages are live, so they are there before somebody without the publish right signs in.
        $pages = [];
        foreach ([...array_keys($this->widgetScreenshotFixtureDefinitions()), 'showcase'] as $widget) {
            $pages[$widget] = Page::factory()->create([
                'uuid' => WidgetScreenshotFixtures::uuid('page-' . $widget),
            ]);
        }

        $admin = User::factory()->create();
        $this->actingAs($admin);

        foreach ($pages as $widget => $page) {
            $this->get(sprintf('/screenshot-fixtures/widgets/%s/editor', $widget))
                ->assertRedirect('/admin/pages/' . $page->getRouteKey() . '/edit')
                ->assertDontSee('fixture-editor', false);
            $this->get(sprintf('/screenshot-fixtures/widgets/%s/public', $widget))
                ->assertRedirect('/widget-showcase/' . $widget)
                ->assertDontSee('Representative workflow', false);
        }

        $this->get('/screenshot-fixtures/widgets/not-a-widget/public')->assertNotFound();
        $this->get('/screenshot-fixtures/widgets/youtube/unknown')->assertNotFound();
    }

    public function test_widget_screenshot_states_pass_the_shipped_input_validation(): void
    {
        $classes = [
            'audio-playlist' => AudioPlaylistInputData::class,
            'before-after' => BeforeAfterInputData::class,
            'content-reveal' => ContentRevealInputData::class,
            'countdown' => CountdownInputData::class,
            'data-chart' => DataChartInputData::class,
            'hotspots' => HotspotsInputData::class,
            'live-poll' => LivePollInputData::class,
            'location-map' => LocationMapInputData::class,
            'slideshow' => SlideshowInputData::class,
            'youtube' => YouTubeInputData::class,
        ];

        foreach (WidgetScreenshotFixtures::states() as $widget => $state) {
            $this->assertInstanceOf($classes[$widget], $classes[$widget]::validateAndCreate($state));
        }

        $instances = [];
        foreach (WidgetScreenshotFixtures::blocks('showcase') as $block) {
            $metadata = $block['data']['__capell'];
            $this->assertIsArray($metadata);
            $this->assertArrayHasKey('instance_id', $metadata);
            $this->assertIsString($metadata['instance_id']);
            $instances[] = $metadata['instance_id'];
        }

        $this->assertCount(count($instances), array_unique($instances));
        $this->assertContains(WidgetScreenshotFixtures::uuid('showcase-' . WidgetScreenshotFixtures::uuid('content-reveal-target')), $instances);
        $this->assertNotContains(WidgetScreenshotFixtures::uuid('live-poll'), $instances);
    }

    public function test_widget_preparation_creates_real_pages_media_and_poll_state_idempotently(): void
    {
        Storage::fake('public');
        $this->assertTrue(DB::connection()->getPdo()->inTransaction(), 'Widget fixture migrations must preserve the test transaction.');
        CapellCore::forcePackageInstalled('capell-app/extra-widgets');
        ExtraWidgetProviders::register($this->app);

        $site = Site::factory()->create(['default' => true]);
        SiteDomain::query()->updateOrCreate([
            'site_id' => $site->id, 'domain' => 'localhost', 'path' => null,
        ], ['scheme' => 'http', 'port' => request()->getPort(), 'language_id' => $site->language_id, 'status' => true, 'default' => true]);
        Page::factory()->site($site)->create(['name' => 'Existing page']);
        $initialPages = Page::query()->count();
        $originalFixture = getenv('CAPELL_SCREENSHOT_FIXTURE');
        $originalPath = getenv('CAPELL_SCREENSHOT_APP_PATH');
        putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
        putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());

        try {
            $action = resolve(PrepareWidgetScreenshotsAction::class);
            $action->handle();
            $action->handle();

            $this->assertSame($initialPages + 11, Page::query()->count());
            $this->assertSame(2, Poll::query()->count());
            foreach ([...array_keys(WidgetScreenshotFixtures::states()), 'showcase'] as $widget) {
                $page = Page::query()->where('uuid', WidgetScreenshotFixtures::uuid('page-' . $widget))->sole();
                $this->assertSame(ContentStructure::Blocks, $page->content_structure);
                $this->assertTrue($page->pageUrls()->exists(), $widget . ' must have a real public URL');
                $page->setRelation('translation', $page->translations()->firstOrFail());
                $context = new FrontendRenderContextData($page, $site, $site->language, $page->layout, $site->theme);
                $payloads = BuildPublicPageRenderDataAction::run($context);
                foreach (WidgetScreenshotFixtures::blocks($widget) as $block) {
                    $html = resolve(RenderPublicWidgetExtensionAction::class)->render($block, $payloads);
                    $this->assertStringContainsString('class="capell-', $html, $widget);
                    $this->assertStringNotContainsString('Representative workflow', $html);
                    $this->assertStringNotContainsString('__capell', $html);
                    $this->assertStringNotContainsString('state_version', $html);
                    if ($block['type'] === 'capell-app.content-reveal') {
                        $this->assertStringContainsString('data-capell-interaction-target-url=', $html);
                    }

                    if ($block['type'] === 'capell-app.live-poll') {
                        $this->assertStringContainsString('data-poll-form', $html);
                    }
                }

                $content = $page->translations()->firstOrFail()->getRawOriginal('content');
                $this->assertIsString($content);
                $this->assertStringContainsString('capell-app.', $content);
            }

            Storage::disk('public')->assertExists([
                'widget-screenshots/workspace.jpg', 'widget-screenshots/workflow.jpg', 'widget-screenshots/reference.wav',
            ]);
        } finally {
            putenv($originalFixture === false ? 'CAPELL_SCREENSHOT_FIXTURE' : 'CAPELL_SCREENSHOT_FIXTURE=' . $originalFixture);
            putenv($originalPath === false ? 'CAPELL_SCREENSHOT_APP_PATH' : 'CAPELL_SCREENSHOT_APP_PATH=' . $originalPath);
        }
    }

    public function test_widget_preparation_refuses_an_unselected_application(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('explicitly selected disposable application');
        resolve(PrepareWidgetScreenshotsAction::class)->handle();
    }

    #[Override]
    public function beginDatabaseTransaction(): void
    {
        // Receipt-table DDL commits a MySQL transaction, so open the bookkeeping before RefreshDatabase begins it.
        $fixture = getenv('CAPELL_SCREENSHOT_FIXTURE');
        $path = getenv('CAPELL_SCREENSHOT_APP_PATH');
        putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
        putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());

        try {
            FixtureState::boot();
        } finally {
            putenv($fixture === false ? 'CAPELL_SCREENSHOT_FIXTURE' : 'CAPELL_SCREENSHOT_FIXTURE=' . $fixture);
            putenv($path === false ? 'CAPELL_SCREENSHOT_APP_PATH' : 'CAPELL_SCREENSHOT_APP_PATH=' . $path);
        }

        parent::beginDatabaseTransaction();
    }

    /** @return list<string> */
    #[Override]
    protected function dependencyMigrationSourceFiles(): array
    {
        // Widget preparation needs poll tables without committing the transaction that owns its fixture rows.
        $files = glob(dirname(__DIR__, 3) . '/extra-widgets/database/migrations/*.php') ?: [];

        return [...parent::dependencyMigrationSourceFiles(), ...$files];
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        parent::getEnvironmentSetUp($app);

        $app->make(Repository::class)->set('app.key', 'base64:' . base64_encode('12345678901234567890123456789012'));

        $migrationWorkspace = storage_path('framework/testing-migrations');

        if (! is_dir($migrationWorkspace)) {
            mkdir($migrationWorkspace, 0775, true);
        }
    }

    #[Override]
    protected function defineRoutes($router): void
    {
        throw_unless($router instanceof Router, RuntimeException::class, 'Expected the layout builder screenshot fixture router.');

        if (! function_exists('registerLayoutBuilderScreenshotFixtureRoutes')) {
            require dirname(__DIR__, 4) . '/workbench/routes/screenshot-fixtures.php';
        }

        $this->registerFixtureRoutes('registerLayoutBuilderScreenshotFixtureRoutes');
        WidgetScreenshotFixtureRoutes::register();
    }

    private function seedNativeEditor(bool $fullWidth = false): Page
    {
        $fixture = getenv('CAPELL_SCREENSHOT_FIXTURE');
        $path = getenv('CAPELL_SCREENSHOT_APP_PATH');
        $email = getenv('CAPELL_SCREENSHOT_ADMIN_EMAIL');
        $actorEmail = data_get(auth()->user(), 'email');
        $this->assertIsString($actorEmail);
        putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
        putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());
        putenv('CAPELL_SCREENSHOT_ADMIN_EMAIL=' . $actorEmail);
        try {
            if ($fullWidth) {
                return resolve(PrepareLayoutBuilderScreenshotAction::class)->handle(fullWidth: true);
            }

            resolve(SeedAdminScreenshotFixtureAction::class)->handle('layout-builder');

            return Page::query()->where('uuid', WidgetScreenshotFixtures::uuid('layout-builder-page'))->firstOrFail();
        } finally {
            putenv($fixture === false ? 'CAPELL_SCREENSHOT_FIXTURE' : 'CAPELL_SCREENSHOT_FIXTURE=' . $fixture);
            putenv($path === false ? 'CAPELL_SCREENSHOT_APP_PATH' : 'CAPELL_SCREENSHOT_APP_PATH=' . $path);
            putenv($email === false ? 'CAPELL_SCREENSHOT_ADMIN_EMAIL' : 'CAPELL_SCREENSHOT_ADMIN_EMAIL=' . $email);
        }
    }

    private function seedIntegrityFixtures(): void
    {
        $fixture = getenv('CAPELL_SCREENSHOT_FIXTURE');
        $path = getenv('CAPELL_SCREENSHOT_APP_PATH');
        putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
        putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());
        try {
            SeedWidgetIntegrityScreenshotFixturesAction::run();
        } finally {
            putenv($fixture === false ? 'CAPELL_SCREENSHOT_FIXTURE' : 'CAPELL_SCREENSHOT_FIXTURE=' . $fixture);
            putenv($path === false ? 'CAPELL_SCREENSHOT_APP_PATH' : 'CAPELL_SCREENSHOT_APP_PATH=' . $path);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function widgetScreenshotFixtureDefinitions(): array
    {
        return WidgetScreenshotFixtureRoutes::definitions();
    }

    private function registerFixtureRoutes(string $callback): void
    {
        $routeRegistrar = $this->fixtureCallback($callback);

        $routeRegistrar();
    }

    private function fixtureCallback(string $callback): callable
    {
        throw_unless(is_callable($callback), RuntimeException::class, sprintf('Screenshot fixture callback [%s] is unavailable.', $callback));

        return $callback;
    }
}
