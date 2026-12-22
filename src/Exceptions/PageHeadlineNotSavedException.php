<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Exceptions;

use RuntimeException;

/**
 * The page's headline could not be saved with the widget, and nothing was written. The message is for the editor.
 */
final class PageHeadlineNotSavedException extends RuntimeException
{
    /**
     * The translated reason, written for the editor: PageHeadline throws this only with a translation key's text.
     */
    public function editorMessage(): string
    {
        return $this->getMessage();
    }
}
