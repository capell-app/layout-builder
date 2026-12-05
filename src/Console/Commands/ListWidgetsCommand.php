<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Console\Commands;

use Capell\LayoutBuilder\Models\Widget;
use Illuminate\Console\Command;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Lists the Layout Builder widgets a site can place, so a site builder or an agent reuses an existing
 * widget before making a new one. By default it applies the same availability rules as LayoutLoader (an
 * enabled, accessible blueprint, an enabled widget inside its publication window); --all lists every widget.
 */
final class ListWidgetsCommand extends Command
{
    protected $signature = 'capell:widgets:list
        {--json : Print the widgets as JSON}
        {--all : Include widgets the site cannot render now (disabled, unpublished or with an unavailable blueprint)}';

    protected $description = 'List the Layout Builder widgets that pages can use';

    public function handle(): int
    {
        $widgets = Widget::query()
            ->with('blueprint')
            ->unless($this->option('all'), fn (Builder $query): Builder => $query
                ->whereHas('blueprint', fn (Builder $blueprint): Builder => $blueprint->enabled()->accessible())
                ->enabled()
                ->publishedDate())
            ->orderBy('key')
            ->get()
            ->map(fn (Widget $widget): array => [
                'key' => (string) $widget->key,
                'name' => (string) $widget->name,
                'blueprint' => $widget->blueprint?->key,
                'component' => $widget->getMetaComponent(),
                'livewire' => $widget->getMetaComponentType() === 'livewire',
                'enabled' => (bool) $widget->status,
            ])
            ->values()
            ->all();

        if ($this->option('json')) {
            // Raw output: the console formatter would strip tag-like text and add colour codes inside the JSON.
            $this->output->writeln(json_encode($widgets, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        if ($widgets === []) {
            $this->components->info(__('capell-layout-builder::message.widgets_list_empty'));

            return self::SUCCESS;
        }

        $this->table(['Key', 'Name', 'Blueprint', 'Component', 'Livewire', 'Enabled'], array_map(
            fn (array $widget): array => [$widget['key'], $widget['name'], $widget['blueprint'] ?? '', $widget['component'] ?? '', $widget['livewire'] ? 'yes' : 'no', $widget['enabled'] ? 'yes' : 'no'],
            $widgets,
        ));

        return self::SUCCESS;
    }
}
