<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Tests\Fixtures;

trait UsesContentFirstSchema
{
    /** @return list<string> */
    protected function dependencyMigrationSourceFiles(): array
    {
        // The editor's optional authoring surface and synthetic asset table must exist before the transaction starts.
        $authoringMigrations = glob(__DIR__ . '/../../../frontend-authoring/database/migrations/*.php') ?: [];

        return [
            ...parent::dependencyMigrationSourceFiles(),
            ...$authoringMigrations,
            __DIR__ . '/database/migrations/2026_12_03_000001_create_layout_builder_non_publishable_assets_table.php',
        ];
    }
}
