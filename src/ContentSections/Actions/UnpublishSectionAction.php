<?php

declare(strict_types=1);

namespace Capell\ContentSections\Actions;

use Capell\ContentSections\Data\SectionVisibilityActionResultData;
use Capell\ContentSections\Models\Section;
use Capell\Core\Support\Publishing\PublishAbility;
use Capell\Frontend\Support\Cache\CacheInvalidationRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\User;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class UnpublishSectionAction
{
    use AsFake;
    use AsObject;

    public function handle(Section $section, User $actor): SectionVisibilityActionResultData
    {
        if (! PublishAbility::allows($actor, $section)) {
            return SectionVisibilityActionResultData::skipped('unauthorized');
        }

        if ($section->isExpired() || $section->isPending()) {
            return SectionVisibilityActionResultData::skipped('not_live');
        }

        $section->visible_until = CarbonImmutable::now();
        $section->save();

        $this->invalidateFrontendCache($section);

        return SectionVisibilityActionResultData::changed();
    }

    private function invalidateFrontendCache(Section $section): void
    {
        $registryClass = CacheInvalidationRegistry::class;

        if (! class_exists($registryClass)) {
            return;
        }

        $registry = resolve($registryClass);

        if (! is_object($registry) || ! method_exists($registry, 'invalidateChangedModel')) {
            return;
        }

        $registry->invalidateChangedModel($section);
    }
}
