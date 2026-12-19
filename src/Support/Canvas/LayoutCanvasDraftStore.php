<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Canvas;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The unsaved layout an editor is looking at, held for the canvas iframe, which loads it with a GET.
 */
final class LayoutCanvasDraftStore
{
    private const int TTL_SECONDS = 7200;

    public function newToken(): string
    {
        return Str::random(48);
    }

    /**
     * @param  array<array-key, mixed>  $containers
     * @param  array<array-key, mixed>  $assets
     */
    public function put(string $token, int|string $userId, int $pageId, int $layoutId, array $containers, array $assets): void
    {
        Cache::put($this->key($token), [
            'user_id' => (string) $userId,
            'page_id' => $pageId,
            'layout_id' => $layoutId,
            'containers' => $containers,
            'assets' => $assets,
        ], self::TTL_SECONDS);
    }

    /**
     * @return array{user_id: string, page_id: int, layout_id: int, containers: array<string, mixed>, assets: array<string, mixed>}|null
     */
    public function get(string $token): ?array
    {
        $draft = Cache::get($this->key($token));

        if (! is_array($draft) || ! is_string($draft['user_id'] ?? null) || ! is_int($draft['page_id'] ?? null) || ! is_int($draft['layout_id'] ?? null)) {
            return null;
        }

        /** @var array<string, mixed> $containers */
        $containers = is_array($draft['containers'] ?? null) ? $draft['containers'] : [];
        /** @var array<string, mixed> $assets */
        $assets = is_array($draft['assets'] ?? null) ? $draft['assets'] : [];

        return [
            'user_id' => $draft['user_id'],
            'page_id' => $draft['page_id'],
            'layout_id' => $draft['layout_id'],
            'containers' => $containers,
            'assets' => $assets,
        ];
    }

    private function key(string $token): string
    {
        return 'capell-layout-builder:canvas-draft:' . hash('sha256', $token);
    }
}
