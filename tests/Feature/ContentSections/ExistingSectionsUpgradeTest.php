<?php

declare(strict_types=1);

use Capell\ContentSections\Models\Section;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('keeps the sections of an install that ran the Content Sections migrations', function (): void {
    $path = dirname(__DIR__, 3) . '/database/migrations';
    $ran = [
        '2026_05_10_190844_01_create_sections_table',
        '2026_08_28_000003_change_section_visibility_to_datetime',
    ];

    $this->allowWorkspaceMigrationRepeat(...$ran);

    foreach ($ran as $migration) {
        expect(is_file($path . '/' . $migration . '.php'))->toBeTrue();
        DB::table('migrations')->updateOrInsert(['migration' => $migration], ['batch' => 1]);
    }

    $section = Section::factory()->createOne(['name' => 'Opening hours']);

    expect(Artisan::call('migrate', [
        '--path' => array_map(static fn (string $migration): string => $path . '/' . $migration . '.php', $ran),
        '--realpath' => true,
        '--force' => true,
    ]))->toBe(0)
        ->and(Schema::hasTable('sections'))->toBeTrue()
        ->and(Section::query()->whereKey($section->getKey())->value('name'))->toBe('Opening hours')
        ->and(DB::table('migrations')->whereIn('migration', $ran)->count())->toBe(2);
});
