<?php

declare(strict_types=1);

use Capell\BlockLibrary\Support\DefaultBlockCatalog;

/**
 * Layout Builder registers every Block Library catalogue block as a frontend component
 * (LayoutBuilderServiceProvider). When Block Library added gallery, media_split and
 * newsletter, this manifest did not declare them, and Doctor reported three manifest
 * contract warnings on a fresh install.
 */
it('declares a frontend component for every block it registers', function (): void {
    $contributions = data_get(
        json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/capell.json'), true, flags: JSON_THROW_ON_ERROR),
        'contributionTraceability.contributions',
    );
    throw_unless(is_array($contributions), RuntimeException::class, 'The manifest has no contributions list.');

    $declared = [];

    foreach ($contributions as $contribution) {
        if (is_array($contribution) && ($contribution['type'] ?? null) === 'frontend-component' && is_string($contribution['key'] ?? null)) {
            $declared[] = $contribution['key'];
        }
    }

    $registered = [...DefaultBlockCatalog::keys(), 'content', 'image', 'title'];

    expect(array_values(array_diff($registered, $declared)))->toBe([]);
});
