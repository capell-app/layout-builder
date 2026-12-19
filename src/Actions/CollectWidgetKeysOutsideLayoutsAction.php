<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions;

use Capell\Core\Models\Layout;
use Capell\Core\Models\LayoutContentSnapshot;
use Capell\LayoutBuilder\Models\LayoutBulkChangeResult;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The widget keys a layout preset, a saved layout history snapshot, a revertible layout bulk change or a deleted (restorable)
 * layout still refers to. A widget
 * that no layout uses today can still come back when someone applies a preset or restores a
 * layout's history, so "unused" leaves these out.
 *
 * Pages, page revisions and other languages hold no widget references of their own: a page
 * reaches its widgets only through its layout, and a layout's containers name widgets by key
 * for every language.
 *
 * @method static list<string> run()
 */
final class CollectWidgetKeysOutsideLayoutsAction
{
    use AsFake;
    use AsObject;

    /**
     * The keys, worked out once per request: the widgets list asks for them per row.
     *
     * @return list<string>
     */
    public static function cached(): array
    {
        return once(static fn (): array => self::run());
    }

    /** @return list<string> */
    public function handle(): array
    {
        /** @var array<string, true> $keys */
        $keys = [];

        foreach (LayoutPreset::query()->withoutGlobalScopes()->select(['id', 'snapshot'])->lazyById(200) as $preset) {
            $this->collect($preset->snapshot, $keys);
        }

        // A bulk change that removed a widget from every layout can be reverted, which puts it back.
        foreach (LayoutBulkChangeResult::query()->select(['id', 'original_containers'])->whereNotNull('original_containers')->lazyById(200) as $result) {
            $this->collect($result->original_containers, $keys);
        }

        foreach (LayoutContentSnapshot::query()->select(['id', 'containers_before'])->lazyById(200) as $snapshot) {
            $this->collect(json_decode((string) $snapshot->containers_before, true), $keys);
        }

        // A deleted layout can be restored with its widgets, on any site.
        foreach (Layout::query()->withoutGlobalScopes()->whereNotNull('deleted_at')->select(['id', 'containers'])->lazyById(200) as $layout) {
            $this->collect($layout->containers, $keys);
        }

        return array_map(strval(...), array_keys($keys));
    }

    /** @param array<string, true> $keys */
    private function collect(mixed $value, array &$keys): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as $key => $item) {
            if ($key === 'widget_key' && is_string($item) && $item !== '') {
                $keys[$item] = true;

                continue;
            }

            $this->collect($item, $keys);
        }
    }
}
