<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Creator;

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Widgets\SampleWidget;
use Illuminate\Support\Facades\DB;

/**
 * A layout, page or section that an installer writes on every run. The installer may write it again only while it is
 * still what the installer left: see {@see DemoFingerprint}. A record without a mark counts as changed.
 */
final class InstalledRecord
{
    /** For a section that every page may use. {@see SampleWidget} takes the demo's own mark for "belongs to a sample". */
    public const string SETUP = 'setup_fingerprint';

    /** The widgets that installers put in the home layout before anybody works on it. */
    private const array HOME_WIDGETS = ['hero', 'page-content', 'starter-hero'];

    /** Whether an installer may write the record. When it may not, the command that runs hears of it. */
    public static function mayWrite(Layout|Page|Widget $record, string $mark = DemoFingerprint::KEY): bool
    {
        if (! $record->exists || self::isUntouched($record, $mark)) {
            return true;
        }

        KeptRecords::note($record);

        return false;
    }

    /** Whether the record is still what an installer left. */
    public static function isUntouched(Layout|Page|Widget $record, string $mark = DemoFingerprint::KEY): bool
    {
        return DemoFingerprint::matches($record, self::content($record), $mark);
    }

    /**
     * Whether a demo may put its own areas in the home layout, which every site shares. The first time it may when
     * nobody has saved the layout and the areas it takes hold nothing but what the installers put there.
     *
     * @param  list<string>  $areas  The areas that the demo fills or takes away.
     */
    public static function mayArrangeHome(Layout $layout, array $areas): bool
    {
        if (DemoFingerprint::isMarked($layout) || $layout->getAttribute('updated_by') !== null) {
            return self::mayWrite($layout);
        }

        $placed = collect($layout->containers ?? [])
            ->only($areas)
            ->flatMap(static fn (mixed $area): array => is_array($area) && is_array($area['widgets'] ?? null) ? $area['widgets'] : [])
            ->map(static fn (mixed $widget): mixed => is_array($widget) ? ($widget['widget_key'] ?? null) : $widget);

        return $placed->diff(self::HOME_WIDGETS)->isEmpty() || self::mayWrite($layout);
    }

    /** Saves the record and marks it as it stands now, after the installer's last change. */
    public static function record(Layout|Page|Widget $record, string $mark = DemoFingerprint::KEY): void
    {
        // As one step: a record without its mark would count as changed for good.
        DB::transaction(static function () use ($record, $mark): void {
            $record->save();
            // Read back, so that the mark is made from what the database gives the next time.
            $record->refresh();
            DemoFingerprint::mark($record, self::content($record), $mark);
            $record->saveQuietly();
        });
    }

    /**
     * Makes the layout with this key, or writes it again when nobody has changed it.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function layout(string $key, array $attributes): Layout
    {
        $layout = Layout::query()->firstOrNew(['key' => $key]);

        if (self::mayWrite($layout)) {
            self::record($layout->forceFill($attributes));
        }

        return $layout;
    }

    /** @return array<string, mixed> What somebody can change in the record. */
    private static function content(Layout|Page|Widget $record): array
    {
        if ($record instanceof Widget) {
            return SampleWidget::content($record);
        }

        if ($record instanceof Layout) {
            return [
                ...$record->only(['name', 'group', 'site_id', 'theme_id', 'status', 'meta', 'containers']),
                // The order of the areas is somebody's choice too; the fingerprint sorts the keys of what it is given.
                'areas' => array_keys($record->containers ?? []),
            ];
        }

        return [
            ...$record->only(['name', 'blueprint_id', 'layout_id', 'parent_id', 'meta', 'content_structure_override']),
            'visible_from' => $record->visible_from?->format('Y-m-d H:i:s'),
            'visible_until' => $record->visible_until?->format('Y-m-d H:i:s'),
            'translations' => $record->translations()->orderBy('language_id')->get()
                ->map(static fn (Translation $translation): array => $translation->only(['language_id', 'title', 'content', 'meta']))
                ->all(),
            // Somebody who put the page in the bin does not want it written again.
            ...($record->trashed() ? ['trashed' => true] : []),
        ];
    }
}
