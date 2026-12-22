<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\Themes;

use Capell\Admin\Actions\Themes\CreateAvailableThemeAction;
use Capell\Admin\Actions\Themes\ResolveThemeDefinitionsAction;
use Capell\Admin\Actions\Themes\SetActiveThemeForSitesAction;
use Capell\Admin\Data\Themes\SetActiveThemeForSitesData;
use Capell\Admin\Enums\Themes\ThemeActivationScope;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Switches one site to another installed theme from the visual editor.
 *
 * Authorisation, the disabled-theme refusal, the site save and its cache flushes all stay in
 * SetActiveThemeForSitesAction. This adds what the editor needs on top: the theme row is created when the theme is
 * installed but not yet in the database, and the site's layouts pinned to the old theme are released so they follow
 * the site. Layouts pinned to any other theme stay as they are. Nothing else is touched, so switching back restores
 * the old look.
 *
 * @method static Theme run(Site $site, string $themeKey)
 */
final class SwitchSiteThemeFromEditorAction
{
    use AsFake;
    use AsObject;

    public const string KEPT_PIN_META_KEY = 'theme_pin_kept';

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(Site $site, string $themeKey): Theme
    {
        return DB::transaction(function () use ($site, $themeKey): Theme {
            // The shared action skips a site the actor cannot see; refuse it here instead of reporting a switch that did not happen.
            throw_unless(
                SiteAccess::current()->query(Site::class)->whereKey($site->getKey())->exists(),
                AuthorizationException::class,
            );

            // A theme row whose package was removed cannot render, so the registry decides first.
            throw_unless(
                array_key_exists($themeKey, ResolveThemeDefinitionsAction::run()),
                ValidationException::withMessages(['theme' => __('capell-admin::theme-library.validation.available_theme_missing')]),
            );

            $theme = Theme::query()->where('key', $themeKey)->first()
                ?? CreateAvailableThemeAction::run($themeKey);

            $previousThemeId = Site::query()->whereKey($site->getKey())->value('theme_id');

            SetActiveThemeForSitesAction::run(new SetActiveThemeForSitesData(
                themeId: $theme->id,
                scope: ThemeActivationScope::SelectedSites,
                siteIds: [$site->id],
            ));

            if (is_int($previousThemeId) && $previousThemeId !== $theme->getKey()) {
                $this->keepPinsToTheme($site, $theme);
                $this->releasePinsToTheme($site, $previousThemeId);
            }

            $site->refresh();

            return $theme;
        });
    }

    /**
     * A layout already pinned to the theme being switched to was pinned on purpose. It is marked so that switching away
     * from that theme later leaves it pinned, and switching back restores the old look.
     */
    private function keepPinsToTheme(Site $site, Theme $theme): void
    {
        Layout::query()
            ->where('site_id', $site->getKey())
            ->where('theme_id', $theme->getKey())
            ->get()
            ->each(function (Layout $layout): void {
                $meta = $layout->meta ?? [];
                if (($meta[self::KEPT_PIN_META_KEY] ?? false) !== true) {
                    $layout->forceFill(['meta' => [...$meta, self::KEPT_PIN_META_KEY => true]])->save();
                }
            });
    }

    private function releasePinsToTheme(Site $site, int $themeId): void
    {
        // Saved one by one so the layout observers and the snapshot rebuild run; a bulk update would skip them.
        Layout::query()
            ->where('site_id', $site->getKey())
            ->where('theme_id', $themeId)
            ->get()
            ->reject(fn (Layout $layout): bool => ($layout->meta[self::KEPT_PIN_META_KEY] ?? false) === true)
            ->each(fn (Layout $layout): bool => $layout->forceFill(['theme_id' => null])->save());
    }
}
