<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use BackedEnum;
use Capell\Admin\Enums\ThemeStudioCardDensityEnum;
use Capell\Admin\Enums\ThemeStudioHeadingScaleEnum;
use Capell\Admin\Enums\ThemeStudioOverlayTreatmentEnum;
use Capell\Admin\Enums\ThemeStudioRadiusEnum;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\ThemeStudio\Data\BrandProfileData;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Capell\LayoutBuilder\Support\Themes\EditorThemeProfile;
use Filament\Actions\Action;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Size;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * The site's colours and presentation defaults, edited in a rail beside the canvas, which shows them before they are
 * saved. They apply to every page, so only someone who may open Settings gets the rail, and it is read-only with the
 * rest of the editor while someone else holds the page.
 */
trait EditsThemeInEditor
{
    /** @var array<array-key, mixed>|null */
    public ?array $themeData = null;

    #[Locked]
    public bool $themeRailOpen = false;

    /** The canvas was rendered before the last save, so it still needs the saved values sent to it. */
    #[Locked]
    public bool $themeSavedHere = false;

    /** The theme and its values as the rail was filled. It holds all of them, so a save over newer ones would undo those. */
    #[Locked]
    public ?string $themeOpenedOn = null;

    public function themeSettingsAction(): Action
    {
        return Action::make('themeSettings')
            ->label(__('capell-layout-builder::button.theme'))
            ->icon('heroicon-o-swatch')
            ->color('gray')
            ->size(Size::Small)
            ->button()
            ->visible(fn (): bool => SettingsPage::canAccess())
            ->disabled(fn (): bool => $this->pageIsHeldBySomeoneElse)
            ->tooltip(fn (): string => $this->pageIsHeldBySomeoneElse
                ? (string) __('capell-layout-builder::button.tip_theme_locked')
                : (string) __('capell-layout-builder::button.tip_theme'))
            ->extraAttributes(fn (): array => [
                'aria-expanded' => $this->themeRailOpen ? 'true' : 'false',
                'data-layout-builder-action' => 'theme',
                'title' => __('capell-layout-builder::button.theme'),
            ])
            ->action(fn () => $this->openThemeRail());
    }

    public function openThemeRail(): void
    {
        $this->assertCanEditTheme();

        if ($this->themeRailOpen) {
            return;
        }

        $this->themeRailOpen = true;
        // Filament built this form at the start of the request, while the rail was closed and it had no fields.
        $this->cacheSchema('themeForm');
        $this->themeForm->fill($this->savedThemeValues());
        $this->themeOpenedOn = $this->printOfTheSavedTheme();
    }

    public function closeThemeRail(): void
    {
        $this->themeRailOpen = false;
        $this->themeData = null;
        $this->resetValidation();
    }

    public function themeForm(Schema $schema): Schema
    {
        $schema->statePath('themeData');

        if (! $this->themeRailOpen) {
            return $schema->components([]);
        }

        $choices = [
            'radius' => [__('capell-admin::form.theme_studio_radius'), ThemeStudioRadiusEnum::class],
            'headingScale' => [__('capell-admin::form.theme_studio_heading_scale'), ThemeStudioHeadingScaleEnum::class],
            'cardDensity' => [__('capell-admin::form.theme_studio_card_density'), ThemeStudioCardDensityEnum::class],
            'overlayTreatment' => [__('capell-admin::form.theme_studio_overlay_treatment'), ThemeStudioOverlayTreatmentEnum::class],
        ];
        $fields = [];

        $themes = resolve(EditorThemeProfile::class);

        foreach (array_diff_key(self::themeColourLabels(), array_flip($this->coloursTheThemeLeavesOut())) as $key => $label) {
            $fields[] = ColorPicker::make($key)
                ->label($label)
                ->regex(EditorThemeProfile::COLOUR_PATTERN)
                ->live(debounce: 250)
                // The picker sends a dragged colour at once but holds a typed one until it closes, so a typed
                // colour is sent after a pause and the picker closed: left open, it covers Save theme.
                ->extraInputAttributes(['x-on:input.debounce.500ms' => 'commitState(); $refs.panel.close()']);
        }

        foreach ($choices as $key => [$label, $options]) {
            $fields[] = ToggleButtons::make($key)->label($label)->enum($options)->options($options)->inline()->live();
        }

        $theme = $this->editorTheme();
        $decidedElsewhere = $themes->decidedElsewhere($theme, $this->editorSite());

        return $schema->columns(1)->components(array_map(static function (Field $field) use ($decidedElsewhere, $themes, $theme): Field {
            $owner = $decidedElsewhere[$field->getName()] ?? null;

            return $field->required()->disabled($owner !== null)->helperText(match ($owner) {
                'site' => (string) __('capell-layout-builder::message.theme_set_in_site_branding'),
                'theme' => (string) __('capell-layout-builder::message.theme_set_on_themes_screen'),
                default => $themes->useOf($field->getName(), $theme) ?: null,
            });
        }, $fields));
    }

