<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Exceptions;

use Illuminate\Contracts\Database\ConcurrencyErrorDetector as DetectorContract;
use Illuminate\Database\ConcurrencyErrorDetector;
use LogicException;
use PDOException;

/**
 * The items on a page were not saved, because somebody else changed the page first or is changing it right now. The message
 * is for the person who pressed Save, whose changes are still on the screen.
 */
final class PageItemsNotSavedException extends LogicException
{
    public static function changedElsewhere(): self
    {
        return new self(__('capell-layout-builder::message.page_changed_elsewhere'));
    }

    public static function busy(PDOException $exception): self
    {
        return new self(__('capell-layout-builder::message.page_busy'), previous: $exception);
    }

    /** Whether the database gave up on a lock, or ended this transaction to let another one through. */
    public static function isAboutLocks(PDOException $exception): bool
    {
        $detector = app()->bound(DetectorContract::class) ? resolve(DetectorContract::class) : new ConcurrencyErrorDetector;

        // PostgreSQL's own code for a lock that took too long, which Laravel does not list.
        return (string) $exception->getCode() === '55P03' || $detector->causedByConcurrencyError($exception);
    }
}
