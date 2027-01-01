<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\EditorDraft;

use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Content\PageHeading;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * The page's own words that are edited in the visual editor: the heading, in the panel of a Hero, and the page's text, in
 * the window that a click on it opens. The page form has them too, with all the page's other words, so the draft names
 * these and leaves the rest of the page alone.
 *
 * @phpstan-type Words array<int, array<string, mixed>>
 * @phpstan-type HeadlineChanges array<int, array<string, array{was: mixed, now: mixed, inForm?: true}>>
 */
final class EditorDraftHeadline
{
    /** The page's text, by the path it has in a translation. */
    public const array TEXT = ['title', 'meta.' . PageHeading::TITLE_KEY, 'content', 'meta.summary', 'meta.description'];

    /** The heading, by its key in the translation's meta: drafts have been stored with these names. */
    private const array HEADING = ['hero_title', PageHeading::HERO_TITLE_KEY, 'hero'];

    /** @return Words by the id of the page's translation */
    public static function of(Page $page, bool $lock = false): array
    {
        $words = [];

        foreach ($page->translations()->when($lock, static fn (mixed $query): mixed => $query->lockForUpdate())->get() as $translation) {
            if ($translation instanceof Translation) {
                $words[$translation->id] = self::in($translation);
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
            foreach ([...self::HEADING, ...self::TEXT] as $key) {
                $was = isset($before[$id][$key]) ? $before[$id][$key]['was'] : $live[$id][$key] ?? null;
                $now = $words[$key] ?? null;

                if ($now !== ($live[$id][$key] ?? null) && $now !== $was) {
                    // Once the page form has the words, words it sets back are the newer ones.
                    $changes[$id][$key] = ['was' => $was, 'now' => $now, ...(isset($before[$id][$key]['inForm']) ? ['inForm' => true] : [])];
                }
            }
        }

        return $changes;
    }

    /** Where a key of the draft stands in a translation, and in the page form's row for it. */
    public static function path(string $key): string
    {
        return in_array($key, self::HEADING, true) ? 'meta.' . $key : $key;
    }

    /**
     * The page's text as it stands now, with every field it can have.
     *
     * @return Words
     */
    public static function textOf(Page $page): array
    {
        return array_map(static fn (array $words): array => [...array_fill_keys(self::TEXT, null), ...array_intersect_key($words, array_flip(self::TEXT))], self::of($page));
    }

    /**
     * The page form's part of the draft with the page's text as the window has just saved it. The window opened on the
     * form's own words, so what it saved is the newer text of the two, also where that is what visitors see now.
     *
     * @param  array<array-key, mixed>  $form
     * @param  Words  $saved
     * @return array<array-key, mixed>
     */
    public static function inForm(array $form, array $saved): array
    {
        foreach ($saved as $id => $words) {
            foreach ($words as $key => $now) {
                $path = sprintf('translations.record-%d.%s', $id, $key);

                if (Arr::has($form, $path) && ! PageFormChanges::isSame(data_get($form, $path), $now)) {
                    Arr::set($form, $path, self::asKept(data_get($form, $path), $now));
                }
            }
        }

        return $form;
    }

    /**
     * Marks the text that the page form's part of the draft has been given.
     *
     * @param  HeadlineChanges  $changes
     * @param  array<array-key, mixed>  $form
     * @param  Words  $saved
     * @return HeadlineChanges
     */
    public static function markInForm(array $changes, array $form, array $saved): array
    {
        foreach ($changes as $id => $words) {
            foreach ($words as $key => $change) {
                if (array_key_exists($key, $saved[$id] ?? []) && Arr::has($form, sprintf('translations.record-%d.%s', $id, $key))) {
                    $changes[$id][$key] = [...$change, 'inForm' => true];
                }
            }
        }

        return $changes;
    }

    /**
     * The changes without the text that somebody put back in the page form since: the page shows, and is given, the form's words.
     *
     * @param  HeadlineChanges  $changes
     * @return HeadlineChanges
     */
    public static function withoutSetBack(Page $page, array $changes): array
    {
        $isInForm = array_any($changes, static fn (array $words): bool => array_any($words, static fn (array $change): bool => isset($change['inForm'])));
        $form = $isInForm ? PageDraft::of($page)?->part(PageFormDraftPart::KEY) : null;

        if ($form === null) {
            return $changes;
        }

        foreach ($changes as $id => $words) {
            $changes[$id] = array_filter(
                $words,
                static fn (array $change, string $key): bool => ! self::isSetBack($change, data_get($form, sprintf('translations.record-%d.%s', $id, self::path($key)), $change['now'])),
                ARRAY_FILTER_USE_BOTH,
            );
        }

        return array_filter($changes);
    }

    /** @param  array{was: mixed, now: mixed, inForm?: true}  $change */
    public static function isSetBack(array $change, mixed $typedInForm): bool
    {
        return isset($change['inForm']) && PageFormChanges::isSame($typedInForm, $change['was']);
    }

    /** The page form keeps a text with a toolbar as a document, and the page keeps it as HTML. */
    public static function asKept(mixed $kept, mixed $words): mixed
    {
        return is_array($kept) && is_string($words) ? RichContentRenderer::make($words)->toArray() : $words;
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
                $now = $change['now'];

                if (self::path($key) !== $key || str_starts_with($key, 'meta.')) {
                    // MySQL writes nothing into a setting of a column that holds nothing.
                    DB::table((new Translation)->getTable())->where('id', $id)->whereNull('meta')->update(['meta' => '{}']);
                }

                DB::table((new Translation)->getTable())->where('id', $id)->update([
                    str_replace('.', '->', self::path($key)) => $key === 'content' && is_array($now) ? json_encode($now) : $now,
                ]);
            }
        }
    }

    /** @return array<string, mixed> */
    private static function in(Translation $translation): array
    {
        $words = [];

        foreach ([...self::HEADING, ...self::TEXT] as $key) {
            $words[$key] = data_get($translation, self::path($key));
        }

        return array_filter($words, static fn (mixed $value): bool => $value !== null);
    }
}
