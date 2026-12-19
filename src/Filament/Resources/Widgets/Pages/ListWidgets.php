<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Resources\Widgets\Pages;

use Capell\Admin\Filament\Concerns\ApplySearchRelationsTable;
use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Core\Models\Language;
use Capell\LayoutBuilder\Enums\ResourceEnum as LayoutResourceEnum;
use Capell\LayoutBuilder\Filament\Actions\CreateWidgetAction;
use Capell\LayoutBuilder\Filament\Resources\Layouts\Tables\LayoutsTable;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Tables\WidgetsTable;
use Capell\LayoutBuilder\Filament\Resources\Widgets\WidgetResource;
use Capell\LayoutBuilder\Models\Widget;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Resource;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use LogicException;
use Override;

class ListWidgets extends ListRecords
{
    use ApplySearchRelationsTable;

    /** @return class-string<resource> */
    #[Override]
    public static function getResource(): string
    {
        return AdminSurfaceLookup::resource(LayoutResourceEnum::Widget);
    }

    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        return __('capell-admin::generic.widget_info');
    }

    /**
     * @return Builder<Model>
     */
    public function getFilteredTableQuery(): Builder
    {
        $query = parent::getFilteredTableQuery();

        throw_unless($query instanceof Builder, LogicException::class, 'List widgets page requires a table query.');

        if (isset($this->getTableFilterState('filter')['language_id'])) {
            $language_id = $this->getTableFilterState('filter')['language_id'];
        } else {
            /** @var class-string<Language> $model */
            $model = Language::class;

            $language_id = $model::query()->default()->value('id');
        }

        $query->with([
            'translation' => fn (BuilderContract $query): BuilderContract => $query->where('language_id', $language_id),
        ]);

        return $query;
    }

    #[Override]
    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }

    #[Override]
    protected function getHeaderActions(): array
    {
        return ListKit::primaryWithOverflow(
            CreateWidgetAction::make('create')->redirectAfterCreate(),
            [LayoutsTable::getBulkChangeLayoutsAction(), $this->deleteUnusedWidgetsAction()],
        );
    }

    #[Override]
    protected function getHeaderWidgets(): array
    {
        $resource = static::getResource();

        return is_subclass_of($resource, DeclaresListKit::class) ? ListKit::headerWidgets($resource) : [];
    }

    protected function getSearchRelationColumns(): array
    {
        return [
            'translations' => [
                'meta->actions',
                'content',
                'title',
            ],
        ];
    }

    /** @return Builder<Widget> */
    private static function unusedWidgetsQuery(): Builder
    {
        return WidgetsTable::applyUnusedFilter(WidgetResource::listKitQuery());
    }

    /**
     * Deletes every widget nothing refers to, after one confirmation. Like the row Delete it only
     * hides them, so each can be restored from the deleted filter.
     */
    private function deleteUnusedWidgetsAction(): Action
    {
        return Action::make('deleteUnused')
            ->label(__('capell-layout-builder::widget.delete_unused.label'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->authorize(fn (): bool => Gate::allows('deleteAny', Widget::class))
            ->visible(fn (): bool => Gate::allows('deleteAny', Widget::class) && self::unusedWidgetsQuery()->exists())
            ->requiresConfirmation()
            ->modalHeading(__('capell-layout-builder::widget.delete_unused.heading'))
            ->modalDescription(function (): string {
                $count = self::unusedWidgetsQuery()->count();

                return trans_choice('capell-layout-builder::widget.delete_unused.description', $count, ['count' => $count]);
            })
            ->action(function (): void {
                $deleted = 0;

                foreach (self::unusedWidgetsQuery()->get() as $widget) {
                    if (Gate::allows('delete', $widget)) {
                        $widget->delete();
                        $deleted++;
                    }
                }

                Notification::make()
                    ->success()
                    ->title(trans_choice('capell-layout-builder::widget.delete_unused.deleted', $deleted, ['count' => $deleted]))
                    ->send();
            });
    }
}
