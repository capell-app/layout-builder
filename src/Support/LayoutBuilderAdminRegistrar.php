<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use BackedEnum;
use Capell\Admin\Contracts\Activity\NamesChangedFields;
use Capell\Admin\Contracts\Activity\ReadsPackageChanges;
use Capell\Admin\Contracts\Extenders\PageResourcePageExtender;
use Capell\Admin\Contracts\Pages\PageEditorProvider;
use Capell\Admin\Data\AdminSurfaceContributionData;
use Capell\Admin\Enums\ConfiguratorTypeEnum as AdminConfiguratorTypeEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\SchemaExtenderEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Core\Contracts\Extensions\ExtensionContribution;
use Capell\Core\Contracts\Extensions\RegistersExtensionAdminResource;
use Capell\Core\Contracts\Extensions\RegistersExtensionAsset;
use Capell\Hero\Filament\Extenders\HeroPageSchemaExtender;
use Capell\LayoutBuilder\Contracts\LayoutContentGroupContributor;
use Capell\LayoutBuilder\Enums\ConfiguratorTypeEnum;
use Capell\LayoutBuilder\Filament\Configurators\Types\WidgetTypeConfigurator;
use Capell\LayoutBuilder\Filament\Extenders\VisualEditorPageResourcePageExtender;
use Capell\LayoutBuilder\Filament\Resources\LayoutBuilderResource;
use Capell\LayoutBuilder\Filament\Resources\LayoutPresets\LayoutPresetResource;
use Capell\LayoutBuilder\Filament\Resources\Layouts\Schemas\Extenders\LayoutSchemaExtender;
use Capell\LayoutBuilder\Filament\Resources\Pages\Schemas\Extenders\PageSchemaExtender;
use Capell\LayoutBuilder\Filament\Resources\Widgets\WidgetResource;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Support\Admin\VisualEditorPageEditorProvider;
use Capell\LayoutBuilder\Support\Assets\FileVersionedCss;
use Capell\LayoutBuilder\Support\Rollback\LayoutContentChanges;
use Capell\LayoutBuilder\Support\Rollback\PageHeadlineName;
use Filament\Support\Assets\AlpineComponent;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Translation\FileLoader;
use Livewire\Livewire;
use Override;
use RuntimeException;

final class LayoutBuilderAdminRegistrar implements ExtensionContribution, RegistersExtensionAdminResource, RegistersExtensionAsset
{
    public const string REGISTRATION_FLAG = 'capell.layout_builder.admin_registered';

    public const string LAYOUT_RESOURCE_NAME = 'layout-builder';

    private const string LEGACY_LAYOUT_RESOURCE = 'Capell\\Admin\\LayoutBuilder\\Filament\\Resources\\Layouts\\LayoutResource';

    private const string LEGACY_WIDGET_RESOURCE = 'Capell\\Admin\\LayoutBuilder\\Filament\\Resources\\Widgets\\WidgetResource';

    private const string WIDGET_TYPE_CONFIGURATOR = WidgetTypeConfigurator::class;

    /**
     * @param  string|null  $basePath  Package root; defaults to this package's own directory.
     */
    public function __construct(
        private readonly Application $app,
        private readonly ?string $basePath = null,
    ) {}

    #[Override]
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    public function register(): void
    {
        if ($this->isRegistered() && $this->hasRegisteredAdminSurface()) {
            return;
        }

        $this->markRegistered();

        $this->app->tag([], LayoutContentGroupContributor::TAG);

        if (interface_exists(ReadsPackageChanges::class)) {
            $this->app->tag([LayoutContentChanges::class], ReadsPackageChanges::TAG);
            $this->app->tag([PageHeadlineName::class], NamesChangedFields::TAG);
        }

        $this->registerViewAndTranslationNamespaces();
        $this->registerResources();
        $this->registerConfigurators();
        $this->registerSchemaExtenders();
        PageLayoutSplits::guardPageForm();
        $this->registerLivewireComponents();
        $this->registerFilamentAssets();
    }

    public function isRegistered(): bool
    {
        return $this->app->bound(self::REGISTRATION_FLAG)
            && $this->app->make(self::REGISTRATION_FLAG) === true;
    }

    public function markRegistered(): void
    {
        $this->app->instance(self::REGISTRATION_FLAG, true);
    }

    public function assertPublishDirectoryExists(): void
    {
        $directory = realpath($this->packageBasePath() . '/publishes');

        if ($directory === false) {
            throw new RuntimeException('Publish directory not found.');
        }
    }

