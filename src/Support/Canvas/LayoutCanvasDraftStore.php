<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Canvas;

use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The unsaved layout an editor is looking at, and what they have typed in the panel, held for the canvas iframe, which
 * loads it with a GET.
 *
 * @phpstan-import-type PanelValues from UnsavedPanelValues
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
     * @param  bool  $inPageDraft  whether what this editor saved is in the page's draft, and not on the page
     */
    public function put(string $token, int|string $userId, int $pageId, int $layoutId, array $containers, array $assets, bool $inPageDraft = false): void
    {
        $this->keep($this->key($token), [
            'user_id' => (string) $userId,
            'page_id' => $pageId,
            'layout_id' => $layoutId,
            'containers' => $containers,
            'assets' => $assets,
            'in_page_draft' => $inPageDraft,
        ]);
    }

    /**
     * What is typed in the panel, held beside the layout so that a new drawing of the editor does not lose it. `good`
     * is each form's last state that could be drawn.
     *
     * @param  PanelValues  $values
     * @param  array<string, array<array-key, mixed>>  $good
     */
    public function putTyped(string $token, array $values, array $good): void
    {
        if ($values === [] && $good === []) {
            $this->forgetTyped($token);

            return;
        }

        $this->keep($this->typedKey($token), ['values' => $values, 'good' => $good]);
    }

    /** @return array{values: PanelValues, good: array<string, array<array-key, mixed>>} */
    public function typed(string $token): array
    {
        $typed = $token === '' ? null : Cache::get($this->typedKey($token));

        /** @var PanelValues $values */
        $values = is_array($typed) && is_array($typed['values'] ?? null) ? $typed['values'] : [];
        /** @var array<string, array<array-key, mixed>> $good */
        $good = is_array($typed) && is_array($typed['good'] ?? null) ? $typed['good'] : [];

        return ['values' => $values, 'good' => $good];
    }

    public function forgetTyped(string $token): void
    {
        if ($token !== '') {
            resolve(EditorDraftWorld::class)->lasting(fn (): bool => Cache::forget($this->typedKey($token)));
        }
    }

    /**
     * @return array{user_id: string, page_id: int, layout_id: int, containers: array<string, mixed>, assets: array<string, mixed>, in_page_draft: bool}|null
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
            'in_page_draft' => ($draft['in_page_draft'] ?? false) === true,
        ];
    }

    /** @param  array<string, mixed>  $value */
    private function keep(string $key, array $value): void
    {
        resolve(EditorDraftWorld::class)->lasting(static fn (): bool => Cache::put($key, $value, self::TTL_SECONDS));
    }

    private function typedKey(string $token): string
    {
        return $this->key($token) . ':typed';
    }

    private function key(string $token): string
    {
        return 'capell-layout-builder:canvas-draft:' . hash('sha256', $token);
    }
}
