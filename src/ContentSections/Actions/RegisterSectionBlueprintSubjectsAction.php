<?php

declare(strict_types=1);

namespace Capell\ContentSections\Actions;

use Capell\ContentSections\Enums\LayoutTypeEnum;
use Capell\Core\Contracts\Extensions\RecordsExtensionContributionReceipt;
use Capell\Core\Data\BlueprintSubjectDescriptorData;
use Capell\Core\Data\PageTypeData;
use Capell\Core\Enums\ExtensionContributionType;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\BlueprintSubjectRegistry;
use Capell\Core\Support\Packages\PackageSurfaceRegistrar;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class RegisterSectionBlueprintSubjectsAction
{
    use AsFake;
    use AsObject;

    public function handle(): void
    {
        foreach (LayoutTypeEnum::cases() as $layoutType) {
            $subject = new BlueprintSubjectDescriptorData(
                key: $layoutType->value,
                label: $layoutType->getLabel(),
                modelClass: $layoutType->getModel(),
                ownerPackage: 'capell-app/layout-builder',
            );
            $existing = resolve(BlueprintSubjectRegistry::class)->descriptorOrNull($subject->key);
            if ($existing !== null && $existing->toArray() === $subject->toArray()) {
                // Layout Builder's installer registers the subject first. Runtime boot still owns the receipt and
                // the page type, so a late install ends up with the same surfaces as a fresh boot.
                resolve(RecordsExtensionContributionReceipt::class)->recordContribution(
                    ExtensionContributionType::BlueprintSubject,
                    $subject->key,
                    $subject->modelClass,
                    PackageSurfaceRegistrar::class,
                );
                CapellCore::registerPageType(new PageTypeData(
                    name: $subject->key,
                    model: $subject->modelClass,
                    label: $subject->label,
                ));

                continue;
            }

            resolve(PackageSurfaceRegistrar::class)->blueprintSubject($subject);
        }
    }
}
