<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Tests\Fixtures;

trait UsesContentFirstSchema
{
    /** @return list<string> */
    protected function dependencyMigrationSourceFiles(): array
    {
        // The synthetic asset table must exist before the transaction starts.
        return [
            ...parent::dependencyMigrationSourceFiles(),
            __DIR__ . '/database/migrations/2026_12_03_000001_create_layout_builder_non_publishable_assets_table.php',
        ];
    }
}
