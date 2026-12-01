<?php

declare(strict_types=1);

use Capell\Core\Actions\Install\RunMigrationsAction;
use Capell\Core\Contracts\PackageLifecycleAction;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\PackageData;
use Capell\Core\Events\DatabaseSchemaChanged;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\LayoutBuilder\Actions\InstallLayoutBuilderPackageAction;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderInstallRecorder;
use Capell\Tests\Support\OwnedTestbenchSkeleton;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->layoutInstallDirectory = sys_get_temp_dir() . '/layout-install-' . bin2hex(random_bytes(8));
    $this->previousDatabasePath = app()->databasePath();
    $this->previousPublicPath = public_path();
    app()->useDatabasePath($this->layoutInstallDirectory . '/database');
    app()->usePublicPath($this->layoutInstallDirectory . '/public');
    CapellCore::clearPackages();
    $this->composerMetadata = OwnedTestbenchSkeleton::installedComposerMetadata();

    app()->instance(RunMigrationsAction::class, new readonly class
    {
        public function handle(
            ProgressReporter $reporter,
            bool $includeSettings = true,
            bool $includeSchema = true,
        ): void {
            Event::dispatch(new DatabaseSchemaChanged);
        }
    });
});

afterEach(function (): void {
    try {
        CapellCore::clearPackages();
        // The install test records layout-builder as Composer-installed; later tests must not inherit it.
        OwnedTestbenchSkeleton::restoreInstalledComposerMetadata($this->composerMetadata);
    } finally {
        app()->useDatabasePath($this->previousDatabasePath);
        app()->usePublicPath($this->previousPublicPath);
        new Filesystem()->deleteDirectory($this->layoutInstallDirectory);
    }
});

it('runs migrations when installing layout builder directly', function (): void {
    CapellCore::registerPackage('capell-app/layout-builder');
    Event::fake([DatabaseSchemaChanged::class]);

    capell_artisan('capell:layout-builder-install')
        ->assertSuccessful();

    Event::assertDispatched(DatabaseSchemaChanged::class);
});

it('installs layout builder from its package manifest', function (): void {
    Artisan::command('capell:publish-migrations {--items=*}', fn (): int => Command::SUCCESS);
    Artisan::command('migrate {--force} {--path=*} {--realpath}', fn (): int => Command::SUCCESS);
    $installRecorder = new LayoutBuilderInstallRecorder;

    test()->instance(InstallLayoutBuilderPackageAction::class, new readonly class($installRecorder) implements PackageLifecycleAction
    {
        public function __construct(private LayoutBuilderInstallRecorder $installRecorder) {}

        /**
         * @param  array<string, mixed>  $arguments
         */
        public function handle(PackageData $package, array $arguments = [], ?ProgressReporter $reporter = null): void
        {
            $this->installRecorder->calls[] = $package->name;
        }
    });

    $manifestPath = dirname(__DIR__, 3) . '/capell.json';
    $manifestData = json_decode((string) file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
    throw_unless(is_array($manifestData), RuntimeException::class, 'Layout builder manifest must decode to an array.');

    $requiredPackages = $manifestData['dependencies']['requires'] ?? [];
    throw_unless(is_array($requiredPackages), RuntimeException::class, 'Layout builder manifest must define required packages.');

    expect($requiredPackages)
        ->toContain('capell-app/core')
        ->toContain('capell-app/frontend');

    // The shared test setup records every booted package as installed and enabled; this test installs it,
    // so it starts from the state of a package that Composer added but nobody has installed yet.
    CapellCore::markPackageUninstalled('capell-app/layout-builder');

    CapellCore::registerManifestPackage(CapellManifestData::fromArray(
        $manifestData,
        dirname($manifestPath),
    ));

    foreach ($requiredPackages as $requiredPackage) {
        if (is_string($requiredPackage)) {
            CapellCore::registerPackage($requiredPackage);
            CapellCore::forcePackageInstalled($requiredPackage);
        }
    }

    // Model Composer's install of the package so Core's extension verification sees it as installed.
    OwnedTestbenchSkeleton::recordComposerPackages(['capell-app/layout-builder' => dirname($manifestPath)]);
    OwnedTestbenchSkeleton::verifyExtensionsAgainstOwnedVendor(app());

    capell_artisan('capell:extension-install', [
        'extension' => 'capell-app/layout-builder',
    ])
        ->expectsOutput('Installing extension: capell-app/layout-builder')
        ->assertSuccessful();

    $extension = CapellExtension::query()
        ->where('composer_name', 'capell-app/layout-builder')
        ->first();
    $extension = capell_test_instance($extension, CapellExtension::class);

    expect($installRecorder->calls)->toBe(['capell-app/layout-builder'])
        ->and($extension->status->value)->toBe('enabled')
        ->and($extension->installed_at)->not->toBeNull()
        ->and(CapellCore::isPackageInstalled('capell-app/layout-builder'))->toBeTrue();

    expect(glob($this->layoutInstallDirectory . '/database/migrations/*.php') ?: [])->not->toBeEmpty();
});
