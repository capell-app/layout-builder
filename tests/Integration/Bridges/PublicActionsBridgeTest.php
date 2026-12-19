<?php

declare(strict_types=1);

use Capell\ContentSections\Bridges\PublicActions\SectionPublicActionsBridge;
use Capell\Core\Facades\CapellCore;
use Capell\PublicActions\Enums\PublicActionStatus;
use Capell\Tests\Support\InstalledRuntimeParity;
use Capell\Tests\Support\InstalledRuntimeState;
use Capell\Tests\Support\InstalledRuntimeTestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('offers Public Actions to section buttons only when that package is available', function (bool $publicActionsAvailable): void {
    InstalledRuntimeState::run(function () use ($publicActionsAvailable): void {
        InstalledRuntimeTestCase::boot(
            InstalledRuntimeParity::manifest('layout-builder'),
            true,
            function (Application $application) use ($publicActionsAvailable): void {
                if ($publicActionsAvailable) {
                    CapellCore::registerPackage('capell-app/public-actions', path: (string) realpath(__DIR__ . '/../../../../public-actions'));
                    CapellCore::forcePackageInstalled('capell-app/public-actions');
                }
            },
        );

        if ($publicActionsAvailable) {
            Schema::create('public_actions', function (Blueprint $table): void {
                $table->id();
                $table->string('key');
                $table->string('name');
                $table->string('status');
            });
            DB::table('public_actions')->insert(['key' => 'contact', 'name' => 'Contact us', 'status' => PublicActionStatus::Active->value]);

            expect(SectionPublicActionsBridge::options())->toBe(['contact' => 'Contact us']);

            return;
        }

        expect(SectionPublicActionsBridge::options())->toBe([]);
    });
})->with(['Public Actions installed' => true, 'Public Actions absent' => false]);
