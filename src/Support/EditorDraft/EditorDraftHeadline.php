<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\EditorDraft;

use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * The page's own heading, which the panel of a Hero edits. The page form has it too, with all the page's other words, so
 * the draft names these two and leaves the rest of the page's text alone.
 *
 * @phpstan-type Words array<int, array<string, mixed>>
 * @phpstan-type HeadlineChanges array<int, array<string, array{was: mixed, now: mixed}>>
 */
final class EditorDraftHeadline
{
    private const array KEYS = ['hero_title', 'hero'];

    /** @return Words by the id of the page's translation */
    public static function of(Page $page, bool $lock = false): array
    {
        $words = [];

        foreach ($page->translations()->when($lock, static fn (mixed $query): mixed => $query->lockForUpdate())->get() as $translation) {
            if ($translation instanceof Translation) {
                $words[$translation->id] = self::in($translation->meta);
            }
        }

        return $words;
    }

    /**
     * @param  Words  $live
     * @param  Words  $draft
     * @param  HeadlineChanges  $before
     * @return HeadlineChanges
     */
    public static function changes(array $live, array $draft, array $before): array
    {
        $changes = [];

        foreach ($draft as $id => $words) {
            foreach (self::KEYS as $key) {
                $was = isset($before[$id][$key]) ? $before[$id][$key]['was'] : $live[$id][$key] ?? null;
                $now = $words[$key] ?? null;

                if ($now !== ($live[$id][$key] ?? null) && $now !== $was) {
                    $changes[$id][$key] = ['was' => $was, 'now' => $now];
                }
            }
        }

        return $changes;
    }

    /**
     * Puts the words in the table without any event. Only for a transaction that is undone.
     *
     * @param  HeadlineChanges  $changes
     */
    public static function apply(array $changes): void
    {
        foreach ($changes as $id => $words) {
            foreach ($words as $key => $change) {
                DB::table((new Translation)->getTable())->where('id', $id)->update(['meta->' . $key => $change['now']]);
            }
        }
    }

    /** @return array<string, mixed> */
    private static function in(mixed $meta): array
    {
        return array_filter(Arr::only(is_array($meta) ? $meta : [], self::KEYS), static fn (mixed $words): bool => $words !== null);
    }
}
