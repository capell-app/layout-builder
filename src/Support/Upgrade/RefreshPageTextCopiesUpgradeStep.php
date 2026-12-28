<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Upgrade;

use Capell\Core\Data\UpgradeContext;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\Core\Support\Upgrade\AbstractUpgradeStep;
use Capell\Frontend\Contracts\FrontendOutputCacheInvalidator;
use Override;

/** Makes stored pages, search, feeds and the other copies of a page's text again, once, by the rule of this release. */
final class RefreshPageTextCopiesUpgradeStep extends AbstractUpgradeStep
{
    public const string TAG = 'capell.upgrade-steps';

    #[Override]
    public function id(): string
    {
        return 'capell-layout-builder.refresh-page-text-copies';
    }

    #[Override]
    public function label(): string
    {
        return __('capell-layout-builder::message.upgrade_refresh_page_text');
    }

    #[Override]
    public function package(): string
    {
        return 'capell-app/layout-builder';
    }

    #[Override]
    public function run(UpgradeContext $context): bool
    {
        if ($context->dryRun) {
            return true;
        }

        event(new FrontendSurrogateKeysInvalidated([
            ...$this->keys('layout-', Layout::query()->withoutGlobalScopes()->pluck('id')->all()),
            ...$this->keys('site-', Site::query()->withoutGlobalScopes()->pluck('id')->all()),
        ]));

        // Bound by HTML Cache, which a site need not have.
        if (app()->bound(FrontendOutputCacheInvalidator::class)) {
            resolve(FrontendOutputCacheInvalidator::class)->invalidateAll();
        }

        return true;
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @return list<string>
     */
    private function keys(string $prefix, array $ids): array
    {
        return array_values(array_map(static fn (mixed $id): string => $prefix . (is_scalar($id) ? $id : ''), $ids));
    }
}
