<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Exceptions;

use RuntimeException;

/** Something has to be asked before a save reaches visitors. Whatever was written for it is undone, and nothing is lost. */
final class PageSaveAskedException extends RuntimeException
{
    /** @param  list<string>  $sentences */
    public function __construct(public readonly array $sentences)
    {
        parent::__construct(implode(' ', $sentences));
    }
}
