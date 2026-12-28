<?php

declare(strict_types=1);

namespace Capell\ContentSections\Providers;

use BackedEnum;
use Capell\Admin\Data\AdminAssetData;
use Capell\Admin\Data\AdminSurfaceContributionData;
use Capell\Admin\Enums\ConfiguratorTypeEnum as AdminConfiguratorTypeEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\BlockLibrary\Contracts\BlockDefinitionProvider;
use Capell\BlockLibrary\Support\BlockRegistry;
use Capell\ContentSections\Actions\Fragments\InvalidateSectionFragmentsForMediaAction;
use Capell\ContentSections\Actions\RegisterDefaultSectionsAction;
use Capell\ContentSections\Actions\RegisterSectionBlueprintSubjectsAction;
use Capell\ContentSections\Actions\RegisterSectionDefinitionProviderAction;
use Capell\ContentSections\Bridges\PublishingStudio\SectionWorkspaceBridge;
use Capell\ContentSections\Console\Commands\InvalidateDueScheduledSectionCachesCommand;
use Capell\ContentSections\Contracts\SectionDefinitionProvider;
use Capell\ContentSections\Data\SectionDefinitionData;
use Capell\ContentSections\Enums\AssetEnum;
use Capell\ContentSections\Enums\FrontendComponentKeyEnum;
use Capell\ContentSections\Enums\LivewireComponentsEnum;
use Capell\ContentSections\Enums\ResourceEnum;
use Capell\ContentSections\Filament\Configurators\Blueprints\ContentBlueprintConfigurator;
use Capell\ContentSections\Fragments\ContentSectionsFragmentUrlResolver;
use Capell\ContentSections\Models\Section;
use Capell\ContentSections\Policies\SectionAssetAttachmentPolicy;
use Capell\ContentSections\Policies\SectionPolicy;
use Capell\ContentSections\Support\ContentSectionsBlockDefinitionProvider;
use Capell\ContentSections\Support\ContentSectionsModelRegistrar;
use Capell\ContentSections\Support\SectionFragmentThrottle;
use Capell\ContentSections\Support\SectionPublicLayoutWidgetPayloadContributor;
use Capell\ContentSections\Support\SectionRegistry;
use Capell\Core\Actions\RegisterBlazeOptimizedViewsAction;
use Capell\Core\Data\AssetData;
use Capell\Core\Data\RenderableDefinitionData;
use Capell\Core\Enums\RenderableTypeEnum;
use Capell\Core\Events\InstalledRuntimeRefreshed;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Core\Support\Renderables\RenderableRegistry;
use Capell\Frontend\Contracts\AssetsRegistryInterface;
use Capell\Frontend\Contracts\Fragments\PublicFragmentUrlResolver;
use Capell\Frontend\Contracts\FrontendComponentRegistryInterface;
use Capell\Frontend\Data\FrontendAssetData;
use Capell\LayoutBuilder\Contracts\PublicLayoutWidgetPayloadContributor;
use Composer\InstalledVersions;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Override;
use Spatie\LaravelPackageTools\Package;

final class ContentSectionsServiceProvider extends AbstractPackageServiceProvider
{
    private const string RESOURCES = __DIR__ . '/../../../resources/modules/content-sections';

    private const string ADMIN_CREATED_MODEL_ACTION = 'Capell\\Admin\\Actions\\CreatedModelAction';

    private const string ADMIN_DELETED_MODEL_ACTION = 'Capell\\Admin\\Actions\\DeletedModelAction';

    private const string BLOCK_DEFINITION_PROVIDER = BlockDefinitionProvider::class;

    private const string PUBLIC_ELEMENT_PAYLOAD_CONTRIBUTOR = PublicLayoutWidgetPayloadContributor::class;

    public static string $name = 'capell-content-sections';

    public static string $packageName = 'capell-app/layout-builder';

