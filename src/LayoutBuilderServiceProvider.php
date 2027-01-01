<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder;

use Capell\Admin\Contracts\Extenders\NewPageFormExtender;
use Capell\Admin\Contracts\Extenders\PageCopyFormExtender;
use Capell\Admin\Contracts\Themes\ThemeChangeNoteProvider;
use Capell\Admin\Contracts\Widgets\ContentWidgetStateProcessor;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Http\Middleware\EnforceLockdownAdminAccess;
use Capell\Admin\Http\Middleware\SetSitePermissionScope;
use Capell\Admin\Support\AdminRouteProvenance;
use Capell\Admin\Support\AdminRuntimeActivator;
use Capell\BlockLibrary\Support\DefaultBlockCatalog;
use Capell\ContentSections\Models\Section;
use Capell\Core\Actions\Install\RegisterCommandsInCurrentProcessAction;
use Capell\Core\Contracts\Capabilities\LayoutWidgetHost;
use Capell\Core\Contracts\PageDrafts\PageDraftPart;
use Capell\Core\Data\BlueprintSubjectDescriptorData;
use Capell\Core\Events\PageDeleted;
use Capell\Core\Events\PageSaved;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Capabilities\CapabilityRegistry;
use Capell\Core\Support\ContentGraph\ContentGraphRegistry;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Core\Support\Packages\RouteGroupIsolation;
use Capell\Core\Support\PublicRead\PublicPageTextRegistry;
use Capell\Core\Support\Publishing\ScheduledPublicationRegistry;
use Capell\Frontend\Contracts\Fragments\PublicFragmentUrlResolver;
use Capell\Frontend\Contracts\FrontendComponentContributor;
use Capell\Frontend\Contracts\FrontendRuntimeManifestContributor;
use Capell\Frontend\Contracts\FrontendWidgetResourceUsageContributor;
use Capell\Frontend\Contracts\PublicContentWidgetPayloadBuilder;
use Capell\Frontend\Contracts\PublicLayoutGraphBuilder;
use Capell\Frontend\Contracts\PublicLayoutRenderPreparer;
use Capell\Frontend\Contracts\PublicWidgetInteractionLocatorBuilder;
use Capell\Frontend\Contracts\WidgetInteractionLocatorResolver;
use Capell\Frontend\Support\Render\PublicRenderDataContributorRegistry;
use Capell\Frontend\Support\Routing\ReservedFrontendPathRegistry;
use Capell\LayoutBuilder\Actions\RepointWidgetAssetReferencesAction;
use Capell\LayoutBuilder\Actions\WidgetExtensions\BuildPublicWidgetPayloadsAction;
use Capell\LayoutBuilder\Actions\WidgetSnapshots\BuildPublicWidgetInteractionLocatorsAction;
use Capell\LayoutBuilder\Bridges\AiOrchestrator\LayoutBuilderAiOrchestratorRegistrar;
use Capell\LayoutBuilder\Bridges\LayoutBuilderAdminBridge;
use Capell\LayoutBuilder\Bridges\PublishingStudio\WidgetItemDraftBridge;
use Capell\LayoutBuilder\Capabilities\LayoutBuilderWidgetHost;
use Capell\LayoutBuilder\Console\Commands\InstallCommand;
use Capell\LayoutBuilder\Console\Commands\LayoutBulkChangeCommand;
use Capell\LayoutBuilder\Console\Commands\ListWidgetsCommand;
use Capell\LayoutBuilder\Console\Commands\MakeWidgetCommand;
use Capell\LayoutBuilder\Console\Commands\PruneLayoutBulkChangeRunsCommand;
use Capell\LayoutBuilder\Console\Commands\PrunePublicWidgetSnapshotsCommand;
use Capell\LayoutBuilder\Console\Commands\ResyncLayoutPresetCommand;
use Capell\LayoutBuilder\Console\Commands\SeedLayoutBuilderScreenshotFixtureCommand;
use Capell\LayoutBuilder\Console\Commands\WidgetVisualRegressionCommand;
use Capell\LayoutBuilder\Contracts\Assets\PublicLayoutWidgetAssetsRenderer;
use Capell\LayoutBuilder\Contracts\LayoutContainerThemePresentationProjector;
use Capell\LayoutBuilder\Contracts\LayoutContentGroupContributor;
use Capell\LayoutBuilder\Contracts\LayoutSidebarWidgetContributor;
use Capell\LayoutBuilder\Contracts\PublicLayoutAssetMembership;
use Capell\LayoutBuilder\Contracts\PublicLayoutWidgetAvailability;
use Capell\LayoutBuilder\Contracts\PublicLayoutWidgetPayloadContributor;
use Capell\LayoutBuilder\Contracts\PublicLayoutWidgetPayloadResolver;
use Capell\LayoutBuilder\Contracts\WidgetAssetReferenceRepointer;
use Capell\LayoutBuilder\Contracts\WidgetSnapshots\WidgetSnapshotLocatorCipher;
use Capell\LayoutBuilder\Data\LayoutWidgets\LayoutWidgetDefinitionData;
use Capell\LayoutBuilder\Enums\LayoutTypeEnum;
use Capell\LayoutBuilder\Enums\LayoutWidgetTarget;
use Capell\LayoutBuilder\Enums\LivewireComponentsEnum;
use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
use Capell\LayoutBuilder\Enums\WidgetGeneralFieldEnum;
use Capell\LayoutBuilder\Enums\WidgetSourceEnum;
use Capell\LayoutBuilder\Exceptions\LayoutNeedsPublishRightException;
use Capell\LayoutBuilder\Exceptions\PageItemsNotSavedException;
use Capell\LayoutBuilder\Filament\Extenders\LayoutBuilderNewPageFormExtender;
use Capell\LayoutBuilder\Filament\Extenders\LayoutBuilderPageCopyFormExtender;
use Capell\LayoutBuilder\Fragments\LayoutBuilderFragmentUrlResolver;
use Capell\LayoutBuilder\Http\Controllers\LayoutCanvasController;
use Capell\LayoutBuilder\Http\Controllers\LazyLayoutWidgetController;
use Capell\LayoutBuilder\Http\Controllers\PublicFragmentController;
use Capell\LayoutBuilder\Http\Middleware\ThrottlePublicLayoutRequests;
use Capell\LayoutBuilder\Listeners\AnnouncePageTextChange;
use Capell\LayoutBuilder\Listeners\KeepItemsWithTheirWidgetListener;
use Capell\LayoutBuilder\Listeners\LetDemoLayoutsFollowTheirSiteListener;
use Capell\LayoutBuilder\Listeners\MaintainPublicWidgetSnapshotsListener;
use Capell\LayoutBuilder\Listeners\RefuseUnreviewedLayoutChangeListener;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Policies\LayoutPresetPolicy;
use Capell\LayoutBuilder\Policies\WidgetPolicy;
use Capell\LayoutBuilder\Support\Admin\SectionWidgetKeys;
use Capell\LayoutBuilder\Support\Assets\LayoutBuilderPublicLayoutAssetMembership;
use Capell\LayoutBuilder\Support\Assets\PageContentLayoutWidgetResourceUsageContributor;
use Capell\LayoutBuilder\Support\BuilderBlockPublicRenderDataContributor;
use Capell\LayoutBuilder\Support\BuilderBlockWidgetsComposer;
use Capell\LayoutBuilder\Support\Canvas\LayoutCanvasRenderScope;
use Capell\LayoutBuilder\Support\CapellLayoutBuilderManager;
use Capell\LayoutBuilder\Support\ContentGraph\Extractors\LayoutWidgetContentGraphExtractor;
use Capell\LayoutBuilder\Support\ContentGraph\Extractors\PageWidgetExtensionContentGraphExtractor;
use Capell\LayoutBuilder\Support\ContentGraph\Extractors\WidgetAssetContentGraphExtractor;
use Capell\LayoutBuilder\Support\ContentGraph\Extractors\WidgetContentGraphExtractor;
use Capell\LayoutBuilder\Support\ContentRights\WidgetBeingSaved;
use Capell\LayoutBuilder\Support\DefaultPublicLayoutWidgetPayloadResolver;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftPart;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Capell\LayoutBuilder\Support\LayoutAreas\LayoutAreaRegistry;
use Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar;
use Capell\LayoutBuilder\Support\LayoutBuilderCoreRegistrar;
use Capell\LayoutBuilder\Support\LayoutBuilderFrontendComponentContributor;
use Capell\LayoutBuilder\Support\LayoutBuilderLayoutWidgetResourceUsageContributor;
use Capell\LayoutBuilder\Support\LayoutBuilderPublicLayoutGraphBuilder;
use Capell\LayoutBuilder\Support\LayoutBuilderPublicLayoutRenderPreparer;
use Capell\LayoutBuilder\Support\LayoutBuilderPublicWidgetAssetsRenderer;
use Capell\LayoutBuilder\Support\LayoutBuilderRuntimeManifestContributor;
use Capell\LayoutBuilder\Support\LayoutModelRegistrar;
use Capell\LayoutBuilder\Support\LayoutWidgets\LayoutWidgetRegistry;
use Capell\LayoutBuilder\Support\Loader\LayoutLoader;
use Capell\LayoutBuilder\Support\OwnSectionWidgetRegistry;
use Capell\LayoutBuilder\Support\PublicPageText\LayoutHidesPublicPageText;
use Capell\LayoutBuilder\Support\PublicPageText\PageTextWidgetKeys;
use Capell\LayoutBuilder\Support\PublicPageText\PageTextWidgetRegistry;
use Capell\LayoutBuilder\Support\PublishRightsMemo;
use Capell\LayoutBuilder\Support\Themes\PagesUnderAnotherTheme;
use Capell\LayoutBuilder\Support\Upgrade\RefreshPageTextCopiesUpgradeStep;
use Capell\LayoutBuilder\Support\View\LayoutContainerPresentationViewComposer;
use Capell\LayoutBuilder\Support\WidgetExtensions\WidgetExtensionContentStateProcessor;
use Capell\LayoutBuilder\Support\WidgetExtensions\WidgetExtensionDefinitionAdapter;
use Capell\LayoutBuilder\Support\WidgetExtensions\WidgetExtensionInputFactory;
use Capell\LayoutBuilder\Support\WidgetExtensions\WidgetExtensionRegistrar;
use Capell\LayoutBuilder\Support\WidgetExtensions\WidgetExtensionRegistry;
use Capell\LayoutBuilder\Support\WidgetExtensions\WidgetExtensionStateWalker;
use Capell\LayoutBuilder\Support\WidgetExtensions\WidgetExtensionViewResolver;
use Capell\LayoutBuilder\Support\WidgetPresentationPublicLayoutWidgetPayloadContributor;
use Capell\LayoutBuilder\Support\Widgets\EmptyWidgetRules;
use Capell\LayoutBuilder\Support\Widgets\WidgetPickerCopyRegistry;
use Capell\LayoutBuilder\Support\WidgetSnapshots\CurrentWidgetSnapshotLocatorCipher;
use Capell\LayoutBuilder\Support\WidgetSnapshots\PrebuiltWidgetInteractionLocatorResolver;
use Capell\LayoutBuilder\Support\WidgetSnapshots\WidgetSnapshotWorkflowSubscriber;
use Closure;
use Filament\Http\Middleware\Authenticate;
use Filament\Notifications\Notification;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;

