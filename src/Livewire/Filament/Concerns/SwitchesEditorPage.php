<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;

/**
 * The full-screen editor's page switcher: the other pages on this page's site that the person may edit.
 */
trait SwitchesEditorPage
{
    public function switchPageAction(): Action
    {
        return Action::make('switchPage')
            ->label(__('capell-layout-builder::button.switch_page'))
            ->tooltip(__('capell-layout-builder::button.tip_switch_page'))
            ->icon('heroicon-o-document-duplicate')
            ->color('gray')
            ->size(Size::Small)
            ->button()
            ->extraAttributes(['title' => __('capell-layout-builder::button.switch_page')])
            ->modalWidth(Width::Medium)
            ->modalDescription(fn (): ?string => $this->switchPageWarning())
            ->modalSubmitActionLabel(__('capell-layout-builder::button.open_page'))
            ->visible(fn (): bool => $this->fullScreen && $this->page instanceof Page)
            ->schema([
                Select::make('page')
                    ->label(__('capell-layout-builder::generic.page'))
                    ->required()
                    ->searchable()
                    ->options(fn (): array => $this->switchablePages(''))
                    ->getSearchResultsUsing(fn (string $search): array => $this->switchablePages($search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => $this->switchablePage($value)?->name),
            ])
            ->action(function (array $data): void {
                $page = $this->switchablePage($data['page'] ?? null);

                abort_unless($page instanceof Page, 403);

                // The modal has already warned about unsaved changes. Set the flag and navigate in one script,
                // so the flag is in place before the browser's own "Leave site?" prompt could fire.
                $this->js(sprintf(
                    'window.capellLayoutBuilderLeaveConfirmed = true; window.location.href = %s;',
                    json_encode(VisualEditorPage::urlFor($page), JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
                ));
            });
    }

    private function switchPageWarning(): ?string
    {
        $lines = [
            $this->layoutModified ? (string) __('capell-layout-builder::message.switch_page_unsaved') : '',
            $this->inspectorWidgetId !== null ? (string) __('capell-layout-builder::message.page_only_layout_open_widget') : '',
        ];

        return implode(' ', array_filter($lines)) ?: null;
    }

    /**
     * @return array<int, string>
     */
    private function switchablePages(string $search): array
    {
        $current = $this->page;

        if (! $current instanceof Page) {
            return [];
        }

        $options = [];
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);

        // Filter by permission first, so the 50-row limit applies to pages the person can open.
        $pages = Page::query()
            ->where('site_id', $current->site_id)
            ->whereKeyNot($current->id)
            ->when($search !== '', fn ($query) => $query->whereRaw("lower(name) like lower(?) escape '!'", ['%' . $escaped . '%']))
            ->with(['layout', 'blueprint'])
            ->orderBy('name')
            ->lazy();

        foreach ($pages as $page) {
            if (VisualEditorPage::offersEditorFor($page)) {
                $options[$page->id] = $page->name;

                if (count($options) >= 50) {
                    break;
                }
            }
        }

        return $options;
    }

    private function switchablePage(mixed $id): ?Page
    {
        $current = $this->page;

        if (! $current instanceof Page || ! is_numeric($id)) {
            return null;
        }

        $page = Page::query()->where('site_id', $current->site_id)->whereKey((int) $id)->first();

        return $page instanceof Page && VisualEditorPage::offersEditorFor($page) ? $page : null;
    }
}
