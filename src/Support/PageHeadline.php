<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\Core\Actions\PageSavedAction;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Content\PageHeading;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
use Capell\LayoutBuilder\Exceptions\LayoutNeedsPublishRightException;
use Capell\LayoutBuilder\Exceptions\PageHeadlineNotSavedException;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * The big heading a Hero shows (the page's `hero_title`, or the one-paragraph `hero` Core seeds when there is none), edited from the Hero widget's panel in the visual editor.
 *
 * It is a page edit, so it follows the rules a page save follows: the person may update the page, their changes do not
 * go to review, and nobody else holds the page. The panel only collects the words. They are written by the widget save
 * ({@see self::requested()} then {@see self::write()}), after the same checks and in the same transaction as the widget.
 */
final readonly class PageHeadline
{
    public const string FIELD = 'page_headline';

    /** The heading as the panel was filled with it, so a save can tell that the page changed in the meantime. */
    public const string SEEN_FIELD = 'page_headline_seen';

    /** The same heading with a little formatting, for a heading of the Hero's own ({@see PageHeading}). */
    public const string FORMATTED_FIELD = 'page_headline_html';

    public const string FORMATTED_SEEN_FIELD = 'page_headline_html_seen';

    public const int MAX_LENGTH = 255;

    public function __construct(private LayoutBuilder $builder) {}

    /**
     * The widget data without the Headline fields, which are not widget columns.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function without(array $data): array
    {
        unset($data[self::FIELD], $data[self::SEEN_FIELD], $data[self::FORMATTED_FIELD], $data[self::FORMATTED_SEEN_FIELD]);

        return $data;
    }

    /**
     * The words the Hero's heading holds now, exactly as stored, or null when this page has none to edit here: no page,
     * no translation in the site's language (the one the canvas draws), or neither a `hero_title` nor a `hero` that is
     * one plain paragraph.
     */
    public function stored(mixed $widget = null): ?string
    {
        return $this->source($widget instanceof Widget ? $widget : null)['text'] ?? null;
    }

    /** The formatted form of the heading as it is stored now, or null when it has none. */
    public function storedFormatted(mixed $widget = null): ?string
    {
        return $this->mayBeFormatted($widget) ? PageHeading::clean(data_get($this->translation()?->meta, PageHeading::HERO_TITLE_KEY)) : null;
    }

    /** Only a `hero_title` has a formatted form. The one-paragraph `hero` is a text of its own. */
    public function mayBeFormatted(mixed $widget = null): bool
    {
        return ($this->source($widget instanceof Widget ? $widget : null)['key'] ?? null) === 'hero_title';
    }

    /** The value the heading is stored as, with the paragraph around a `hero`, or null when there is none to edit here. */
    public function asStored(Widget $widget): ?string
    {
        $key = $this->source($widget)['key'] ?? null;
        $meta = $this->translation()?->meta;
        $stored = $key !== null && is_array($meta) ? ($meta[$key] ?? null) : null;

        return is_string($stored) ? $stored : null;
    }

    /**
     * Whether this widget's panel should offer the Headline: a Hero that shows the page's own heading, on a page this
     * person may change directly and nobody else holds.
     */
    public function offeredFor(mixed $widget): bool
    {
        return $widget instanceof Widget
            && $widget->exists
            && $this->showsPageHeading($widget)
            && $this->stored($widget) !== null
            && $this->mayWrite();
    }

    /**
     * Checks what the Headline fields ask for and returns the new heading when it should be written, or null to leave
     * it. Call it on the raw form state before the form is read, so a refusal saves nothing. An unchanged value means
     * "leave it", compared as submitted, before any trimming. So does a blank one.
     *
     * @param  array<array-key, mixed>  $state
     *
     * @throws AuthorizationException when this person may not change the page directly
     * @throws PageHeadlineNotSavedException when the heading cannot be saved now; nothing has been written
     */
    public function requested(Widget $widget, array $state): ?string
    {
        $submitted = $state[self::FIELD] ?? null;
        $seen = $state[self::SEEN_FIELD] ?? null;

        if (! is_string($submitted) || $submitted === $seen) {
            return null;
        }

        // Both outputs are escaped (e() on save, {{ }} in the Hero), so text such as "Save <50% now" is kept whole.
        $headline = trim($submitted);

        if ($headline === '') {
            return null;
        }

        throw_if(mb_strlen($headline) > self::MAX_LENGTH, PageHeadlineNotSavedException::class, __('capell-layout-builder::message.page_headline_too_long', ['max' => self::MAX_LENGTH]));

        $this->authorise();

        $stored = $this->stored($widget);

        $this->refuseUnlessWritable($widget, $stored !== null, $stored === $seen);

        return $headline;
    }

    /**
     * The same checks for the formatted form of the heading: what to write, an empty text to take it away, or null to
     * leave it. New plain words never change it.
     *
     * @param  array<array-key, mixed>  $state
     *
     * @throws AuthorizationException when this person may not change the page directly
     * @throws PageHeadlineNotSavedException when it cannot be saved now; nothing has been written
     */
    public function requestedFormatted(Widget $widget, array $state): ?string
    {
        if (! array_key_exists(self::FORMATTED_FIELD, $state)) {
            return null;
        }

        $formatted = PageHeading::clean($state[self::FORMATTED_FIELD]);
        $seen = PageHeading::clean($state[self::FORMATTED_SEEN_FIELD] ?? null);

        if ($formatted === $seen) {
            return null;
        }

        throw_if(mb_strlen((string) $formatted) > PageHeading::MAX_LENGTH, PageHeadlineNotSavedException::class, __('capell-layout-builder::message.page_headline_too_long', ['max' => PageHeading::MAX_LENGTH]));

        $this->authorise();
        $this->refuseUnlessWritable($widget, $this->mayBeFormatted($widget), $this->storedFormatted($widget) === $seen);

        return (string) $formatted;
    }

    /**
     * Writes the heading where the Hero reads it from and records the page revision the way a page save does. Call it
     * inside the widget's transaction.
     *
     * @param  string|null  $headline  the plain words, or null to leave them
     * @param  string|null  $asStored  what {@see self::asStored()} gave for this heading before, to put back to the letter
     * @param  string|null  $formatted  what {@see self::requestedFormatted()} gave
     */
    public function write(?string $headline, ?string $asStored = null, ?string $formatted = null): void
    {
        $translation = $this->withHeadline($headline, $asStored, $formatted);
        $page = $this->page();

        throw_unless($translation instanceof Translation && $page instanceof Page, PageHeadlineNotSavedException::class, __('capell-layout-builder::message.page_headline_unavailable'));

        $translation->save();

        PageSavedAction::run($page->fresh() ?? $page);
    }

    /** The page's words with this heading where the Hero reads it from, not stored. */
    public function withHeadline(?string $headline, ?string $asStored = null, ?string $formatted = null): ?Translation
    {
        $translation = $this->translation();
        $source = $this->source();

        if (! $translation instanceof Translation || $source === null) {
            return null;
        }

        $meta = is_array($translation->meta) ? $translation->meta : [];

        if ($headline !== null) {
            $meta[$source['key']] = $asStored ?? ($source['key'] === 'hero' ? '<p>' . e($headline) . '</p>' : $headline);
        }

        if ($formatted !== null && $source['key'] === 'hero_title') {
            $meta[PageHeading::HERO_TITLE_KEY] = $formatted;
            $meta = PageHeading::cleanMeta($meta);
        }

        return $translation->fill(['meta' => $meta]);
    }

    /**
     * @param  bool  $isThere  whether the page has this heading to change here
     * @param  bool  $isAsSeen  whether it still is what the form was filled with
     *
     * @throws PageHeadlineNotSavedException
     */
    private function refuseUnlessWritable(Widget $widget, bool $isThere, bool $isAsSeen): void
    {
        throw_unless($widget->exists && $this->showsPageHeading($widget) && $isThere, PageHeadlineNotSavedException::class, __('capell-layout-builder::message.page_headline_unavailable'));

        // Someone changed the heading after this form was filled: theirs must not be written over unseen.
        throw_unless($isAsSeen, PageHeadlineNotSavedException::class, __('capell-layout-builder::message.page_headline_changed'));

        throw_if($this->builder->pageIsHeldBySomeoneElse, PageHeadlineNotSavedException::class, __('capell-layout-builder::message.theme_page_locked'));
    }

    /**
     * @throws AuthorizationException
     */
    private function authorise(): void
    {
        $actor = Filament::auth()->user();
        $page = $this->page();

        throw_unless($actor !== null && $page instanceof Page && Gate::forUser($actor)->allows('update', $page), AuthorizationException::class);
        throw_if(LayoutReviewGuard::pageRequiresReview($actor, $page), LayoutNeedsPublishRightException::forPage(PageReviewGuard::canStage($page)));
    }

    /**
     * Whether this person may write the heading now: they may update the page, their changes do not go to review, and
     * nobody else holds it.
     */
    private function mayWrite(): bool
    {
        try {
            $this->authorise();
        } catch (AuthorizationException) {
            return false;
        }

        return ! $this->builder->pageIsHeldBySomeoneElse;
    }

    /**
     * A Hero shows the page's heading unless it is built from its own slides.
     */
    private function showsPageHeading(Widget $widget): bool
    {
        $meta = $widget->meta;
        $isHero = (is_array($meta) && ($meta['component'] ?? null) === WidgetComponentEnum::Hero->value)
            || str_starts_with((string) $widget->key, 'hero');

        return $isHero && ! $widget->assets()->exists();
    }

    private function page(): ?Page
    {
        $page = $this->builder->page;

        return $page instanceof Page && $page->exists ? $page : null;
    }

    /**
     * Where the Hero's heading comes from on this page: `hero_title` when it has one, else the page's `hero` when that is
     * exactly one plain paragraph, which is how Core seeds a new page. Anything richer is left to the page form.
     *
     * @return array{key: 'hero_title'|'hero', text: string}|null
     */
    private function source(?Widget $widget = null): ?array
    {
        $meta = $this->translation()?->meta;

        if (! is_array($meta)) {
            return null;
        }

        $title = $meta['hero_title'] ?? null;

        if (is_string($title) && trim($title) !== '') {
            return ['key' => 'hero_title', 'text' => $title];
        }

        // The page form has a field for this paragraph and goes on with what it was opened on, so there it is changed.
        if ($this->builder->inPageForm) {
            return null;
        }

        $hero = $meta['hero'] ?? null;

        // The `hero` paragraph is the heading only when the Hero has no title of its own; otherwise it is the line under it.
        if ($widget instanceof Widget && $this->widgetHasTitle($widget, $this->translation())) {
            return null;
        }

        if (is_string($hero) && preg_match('#^<p>([^<]*)</p>$#', $hero, $paragraph) === 1) {
            $text = html_entity_decode($paragraph[1], ENT_QUOTES | ENT_HTML5);

            return trim($text) !== '' ? ['key' => 'hero', 'text' => $text] : null;
        }

        return null;
    }

    /**
     * Whether the Hero widget has its own title in the page's language, which it shows as the heading in place of the
     * page's `hero` paragraph.
     */
    private function widgetHasTitle(Widget $widget, ?Translation $pageTranslation): bool
    {
        $title = $widget->translations()->where('language_id', $pageTranslation?->language_id)->value('title');

        return is_string($title) && trim($title) !== '';
    }

    /**
     * The translation in the site's language, which is the one the canvas draws. Another language's heading is not
     * what the Hero shows, so there is no fallback to it.
     */
    private function translation(): ?Translation
    {
        $page = $this->page();
        $languageId = $page?->site?->language_id;

        if (! $page instanceof Page || $languageId === null) {
            return null;
        }

        $translation = $page->translations()->where('language_id', $languageId)->first();

        return $translation instanceof Translation ? $translation : null;
    }
}
