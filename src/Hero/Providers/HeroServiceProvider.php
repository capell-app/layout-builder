<?php

declare(strict_types=1);

namespace Capell\Hero\Providers;

use Capell\Core\Data\VendorAssetData;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Hero\Console\Commands\SetupCommand;
use Capell\Hero\Filament\Extenders\HeroBackgroundThemeSchemaExtender;
use Capell\Hero\Filament\Extenders\HeroBackgroundWidgetAssetSchemaExtender;
use Capell\Hero\Filament\Extenders\HeroBackgroundWidgetSchemaExtender;
use Capell\Hero\View\Components\Widget\Hero;
use Capell\LayoutBuilder\Contracts\Extenders\WidgetAssetSchemaExtender;
use Capell\LayoutBuilder\Contracts\Extenders\WidgetSchemaExtender;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Support\Facades\Blade;
use Override;
use Spatie\LaravelPackageTools\Package;

final class HeroServiceProvider extends AbstractPackageServiceProvider
{
    private const string RESOURCES = __DIR__ . '/../../../resources/modules/hero';

    public static string $name = 'capell-hero';

    public static string $packageName = 'capell-app/layout-builder';

    public static PackageTypeEnum $type = PackageTypeEnum::Package;

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasCommands([
                SetupCommand::class,
            ]);
    }

    #[Override]
    public function packageRegistered(): void
    {
        // Spatie resolves config paths from the provider's directory, which is not the package root here.
        $config = __DIR__ . '/../../../config/capell-hero.php';
        $this->mergeConfigFrom($config, 'capell-hero');
        $this->publishes([$config => config_path('capell-hero.php')], 'capell-hero-config');
    }

    #[Override]
    public function packageBooted(): void
    {
        // Blade aliases and schema-extender tags also support pre-install discovery.
        $this->registerViews();
        $this->registerBladeComponents();
        $this->registerSchemaExtenders();
    }

    /** Layout Builder's own provider registers the package metadata. */
    #[Override]
    protected function registerPackageMetadata(): static
    {
        return $this;
    }

    #[Override]
    protected function bootInstalledRuntime(): void
    {
        $this->registerTailwindSources();
    }

    #[Override]
    protected function isPackageInstalled(): bool
    {
        return CapellCore::isPackageInstalled(self::$packageName);
    }

    private function registerViews(): void
    {
        resolve(ViewFactory::class)->addNamespace(
            'capell-hero',
            self::RESOURCES . '/views',
        );
    }

    private function registerBladeComponents(): void
    {
        Blade::anonymousComponentPath(self::RESOURCES . '/views/components', 'capell-hero');
        Blade::component(Hero::class, 'capell::widget.hero');
    }

    private function registerTailwindSources(): void
    {
        CapellCore::registerVendorAsset(
            VendorAssetData::tailwindImport('resources/modules/hero/css/hero.css', self::$packageName),
        );

        CapellCore::registerVendorAsset(
            VendorAssetData::tailwindSource('resources/modules/hero/views/**/*.blade.php', self::$packageName),
        );
    }

    private function registerSchemaExtenders(): void
    {
        $this->app->tag(HeroBackgroundThemeSchemaExtender::class, HeroBackgroundThemeSchemaExtender::TAG);
        $this->app->tag(HeroBackgroundWidgetSchemaExtender::class, WidgetSchemaExtender::TAG);
        $this->app->tag(HeroBackgroundWidgetAssetSchemaExtender::class, WidgetAssetSchemaExtender::TAG);
    }
}
