<?php

declare(strict_types=1);

namespace Capell\ContentSections\Support;

use Capell\ContentSections\Models\Section;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Capell\LayoutBuilder\Support\LayoutReviewGuard;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * A section is stored once and every page that shows it shows a change at once, so its own screen asks the same as the
 * builder does. The one place the sections ask that rule.
 */
final class SectionReview
{
    /** Whether published pages show the section and this person may not publish them. */
    public static function isNeeded(?Authenticatable $actor, Section $section): bool
    {
        return LayoutReviewGuard::itemRequiresReview($actor, $section);
    }

    /** The same for a section that visitors do not see yet and would see now: one that is a draft or taken off the site. */
    public static function isNeededToShow(?Authenticatable $actor, Section $section): bool
    {
        return LayoutReviewGuard::placementRequiresReview($actor, $section);
    }

    /** The same for a deleted section that is put back, which keeps the dates it had. */
    public static function isNeededToRestore(?Authenticatable $actor, Section $section): bool
    {
        $restored = clone $section;
        $restored->setAttribute($restored->getDeletedAtColumn(), null);

        return self::isNeeded($actor, $restored);
    }

    /** Whether what changes now goes in a page's draft, which reaches nobody: whoever publishes that is asked. */
    public static function waitsForPublish(): bool
    {
        return resolve(EditorDraftWorld::class)->isOpen();
    }

    public static function reason(): string
    {
        return (string) __('capell-layout-builder::message.section_needs_publish_right');
    }
}
