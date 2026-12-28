<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions;

use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\LayoutBuilder\Models\LayoutPreset;
use Capell\LayoutBuilder\Support\LayoutContainerVisibility;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static LayoutPreset run(Layout $layout, Site $site, string $name, ?string $key = null, string $category = 'general', ?string $themeKey = null, array<array-key, mixed>|null $containers = null, bool $includeStarterContent = false, bool $replaceExisting = false) */
final class SaveLayoutPresetAction
{
    use AsFake;
    use AsObject;

    /** @var list<string> */
    private const array UNSAFE_PRESET_KEYS = [
        'admin_schema',
        'admin_url',
        'adminSchema',
        'authoring',
        'data_model_id',
        'data_model_type',
        'diagnostics',
        'edit_url',
        'editUrl',
        'editor_selectors',
        'editorSelectors',
        'editor_url',
        'editorUrl',
        'field_path',
        'fieldPath',
        'model_id',
        'modelId',
        'package',
        'package_name',
        'permissions',
        'preview_view',
        'public_view',
        'schema',
        'signed_url',
        'signed_admin_url',
        'signed_editor_url',
        'signedAdminUrl',
        'signedEditorUrl',
        'signedUrl',
    ];

    /**
     * @param  array<array-key, mixed>|null  $containers
     */
    public function handle(
        Layout $layout,
        Site $site,
        string $name,
        ?string $key = null,
        string $category = 'general',
        ?string $themeKey = null,
        ?array $containers = null,
        bool $includeStarterContent = false,
        bool $replaceExisting = false,
    ): LayoutPreset {
        throw_if($layout->site_id !== null && $layout->site_id !== (int) $site->getKey(), LogicException::class, 'Layout presets can only be saved for the layout site.');

        $presetKey = $key !== null && trim($key) !== '' ? Str::slug($key) : Str::slug($name);

        throw_if($presetKey === '', InvalidArgumentException::class, 'Layout preset key must not be empty.');

        return DB::transaction(function () use ($site, $presetKey, $themeKey, $name, $category, $layout, $containers, $includeStarterContent, $replaceExisting): LayoutPreset {
            $identity = [
                'site_id' => $site->getKey(),
                'key' => $presetKey,
            ];

            $values = [
                'theme_key' => $themeKey,
                'name' => $name,
                'category' => $category,
                'scope' => $includeStarterContent ? 'starter_content' : 'layout_only',
                'snapshot' => [
                    'containers' => $this->snapshotContainers($layout, $includeStarterContent, $containers),
                    'includeStarterContent' => $includeStarterContent,
                ],
            ];

            $existingPreset = LayoutPreset::query()
                ->where($identity)
                ->lockForUpdate()
                ->first();

            if ($existingPreset instanceof LayoutPreset) {
                throw_unless($replaceExisting, LogicException::class, 'A layout preset with this key already exists for the site.');

                $existingPreset->fill($values);
                $existingPreset->save();

                return $existingPreset->refresh();
            }

            try {
                // Its own savepoint: PostgreSQL refuses every later query of a transaction in which one failed.
                return DB::transaction(static fn (): LayoutPreset => LayoutPreset::query()->create([...$identity, ...$values]));
            } catch (QueryException $queryException) {
                $conflictingPreset = LayoutPreset::query()
                    ->where($identity)
                    ->lockForUpdate()
                    ->first();

                throw_unless($conflictingPreset instanceof LayoutPreset, $queryException);

                if (! $replaceExisting) {
                    throw new LogicException('A layout preset with this key already exists for the site.', 0, $queryException);
                }

                $conflictingPreset->fill($values);
                $conflictingPreset->save();

                return $conflictingPreset->refresh();
            }
        });
    }

    /**
     * @param  array<array-key, mixed>  $containers
     * @return array<array-key, mixed>
     */
    public function sanitizePresetContainers(array $containers): array
    {
        $sanitized = $this->scrubUnsafePresetData($containers);

        return is_array($sanitized)
            ? array_map(fn (mixed $container): mixed => is_array($container) ? $this->withoutVisibility($container) : $container, $sanitized)
            : [];
    }

    /**
     * @param  array<string, mixed>  $container
     * @return array<string, mixed>
     */
    public function sanitizeLinkedPresetContainer(array $container): array
    {
        $container = StripLayoutPresetLinkAction::run($container);
        $sanitized = $this->scrubUnsafePresetData($container);

        return is_array($sanitized) ? $this->withoutVisibility($sanitized) : [];
    }

    /**
     * Hiding belongs to the layout it was set in. A preset carries no hidden
     * flag, so inserting or syncing one never hides a container elsewhere.
     *
     * @param  array<array-key, mixed>  $container
     * @return array<array-key, mixed>
     */
    private function withoutVisibility(array $container): array
    {
        if (is_array($container['meta'] ?? null)) {
            unset($container['meta'][LayoutContainerVisibility::META_KEY]);
        }

        return $container;
    }

