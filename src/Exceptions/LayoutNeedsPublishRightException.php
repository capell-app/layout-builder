<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;

/**
 * Published pages show the layout, widget or section, and the person may not publish them. The message is for that person.
 */
final class LayoutNeedsPublishRightException extends AuthorizationException
{
    /** @param  bool  $takesReview  whether the page form can send changes to this page for review */
    public static function forPage(bool $takesReview): self
    {
        return new self((string) ($takesReview ? __('capell-layout-builder::message.changes_need_review') : __('capell-layout-builder::message.changes_need_publish_right')));
    }

    public static function forLayout(): self
    {
        return new self((string) __('capell-layout-builder::message.layout_needs_publish_right'));
    }

    public static function forWidget(): self
    {
        return new self((string) __('capell-layout-builder::message.widget_needs_publish_right'));
    }

    public static function forSection(): self
    {
        return new self((string) __('capell-layout-builder::message.section_needs_publish_right'));
    }
}
