<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\ContentBlocks;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Frontend\Support\Locale\FrontendLocaleScope;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The words of a page's own blocks as visitors read them, for a copy that is made outside the page: the blocks as they
 * are drawn, without what a visitor uses or never sees.
 *
 * Needs the page's `translation` in the language asked for.
 *
 * @experimental
 *
 * @method static list<string> run(Model&Pageable $page, array<array-key, mixed> $blocks, Site $site, Language $language)
 */
final class ReadPageBlocksAction
{
    use AsFake;
    use AsObject;

    /** What a visitor uses or never sees. A panel that a button opens is read like the rest. */
    private const string NOT_WORDS = 'script, noscript, style, template, input, select, textarea, progress, meter, [aria-hidden="true"], button:not([aria-controls], [aria-expanded], [role="tab"])';

    /** @param  array<array-key, mixed>  $content */
    public static function areBlocks(array $content): bool
    {
        return $content !== [] && array_all($content, static fn (mixed $block): bool => is_array($block) && is_string($block['type'] ?? null) && is_array($block['data'] ?? null));
    }

    /**
     * @param  Model&Pageable<Model>  $page
     * @param  array<array-key, mixed>  $blocks
     * @return list<string> the HTML of each block that says something; empty when a block refuses the page to a stranger
     */
    public function handle(Model&Pageable $page, array $blocks, Site $site, Language $language): array
    {
        return array_map($this->readable(...), $this->draw($page, $blocks, $site, $language));
    }

    /**
     * A block has words of its own, such as "Read more". They are in the language asked for, whoever asks.
     *
     * @param  Model&Pageable<Model>  $page
     * @param  array<array-key, mixed>  $blocks
     * @return list<string>
     */
    private function draw(Model&Pageable $page, array $blocks, Site $site, Language $language): array
    {
        $before = app()->getLocale();
        $locale = filled($language->locale) ? (string) $language->locale : (string) $language->code;

        if (! FrontendLocaleScope::isSafeLocale($locale)) {
            return DrawPageBlocksAction::run($page, $blocks, $site, $language);
        }

        app()->setLocale($locale);

        try {
            return DrawPageBlocksAction::run($page, $blocks, $site, $language);
        } finally {
            app()->setLocale($before);
        }
    }

    private function readable(string $html): string
    {
        $document = HTMLDocument::createFromString('<!DOCTYPE html><body>' . $html . '</body>', LIBXML_NOERROR);

        foreach ($document->querySelectorAll(self::NOT_WORDS) as $element) {
            $element->remove();
        }

        foreach ($document->querySelectorAll('[hidden]:not([aria-roledescription="slide"])') as $element) {
            $id = $element->getAttribute('id');

            // A closed answer, a closed tab and the next slide hold words. A message that waits for its moment, such as an
            // error, does not.
            if ($element->getAttribute('role') !== 'tabpanel' && $element->getAttribute('hidden') !== 'until-found'
                && ($id === null || ! $document->querySelector('[aria-controls="' . addcslashes($id, '"\\') . '"]') instanceof Element)) {
                $element->remove();
            }
        }

        return '<div>' . ($document->body->innerHTML ?? '') . '</div>';
    }
}
