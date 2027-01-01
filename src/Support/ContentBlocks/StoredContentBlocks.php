<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\ContentBlocks;

/**
 * The blocks a page holds, whatever way it is edited now. "Edit as HTML" changes the way at once and leaves the blocks
 * stored until somebody saves, and the model gives them as the stored text then.
 */
final class StoredContentBlocks
{
    /** @return array<array-key, mixed>|null null where the content holds text */
    public static function in(mixed $content): ?array
    {
        if (is_array($content)) {
            return $content;
        }

        if (! is_string($content) || preg_match('/^\s*\[\s*[{\]]/', $content) !== 1) {
            return null;
        }

        $blocks = json_decode($content, true);

        return is_array($blocks) && array_all($blocks, static fn (mixed $block): bool => is_array($block) && is_string($block['type'] ?? null)) ? $blocks : null;
    }
}
