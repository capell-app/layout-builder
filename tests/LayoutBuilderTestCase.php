<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Tests;

use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\BlockLibrary\Providers\BlockLibraryServiceProvider;
use Capell\ContentSections\Enums\LayoutTypeEnum;
use Capell\ContentSections\Models\Section;
use Capell\ContentSections\Providers\ContentSectionsServiceProvider;
use Capell\Core\Data\PageTypeData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Media;
use Capell\DiscoveryFoundation\Providers\DiscoveryFoundationServiceProvider;
use Capell\FoundationTheme\Providers\FoundationThemeServiceProvider;
use Capell\Frontend\Providers\FrontendServiceProvider;
use Capell\Hero\Providers\HeroServiceProvider;
use Capell\HtmlCache\Providers\HtmlCacheServiceProvider;
use Capell\LayoutBuilder\LayoutBuilderServiceProvider;
use Capell\LayoutBuilder\Tests\Support\UndoStepWatch;
use Capell\MigrationAssistant\Providers\MigrationAssistantServiceProvider;
use Capell\Navigation\Providers\NavigationServiceProvider;
use Capell\PublishingStudio\Providers\PublishingStudioServiceProvider;
use Capell\Tests\AbstractTestCase;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Blade;
use Livewire\LivewireServiceProvider;
use Override;
use ReflectionClass;
use Spatie\ImageOptimizer\Optimizers\Svgo;

abstract class LayoutBuilderTestCase extends AbstractTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        UndoStepWatch::watch();

        if ($this->isSectionTest()) {
            $this->setUpSectionIntegrations();
        }

        $this->registerAndMigrateSettings(
            CapellCore::getSettingMigrations(),
            __DIR__ . '/../../../vendor/capell-app/core/database/settings',
        );

        $this->registerAndMigrateSettings(
            CapellAdmin::getSettingMigrations(),
            __DIR__ . '/../../../vendor/capell-app/admin/database/settings',
        );
    }

    protected function getPackageServiceName(): string
    {
        return 'capell-layout-builder';
    }

    /**
     * @param  Application  $app
     * @return class-string[]
     */
    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            AdminServiceProvider::class,
            BlockLibraryServiceProvider::class,
            ...($this->isSectionTest() ? [
                DiscoveryFoundationServiceProvider::class,
                MigrationAssistantServiceProvider::class,
                PublishingStudioServiceProvider::class,
            ] : []),
            ContentSectionsServiceProvider::class,
            FrontendServiceProvider::class,
            FoundationThemeServiceProvider::class,
            HeroServiceProvider::class,
            HtmlCacheServiceProvider::class,
            AdminPanelProvider::class,
            LayoutBuilderServiceProvider::class,
            NavigationServiceProvider::class,
            LivewireServiceProvider::class,
        ];
    }

    /**
     * @param  Application  $app
     */
    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        parent::getEnvironmentSetUp($app);

        CapellCore::forcePackageInstalled(AdminServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(BlockLibraryServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(ContentSectionsServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(FrontendServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(HtmlCacheServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(LayoutBuilderServiceProvider::$packageName);
        if ($this->isSectionTest()) {
            CapellCore::forcePackageInstalled(DiscoveryFoundationServiceProvider::$packageName);
            CapellCore::forcePackageInstalled(MigrationAssistantServiceProvider::$packageName);
            CapellCore::registerPackage(
                PublishingStudioServiceProvider::$packageName,
                path: realpath(__DIR__ . '/../../publishing-studio') ?: null,
            );
            CapellCore::forcePackageInstalled(PublishingStudioServiceProvider::$packageName);
        }

        CapellCore::forcePackageInstalled(NavigationServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(FoundationThemeServiceProvider::$packageName);

        if ($this->isSectionTest()) {
            $app->make(Repository::class)->set('media-library.media_model', Media::class);
            $app->make(Repository::class)->set('media-library.image_optimizers', [Svgo::class => []]);
        }
    }

    /**
     * Publishing Studio turns on page review, so only the section tests, which need it, boot it.
     */
    private function isSectionTest(): bool
    {
        $class = new ReflectionClass(static::class);
        $file = $class->hasProperty('__filename')
            ? $class->getStaticPropertyValue('__filename', $class->getFileName())
            : $class->getFileName();

        return is_string($file) && str_contains($file, '/ContentSections/');
    }

    private function setUpSectionIntegrations(): void
    {
        Blade::anonymousComponentPath(__DIR__ . '/../../theme-foundation/resources/views/components', 'capell');
        CapellCore::registerPageType(new PageTypeData(
            name: LayoutTypeEnum::Section->value,
            model: Section::class,
            label: LayoutTypeEnum::Section->getLabel(),
        ));
    }
}
