<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\Core\Models\Language;
use Capell\Frontend\Support\Locale\FrontendLocaleScope;
use Closure;

/**
 * A part of a page that is fetched by itself, such as what a Content reveal button opens, comes from an address where
 * nothing sets the language. Its own words, such as "Read more", are drawn in the language of the page it belongs to.
 */
final class PageLanguage
{
    /**
     * @template TDrawn
     *
     * @param  Closure(): TDrawn  $draw
     * @return TDrawn
     */
    public static function draw(?Language $language, Closure $draw): mixed
    {
        $locale = $language instanceof Language
            ? (filled($language->locale) ? (string) $language->locale : (string) $language->code)
            : '';

        if (! FrontendLocaleScope::isSafeLocale($locale)) {
            return $draw();
        }

        // Put back by hand: the scope of the request would go back to the installation's in the middle of a page.
        $before = app()->getLocale();
        app()->setLocale($locale);

        try {
            return $draw();
        } finally {
            app()->setLocale($before);
        }
    }
}
