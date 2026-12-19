<?php

declare(strict_types=1);

use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\ContentSections\Filament\Resources\Sections\SectionResource;

it('lists reusable sections under Design, not as a top-level page item', function (): void {
    expect(SectionResource::getNavigationGroup())->toBe(NavigationGroupEnum::Design)
        ->and(SectionResource::getNavigationParentItem())->toBeNull()
        ->and(SectionResource::getNavigationSort())->toBe(5);
});
