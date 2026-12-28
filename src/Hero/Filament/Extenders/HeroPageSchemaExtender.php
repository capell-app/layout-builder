<?php

declare(strict_types=1);

namespace Capell\Hero\Filament\Extenders;

use Capell\Admin\Contracts\Extenders\PageSchemaExtender;
use Capell\Admin\Enums\PageTranslationSchemaHookEnum;
use Capell\Admin\Filament\Components\Forms\Page\SettingsSchema;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Translation;
use Capell\Hero\Enums\PageHeroAssetSource;
use Capell\Hero\Enums\PageHeroStyle;
use Capell\Hero\Filament\Components\Forms\Page\HeroEditor;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * Adds the page hero to the page's content: Add a hero, then the hero text in
 * each language with Hero options on its label line.
 */
class HeroPageSchemaExtender implements PageSchemaExtender
{
    #[Override]
    public function extendRelationManagers(Model $record, array $relationManagers): array
    {
        return $relationManagers;
    }

    #[Override]
    public function extendTabs(Schema $configurator, array $tabs): array
    {
        return $tabs;
    }

    /**
     * @return array<int, Component>
     */
    #[Override]
    public function extendTranslationComponentsForHook(Schema $configurator, PageTranslationSchemaHookEnum $hook): array
    {
        if ($hook !== PageTranslationSchemaHookEnum::AfterTitle) {
            return [];
        }

        if ($this->coreProvidesHeroSettings()) {
            return [HeroEditor::make()];
        }

        return [
            $this->heroLine(),
            // From the text box, inside the translation's meta, the page form is three levels up.
            HeroEditor::make()->labelAction($this->optionsAction('../../../')),
        ];
    }

    /**
     * The page-level hero choice and options, kept in the form so they save; the
     * page's content edits them through Add a hero and Hero options.
     *
     * @return array<int, Component>
     */
    #[Override]
    public function extendSidebarComponents(Schema $configurator): array
    {
        if ($this->coreProvidesHeroSettings()) {
            return [];
        }

        return [
            // Themes show a hero when a page never stored a choice, so such a
            // page starts with a hero and nothing is stored until it is removed.
            Hidden::make('meta.show_hero')
                ->default(false)
                ->afterStateHydrated(static function (Hidden $component, mixed $state, ?Model $record): void {
                    if ($record instanceof Model && ! self::hasStoredHeroChoice($record)) {
                        $component->state(true);
                    }
                })
                ->dehydrated(static fn (mixed $state, ?Model $record): bool => ! $record instanceof Model
                    || self::hasStoredHeroChoice($record)
                    || $state !== true),
            // Kept while the hero is removed, so adding it again restores them.
            Hidden::make('meta.hero_style')->default(PageHeroStyle::Default->value),
            Hidden::make('meta.hero_asset_source')->default(PageHeroAssetSource::Element->value),
            Hidden::make('meta.hero_height'),
            Hidden::make('meta.header_over_hero'),
        ];
    }

    private static function hasStoredHeroChoice(Model $record): bool
    {
        $meta = $record->getAttribute('meta');

        // Themes hide the hero only for an explicit false, so a stored null is no choice.
        return is_array($meta) && isset($meta['show_hero']);
    }

    /**
     * Admin releases before the hero move still render their own hero settings on
     * the same meta keys; on those, this package adds only the hero text.
     */
    private function coreProvidesHeroSettings(): bool
    {
        return method_exists(SettingsSchema::class, 'heroSettingsSection');
    }

    /**
     * One line where the hero text would be: Add a hero while the page has none, or
     * Hero options while a hero widget on the page supplies the text, so that there is
     * no text box to carry them. It sits in a translation row, so the page's own fields
     * are two levels up.
     */
    private function heroLine(): Actions
    {
        $hasHero = static fn (Get $get): bool => (bool) $get('../../meta.show_hero');

        return Actions::make([
            Action::make('addHero')
                ->label(__('capell-layout-builder::hero.form.page_hero.add'))
                ->icon(Heroicon::OutlinedPlus)
                ->link()
                ->color('gray')
                ->hidden($hasHero)
                ->action(static fn (Set $set): mixed => $set('../../meta.show_hero', true)),
            $this->optionsAction('../../')
                ->visible($hasHero),
        ])
            ->key('hero-line')
            ->columnSpanFull()
            // Focused system pages have no page hero settings to edit.
            ->visible(static fn (Actions $component, Get $get, null|Translation|Pageable $record): bool => $component->getRootContainer()->getComponentByStatePath('meta.show_hero', withHidden: true) instanceof Hidden
                && (! $hasHero($get) || ! HeroEditor::showsTextFor($record)));
    }

    /** @param  string  $pageForm  the way from where the action sits up to the page form */
    private function optionsAction(string $pageForm): Action
    {
        return Action::make('heroOptions')
            ->label(__('capell-layout-builder::hero.form.page_hero.options'))
            ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->link()
            ->modalHeading(__('capell-layout-builder::hero.form.page_hero.options'))
            ->modalWidth(Width::Large)
            ->fillForm(static fn (Get $get): array => [
                'show_hero' => true,
                'hero_style' => $get($pageForm . 'meta.hero_style') ?? PageHeroStyle::Default->value,
                'hero_asset_source' => $get($pageForm . 'meta.hero_asset_source') ?? PageHeroAssetSource::Element->value,
                'hero_height' => $get($pageForm . 'meta.hero_height'),
                'header_over_hero' => (bool) $get($pageForm . 'meta.header_over_hero'),
            ])
            ->schema([
                Toggle::make('show_hero')
                    ->label(__('capell-layout-builder::hero.form.page_hero.show')),
                Select::make('hero_style')
                    ->label(__('capell-layout-builder::hero.form.page_hero.style'))
                    ->options(PageHeroStyle::options())
                    ->required(),
                Select::make('hero_asset_source')
                    ->label(__('capell-layout-builder::hero.form.page_hero.asset_source'))
                    ->options(PageHeroAssetSource::options())
                    ->required(),
                TextInput::make('hero_height')
                    ->label(__('capell-layout-builder::hero.form.page_hero.height'))
                    ->placeholder('min(760px, 92vh)')
                    ->maxLength(64),
                Checkbox::make('header_over_hero')
                    ->label(__('capell-layout-builder::hero.form.page_hero.header_over')),
            ])
            ->action(static function (array $data, Set $set) use ($pageForm): void {
                foreach (['show_hero', 'hero_style', 'hero_asset_source', 'hero_height', 'header_over_hero'] as $key) {
                    $set($pageForm . 'meta.' . $key, $data[$key] ?? null);
                }
            });
    }
}
