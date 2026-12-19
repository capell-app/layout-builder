<?php

declare(strict_types=1);

use Capell\BlockLibrary\Data\BlockDefinitionData;
use Capell\BlockLibrary\Support\BlockRegistry;
use Illuminate\Support\Facades\Artisan;

/**
 * @param  array<string, mixed>  $options
 * @return list<array<mixed>>
 */
function listedBlocks(array $options = []): array
{
    expect(Artisan::call('capell:blocks:list', ['--json' => true, ...$options]))->toBe(0);
    $decoded = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    if (! is_array($decoded)) {
        throw new RuntimeException('capell:blocks:list --json did not print a JSON list.');
    }

    return array_values(array_filter($decoded, is_array(...)));
}

it('lists the usable blocks as JSON, filtered by category, and deprecated blocks only with --all', function (): void {
    $registry = resolve(BlockRegistry::class);
    $registry->register(new BlockDefinitionData(
        key: 'test-<info>other</info>',
        label: 'Other <comment>block</comment>',
        description: 'A block in its own category.',
        category: 'test-category',
        view: 'capell-block-library::blocks.fallback',
        sourcePackage: 'capell-app/block-library-tests',
    ));
    $registry->register(new BlockDefinitionData(
        key: 'test-deprecated',
        label: 'Deprecated block',
        description: 'A block that has been replaced.',
        category: 'test-category',
        view: 'capell-block-library::blocks.fallback',
        deprecated: true,
        replacementKey: 'test-<info>other</info>',
        deprecationNote: 'Use the other block.',
    ));

    $usable = collect(listedBlocks());
    $inCategory = collect(listedBlocks(['--category' => 'test-category']));
    $inCategoryWithDeprecated = collect(listedBlocks(['--category' => 'test-category', '--all' => true]));
    $all = collect(listedBlocks(['--all' => true]));

    $expectedUsable = collect($registry->all())->reject(fn (BlockDefinitionData $block): bool => $block->deprecated)->keys()->sort()->values()->all();

    expect($usable->pluck('key')->sort()->values()->all())->toBe($expectedUsable)
        ->and($usable->pluck('key')->all())->not->toContain('test-deprecated')
        ->and($usable->pluck('category')->unique()->count())->toBeGreaterThan(1)
        ->and($inCategory->pluck('key')->all())->toBe(['test-<info>other</info>'])
        ->and($inCategory->first())->toMatchArray([
            'label' => 'Other <comment>block</comment>',
            'category' => 'test-category',
            'package' => 'capell-app/block-library-tests',
            'deprecated' => false,
        ])
        ->and($inCategoryWithDeprecated->pluck('key')->all())->toBe(['test-<info>other</info>', 'test-deprecated'])
        ->and($inCategoryWithDeprecated->firstWhere('key', 'test-deprecated'))->toMatchArray(['deprecated' => true, 'replacement' => 'test-<info>other</info>'])
        ->and($all->pluck('key')->sort()->values()->all())->toBe(collect($registry->all())->keys()->sort()->values()->all());
});