use function Livewire\before;

use Livewire\Livewire;
use Override;
use Spatie\LaravelPackageTools\Package;
use Throwable;

final class LayoutBuilderServiceProvider extends AbstractPackageServiceProvider
{
    public static string $name = 'capell-layout-builder';

    public static string $packageName = 'capell-app/layout-builder';

    #[Override]
    public function configurePackage(Package $package): void
    {

        $package
            ->name(self::$name)
            ->hasConfigFile('capell-layout-builder')
            ->hasMigrations(CapellLayoutBuilderManager::getMigrations())
            ->hasTranslations()
            ->hasViews(self::$name);
    }

    #[Override]
    public function packageRegistered(): void
    {
        // Installed-runtime hooks of this package's providers can run while Filament builds the panel,
        // before this provider boots. A key read before its namespace exists caches an empty group
        // for the whole process, so the namespace is registered here rather than only at boot.
        $this->loadTranslationsFrom(__DIR__ . '/../resources/lang', self::$name);
        $this->app->singleton(LayoutAreaRegistry::class, fn (): LayoutAreaRegistry => new LayoutAreaRegistry);
        $this->app->singleton(WidgetPickerCopyRegistry::class, static function (): WidgetPickerCopyRegistry {
            $registry = new WidgetPickerCopyRegistry;

            foreach (WidgetComponentEnum::cases() as $component) {
                $registry->register(
                    $component->value,
                    static fn (): string => $component->pickerName(),
                    static fn (): string => (string) $component->summary(),
                    static fn (string $stored): bool => $component->isInstalledName($stored),
                    $component->icon(),
                    static fn (): string => $component->searchWords(),
                    $component->source(),
                );
                $registry->registerDrawn($component->value, ...$component->draws());
            }

            $registry->register(
                LivewireComponentsEnum::PagesWidget->value,
                static fn (): string => __('capell-layout-builder::generic.widget_name_pages'),
                static fn (): string => __('capell-layout-builder::widget_summary.pages_live'),
                icon: 'heroicon-o-queue-list',
                words: static fn (): string => __('capell-layout-builder::widget_words.pages_live'),
                source: WidgetSourceEnum::Automatic,
            );
            $registry->registerDrawn(LivewireComponentsEnum::PagesWidget->value, WidgetGeneralFieldEnum::Words);

            return $registry;
        });
        $this->app->singleton(PageTextWidgetRegistry::class);
        $this->app->singleton(OwnSectionWidgetRegistry::class);
        $this->app->singleton(EmptyWidgetRules::class);
        $this->app->scoped(EditorDraftWorld::class);
        $this->app->scoped(WidgetBeingSaved::class);
        $this->app->terminating(fn () => $this->app->make(EditorDraftWorld::class)->abandon());
        $this->app->tag([EditorDraftPart::class], PageDraftPart::TAG);
        $this->app->scoped(PageTextWidgetKeys::class);
        $this->app->scoped(PublishRightsMemo::class);
        $this->app->scoped(SectionWidgetKeys::class);
        $this->app->singleton(LayoutWidgetRegistry::class, fn (): LayoutWidgetRegistry => new LayoutWidgetRegistry);
        $this->app->singleton(WidgetExtensionDefinitionAdapter::class);
        $this->app->singleton(WidgetExtensionRegistrar::class);
        $this->app->singleton(WidgetExtensionViewResolver::class);
        $this->app->singleton(WidgetExtensionContentStateProcessor::class);
        $this->app->singleton(WidgetExtensionStateWalker::class);
        $this->app->singleton(WidgetExtensionInputFactory::class);
        $this->app->singleton(WidgetSnapshotLocatorCipher::class, CurrentWidgetSnapshotLocatorCipher::class);
        $this->app->singleton(
            WidgetExtensionRegistry::class,
            fn (): WidgetExtensionRegistry => new WidgetExtensionRegistry(
                $this->app->make(WidgetExtensionDefinitionAdapter::class),
            ),
        );
        $this->registerDefaultLayoutWidgets();
        $this->app->tag([RefreshPageTextCopiesUpgradeStep::class], RefreshPageTextCopiesUpgradeStep::TAG);
        $this->app->tag([], LayoutContentGroupContributor::TAG);
        $this->app->tag([], LayoutContainerThemePresentationProjector::TAG);
        $this->app->tag([WidgetExtensionContentStateProcessor::class], ContentWidgetStateProcessor::TAG);
        $this->app->tag([], LayoutSidebarWidgetContributor::TAG);
        $this->app->tag([], PublicLayoutWidgetAvailability::TAG);
        $this->app->scoped(LayoutLoader::class);
        $this->app->scoped(LayoutBuilderFrontendComponentContributor::class);
        $this->app->scoped(LayoutBuilderLayoutWidgetResourceUsageContributor::class);
        $this->app->scoped(PageContentLayoutWidgetResourceUsageContributor::class);
        $this->app->scoped(PublicLayoutWidgetPayloadResolver::class, DefaultPublicLayoutWidgetPayloadResolver::class);
        $this->app->scoped(PublicLayoutWidgetAssetsRenderer::class, LayoutBuilderPublicWidgetAssetsRenderer::class);
        $this->app->scoped(PublicLayoutAssetMembership::class, LayoutBuilderPublicLayoutAssetMembership::class);
        $this->app->scoped(WidgetAssetReferenceRepointer::class, RepointWidgetAssetReferencesAction::class);
        $this->app->scoped(PublicLayoutGraphBuilder::class, LayoutBuilderPublicLayoutGraphBuilder::class);
        if (interface_exists(PublicLayoutRenderPreparer::class)) {
            $this->app->scoped(PublicLayoutRenderPreparer::class, LayoutBuilderPublicLayoutRenderPreparer::class);
        }

        if (interface_exists(ThemeChangeNoteProvider::class)) {
            $this->app->tag([PagesUnderAnotherTheme::class], ThemeChangeNoteProvider::TAG);
        }

        $this->app->scoped(PublicContentWidgetPayloadBuilder::class, BuildPublicWidgetPayloadsAction::class);
        $this->app->scoped(PublicWidgetInteractionLocatorBuilder::class, BuildPublicWidgetInteractionLocatorsAction::class);
        $this->app->scoped(WidgetInteractionLocatorResolver::class, PrebuiltWidgetInteractionLocatorResolver::class);
        $this->app->tag([WidgetPresentationPublicLayoutWidgetPayloadContributor::class], PublicLayoutWidgetPayloadContributor::TAG);
        $this->app->tag([LayoutBuilderRuntimeManifestContributor::class], FrontendRuntimeManifestContributor::TAG);
        $this->app->tag([LayoutBuilderFragmentUrlResolver::class], PublicFragmentUrlResolver::TAG);
        $this->app->tag([LayoutBuilderFrontendComponentContributor::class], FrontendComponentContributor::TAG);
        $this->app->tag([LayoutBuilderLayoutWidgetResourceUsageContributor::class, PageContentLayoutWidgetResourceUsageContributor::class], FrontendWidgetResourceUsageContributor::TAG);
        $this->app->tag([
            WidgetAssetContentGraphExtractor::class,
            WidgetContentGraphExtractor::class,
            LayoutWidgetContentGraphExtractor::class,
            PageWidgetExtensionContentGraphExtractor::class,
        ], ContentGraphRegistry::TAG);
        LayoutModelRegistrar::register();

        $this->app->booting(function (): void {
            // Resolve after every provider has registered so definitions declared
            // before or after Layout Builder are adapted into WidgetDiscovery.
            $this->app->make(WidgetExtensionRegistry::class);

        });

    }

