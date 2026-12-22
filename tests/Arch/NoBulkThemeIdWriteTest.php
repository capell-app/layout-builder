<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/** True when the source writes theme_id through a query-builder update, inline or through a variable. */
function writesThemeIdInBulk(string $contents): bool
{
    $inline = '/->(?:update|upsert|updateOrInsert)\s*\((?:(?!;).)*[\'"]theme_id[\'"]/s';
    $viaVariable = '/\$(\w+)\s*=\s*\[(?:(?!\];).)*[\'"]theme_id[\'"].*?->(?:update|upsert|updateOrInsert)\s*\(\s*\$\1\b/s';

    return preg_match($inline, $contents) === 1 || preg_match($viaVariable, $contents) === 1;
}

it('never writes theme_id through a query builder update in any package', function (): void {
    // Bug caught: a bulk update skips the Site and Layout observers, so caches stay stale and snapshots stay on the old theme.
    $packagesPath = dirname(__DIR__, 3);

    $files = array_filter(
        iterator_to_array((new Finder)->files()->in($packagesPath)->name('*.php')->notPath('/(^|\/)(tests|vendor|node_modules)(\/|$)/'), false),
        fn (SplFileInfo $file): bool => str_contains($file->getPathname(), '/src/'),
    );

    $offenders = [];
    foreach ($files as $file) {
        if (writesThemeIdInBulk((string) file_get_contents($file->getPathname()))) {
            $offenders[] = str_replace($packagesPath . '/', '', $file->getPathname());
        }
    }

    sort($offenders);

    expect($offenders)->toBe([]);
});

it('catches theme_id written through a variable or inline, and ignores model saves', function (): void {
    expect(writesThemeIdInBulk("\$attributes = ['theme_id' => 3];\nLayout::query()->where('a', 1)->update(\$attributes);"))->toBeTrue()
        ->and(writesThemeIdInBulk("Layout::query()->update(['theme_id' => 3]);"))->toBeTrue()
        ->and(writesThemeIdInBulk("\$layout->forceFill(['theme_id' => null])->save();"))->toBeFalse();
});