    #[Override]
    public function packageRegistered(): void
    {
        $this->app->tag([ContentSectionsFragmentUrlResolver::class], PublicFragmentUrlResolver::TAG);

        // Spatie resolves config and view paths from the provider's directory, which is not the package root here.
        $config = __DIR__ . '/../../../config/capell-content-sections.php';
        $this->mergeConfigFrom($config, 'capell-content-sections');
        $this->publishes([$config => config_path('capell-content-sections.php')], 'capell-content-sections-config');
        $this->loadViewsFrom(self::RESOURCES . '/views', self::$name);
    }

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package->name(self::$name);
    }

    /** Layout Builder's own provider registers the package metadata. */
    #[Override]
    protected function registerPackageMetadata(): static
    {
        return $this;
    }

    #[Override]
    protected function isPackageInstalled(): bool
    {
        return CapellCore::getPackage(self::$packageName)->isInstalled();
    }

    #[Override]
    protected function isLivewireV3(): bool
    {
        $version = InstalledVersions::getVersion('livewire/livewire');

        if (! is_string($version)) {
            return true;
        }

        return version_compare($version, '0.0.0', '<');
    }

    #[Override]
    protected function bootInstalledRuntime(): void
    {
        SectionFragmentThrottle::register();
        $this->registerScheduledVisibilityInvalidation();
        $this->loadRoutesFrom(self::RESOURCES . '/routes/web.php');

        $this
            ->registerPackageLivewireComponents()
            ->registerModels()
            ->registerPolicies()
            ->registerSectionRegistry()
            ->registerRelationships()
            ->registerResources()
            ->registerConfigurators()
            ->registerPageTypes()
            ->registerAssets()
            ->registerPublicLayoutWidgetPayloadContributor()
            ->registerFrontendComponents()
            ->registerEvents()
            ->registerBladeComponents()
            ->registerBlazeComponents()
            ->registerPublishingStudio();

    }

    private function registerSectionBlocks(BlockRegistry $registry): void
    {
        foreach (resolve(ContentSectionsBlockDefinitionProvider::class)->definitions() as $definition) {
            if (! $registry->has($definition->key)) {
                $registry->register($definition);
            }
        }
    }

    private function registerScheduledVisibilityInvalidation(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([InvalidateDueScheduledSectionCachesCommand::class]);
        }

        $this->registerSchedule(static function (Schedule $schedule): void {
            $schedule->command('content-sections:invalidate-due-caches')
                ->everyMinute()
                ->withoutOverlapping()
                ->onOneServer();
        });
    }

    private function registerModels(): self
    {
        ContentSectionsModelRegistrar::register();

        return $this;
    }

    private function registerPolicies(): self
    {
        Gate::policy(Section::class, SectionPolicy::class);

        if (Gate::getPolicyFor(AssetAttachment::class) === null) {
            Gate::policy(AssetAttachment::class, SectionAssetAttachmentPolicy::class);
        }

        return $this;
    }

    private function registerSectionRegistry(): self
    {
        $this->app->singleton(SectionRegistry::class);

        $this->callAfterResolving(SectionRegistry::class, function (SectionRegistry $registry): void {
            RegisterDefaultSectionsAction::run($registry);
            $this->registerTaggedSectionDefinitions($registry);
        });

        // The lifecycle hook runs once even when the provider is registered again.
        if (interface_exists(self::BLOCK_DEFINITION_PROVIDER)) {
            $this->app->tag(
                [ContentSectionsBlockDefinitionProvider::class],
                self::BLOCK_DEFINITION_PROVIDER::TAG,
            );
        }

        $this->callAfterResolving(BlockRegistry::class, $this->registerSectionBlocks(...));

        return $this;
    }

    private function registerRelationships(): self
    {
        Site::resolveRelationUsing(
            'sections',
            fn (Site $model): HasMany => $model->hasMany(Section::class, 'site_id'),
        );

        Blueprint::resolveRelationUsing(
            'sections',
            fn (Blueprint $model): HasMany => $model->hasMany(Section::class, 'blueprint_id'),
        );

        return $this;
    }

    private function registerResources(): self
    {
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::resource(
            class: ResourceEnum::Section->value,
            group: ResourceEnum::Section->name,
        ));

        return $this;
    }

    /**
     * Registers the definitions of tagged providers not taken yet.
     *
     * @return list<SectionDefinitionData> the definitions this call added
     */
    private function registerTaggedSectionDefinitions(SectionRegistry $registry): array
    {
        $added = [];
        foreach ($this->app->tagged(SectionDefinitionProvider::TAG) as $provider) {
            if (! $provider instanceof SectionDefinitionProvider || ! $registry->claimProvider($provider::class)) {
                continue;
            }

            $known = $registry->all();
            RegisterSectionDefinitionProviderAction::run($registry, $provider);
            array_push($added, ...array_values(array_diff_key($registry->all(), $known)));
        }

        return $added;
    }

    /**
     * Packages that activate after Content Sections tag their providers once the registry
     * already exists: in the same boot, or on a later install.
     */
    private function registerLateSectionDefinitions(): void
    {
        $added = $this->registerTaggedSectionDefinitions($this->app->make(SectionRegistry::class));
        foreach ($added as $definition) {
            $this->contributeSectionConfigurator($definition);
        }

        if ($added !== [] && $this->app->resolved(BlockRegistry::class)) {
            $this->registerSectionBlocks($this->app->make(BlockRegistry::class));
        }
    }

    private function contributeSectionConfigurator(SectionDefinitionData $definition): void
    {
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::configurator(
            class: $definition->configurator,
            group: $definition->configuratorType instanceof BackedEnum
                ? (string) $definition->configuratorType->value
                : $definition->configuratorType->getName(),
            name: $definition->configurator::getKey(),
        ));
    }

    private function registerConfigurators(): self
    {
        foreach (resolve(SectionRegistry::class)->all() as $definition) {
            $this->contributeSectionConfigurator($definition);
        }

        $this->app->booted(fn () => $this->registerLateSectionDefinitions());
        Event::listen(InstalledRuntimeRefreshed::class, fn () => $this->registerLateSectionDefinitions());

        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::configurator(
            class: ContentBlueprintConfigurator::class,
            group: AdminConfiguratorTypeEnum::Blueprint->value,
            name: ContentBlueprintConfigurator::getKey(),
        ));

        return $this;
    }

    private function registerPageTypes(): self
    {
        RegisterSectionBlueprintSubjectsAction::run();

        return $this;
    }

    private function registerAssets(): self
    {
        $sectionAsset = AssetEnum::Section;

        CapellCore::registerAsset(
            new AssetData(
                name: $sectionAsset->name,
                model: $sectionAsset->getModel(),
                icon: $sectionAsset->getIcon(),
                hasTranslations: $sectionAsset->hasTranslations(),
            ),
        );

        CapellAdmin::registerAsset(
            $sectionAsset,
            new AdminAssetData(
                formClass: $sectionAsset->getFormClass(),
                createAction: $sectionAsset->getCreateActionClass(),
                defaultDataAction: $sectionAsset->getDefaultDataActionClass(),
            ),
        );

        $this->callAfterResolving(AssetsRegistryInterface::class, function (AssetsRegistryInterface $assets) use ($sectionAsset): void {
            $assets->registerAsset(
                $sectionAsset,
                new FrontendAssetData(
                    component: $sectionAsset->getComponent(),
                ),
            );
        });

        // The registry above only names the component; this is what lets a theme draw it.
        $this->app->make(RenderableRegistry::class)->register(new RenderableDefinitionData(
            key: $sectionAsset->getComponent(),
            type: RenderableTypeEnum::Asset,
            blade: $sectionAsset->getComponent(),
        ));

        return $this;
    }

    private function registerPublicLayoutWidgetPayloadContributor(): self
    {
        if (interface_exists(self::PUBLIC_ELEMENT_PAYLOAD_CONTRIBUTOR)) {
            $this->app->tag([SectionPublicLayoutWidgetPayloadContributor::class], self::PUBLIC_ELEMENT_PAYLOAD_CONTRIBUTOR::TAG);
        }

        return $this;
    }

    private function registerFrontendComponents(): self
    {
        $this->callAfterResolving(FrontendComponentRegistryInterface::class, function (FrontendComponentRegistryInterface $registry): void {
            $registry
                ->register(
                    key: FrontendComponentKeyEnum::SectionWidget->value,
                    component: 'capell-content-sections::section.widget',
                    aliases: ['capell-content-sections::section.widget'],
                    props: [
                        'asset',
                        'class',
                        'color',
                        'icon',
                        'image',
                        'linkText',
                        'loop',
                        'meta',
                        'size',
                        'summary',
                        'tags',
                        'title',
                        'url',
                    ],
                )
                ->register(
                    key: FrontendComponentKeyEnum::SectionTeamMember->value,
                    component: 'capell-content-sections::section.team-member',
                    aliases: ['capell-content-sections::section.team-member'],
                    props: [
                        'asset',
                        'class',
                        'color',
                        'icon',
                        'image',
                        'linkText',
                        'loop',
                        'meta',
                        'size',
                        'summary',
                        'title',
                        'url',
                    ],
                );
        });

        return $this;
    }

    private function registerEvents(): self
    {
        Section::created(function (Section $section): void {
            $action = self::ADMIN_CREATED_MODEL_ACTION;

            if (class_exists($action)) {
                $action::run($section);
            }
        });

        foreach (['saved', 'deleted', 'restored'] as $event) {
            Event::listen(sprintf('eloquent.%s: ', $event) . Media::class, static function (Media $media): void {
                InvalidateSectionFragmentsForMediaAction::run($media);
            });
        }

        // Alt text and the decorative flag are translations of the media.
        foreach (['saved', 'deleted'] as $event) {
            Event::listen(sprintf('eloquent.%s: ', $event) . Translation::class, static function (Translation $translation): void {
                InvalidateSectionFragmentsForMediaAction::run($translation);
            });
        }

        Event::listen('eloquent.deleted: ' . Section::class, function (Section $section): void {
            $action = self::ADMIN_DELETED_MODEL_ACTION;

            if (class_exists($action)) {
                $action::run($section);
            }
        });

        return $this;
    }

    private function registerPackageLivewireComponents(): self
    {
        if (! $this->isLivewireV3()) {
            Livewire::addNamespace(
                namespace: 'capell-content-sections',
                classNamespace: 'Capell\\ContentSections\\Livewire',
                classPath: __DIR__ . '/../Livewire',
                classViewPath: self::RESOURCES . '/views/livewire',
            );

            return $this;
        }

        foreach (LivewireComponentsEnum::getComponents() as $name => $component) {
            if (! $component) {
                continue;
            }

            Livewire::component($name, $component);
        }

        return $this;
    }

    private function registerBladeComponents(): self
    {
        Blade::componentNamespace('Capell\\ContentSections\\View\\Components', 'capell-content-sections');
        Blade::anonymousComponentNamespace('Capell\\ContentSections\\View\\Components');

        return $this;
    }

    private function registerBlazeComponents(): self
    {
        RegisterBlazeOptimizedViewsAction::run(self::RESOURCES . '/views/components');

        return $this;
    }

    private function registerPublishingStudio(): self
    {
        SectionWorkspaceBridge::registerWorkspace();

        return $this;
    }
}