    public function registerDefaultWidgetPolicy(): void
    {
        $policy = Gate::getPolicyFor(Widget::class);
        // Persist our conventionally discovered default before another provider changes the guesser.
        if ($policy === null || $policy instanceof WidgetPolicy) {
            Gate::policy(Widget::class, WidgetPolicy::class);
        }

        // Asset rows are edited as part of the same global widget library.
        if (Gate::getPolicyFor(WidgetAsset::class) === null) {
            Gate::policy(WidgetAsset::class, WidgetPolicy::class);
        }
    }

    #[Override]
    public function packageBooted(): void
    {
        if ($this->isDiscoveringPackages() || ! $this->isPackageInstalled()) {
            return;
        }

        // Boot validation must escape the installed-runtime lifecycle's failure handler.
        $this->app->make(LayoutBuilderAdminRegistrar::class)->assertPublishDirectoryExists();
    }

    #[Override]
    protected function bootInstalledRuntime(): void
    {
        // Before Livewire's own listeners: an event is carried out by one of them.
        before('call', function (object $component): void {
            if ($component instanceof LayoutBuilder) {
                $component->beginLayoutAction();
            }
        });

        Event::listen(['eloquent.saved: *', 'eloquent.deleted: *'], function (string $event, array $models): void {
            $this->app->make(EditorDraftWorld::class)->saw($models[0]);
        });

        // The visual editor's Theme panel is where these are edited, so Admin leaves them out of Settings.
        $editedElsewhere = (array) config('capell-admin.settings.groups_edited_elsewhere', []);

        if (! in_array('theme_studio', $editedElsewhere, true)) {
            config()->set('capell-admin.settings.groups_edited_elsewhere', [...$editedElsewhere, 'theme_studio']);
        }

        // Installed-runtime boot runs on a fresh installed boot and after a late install alike.
        $this->app->make(CapabilityRegistry::class)->provide(LayoutWidgetHost::class, LayoutBuilderWidgetHost::class);
        $this->registerAiOrchestratorBridge();
        $this->callAfterResolving(PublicPageTextRegistry::class, function (PublicPageTextRegistry $registry): void {
            $registry->register($this->app->make(LayoutHidesPublicPageText::class));
        });
        $this->callAfterResolving(PublicRenderDataContributorRegistry::class, function (PublicRenderDataContributorRegistry $contributors): void {
            if (! isset($contributors->all()['builder_blocks'])) {
                $contributors->register(new BuilderBlockPublicRenderDataContributor);
            }
        });
        View::composer([
            'capell-layout-builder::components.layout.container',
            'capell::components.layout.container',
        ], LayoutContainerPresentationViewComposer::class);

        Gate::policy(LayoutPreset::class, LayoutPresetPolicy::class);
        // Installed runtime activation follows provider boot, preserving the host's policy.
        $this->registerDefaultWidgetPolicy();
        $this->registerConsoleCommands();

        $this->registerPageTypes();
        if (! $this->app->bound(LayoutBuilderNewPageFormExtender::class)) {
            $this->app->singleton(LayoutBuilderNewPageFormExtender::class);
            $this->app->tag([LayoutBuilderNewPageFormExtender::class], NewPageFormExtender::TAG);
        }

        if (! $this->app->bound(LayoutBuilderPageCopyFormExtender::class)) {
            $this->app->singleton(LayoutBuilderPageCopyFormExtender::class);
            $this->app->tag([LayoutBuilderPageCopyFormExtender::class], PageCopyFormExtender::TAG);
        }

        CapellCore::subscriberManager()->subscribe(WidgetSnapshotWorkflowSubscriber::class);
        Event::listen(PageSaved::class, [MaintainPublicWidgetSnapshotsListener::class, 'handleSaved']);
        Event::listen(PageDeleted::class, [MaintainPublicWidgetSnapshotsListener::class, 'handleDeleted']);
        // One instance sees both halves of a save: where the widgets were, and where they are now.
        $this->app->singletonIf(KeepItemsWithTheirWidgetListener::class);
        Event::listen('eloquent.saving: ' . Layout::class, [KeepItemsWithTheirWidgetListener::class, 'handleSaving']);
        Event::listen('eloquent.updated: ' . Layout::class, [KeepItemsWithTheirWidgetListener::class, 'handleUpdated']);
        Event::listen('eloquent.saved: ' . Layout::class, [MaintainPublicWidgetSnapshotsListener::class, 'handleLayoutSaved']);
        // First, so that the snapshots are made for the theme the pages have from now on.
        Event::listen('eloquent.saved: ' . Site::class, [LetDemoLayoutsFollowTheirSiteListener::class, 'handleSiteSaved']);
        Event::listen('eloquent.saved: ' . Site::class, [MaintainPublicWidgetSnapshotsListener::class, 'handleSiteSaved']);
        $this->refuseUnreviewedLayoutChanges();
        $this->registerPageTextChanges();
        Event::listen(RequestHandled::class, function (RequestHandled $event): void {
            if (! $event->request->is('_fragments/*') || ! $event->response->isSuccessful()) {
                return;
            }

            $event->response->headers->remove('Set-Cookie');
            $event->response->headers->set('X-Robots-Tag', 'noindex');
        });
        WidgetItemDraftBridge::clearPagesWhenItemsMove();
        WidgetItemDraftBridge::copyPicturesWithDraftItems();
        // Whichever screen the save came from, the person is told in words, and the form stays as they left it.
        Livewire::listen('exception', static function (object $component, Throwable $exception, Closure $stopPropagation): void {
            if ($exception instanceof PageItemsNotSavedException) {
                Notification::make('page-items-not-saved')->title(__('capell-layout-builder::message.layout_save_failed_title'))->body($exception->getMessage())->danger()->persistent()->send();
                $stopPropagation();
            }

            if ($exception instanceof LayoutNeedsPublishRightException) {
                Notification::make('layout-needs-publish-right')->title($exception->getMessage())->warning()->persistent()->send();
                $stopPropagation();
            }
        });
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if (! $this->isPackageInstalled()) {
                return;
            }

            $schedule->command('capell:widget-snapshots:prune')
                ->dailyAt('02:30')
                ->withoutOverlapping()
                ->onOneServer();
            $schedule->command('capell:layout-builder:prune-bulk-change-runs')
                ->daily()
                ->withoutOverlapping()
                ->onOneServer();
        });

        $this->app->make(LayoutBuilderCoreRegistrar::class)->register();
        // Roles that exclude authoring providers never register Admin, so there is nothing to bridge into;
        // the public routes below must still be registered.
        if ($this->app->bound(AdminRuntimeActivator::class)) {
            // Admin's built-ins must exist before any dependent contribution so fresh boot and late installation order them alike.
            $this->app->make(AdminRuntimeActivator::class)->prepare();
            CapellAdmin::registerAdminBridge(self::$packageName, LayoutBuilderAdminBridge::class);
        }

        RouteGroupIsolation::run($this->app->make(Router::class), function (): void {
            $this->registerCanvasRoute();
            $this->registerPublicFragmentRoute();
            $this->registerLazyLayoutWidgetRoute();
        });

        $this->reservePublicFragmentPath();
        $this->reserveLazyLayoutWidgetPath();
    }

    #[Override]
    protected function isPackageInstalled(): bool
    {
        return CapellCore::isPackageInstalled(self::$packageName);
    }

    /** Core's scheduled-publication sweep asks a widget what to clear when its visible_from or visible_until passes. */
    private function registerPageTextChanges(): void
    {
        $this->app->make(ScheduledPublicationRegistry::class)->register(Widget::class);
        Event::listen('eloquent.created: ' . Widget::class, [AnnouncePageTextChange::class, 'handleWidgetCreated']);
        Event::listen('eloquent.updated: ' . Widget::class, [AnnouncePageTextChange::class, 'handleWidgetUpdated']);
        Event::listen('eloquent.deleted: ' . Widget::class, [AnnouncePageTextChange::class, 'handleWidgetDeleted']);
        Event::listen('eloquent.updated: ' . Blueprint::class, [AnnouncePageTextChange::class, 'handleTypeUpdated']);
        Event::listen('eloquent.deleted: ' . Blueprint::class, [AnnouncePageTextChange::class, 'handleTypeDeleted']);
    }

    /** Whoever writes a layout, a widget or a section that published pages show, a person who may not publish them is refused. */
    private function refuseUnreviewedLayoutChanges(): void
    {
        $checks = [
            Layout::class => ['updating' => 'handleLayoutUpdating', 'deleting' => 'handleLayoutDeleting'],
            Widget::class => ['creating' => 'handleWidgetCreating', 'updating' => 'handleWidgetUpdating', 'deleting' => 'handleWidgetDeleting'],
            WidgetAsset::class => ['creating' => 'handleItemChanging', 'updating' => 'handleItemChanging', 'deleting' => 'handleItemDeleting'],
            Translation::class => ['creating' => 'handleTranslationChanging', 'updating' => 'handleTranslationChanging', 'deleting' => 'handleTranslationChanging'],
            Section::class => ['updating' => 'handleSectionUpdating', 'deleting' => 'handleSectionDeleting'],
            AssetAttachment::class => ['creating' => 'handleAttachmentChanging', 'updating' => 'handleAttachmentChanging', 'deleting' => 'handleAttachmentChanging'],
        ];

        foreach ($checks as $model => $handlers) {
            foreach ($handlers as $event => $handler) {
                Event::listen(sprintf('eloquent.%s: %s', $event, $model), [RefuseUnreviewedLayoutChangeListener::class, $handler]);
            }
        }
    }

    private function registerAiOrchestratorBridge(): void
    {
        if (! CapellCore::isPackageAvailable('capell-app/ai-orchestrator')) {
            return;
        }

        LayoutBuilderAiOrchestratorRegistrar::register($this->app);
    }

    private function registerConsoleCommands(): void
    {
        if ($this->app->runningInConsole()) {
            $commands = [
                WidgetVisualRegressionCommand::class,
                InstallCommand::class,
                LayoutBulkChangeCommand::class,
                PruneLayoutBulkChangeRunsCommand::class,
                PrunePublicWidgetSnapshotsCommand::class,
                ResyncLayoutPresetCommand::class,
                SeedLayoutBuilderScreenshotFixtureCommand::class,
                MakeWidgetCommand::class,
                ListWidgetsCommand::class,
            ];
            $this->commands($commands);
            if ($this->app->isBooted()) {
                RegisterCommandsInCurrentProcessAction::run($commands);
            }
        }
    }

    private function registerDefaultLayoutWidgets(): void
    {
        View::composer('capell-layout-builder::components.layout-widgets.index', BuilderBlockWidgetsComposer::class);

        /** @var LayoutWidgetRegistry $registry */
        $registry = $this->app->make(LayoutWidgetRegistry::class);

        foreach (DefaultBlockCatalog::keys() as $type) {
            if ($type !== 'content') {
                $registry->register($type, LayoutWidgetTarget::FrontendBlade, 'capell-block-library::builder.' . DefaultBlockCatalog::viewSlug($type));
            }
        }

        $registry->register('content', LayoutWidgetTarget::FrontendBlade, 'capell-layout-builder::layout-widgets.content');
        $registry->register('image', LayoutWidgetTarget::FrontendBlade, 'capell-layout-builder::layout-widgets.image');
        $registry->register('title', LayoutWidgetTarget::FrontendBlade, 'capell-layout-builder::layout-widgets.title');
        $registry->registerDefinition(LayoutWidgetDefinitionData::frontendInertia('content', 'Capell/Widgets/Content'));
        $registry->registerDefinition(LayoutWidgetDefinitionData::frontendInertia('image', 'Capell/Widgets/Image'));
        $registry->registerDefinition(LayoutWidgetDefinitionData::frontendInertia('title', 'Capell/Widgets/Title'));
    }

    private function registerCanvasRoute(): void
    {
        $this->app->scopedIf(LayoutCanvasRenderScope::class);

        AdminRouteProvenance::entrypoint(static function (): void {
            Route::get('layout-builder/canvas/{token}', LayoutCanvasController::class)
                ->middleware(['web', Authenticate::class, EnforceLockdownAdminAccess::class, SetSitePermissionScope::class])
                ->where('token', '[A-Za-z0-9]+')
                ->name('capell-layout-builder.canvas');
        });
    }

    private function registerPublicFragmentRoute(): void
    {
        Route::name('capell-layout-builder.fragments.')
            ->prefix('_fragments')
            ->middleware(ThrottlePublicLayoutRequests::class)
            ->group(function (): void {
                Route::get('{reference}', PublicFragmentController::class)
                    ->where('reference', '.*')
                    ->name('show');
            });
    }

    private function reservePublicFragmentPath(): void
    {
        if (! class_exists(ReservedFrontendPathRegistry::class) || ! $this->app->bound(ReservedFrontendPathRegistry::class)) {
            return;
        }

        $this->app->make(ReservedFrontendPathRegistry::class)->reservePrefix('_fragments');
    }

    private function registerLazyLayoutWidgetRoute(): void
    {
        Route::middleware(['web', ThrottlePublicLayoutRequests::class])
            ->name('capell-layout-builder.layout-widgets.')
            ->group(function (): void {
                Route::get('/{siteDomainPath}/_capell/layout-widgets/{reference}', LazyLayoutWidgetController::class)
                    ->where([
                        'siteDomainPath' => '.+',
                        'reference' => '[^/]+',
                    ])
                    ->name('localized.show');
                Route::get('/_capell/layout-widgets/{reference}', LazyLayoutWidgetController::class)
                    ->where('reference', '[^/]+')
                    ->name('show');
            });
    }

    private function reserveLazyLayoutWidgetPath(): void
    {
        if (! class_exists(ReservedFrontendPathRegistry::class) || ! $this->app->bound(ReservedFrontendPathRegistry::class)) {
            return;
        }

        $this->app->make(ReservedFrontendPathRegistry::class)->reservePrefix('_capell/layout-widgets');
    }

    private function registerPageTypes(): void
    {
        foreach (LayoutTypeEnum::cases() as $type) {
            $this->surface()->blueprintSubject(
                new BlueprintSubjectDescriptorData(
                    key: $type->value,
                    label: $type->getLabel(),
                    modelClass: $type->getModel(),
                    ownerPackage: 'capell-app/layout-builder',
                ),
            );
        }
    }
}