    public function saveTheme(): void
    {
        $this->assertCanEditTheme();

        if (! $this->themeRailOpen) {
            return;
        }

        if ($this->pageIsHeldBySomeoneElse) {
            $this->refuseThemeSave(__('capell-layout-builder::message.theme_page_locked'));

            return;
        }

        if ($this->themeOpenedOn !== $this->printOfTheSavedTheme()) {
            $this->refuseThemeSave(__('capell-layout-builder::message.theme_changed_meanwhile'));

            return;
        }

        $themes = resolve(EditorThemeProfile::class);
        $theme = $this->editorTheme();
        $site = $this->editorSite();
        $profile = $themes->withUnsaved($this->plainThemeValues($this->themeForm->getState()), $theme, $site);
        $saved = $this->savedThemeValues();
        $values = $themes->values($profile);
        $backgroundChanged = strcasecmp($values['surfaceColor'], $saved['surfaceColor']) !== 0;
        // Nobody can change a colour that is not in the window, so it does not stop a save.
        $hardToRead = array_values(array_diff($themes->unreadable($profile), $this->coloursTheThemeLeavesOut()));
        // A colour that was already there does not stop somebody from saving something else.
        $unreadable = array_values(array_filter(
            $hardToRead,
            static fn (string $key): bool => $backgroundChanged || strcasecmp($values[$key], $saved[$key]) !== 0,
        ));
        $notes = $this->unreadableColourNotes(array_diff($hardToRead, $unreadable));
        $grey = null;

        // A grey nobody touched does not stand in the way of a new background.
        if (in_array('neutralColor', $unreadable, true) && ! $this->themeValueWasChanged('neutralColor')) {
            $unreadable = array_values(array_diff($unreadable, ['neutralColor']));
            $grey = isset($themes->decidedElsewhere($theme, $site)['neutralColor']) ? null : $themes->readableGrey($profile);
        }

        if ($unreadable !== []) {
            $this->refuseThemeSave(implode(PHP_EOL, $this->unreadableColourNotes($unreadable)));

            return;
        }

        if ($grey !== null) {
            $profile = $profile->merge(['neutralColor' => $grey]);
            $this->themeData = [...$this->themeData ?? [], 'neutralColor' => $grey];
            $notes[] = (string) __('capell-layout-builder::message.theme_grey_made_readable', ['colour' => self::themeColourLabels()['neutralColor']]);
        }

        // The theme is the whole site's, so it is not in the draft of one page.
        resolve(EditorDraftWorld::class)->outside(static fn () => $themes->save($profile, $theme, $site));
        $this->themeSavedHere = true;
        $this->themeOpenedOn = $this->printOfTheSavedTheme();
        unset($this->themePreviewCss, $this->themeOwnPreviewCss, $this->themeModified);

        event(new FrontendSurrogateKeysInvalidated(array_values(Site::query()
            ->pluck('id')
            ->map(static fn (mixed $siteId): string => 'site-' . (is_scalar($siteId) ? $siteId : ''))
            ->all())));

        Notification::make()
            ->title(__('capell-layout-builder::message.theme_saved'))
            ->body($notes === [] ? null : implode(PHP_EOL, $notes))
            ->status($notes === [] || $grey !== null ? 'success' : 'warning')
            ->send();
    }

