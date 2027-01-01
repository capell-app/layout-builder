<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Creator;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Closure;

/** What one run of an installer left as it was, so that its command can say so. */
final class KeptRecords
{
    private const int NAMES_SHOWN = 8;

    /** @var array<string, array<string, string>> The names by kind and by id, so that a record counts once. */
    private array $names = ['layouts' => [], 'sections' => [], 'pages' => [], 'addresses' => []];

    /** Runs the installer and gives back what it left alone. */
    public static function during(Closure $run): self
    {
        $outer = app()->bound(self::class) ? resolve(self::class) : null;
        $kept = new self;
        app()->instance(self::class, $kept);

        try {
            $run();
        } finally {
            if ($outer instanceof self) {
                // One command may run another, and each of them says what was kept.
                $outer->names = array_replace_recursive($outer->names, $kept->names);
                app()->instance(self::class, $outer);
            } else {
                app()->forgetInstance(self::class);
            }
        }

        return $kept;
    }

    /** Outside a command nobody asks, so nothing is kept. */
    public static function note(Layout|Pageable|Widget $record): void
    {
        if (! app()->bound(self::class)) {
            return;
        }

        $kind = match (true) {
            $record instanceof Layout => 'layouts',
            $record instanceof Pageable => 'pages',
            default => 'sections',
        };

        $key = $record->getKey();
        $name = $record->getAttribute('name');
        resolve(self::class)->names[$kind][$record->getMorphClass() . ' ' . (is_scalar($key) ? $key : '')] = is_scalar($name) ? (string) $name : '';
    }

    /** A section that is no widget of its own but an item placed on a page. */
    public static function noteItem(WidgetAsset $item, string $name): void
    {
        if (app()->bound(self::class)) {
            resolve(self::class)->names['sections']['item ' . $item->id] = $name;
        }
    }

    /** A page that was left out, because something else on the site has the address it would get. */
    public static function noteTakenAddress(string $name, string $address): void
    {
        if (app()->bound(self::class)) {
            resolve(self::class)->names['addresses'][$address] = sprintf('%s (%s)', $name, $address);
        }
    }

    /** @return list<string> One line for each kind of which something was left alone. */
    public function lines(): array
    {
        $lines = [];

        foreach (array_filter($this->names) as $kind => $names) {
            $more = count($names) - self::NAMES_SHOWN;
            $lines[] = trans_choice('capell-layout-builder::commands.kept_' . $kind, count($names), [
                'count' => count($names),
                'names' => implode(', ', array_slice($names, 0, self::NAMES_SHOWN))
                    . ($more > 0 ? ' ' . __('capell-layout-builder::commands.kept_more', ['count' => $more]) : ''),
            ]);
        }

        return $lines;
    }
}
