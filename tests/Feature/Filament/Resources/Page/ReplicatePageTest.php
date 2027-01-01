<?php

declare(strict_types=1);

use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\Filament\PageReplicationAssertions;

uses(CreatesAdminUser::class);

it('mounts and submits the page replicate modal with translations and the layout the person chose', function (string $entryPoint, bool $sharesLayout): void {
    $this->actingAsAdmin();
    PageReplicationAssertions::assert($entryPoint, $sharesLayout);
})->with(['header', 'row'])->with(['a layout of its own' => false, 'the shared layout' => true]);
