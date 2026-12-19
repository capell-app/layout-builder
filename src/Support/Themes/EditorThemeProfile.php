<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Themes;

use Capell\Admin\Actions\PersistMissingSettingsDefaultsAction;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\ThemeStudio\Actions\ResolveThemeRuntimeAction;
use Capell\Core\ThemeStudio\Assets\ThemeTokenRenderer;
use Capell\Core\ThemeStudio\Assets\ThemeTokenStore;
use Capell\Core\ThemeStudio\Data\BrandProfileData;
use Capell\Core\ThemeStudio\Settings\ThemeStudioSettings;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;

/**
 * The theme values the visual editor's rail edits, as the public page resolves them: the shared defaults, then the
 * theme's preset, then the values saved for that theme, then the theme record's own tokens and the site's branding.
 * Saving to the shared defaults alone would change nothing, because every first-party preset sets its own colours.
 */
final readonly class EditorThemeProfile
{
    public const array COLOURS = ['primaryColor', 'accentColor', 'neutralColor', 'surfaceColor', 'foregroundColor'];

    public const array KEYS = [...self::COLOURS, 'radius', 'headingScale', 'cardDensity', 'overlayTreatment'];

    public const string COLOUR_PATTERN = '/\A#(?:[a-fA-F0-9]{3}|[a-fA-F0-9]{6})\z/';

    public function __construct(
        private ThemeRegistry $themes,
        private ThemeTokenStore $tokens,
    ) {}

    public function current(?Theme $theme, ?Site $site): BrandProfileData
    {
        $settings = resolve(ThemeStudioSettings::class);

        return $this->resolve($settings, $settings->themeOverrides, $theme, $site);
    }

    /**
     * Values set somewhere that outranks the rail, so changing them here would do nothing.
     *
     * @return array<string, 'site'|'theme'>
     */
    public function decidedElsewhere(?Theme $theme, ?Site $site): array
    {
        if (! $this->usesTheme($theme)) {
            return [];
        }

        return [
            ...array_fill_keys(array_intersect(self::KEYS, array_keys($this->themeRecordTokens($theme))), 'theme'),
            ...array_fill_keys(array_keys($site?->brandingForTheme($theme)->themeTokens() ?? []), 'site'),
        ];
    }

    /**
     * The current values with unsaved ones laid over them. A value that is not a whole colour yet is left out.
     *
     * @param  array<array-key, mixed>  $values
     */
    public function withUnsaved(array $values, ?Theme $theme, ?Site $site): BrandProfileData
    {
        $values = array_filter(
            array_diff_key(array_intersect_key($values, array_flip(self::KEYS)), $this->decidedElsewhere($theme, $site)),
            static fn (mixed $value, string $key): bool => ! in_array($key, self::COLOURS, true)
                || (is_string($value) && preg_match(self::COLOUR_PATTERN, $value) === 1),
            ARRAY_FILTER_USE_BOTH,
        );

        return $this->current($theme, $site)->merge($values);
    }

    public function css(BrandProfileData $profile): string
    {
        return (new ThemeTokenRenderer)->css($profile);
    }

    /**
     * @return array<int, string>
     */
    public function issues(BrandProfileData $profile): array
    {
        return $this->tokens->issues($profile);
    }

    /**
     * Saves the values for the page's theme, keeping only those that differ from its preset so the rest still follow
     * it. A layout opened without a page has no theme to save for, so its values become the shared defaults.
     */
    public function save(BrandProfileData $profile, ?Theme $theme, ?Site $site): void
    {
        PersistMissingSettingsDefaultsAction::run(ThemeStudioSettings::class);

        $settings = resolve(ThemeStudioSettings::class);
        $values = array_diff_key($this->values($profile), $this->decidedElsewhere($theme, $site));

        if (! $this->usesTheme($theme)) {
            /** @var array<string, string> $brandProfile */
            $brandProfile = BrandProfileData::from($settings->brandProfile)->merge($values)->toArray();
            $settings->brandProfile = $brandProfile;
            $settings->save();

            return;
        }

        $overrides = $settings->themeOverrides;
        $saved = is_array($overrides[$theme->key] ?? null) ? $overrides[$theme->key] : [];
        $kept = array_diff_key($saved, $values);
        $inherited = $this->values($this->resolve($settings, [...$overrides, $theme->key => $kept], $theme, $site));

        $settings->themeOverrides = array_filter([...$overrides, $theme->key => [...$kept, ...array_diff_assoc($values, $inherited)]]);
        $settings->save();
    }

    /**
     * @return array<string, string>
     */
    public function values(BrandProfileData $profile): array
    {
        return [
            'primaryColor' => $profile->primaryColor,
            'accentColor' => $profile->accentColor,
            'neutralColor' => $profile->neutralColor,
            'surfaceColor' => $profile->surfaceColor,
            'foregroundColor' => $profile->foregroundColor,
            'radius' => $profile->radius,
            'headingScale' => $profile->headingScale,
            'cardDensity' => $profile->cardDensity,
            'overlayTreatment' => $profile->overlayTreatment,
        ];
    }

    /**
     * Resolves in the order Frontend's head hook does.
     *
     * @param  array<array-key, mixed>  $overrides
     */
    private function resolve(ThemeStudioSettings $settings, array $overrides, ?Theme $theme, ?Site $site): BrandProfileData
    {
        if (! $this->usesTheme($theme)) {
            return $settings->brandProfile();
        }

        $preset = data_get($theme->meta, 'editor.preset.active');
        $saved = is_array($overrides[$theme->key] ?? null) ? $overrides[$theme->key] : [];
        $overrides[$theme->key] = [
            ...$saved,
            ...$this->themeRecordTokens($theme),
            ...($site?->brandingForTheme($theme)->themeTokens() ?? []),
        ];

        /** @var array<string, array<string, mixed>> $overrides */
        return ResolveThemeRuntimeAction::run(
            activeTheme: $theme->key,
            activePreset: is_string($preset) && $preset !== '' ? $preset : $settings->activePreset(),
            brand: $settings->brandProfile(),
            themeOverrides: $overrides,
        )->brand;
    }

    /**
     * @phpstan-assert-if-true Theme $theme
     */
    private function usesTheme(?Theme $theme): bool
    {
        return $theme instanceof Theme && $this->themes->has($theme->key);
    }

    /**
     * @return array<string, string>
     */
    private function themeRecordTokens(Theme $theme): array
    {
        $tokens = data_get($theme->meta, 'editor.tokens', []);

        return is_array($tokens)
            ? array_filter($tokens, static fn (mixed $value, mixed $key): bool => is_string($key) && is_string($value), ARRAY_FILTER_USE_BOTH)
            : [];
    }
}
