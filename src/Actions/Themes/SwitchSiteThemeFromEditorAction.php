<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\Themes;

use Capell\Admin\Actions\Themes\CreateAvailableThemeAction;
use Capell\Admin\Actions\Themes\ResolveThemeDefinitionsAction;
use Capell\Admin\Actions\Themes\SetActiveThemeForSitesAction;
use Capell\Admin\Data\Themes\SetActiveThemeForSitesData;
use Capell\Admin\Enums\Themes\ThemeActivationScope;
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
 * installed but not yet in the database. The layouts of a demo follow their site whichever way it changes theme. A
 * theme that somebody chose for a layout stays, as the editor says before the change, so switching back restores the
 * old look.
 *
 * @method static Theme run(Site $site, string $themeKey)
 */
final class SwitchSiteThemeFromEditorAction
{
    use AsFake;
    use AsObject;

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

            SetActiveThemeForSitesAction::run(new SetActiveThemeForSitesData(
                themeId: $theme->id,
                scope: ThemeActivationScope::SelectedSites,
                siteIds: [$site->id],
            ));

            $site->refresh();

            return $theme;
        });
    }
}
