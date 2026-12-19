<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Page;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Layout;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\LayoutBuilder\Filament\Components\Forms\Page\Tab\LayoutTab;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Livewire\Filament\WidgetPicker;
use Capell\LayoutBuilder\Models\Widget;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * The page editor's "Add to this page" button, once for the page in its sidebar: it opens the
 * widget picker, and the widget picked goes into the page's layout builder. The
 * widget is kept when the page is saved, like any other change to the builder.
 */
class AddToPageAction
{
    public static function make(): Actions
    {
        return Actions::make([
            Action::make('addToPage')
                ->label(__('capell-layout-builder::button.add_to_page'))
                ->icon(Heroicon::OutlinedPlus)
                ->color('gray')
                ->visible(fn (Get $get, mixed $livewire): bool => self::canAdd($get, self::page($livewire)))
                ->modalHeading(__('capell-layout-builder::heading.add_widget_to_container'))
                ->modalDescription(__('capell-layout-builder::message.widget_picker_description'))
                ->modalSubmitAction(false)
                ->modalWidth(Width::ScreenLarge)
                ->closeModalByClickingAway(false)
                ->schema(function (Schema $schema, Get $get, mixed $livewire): Schema {
                    $containers = self::containerKeys($get, self::page($livewire));
                    $components = [];

                    // A layout with one container needs no question.
                    if (count($containers) > 1) {
                        $components[] = Select::make('container')
                            ->label(__('capell-admin::form.container'))
                            ->required()
                            ->options(collect($containers)->mapWithKeys(fn (string $key): array => [$key => __($key)])->all())
                            ->default($containers[0])
                            ->columnSpanFull();
                    }

                    $components[] = Livewire::make(WidgetPicker::class, ['area' => null])
                        ->key('add-to-page-widget-picker')
                        ->columnSpanFull();

                    return $schema->schema($components);
                })
                ->action(function (array $data, array $arguments, Get $get, Component $livewire): void {
                    $record = self::page($livewire);

                    abort_unless(self::canAdd($get, $record), 403);

                    $widgetId = filter_var($arguments['widget'] ?? null, FILTER_VALIDATE_INT);
                    $widget = $widgetId === false
                        ? null
                        : Widget::query()->whereKey($widgetId)->where('status', true)->first();

                    if (! $widget instanceof Widget) {
                        Notification::make('widget-unavailable')
                            ->title(__('capell-layout-builder::message.widget_unavailable'))
                            ->warning()
                            ->send();

                        return;
                    }

                    $containers = self::containerKeys($get, $record);
                    $containerKey = count($containers) === 1 ? $containers[0] : ($data['container'] ?? null);

                    if (! is_string($containerKey) || ! in_array($containerKey, $containers, true)) {
                        return;
                    }

                    // The builder adds it in memory; the page save keeps it.
                    $livewire->dispatch('add-widgets-to-container', containerKey: $containerKey, widgets: [$widgetId])
                        ->to(LayoutBuilder::class);

                    Notification::make('widget-added-to-page')
                        ->title(__('capell-layout-builder::message.widget_added_to_page'))
                        ->success()
                        ->send();
                }),
        ])->key('add-to-page-actions');
    }

    /**
     * The page being edited, read from the editor.
     */
    private static function page(mixed $livewire): ?Pageable
    {
        $record = is_object($livewire) && method_exists($livewire, 'getRecord') ? $livewire->getRecord() : null;

        return $record instanceof Pageable ? $record : null;
    }

    /**
     * Whoever may add here may also use the builder it hands the widget to: update
     * the page, edit the layout of the page and of its layout, and not have their
     * changes to this page go to review.
     */
    private static function canAdd(Get $get, ?Pageable $record): bool
    {
        $user = Filament::auth()->user();

        if (! $record instanceof Pageable || ! $record instanceof Model || ! $user instanceof Authenticatable) {
            return false;
        }

        $layout = LayoutTab::layout($get, $record);

        return $layout instanceof Layout
            && self::containerKeys($get, $record) !== []
            && Gate::forUser($user)->allows('update', $record)
            && self::allows($user, 'editLayout', $record)
            && self::allows($user, 'editLayout', $layout)
            && ! PageReviewGuard::requiresReview($user, $record, includingStagedCopies: true);
    }

    /** An ability the record's policy does not define falls back to update, as the builder does. */
    private static function allows(Authenticatable $user, string $ability, Model $record): bool
    {
        $policy = Gate::getPolicyFor($record);

        if (! is_object($policy)) {
            return true;
        }

        return Gate::forUser($user)->allows(method_exists($policy, $ability) ? $ability : 'update', $record);
    }

    /**
     * @return array<int, string>
     */
    private static function containerKeys(Get $get, ?Pageable $record): array
    {
        $layout = LayoutTab::layout($get, $record);

        if (! $layout instanceof Layout || ! is_array($layout->containers)) {
            return [];
        }

        return array_values(array_map(strval(...), array_keys($layout->containers)));
    }
}
