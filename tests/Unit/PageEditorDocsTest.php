<?php

declare(strict_types=1);

/**
 * Core removed the page form choice ("Page form shows", before it "Allow editors to change layouts"):
 * there is one page editor. A package's docs or changelog may say it is gone, but must not describe it
 * as a setting a person can still use.
 */
$packagesPath = dirname(__DIR__, 3);

it('describes no page form choice that Core no longer offers', function () use ($packagesPath): void {
    $stale = [
        '/One setting, three values/',
        '/\*\*Page form shows\*\*\s+decides/',
        '/\*\*Page form shows\*\*\s+setting (?:offers|in place)/',
        '/Core\'s\s+\*\*Page form shows\*\*/',
        '/own\s+\*\*Page form shows\*\*\s+choice/',
        '/The setting lives in Core/',
        '/a page set to \*\*Title and content\*\* has neither/',
    ];
    $found = [];

    foreach (glob($packagesPath . '/*/{CHANGELOG.md,docs/*.md}', GLOB_BRACE) ?: [] as $file) {
        $text = (string) file_get_contents($file);

        foreach ($stale as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                $found[] = str_replace($packagesPath . '/', '', $file) . ' matches ' . $pattern;
            }
        }
    }

    expect($found)->toBe([]);
});

it('says in the visual editor design record that there is one page editor', function () use ($packagesPath): void {
    $record = (string) file_get_contents($packagesPath . '/layout-builder/docs/visual-editor.md');

    expect($record)->toContain('There is one page editor and no mode to choose');
});
