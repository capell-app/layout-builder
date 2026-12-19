<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions;

use Capell\LayoutBuilder\Support\LayoutAreas\LayoutAreaRegistry;
use Capell\LayoutBuilder\Support\LayoutContainerVisibility;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class ResolveLayoutAreaContainersAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly LayoutAreaRegistry $areas) {}

    /**
     * @return array<string, array<string, mixed>>
     */
    public function handle(mixed $containers, string $area = LayoutAreaRegistry::MAIN): array
    {
        if (! is_array($containers)) {
            return [];
        }

        $areaKey = $this->areas->normalizeAreaKey($area);

        // Public area rendering only: a hidden container renders nothing there.
        return collect(LayoutContainerVisibility::visible($containers))
            ->filter(fn (mixed $container): bool => is_array($container) && $this->areas->containerArea($container) === $areaKey)
            ->map(fn (array $container): array => $container)
            ->all();
    }
}