    /**
     * The theme's CSS variables for the canvas: the rail's unsaved values while it is open, the saved ones once this
     * editor has saved, and nothing when the canvas is already right.
     */
    #[Computed]
    public function themePreviewCss(): string
    {
        $profile = $this->themeOnTheCanvas();

        return $profile instanceof BrandProfileData ? resolve(EditorThemeProfile::class)->css($profile) : '';
    }

    /** What the theme itself writes from the same values. */
    #[Computed]
    public function themeOwnPreviewCss(): string
    {
        $profile = $this->themeOnTheCanvas();

        return $profile instanceof BrandProfileData
            ? resolve(EditorThemeProfile::class)->ownThemeCss($profile, $this->editorTheme(), $this->editorSite())
            : '';
    }

    #[Computed]
    public function themeModified(): bool
    {
        return $this->themeRailOpen
            && array_diff_assoc(
                array_diff_key($this->savedThemeValues(), array_flip($this->coloursTheThemeLeavesOut())),
                $this->plainThemeValues($this->themeData ?? []),
            ) !== [];
    }

    /** @return array<string, string> */
    private static function themeColourLabels(): array
    {
        return [
            'primaryColor' => (string) __('capell-admin::form.theme_studio_primary_color'),
            'accentColor' => (string) __('capell-admin::form.theme_studio_accent_color'),
            'neutralColor' => (string) __('capell-admin::form.theme_studio_neutral_color'),
            'surfaceColor' => (string) __('capell-admin::form.theme_studio_surface_color'),
            'foregroundColor' => (string) __('capell-admin::form.theme_studio_foreground_color'),
        ];
    }

    /**
     * Colours that no part of the theme uses. They are not offered, and what is stored for them stays.
     *
     * @return list<string>
     */
    private function coloursTheThemeLeavesOut(): array
    {
        return array_values(array_filter(
            EditorThemeProfile::COLOURS,
            fn (string $colour): bool => resolve(EditorThemeProfile::class)->useOf($colour, $this->editorTheme()) === false,
        ));
    }

    /** The values the canvas shows, or null when the page there has them already. */
    private function themeOnTheCanvas(): ?BrandProfileData
    {
        if ((! $this->themeRailOpen && ! $this->themeSavedHere) || ! SettingsPage::canAccess()) {
            return null;
        }

        return resolve(EditorThemeProfile::class)->withUnsaved($this->plainThemeValues($this->themeData ?? []), $this->editorTheme(), $this->editorSite());
    }

    private function themeValueWasChanged(string $key): bool
    {
        return ($this->savedThemeValues()[$key] ?? null) !== ($this->plainThemeValues($this->themeData ?? [])[$key] ?? null);
    }

    /**
     * @return array<string, string>
     */
    private function savedThemeValues(): array
    {
        $themes = resolve(EditorThemeProfile::class);

        return $themes->values($themes->current($this->editorTheme(), $this->editorSite()));
    }

    private function printOfTheSavedTheme(): string
    {
        return hash('xxh128', json_encode([$this->editorTheme()?->key, $this->savedThemeValues()], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, string>
     */
    private function plainThemeValues(array $values): array
    {
        return array_filter(
            array_map(static fn (mixed $value): mixed => $value instanceof BackedEnum ? $value->value : $value, $values),
            is_string(...),
        );
    }

    /**
     * @param  array<int, string>  $keys
     * @return list<string>
     */
    private function unreadableColourNotes(array $keys): array
    {
        return array_values(array_map(
            static fn (string $key): string => (string) __('capell-layout-builder::message.theme_colour_unreadable', ['colour' => self::themeColourLabels()[$key]]),
            $keys,
        ));
    }

    private function refuseThemeSave(string $reason): void
    {
        Notification::make()
            ->title(__('capell-layout-builder::message.theme_not_saved'))
            ->body($reason)
            ->danger()
            ->send();
    }

    private function assertCanEditTheme(): void
    {
        throw_unless(SettingsPage::canAccess(), AuthorizationException::class);
    }

    private function editorSite(): ?Site
    {
        $site = $this->page instanceof Page ? $this->page->site : $this->site;

        return $site instanceof Site ? $site : null;
    }

    private function editorTheme(): ?Theme
    {
        $theme = $this->editorSite()?->theme;

        return $theme instanceof Theme ? $theme : null;
    }
}
