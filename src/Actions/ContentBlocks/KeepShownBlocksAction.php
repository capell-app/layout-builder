<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\ContentBlocks;

use Capell\LayoutBuilder\Data\WidgetExtensions\WidgetExtensionDefinitionData;
use Capell\LayoutBuilder\Support\ContentBlocks\PublicContentBlocks;
use Capell\LayoutBuilder\Support\WidgetExtensions\WidgetExtensionRegistry;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Keeps the blocks of a page's stored text that visitors see, for search and the API, which read the stored text and
 * not the page. Text that is not made of blocks stays as it is. Search asks for the words of now: a front end of your
 * own needs the last words of a countdown before its time, and a reader does not. Such a front end may also draw a
 * block that nothing here knows, so only search leaves that one out.
 *
 * @experimental
 *
 * @method static string|array<array-key, mixed>|null run(string|array<array-key, mixed>|null $content, bool $onlyWordsOfNow = false)
 */
final class KeepShownBlocksAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly PublicContentBlocks $blocks,
        private readonly WidgetExtensionRegistry $extensions,
    ) {}

    /**
     * @param  string|array<array-key, mixed>|null  $content
     * @return string|array<array-key, mixed>|null
     */
    public function handle(string|array|null $content, bool $onlyWordsOfNow = false): string|array|null
    {
        $blocks = is_string($content) && str_starts_with(ltrim($content), '[') ? json_decode($content, true) : $content;

        if (! is_array($blocks) || ! array_is_list($blocks)) {
            return $content;
        }

        $shown = array_values(array_filter($blocks, fn (mixed $block): bool => $this->isShown($block, $onlyWordsOfNow)));
        $shown = $onlyWordsOfNow ? array_map($this->withoutLaterWords(...), $shown) : $shown;

        if ($shown === $blocks) {
            return $content;
        }

        return is_string($content) ? json_encode($shown, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $shown;
    }

    private function isShown(mixed $block, bool $onlyWordsOfNow): bool
    {
        $type = is_array($block) && is_array($block['data'] ?? null) ? $block['type'] ?? null : null;

        return ! is_string($type)
            || $this->extensions->definition($type) instanceof WidgetExtensionDefinitionData
            || $this->blocks->canBeShown($type)
            || (! $onlyWordsOfNow && $this->blocks->isUnknown($type));
    }

    /** A countdown says its last words only when its time has come. */
    private function withoutLaterWords(mixed $block): mixed
    {
        if (! is_array($block) || ($block['type'] ?? null) !== 'capell-app.countdown' || ! is_array($block['data'] ?? null)) {
            return $block;
        }

        $target = $block['data']['targetUtc'] ?? null;

        try {
            $isOver = is_string($target) && now()->gte(now()->parse($target, 'UTC'));
        } catch (Throwable) {
            $isOver = false;
        }

        if (! $isOver) {
            unset($block['data']['expiredLabel']);
        }

        return $block;
    }
}
