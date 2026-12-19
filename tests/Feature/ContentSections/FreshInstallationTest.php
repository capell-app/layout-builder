<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Tests\Feature\ContentSections;

use Capell\ContentSections\Providers\ContentSectionsServiceProvider;
use Capell\Core\Actions\Install\PublishPackageMigrationsAction;
use Capell\Core\Actions\Install\RunMigrationsAction;
use Capell\Core\Actions\InstallPackageAction;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Support\BlueprintSubjectRegistry;
use Capell\Core\Support\Manifest\ManifestLoader;
use Capell\Core\Support\Manifest\ManifestValidator;
use Capell\LayoutBuilder\Actions\InstallLayoutBuilderPackageAction;
use Capell\LayoutBuilder\Actions\PublishLayoutBuilderAdminAssetsAction;
use Capell\LayoutBuilder\Tests\LayoutBuilderTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Override;

final class FreshInstallationTest extends LayoutBuilderTestCase
{
    public function test_it_installs_from_an_uninstalled_state_and_preserves_blueprint_identities(): void
    {
        $package = CapellCore::getPackage(ContentSectionsServiceProvider::$packageName);
        // Provider registration can retain installed Composer metadata; exercise
        // the lifecycle declared by the source manifest under review.
        $package->manifest = new ManifestLoader(new ManifestValidator)->load(dirname(__DIR__, 3) . '/capell.json');
        $this->assertSame(InstallLayoutBuilderPackageAction::class, $package->getInstallAction());
        $this->assertFalse($package->isInstalled());
        $this->assertNull(resolve(BlueprintSubjectRegistry::class)->descriptorOrNull('section'));
        $this->assertSame(0, Blueprint::query()->where('type', 'section')->count());
        $this->assertTrue(DB::connection()->getPdo()->inTransaction(), 'Section fixture migrations must preserve the test transaction.');
        // Only migration orchestration is doubled: the isolated schema exists,
        // while the real installer still owns subject registration and lifecycle order.
        $this->assertTrue(Schema::hasTable('sections'));
        app()->instance(RunMigrationsAction::class, new readonly class
        {
            public function handle(ProgressReporter $reporter, bool $includeSettings = true, bool $includeSchema = true): void {}
        });
        app()->instance(PublishPackageMigrationsAction::class, new readonly class
        {
            public function handle(mixed ...$arguments): void {}
        });
        app()->instance(PublishLayoutBuilderAdminAssetsAction::class, new readonly class
        {
            public function handle(): void {}
        });
        $page = Blueprint::factory()->page()->createOne(['key' => 'hero']);

        InstallPackageAction::run($package);

        $this->assertTrue($package->isInstalled());
        $ids = Blueprint::query()->where('type', 'section')->orderBy('key')->pluck('id', 'key')->all();
        $this->assertCount(17, $ids);
        foreach (['hero', 'features', 'faq'] as $key) {
            $this->assertArrayHasKey($key, $ids);
        }

        InstallPackageAction::run($package);
        $this->assertSame($ids, Blueprint::query()->where('type', 'section')->orderBy('key')->pluck('id', 'key')->all());
        $this->assertSame('page', $page->refresh()->getRawOriginal('type'));
    }

    /** @return list<string> */
    #[Override]
    protected function dependencyMigrationSourceFiles(): array
    {
        // The installer starts uninstalled, but its schema fixture must precede RefreshDatabase's transaction.
        $files = glob(dirname(__DIR__, 3) . '/database/migrations/*.php') ?: [];

        return [...parent::dependencyMigrationSourceFiles(), ...$files];
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        parent::getEnvironmentSetUp($app);
        CapellCore::markPackageUninstalled(ContentSectionsServiceProvider::$packageName);
    }
}
