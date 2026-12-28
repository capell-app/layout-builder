<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\Core\Exceptions\UrlMissingSiteDomainException;
use Capell\Core\Models\PageUrl;

/** The full address of a page that a widget links to. A site without a domain has none, and the widget is drawn without the link. */
final class FullPageAddress
{
    public static function of(mixed $pageUrl): ?string
    {
        try {
            $address = $pageUrl instanceof PageUrl ? $pageUrl->fullUrl() : data_get($pageUrl, 'full_url');
        } catch (UrlMissingSiteDomainException) {
            return null;
        }

        return is_string($address) && $address !== '' ? $address : null;
    }
}