    /**
     * @param  array<array-key, mixed>|null  $containers
     * @return array<array-key, mixed>
     */
    private function snapshotContainers(Layout $layout, bool $includeStarterContent, ?array $containers = null): array
    {
        $containers ??= is_array($layout->containers) ? $layout->containers : [];

        return collect($containers)
            ->map(function (mixed $container) use ($includeStarterContent): array {
                $container = is_array($container) ? $container : [];
                $widgets = is_array($container['widgets'] ?? null) ? $container['widgets'] : [];

                $scrubbed = $this->scrubUnsafePresetData($container);
                $container = is_array($scrubbed) ? $this->withoutVisibility($scrubbed) : [];
                $container['widgets'] = array_map(
                    fn (array $widget): array => $this->snapshotWidget($widget, $includeStarterContent),
                    LayoutWidgetData::normalizeMany($widgets),
                );

                return $container;
            })
            ->all();
    }

    /**
     * @param  array<array-key, mixed>  $widget
     * @return array<array-key, mixed>
     */
    private function snapshotWidget(array $widget, bool $includeStarterContent): array
    {
        $snapshot = array_intersect_key($widget, array_flip(['widget_key', 'occurrence']));
        $snapshot['occurrence'] = LayoutWidgetData::occurrence($widget);

        $meta = is_array($widget['meta'] ?? null) ? $widget['meta'] : [];
        $snapshot['meta'] = $this->safeWidgetMeta($meta, $includeStarterContent);

        if (! $includeStarterContent) {
            return $snapshot;
        }

        foreach (['content', 'items', 'cta', 'media', 'image', 'images'] as $key) {
            if (array_key_exists($key, $widget)) {
                $snapshot[$key] = $this->scrubUnsafePresetData($widget[$key]);
            }
        }

        return $snapshot;
    }

    /**
     * @param  array<array-key, mixed>  $meta
     * @return array<array-key, mixed>
     */
    private function safeWidgetMeta(array $meta, bool $includeStarterContent): array
    {
        $safeMeta = array_intersect_key($meta, array_flip(['widget_key', 'widget_variant']));

        // A preset without this would show a hidden widget to visitors wherever it is inserted or synced.
        if (LayoutContainerVisibility::isHidden(['meta' => $meta])) {
            $safeMeta[LayoutContainerVisibility::META_KEY] = true;
        }

        $settings = is_array($meta['widget_settings'] ?? null) ? $meta['widget_settings'] : [];
        $safeSettings = array_intersect_key($settings, array_flip([
            'spacing',
            'background',
            'media_position',
            'cards_per_row',
            'show_cta',
            'heading_width',
            'anchor_id',
        ]));

        if ($safeSettings !== []) {
            $safeMeta['widget_settings'] = $safeSettings;
        }

        if ($includeStarterContent && is_array($meta['content'] ?? null)) {
            $safeMeta['content'] = $this->scrubUnsafePresetData($meta['content']);
        }

        return $this->scrubUnsafePresetData($safeMeta);
    }

    private function scrubUnsafePresetData(mixed $value): mixed
    {
        if (is_string($value) && $this->containsUnsafePresetToken($value)) {
            return '';
        }

        if (! is_array($value)) {
            return $value;
        }

        $value = array_filter(
            $value,
            fn (mixed $item, mixed $key): bool => ! is_string($key) || ! $this->isUnsafePresetKey($key),
            ARRAY_FILTER_USE_BOTH,
        );

        return array_map($this->scrubUnsafePresetData(...), $value);
    }

    private function isUnsafePresetKey(string $key): bool
    {
        $normalizedKey = Str::of($key)
            ->snake()
            ->replace('-', '_')
            ->lower()
            ->value();

        return in_array($normalizedKey, self::UNSAFE_PRESET_KEYS, true)
            || str_contains($normalizedKey, 'authoring')
            || str_contains($normalizedKey, 'editor')
            || str_contains($normalizedKey, 'field_path')
            || str_contains($normalizedKey, 'model_id')
            || str_contains($normalizedKey, 'permission')
            || str_contains($normalizedKey, 'signed')
            || str_starts_with($normalizedKey, 'admin_')
            || str_starts_with($normalizedKey, 'data_model_');
    }

    private function containsUnsafePresetToken(string $value): bool
    {
        $normalizedValue = Str::of($value)
            ->lower()
            ->replace(['-', ' '], '_')
            ->value();

        $urlLike = str_starts_with($normalizedValue, 'http://')
            || str_starts_with($normalizedValue, 'https://')
            || str_starts_with($normalizedValue, '/')
            || str_contains($normalizedValue, '?')
            || str_contains($normalizedValue, '=');

        if (! $urlLike) {
            return false;
        }

        return str_contains($normalizedValue, 'signed')
            || str_contains($normalizedValue, 'editor')
            || str_contains($normalizedValue, '/admin')
            || str_contains($normalizedValue, 'admin/')
            || str_contains($normalizedValue, 'signature=');
    }
}
