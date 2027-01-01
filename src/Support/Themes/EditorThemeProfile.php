<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Themes;

use Capell\Admin\Actions\PersistMissingSettingsDefaultsAction;
use Capell\Admin\Actions\Themes\ResolveChosenThemeLookAction;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\ThemeStudio\Actions\ResolveThemeRuntimeAction;
use Capell\Core\ThemeStudio\Assets\ThemeTokenRenderer;
use Capell\Core\ThemeStudio\Assets\ThemeTokenValidator;
use Capell\Core\ThemeStudio\Data\BrandProfileData;
use Capell\Core\ThemeStudio\Settings\ThemeStudioSettings;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Capell\LayoutBuilder\Contracts\ThemePreviewCssContributor;
use Illuminate\Support\Arr;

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
    ) {}

    public function current(?Theme $theme, ?Site $site): BrandProfileData
    {
        $settings = resolve(ThemeStudioSettings::class);
        $overrides = $settings->themeOverrides;

        if ($theme instanceof Theme) {
            $overrides[$theme->key] = $this->savedFor($settings, $theme);
        }

        return $this->resolve($settings, $overrides, $theme, $site);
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
     * What the theme says about its colours, by the key of the colour: a sentence on what it colours, or false when no
     * part of the theme uses it. A theme that says nothing keeps the plain field.
     */
    public function useOf(string $colour, ?Theme $theme): string|false|null
    {
        $uses = $this->usesTheme($theme) ? ($this->themes->definition($theme->key)->frontend['colourUses'] ?? null) : null;
        $use = is_array($uses) ? ($uses[$colour] ?? null) : null;

        return is_string($use) ? (string) __($use) : ($use === false ? false : null);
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
     * The CSS the theme itself writes from these values. It belongs after everything in the page's head, as the theme's own does.
     */
    public function ownThemeCss(BrandProfileData $profile, ?Theme $theme, ?Site $site): string
    {
        if (! $this->usesTheme($theme)) {
            return '';
        }

        $values = array_filter($this->storedFor($profile, $theme, $site), is_string(...));
        $css = '';

        /** @var ThemePreviewCssContributor $contributor */
        foreach (app()->tagged(ThemePreviewCssContributor::TAG) as $contributor) {
            $css .= $contributor->themePreviewCss($theme, $site, $values);
        }

        return $css;
    }

    /**
     * The colours that are hard to read on the background.
     *
     * @return list<string>
     */
    public function unreadable(BrandProfileData $profile): array
    {
        $colours = $this->values($profile);

        return array_values(array_filter(
            array_diff(self::COLOURS, ['surfaceColor']),
            static fn (string $key): bool => new ThemeTokenValidator()->contrastIssues($colours[$key], $profile->surfaceColor) !== [],
        ));
    }

    /**
     * The same grey, only as much stronger as it takes to be read on the background. Null when no strength is enough.
     */
    public function readableGrey(BrandProfileData $profile): ?string
    {
        $validator = new ThemeTokenValidator;
        $grey = ltrim($profile->neutralColor, '#');
        $grey = strlen($grey) === 3 ? (string) preg_replace('/(.)/', '$1$1', $grey) : $grey;

        $end = $validator->contrastIssues('#000000', $profile->surfaceColor) === [] ? 0 : 255;

        for ($step = 1; $step <= 20; $step++) {
            $candidate = '#' . implode('', array_map(
                static fn (string $part): string => sprintf('%02x', (int) round(hexdec($part) + ($end - hexdec($part)) * $step / 20)),
                str_split($grey, 2),
            ));

            if ($validator->contrastIssues($candidate, $profile->surfaceColor) === []) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Saves the values for the page's theme, keeping only those that differ from its preset so the rest still follow
     * it. A layout opened without a page has no theme to save for, so its values become the shared defaults.
     */
    public function save(BrandProfileData $profile, ?Theme $theme, ?Site $site): void
    {
        PersistMissingSettingsDefaultsAction::run(ThemeStudioSettings::class);

        $settings = resolve(ThemeStudioSettings::class);

        if (! $this->usesTheme($theme)) {
            $values = array_diff_key($this->values($profile), $this->decidedElsewhere($theme, $site));
            /** @var array<string, string> $brandProfile */
            $brandProfile = BrandProfileData::from($settings->brandProfile)->merge($values)->toArray();
            $settings->brandProfile = $brandProfile;
            $settings->save();

            return;
        }

        $settings->themeOverrides = array_filter([...$settings->themeOverrides, $theme->key => $this->storedFor($profile, $theme, $site)]);
        $settings->save();
        $this->clearRecordColours($theme);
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
     * What a save of these values stores for the theme: only what differs from its preset, so the rest still follows it.
     *
     * @return array<string, mixed>
     */
    private function storedFor(BrandProfileData $profile, Theme $theme, ?Site $site): array
    {
        $settings = resolve(ThemeStudioSettings::class);
        $values = array_diff_key($this->values($profile), $this->decidedElsewhere($theme, $site));
        $saved = $this->savedFor($settings, $theme);
        $kept = array_diff_key($saved, $values);
        $inherited = $this->values($this->resolve($settings, [...$settings->themeOverrides, $theme->key => $kept], $theme, $site));
        // Foundation's own settings stand between its preset and a chosen colour. One that nobody touched stays stored,
        // also when the preset has the same, or the page would turn to the colour in those settings.
        $untouched = $this->showsRecordColours($theme)
            ? array_intersect_assoc(array_intersect_key($values, array_flip(self::COLOURS)), array_filter($saved, is_string(...)))
            : [];

        return [...$kept, ...array_diff_assoc($values, $inherited), ...$untouched];
    }

    /**
     * What is stored for the theme. The colours that a Foundation site has on its theme record count as well, below
     * those saved here.
     *
     * @return array<string, mixed>
     */
    private function savedFor(ThemeStudioSettings $settings, Theme $theme): array
    {
        $overrides = $settings->themeOverrides;

        return [
            ...($this->showsRecordColours($theme)
                ? array_intersect_key(ResolveChosenThemeLookAction::run($theme), array_flip(self::COLOURS))
                : []),
            ...(is_array($overrides[$theme->key] ?? null) ? $overrides[$theme->key] : []),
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
     * Whether visitors see colours that the form in Themes once kept on the theme record. Only Foundation shows them.
     */
    private function showsRecordColours(Theme $theme): bool
    {
        return $this->themes->has($theme->key) && ResolveChosenThemeLookAction::siteReadsTheRecord($theme);
    }

    /**
     * The colours just saved hold every one the record had, also those that a site's branding covers, so the record's
     * own are of no more use. Left there, one would come back as soon as somebody returns that colour to the preset.
     */
    private function clearRecordColours(Theme $theme): void
    {
        if (! $this->showsRecordColours($theme)) {
            return;
        }

        $meta = $theme->meta ?? [];

        foreach (ResolveChosenThemeLookAction::COLOURS as $key => $part) {
            Arr::forget($meta, 'editor.' . $part . '.' . $key);
        }

        if ($meta !== ($theme->meta ?? [])) {
            $theme->meta = $meta;
            $theme->save();
        }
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
