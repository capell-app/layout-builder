<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Admin\Actions\Themes\ResolveThemeChangeNotesAction;
use Capell\Admin\Actions\Themes\ResolveThemeDefinitionsAction;
use Capell\Admin\Data\Themes\ThemeChangeNoteData;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\LayoutBuilder\Actions\Themes\SwitchSiteThemeFromEditorAction;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Computed;

/** Another theme for the whole site, chosen in the Theme panel. The panel offers it where there is one to choose. */
trait ChoosesTheSitesTheme
{
    public function changeSiteThemeAction(): Action
    {
        return Action::make('changeSiteTheme')
            ->label(__('capell-layout-builder::button.change_theme'))
            ->link()
            ->size(Size::Small)
            ->modalWidth(Width::Medium)
            ->modalHeading(__('capell-layout-builder::button.change_theme'))
            ->modalDescription(__('capell-layout-builder::message.change_theme_description'))
            ->modalSubmitActionLabel(__('capell-layout-builder::button.change_theme'))
            ->visible(fn (): bool => $this->fullScreen && $this->themesToChooseFrom !== [])
            ->disabled(fn (): bool => $this->pageIsHeldBySomeoneElse)
            ->schema([
                Select::make('theme')
                    ->label(__('capell-layout-builder::form.theme'))
                    ->options(fn (): array => $this->themesToChooseFrom)
                    ->required()
                    ->native(false)
                    ->live()
                    ->helperText(fn (?string $state): ?HtmlString => $this->whatTheThemeChanges($state)),
            ])
            ->action(fn (array $data) => $this->changeSiteTheme(is_string($data['theme'] ?? null) ? $data['theme'] : ''));
    }

    public function nameOfTheSitesTheme(): string
    {
        $name = $this->editorTheme()?->name;

        return is_string($name) ? $name : '';
    }

    /**
     * The other themes this person can give the site, by key.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function themesToChooseFrom(): array
    {
        $site = $this->editorSite();
        $actor = Filament::auth()->user();

        if (! $site instanceof Site || $actor === null || Gate::forUser($actor)->denies('update', $site)) {
            return [];
        }

        $stored = Theme::query()->get()->keyBy('key');
        $names = [];

        foreach (ResolveThemeDefinitionsAction::run() as $key => $definition) {
            $theme = $stored->get($key);
            $isOpen = $theme instanceof Theme
                ? $theme->status && ! $theme->is($site->theme) && Gate::forUser($actor)->allows('update', $theme)
                : Gate::forUser($actor)->allows('create', Theme::class) && Gate::forUser($actor)->allows('update', new Theme);

            if ($isOpen) {
                $names[$key] = $theme instanceof Theme && is_string($theme->name) && $theme->name !== '' ? $theme->name : $definition->name;
            }
        }

        asort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    private function changeSiteTheme(string $key): void
    {
        $this->assertCanEditTheme();

        if ($this->pageIsHeldBySomeoneElse) {
            $this->refuseThemeSave(__('capell-layout-builder::message.theme_page_locked'));

            return;
        }

        if ($this->hasUnsavedChanges() || $this->themeModified) {
            $this->refuseThemeSave(__('capell-layout-builder::message.change_theme_save_first'));

            return;
        }

        $site = $this->editorSite();

        if (! $site instanceof Site || ! isset($this->themesToChooseFrom[$key])) {
            $this->refuseThemeSave(__('capell-layout-builder::message.change_theme_not_offered'));

            return;
        }

        // The theme is the whole site's, so it is not in the draft of one page.
        resolve(EditorDraftWorld::class)->outside(static fn (): Theme => SwitchSiteThemeFromEditorAction::run($site, $key));

        Notification::make()->title(__('capell-layout-builder::message.theme_changed'))->success()->send();

        // The canvas, the widgets on offer and the colours in this panel all belong to the theme.
        if ($this->page instanceof Page) {
            $this->redirect(VisualEditorPage::urlFor($this->page));
        }
    }

    private function whatTheThemeChanges(?string $key): ?HtmlString
    {
        $site = $this->editorSite();

        if ($key === null || ! $site instanceof Site || ! isset($this->themesToChooseFrom[$key])) {
            return null;
        }

        // Each line is a section or a sentence of its own, as on the Themes screen.
        return new HtmlString(implode('<br><br>', array_map(
            static fn (ThemeChangeNoteData $note): string => implode('<br>', array_map(static fn (string $line): string => e($line), [$note->title, ...$note->lines])),
            ResolveThemeChangeNotesAction::run($key, [$site->id]),
        )));
    }
}
