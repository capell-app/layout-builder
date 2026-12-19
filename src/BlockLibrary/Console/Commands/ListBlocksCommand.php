<?php

declare(strict_types=1);

namespace Capell\BlockLibrary\Console\Commands;

use Capell\BlockLibrary\Data\BlockDefinitionData;
use Capell\BlockLibrary\Support\BlockRegistry;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Lists the Block Library blocks editors can add, so a site builder or an agent uses an existing block
 * before building a new widget.
 */
final class ListBlocksCommand extends Command
{
    protected $signature = 'capell:blocks:list
        {--json : Print the blocks as JSON}
        {--category= : Only list blocks in this category}
        {--all : Include deprecated blocks}';

    protected $description = 'List the Block Library blocks that editors can add';

    public function handle(BlockRegistry $registry): int
    {
        $category = $this->option('category');
        $definitions = is_string($category) && $category !== '' ? $registry->forCategory($category) : $registry->all();

        $blocks = collect($definitions)
            ->filter(fn (BlockDefinitionData $block): bool => $this->option('all') || ! $block->deprecated)
            ->sortBy('key')
            ->map(fn (BlockDefinitionData $block): array => [
                'key' => $block->key,
                'label' => $block->label,
                'category' => $block->category,
                'description' => $block->description,
                'package' => $block->sourcePackage,
                'deprecated' => $block->deprecated,
                'replacement' => $block->replacementKey,
            ])
            ->values()
            ->all();

        if ($this->option('json')) {
            // Raw output: the console formatter would strip tag-like text and add colour codes inside the JSON.
            $this->output->writeln(json_encode($blocks, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        if ($blocks === []) {
            $this->components->info(__('capell-layout-builder::commands.blocks_list_empty'));

            return self::SUCCESS;
        }

        $this->table(['Key', 'Label', 'Category', 'Package'], array_map(
            fn (array $block): array => [$block['key'], $block['label'], $block['category'], $block['package']],
            $blocks,
        ));

        return self::SUCCESS;
    }
}
