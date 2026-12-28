<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\EditorDraft;

use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Translation;
use Illuminate\Support\Str;

/**
 * What the page's draft holds from the page form. The visual editor does not show it, and Publish puts it live too, so the
 * person has to be told.
 */
final class PageFormChanges
{
    /** @return list<string> empty when the draft has nothing from the page form */
    public static function in(PageDraft $draft, Page $page): array
    {
        $form = $draft->part(PageFormDraftPart::KEY);

        if ($form === null) {
            return [];
        }

        $names = [];

        if (is_string($form['name'] ?? null) && $form['name'] !== $page->name) {
            $names[] = (string) __('capell-layout-builder::message.form_changed_name', ['words' => $form['name']]);
        }

        foreach (Translation::query()->whereMorphedTo('translatable', $page)->get() as $live) {
            $typed = data_get($form, 'translations.record-' . $live->id);

            if (is_array($typed)) {
                $title = $typed['title'] ?? null;
                $hero = data_get($typed, 'meta.hero');
                $heading = is_array($hero) ? self::words($hero) : data_get($typed, 'meta.hero_title');
                $liveHeading = is_array($hero) ? self::words(data_get($live->meta, 'hero')) : data_get($live->meta, 'hero_title');

                if (is_string($title) && $title !== $live->title) {
                    $names[] = (string) __('capell-layout-builder::message.form_changed_title', ['words' => $title]);
                }

                if (array_key_exists('content', $typed) && self::letters($typed['content']) !== self::letters($live->content)) {
                    $names[] = (string) __('capell-layout-builder::message.form_changed_text');
                }

                if (is_string($heading) && self::letters($heading) !== self::letters($liveHeading)) {
                    $names[] = (string) __('capell-layout-builder::message.form_changed_heading', ['words' => $heading]);
                }
            }
        }

        // The form can hold more than is compared here, such as an address or a setting.
        return $names === [] ? [(string) __('capell-admin::page_drafts.part_form')] : array_values(array_unique($names));
    }

    /** The form keeps a text with a toolbar as a document, and the page keeps it as HTML. */
    public static function isSame(mixed $one, mixed $other): bool
    {
        return $one === $other || ((is_array($one) || is_array($other)) && self::letters($one) === self::letters($other));
    }

    /** For comparing: what stands between two paragraphs differs with the way a text is kept. */
    private static function letters(mixed $content): string
    {
        return str_replace(' ', '', self::words($content));
    }

    /** The words of a text, whichever way it is kept. */
    private static function words(mixed $content): string
    {
        if (is_array($content)) {
            $words = [];
            array_walk_recursive($content, static function (mixed $value, int|string $key) use (&$words): void {
                if ($key === 'text' && is_string($value)) {
                    $words[] = $value;
                }
            });
            $content = implode('', $words);
        }

        return is_string($content) ? Str::of(html_entity_decode(strip_tags($content)))->squish()->toString() : '';
    }
}
