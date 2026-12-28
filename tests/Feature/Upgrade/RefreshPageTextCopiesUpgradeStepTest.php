<?php

declare(strict_types=1);

use Capell\Core\Data\UpgradeContext;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Models\Site;
use Capell\Frontend\Contracts\FrontendOutputCacheInvalidator;
use Capell\LayoutBuilder\Support\Upgrade\RefreshPageTextCopiesUpgradeStep;
use Illuminate\Support\Facades\Event;

it('finishes the upgrade on a site without HTML Cache', function (): void {
    app()->offsetUnset(FrontendOutputCacheInvalidator::class);
    expect(app()->bound(FrontendOutputCacheInvalidator::class))->toBeFalse();
    $site = Site::factory()->create();
    Event::fake([FrontendSurrogateKeysInvalidated::class]);

    $isDone = resolve(RefreshPageTextCopiesUpgradeStep::class)
        ->run(new UpgradeContext(composerVersions: [], ledgerVersions: [], appliedStepIds: []));

    expect($isDone)->toBeTrue();
    Event::assertDispatched(
        FrontendSurrogateKeysInvalidated::class,
        static fn (FrontendSurrogateKeysInvalidated $event): bool => in_array('site-' . $site->getKey(), $event->surrogateKeys, true),
    );
});
