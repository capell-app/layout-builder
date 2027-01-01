<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Filament\Notifications\Notification;

/** Says how a change across many layouts ended, with the layouts it left as they were. */
final class LayoutBulkChangeOutcome
{
    /** @param array<string, mixed> $summary */
    public static function notification(array $summary): Notification
    {
        $changed = self::count($summary, 'applied_layouts');
        $left = self::count($summary, 'drifted_layouts') + self::count($summary, 'apply_skipped_layouts');

        if ($left > 0) {
            return Notification::make()
                ->title(__('capell-layout-builder::message.bulk_change_applied_in_part'))
                ->body(__('capell-layout-builder::message.bulk_change_applied_in_part_body', ['count' => $changed, 'left' => $left]))
                ->warning();
        }

        return Notification::make()
            ->title(__('capell-layout-builder::message.bulk_change_applied'))
            ->body(__('capell-layout-builder::message.bulk_change_applied_body', ['count' => $changed]))
            ->success();
    }

    /** @param array<string, mixed> $summary */
    private static function count(array $summary, string $key): int
    {
        $value = $summary[$key] ?? null;

        return is_numeric($value) ? (int) $value : 0;
    }
}
