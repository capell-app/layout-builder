<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\PublicPageText;

use Capell\Core\Models\Blueprint;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\TableName;
use Capell\LayoutBuilder\Models\Widget;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * Which stored widgets print the page's own text and which may render at all, read once for each request.
 *
 * The page address is resolved before anything renders, so both are known by
 * the time a Blade view, which may not query, asks for them.
 */
final class PageTextWidgetKeys
{
    private const string PAGE_CONTENT = 'page-content';

    /** @var array<string, array<array-key, mixed>>|null The parts of a page chosen in each widget that prints its text. */
    private ?array $pageText = null;

    /** @var array<string, bool>|null Whether each stored widget may render. A key that is missing has no widget at all. */
    private ?array $renderable = null;

    /** @var array<string, true> The widgets that print nothing for "Show page content", so a box left ticked shows nothing. */
    private array $ignoresShowPageContent = [];

    public function __construct(private readonly PageTextWidgetRegistry $registry) {}

    /**
     * Whether somebody who sees this widget reads the page's text in it. The page content widget with a component of a
     * theme's own is taken to print it.
     *
     * @param  array<array-key, mixed>  $placed  the widget as the layout holds it, with the settings made there
     */
    public function printsPageText(string $widgetKey, array $placed = []): bool
    {
        $this->load();

        if (data_get($placed, 'meta.show_page_content', false) && ! isset($this->ignoresShowPageContent[$widgetKey])) {
            return true;
        }

        if (! isset($this->pageText[$widgetKey])) {
            return false;
        }

        // Nothing chosen means the title and the text.
        $parts = array_filter((array) (data_get($placed, 'meta.page_content') ?? $this->pageText[$widgetKey]));

        return $parts === [] || in_array('content', $parts, true);
    }

    /** Matches what the layout loader reads for a page: a widget that is switched off or unpublished prints nothing. */
    public function renders(string $widgetKey): bool
    {
        $this->load();

        return $this->renderable[$widgetKey] ?? false;
    }

    /** The same widgets, as they would be if this one rendered or did not. */
    public function assuming(string $widgetKey, bool $renders): self
    {
        $this->load();
        $assumed = clone $this;
        $assumed->renderable[$widgetKey] = $renders;

        return $assumed;
    }

    /** Reads the widgets again next time, because one of them has changed or a date has passed. */
    public function forget(): void
    {
        $this->pageText = null;
        $this->renderable = null;
    }

    /** Both together, so that no later question runs a query. */
    private function load(): void
    {
        if ($this->pageText !== null && $this->renderable !== null) {
            return;
        }

        $this->pageText = [];
        $this->renderable = [];
        $this->ignoresShowPageContent = [];

        if (! resolve(RuntimeSchemaState::class)->hasTableOrFail(TableName::resolve('widgets'))) {
            return;
        }

        $table = (new Widget)->getTable();
        $types = (new Blueprint)->getTable();
        $rendering = Widget::query()
            ->whereHas('blueprint', fn (Builder $query): Builder => $query->enabled()->accessible())
            ->enabled()
            ->publishedDate()
            ->select($table . '.id as rendering_id');
        $widgets = Widget::query()
            ->withTrashed()
            ->leftJoinSub($rendering, 'rendering', 'rendering.rendering_id', '=', $table . '.id')
            ->select([
                $table . '.key',
                $table . '.deleted_at',
                $table . '.component',
                $table . '.meta->component as meta_component',
                'rendering.rendering_id',
            ])
            ->selectSub(
                Blueprint::query()->withTrashed()->select($types . '.component')->whereColumn($types . '.id', $table . '.blueprint_id'),
                'type_component',
            )
            ->toBase()
            ->get();
        $live = [];

        foreach ($widgets as $widget) {
            $this->renderable[$widget->key] = ($this->renderable[$widget->key] ?? false) || $widget->rendering_id !== null;

            if ($widget->deleted_at !== null) {
                continue;
            }

            $live[$widget->key] = true;
            // The same order as Widget::getMetaComponent().
            $component = $widget->component ?? $widget->meta_component ?? $widget->type_component;

            if (! $this->registry->followsShowPageContent(is_string($component) ? $component : null)) {
                $this->ignoresShowPageContent[$widget->key] = true;
            }
        }

        $this->pageText = $this->readPageText($live);
    }

    /**
     * Reads the widgets that name a page text component anywhere, then lets each say which component it gets.
     * A deleted widget says nothing about a key that another holds now.
     *
     * @param  array<string, true>  $live
     * @return array<string, array<array-key, mixed>>
     */
    private function readPageText(array $live): array
    {
        $components = $this->registry->components();
        $names = static fn (Builder $query): Builder => $query
            ->whereIn('component', $components)
            ->orWhereIn('meta->component', $components);
        $pageText = [];

        Widget::query()
            ->withTrashed()
            ->where(static fn (EloquentBuilder $query): EloquentBuilder => $query
                ->where($names)
                ->orWhere('key', self::PAGE_CONTENT)
                ->orWhereIn('blueprint_id', Blueprint::query()->withTrashed()->where($names)->select('id')))
            ->with(['blueprint' => static fn (Builder $query): Builder => $query->withoutGlobalScope(SoftDeletingScope::class)])
            ->get(['id', 'key', 'component', 'meta', 'blueprint_id', 'deleted_at'])
            ->each(function (Widget $widget) use (&$pageText, $components, $live): void {
                if ($widget->trashed() && isset($live[$widget->key])) {
                    return;
                }

                $component = $widget->getMetaComponent();

                if (in_array($component, $components, true) || ($widget->key === self::PAGE_CONTENT && $this->registry->mayPrintUnnamed($component))) {
                    $pageText[$widget->key] = (array) $widget->getMeta('page_content');
                }
            });

        return $pageText;
    }
}