    public function registerResources(): void
    {
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::resource(
            class: WidgetResource::class,
            group: 'Widget',
        ));

        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::resource(
            class: LayoutBuilderResource::class,
            group: ResourceEnum::Layout->name,
            name: self::LAYOUT_RESOURCE_NAME,
        ));

        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::resource(
            class: LayoutPresetResource::class,
            group: ResourceEnum::Layout->name,
            name: 'preset',
        ));
    }

    private function registerViewAndTranslationNamespaces(): void
    {
        $basePath = $this->packageBasePath();

        // Package Tools appends its namespace during provider boot; replace it afterwards.
        $this->app->booted(function () use ($basePath): void {
            $this->app->make(ViewFactory::class)->replaceNamespace(
                'capell-layout-builder',
                $basePath . '/resources/views',
            );
        });

        $this->app->afterResolving('translation.loader', function (mixed $translatorLoader) use ($basePath): void {
            if ($translatorLoader instanceof FileLoader) {
                $translatorLoader->addNamespace('capell-layout-builder', $basePath . '/resources/lang');
            }
        });
    }

    private function registerConfigurators(): void
    {
        foreach (ConfiguratorTypeEnum::getAllConfigurators() as $type => $configurators) {
            foreach ($configurators as $configurator) {
                $configuratorClass = $configurator instanceof BackedEnum ? $configurator->value : $configurator;

                if (! is_string($configuratorClass)) {
                    continue;
                }

                if (! class_exists($configuratorClass)) {
                    continue;
                }

                if (! method_exists($configuratorClass, 'getKey')) {
                    continue;
                }

                CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::configurator(
                    class: $configuratorClass,
                    group: $type,
                    name: $configuratorClass::getKey(),
                ));
            }
        }

        if (class_exists(self::WIDGET_TYPE_CONFIGURATOR)) {
            CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::configurator(
                class: self::WIDGET_TYPE_CONFIGURATOR,
                group: AdminConfiguratorTypeEnum::Blueprint->value,
                name: self::WIDGET_TYPE_CONFIGURATOR::getKey(),
            ));
        }
    }

    private function registerSchemaExtenders(): void
    {
        $this->registerSchemaExtender(SchemaExtenderEnum::Page->value, PageSchemaExtender::class);
        // Registered here, not in the Hero provider, so a fresh boot and a late install keep the same order.
        $this->registerSchemaExtender(SchemaExtenderEnum::Page->value, HeroPageSchemaExtender::class);
        $this->registerSchemaExtender(SchemaExtenderEnum::Layout->value, LayoutSchemaExtender::class);
        // The full-screen visual editor: its route on the page resource, and the place a page can open in.
        $this->registerSchemaExtender(PageResourcePageExtender::TAG, VisualEditorPageResourcePageExtender::class);
        $this->registerSchemaExtender(PageEditorProvider::TAG, VisualEditorPageEditorProvider::class);
    }

    private function registerSchemaExtender(string $tag, string $class): void
    {
        $alreadyTagged = collect($this->app->tagged($tag))
            ->contains(fn (object $extender): bool => $extender instanceof $class);

        if ($alreadyTagged) {
            return;
        }

        $this->app->singleton($class, fn (): object => new $class);
        $this->app->tag($class, $tag);
    }

    private function registerLivewireComponents(): void
    {
        $register = function (): void {
            Livewire::component('capell-layout-builder::filament.layout-builder', LayoutBuilder::class);

            $livewire = Livewire::getFacadeRoot();

            if (! is_object($livewire) || ! method_exists($livewire, 'addNamespace')) {
                return;
            }

            Livewire::addNamespace(
                namespace: 'capell-layout-builder',
                classNamespace: 'Capell\\LayoutBuilder\\Livewire',
                viewPath: $this->packageBasePath() . '/resources/views/livewire',
                classPath: __DIR__ . '/../Livewire',
                classViewPath: $this->packageBasePath() . '/resources/views/livewire',
            );

        };

        if ($this->app->isBooted()) {
            $register();

            return;
        }

        $this->app->booted($register);
    }

    private function registerFilamentAssets(): void
    {
        $this->assertPublishDirectoryExists();

        $basePath = $this->packageBasePath();
        $publishDir = $basePath . '/publishes';
        $cssSourcePath = $basePath . '/resources/css/layout-builder/admin/capell-layout-filament.css';
        $cssRelativePublicPath = 'css/capell-layout-builder/capell-layout-builder-filament.css';

        FilamentAsset::register(
            [
                FileVersionedCss::make('capell-layout-builder-filament', $cssSourcePath)
                    ->relativePublicPath($cssRelativePublicPath),
                AlpineComponent::make('layout-builder', $publishDir . '/build/js/components/layout-builder/admin/layout-builder.js')
                    ->loadedOnRequest(),
            ],
            package: 'capell-layout-builder',
        );
    }

    private function packageBasePath(): string
    {
        return $this->basePath ?? dirname(__DIR__, 2);
    }

    private function hasRegisteredAdminSurface(): bool
    {
        if (! class_exists(LayoutBuilderResource::class) || ! class_exists(LayoutPresetResource::class) || ! class_exists(WidgetResource::class)) {
            return false;
        }

        $resources = CapellAdmin::getAdminSurfaceRegistry()->resources();

        return $this->containsResource($resources, LayoutBuilderResource::class, self::LEGACY_LAYOUT_RESOURCE)
            && $this->containsResource($resources, LayoutPresetResource::class)
            && $this->containsResource($resources, WidgetResource::class, self::LEGACY_WIDGET_RESOURCE);
    }

    /**
     * @param  array<int, class-string>  $resources
     */
    private function containsResource(array $resources, string ...$classes): bool
    {
        return array_any($classes, fn (string $class): bool => in_array($class, $resources, true));
    }
}
