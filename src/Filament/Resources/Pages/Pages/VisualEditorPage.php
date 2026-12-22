<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Resources\Pages\Pages;

use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Pages\PageLayoutEditAccess;
use Capell\Admin\Support\PageUrlPresenter;
use Capell\Core\Actions\PublicRead\PageUrlIsPubliclyReadableAction;
use Capell\Core\Enums\PageEditingMode;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\LayoutBuilder\Enums\LivewireComponentsEnum;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\Concerns\PublishesFromTheVisualEditor;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page as FilamentPage;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;
use Override;

/**
 * The page's layout in a full-screen editor: no admin sidebar or top bar, a slim
 * bar with the way back to the page form, and the Layout Builder filling the rest
 * of the window. It reuses the builder exactly as the page form mounts it, so
 * permissions, saving, undo and the preview behave the same in both places.
 *
 * @property Page $record
 */
class VisualEditorPage extends FilamentPage
{
    use InteractsWithRecord;
    use PublishesFromTheVisualEditor;

    public const string NAME = 'visual-editor';

    /**
     * Session key holding the page just given its own copy of a shared layout. Not flash data: the closing editor's
     * page-lock release is a request of its own and would use a flash up before the editor is loaded again.
     */
    public const string OWN_LAYOUT_NOTICE = 'capell-layout-builder.page-has-own-layout';

    /** Query parameters that open the editor on one section, and on one widget in it. */
    public const string CONTAINER_QUERY = 'container';

    public const string WIDGET_QUERY = 'widget';

    /** The section the editor opens on, from the link that opened it. */
    #[Locked]
    public ?string $initialContainerKey = null;

    /** The widget in that section the editor opens on. */
    #[Locked]
    public ?int $initialWidgetIndex = null;

    protected static ?string $slug = '{record}/visual-editor';

    protected static string $resource = PageResource::class;

    protected static bool $shouldRegisterNavigation = false;

    /** No admin sidebar or top bar: the editor uses the whole window. */
    protected static string $layout = 'filament-panels::components.layout.base';

    protected string $view = 'capell-layout-builder::filament.pages.visual-editor';

    #[Override]
    public static function getResource(): string
    {
        return AdminSurfaceLookup::resource(ResourceEnum::Page);
    }

    /**
     * Only someone who may edit the page opens its editor, and only when the page's
     * form offers its layout: a page type set to title and content has no layout
     * editing. The builder then checks content and layout rights itself.
     *
     * @param  array<string, mixed>  $parameters
     */
    #[Override]
    public static function canAccess(array $parameters = []): bool
    {
        $record = $parameters['record'] ?? null;

        return $record instanceof Page
            && PageEditingMode::forPage($record)->showsLayout()
            && static::getResource()::canEdit($record);
    }

    /**
     * Whether the page form offers the Visual editor button and the page outline: the
     * page has a layout its site may use, the page's form offers its layout, the layout
     * has not switched the builder off, and the person may change the layout.
     */
    public static function offersEditorFor(?Model $page): bool
    {
        if (! $page instanceof Page) {
            return false;
        }

        $layout = static::layoutFor($page);

        return $layout instanceof Layout
            && data_get($layout->admin ?? [], 'disable_layout_builder') !== true
            && static::canAccess(['record' => $page])
            && PageLayoutEditAccess::allows(Filament::auth()->user(), $page, $layout);
    }

    /**
     * The editor's address, opened on one section, or one widget in it, when given.
     */
    public static function urlFor(Page $page, ?string $containerKey = null, ?int $widgetIndex = null): string
    {
        $query = [];

        if ($containerKey !== null && $containerKey !== '') {
            $query[self::CONTAINER_QUERY] = $containerKey;

            if ($widgetIndex !== null && $widgetIndex >= 0) {
                $query[self::WIDGET_QUERY] = $widgetIndex;
            }
        }

        $url = static::getUrl(['record' => $page]);

        return $query === [] ? $url : $url . '?' . http_build_query($query);
    }

    /**
     * The layout the page uses, when this page's site may use it: the site's own or
     * a shared one. Anything else is treated as no layout.
     */
    public static function layoutFor(Page $page): ?Layout
    {
        $layout = $page->getRelationValue('layout');

        if (! $layout instanceof Layout) {
            return null;
        }

        $layoutSiteId = $layout->getAttribute('site_id');
        $pageSiteId = $page->getAttribute('site_id');

        if ($layoutSiteId !== null && (! is_numeric($layoutSiteId) || ! is_numeric($pageSiteId) || (int) $layoutSiteId !== (int) $pageSiteId)) {
            return null;
        }

        return $layout;
    }

    public function mount(string|int $record): void
    {
        $resolvedRecord = $this->resolveRecord($record);

        abort_unless($resolvedRecord instanceof Page, 404);

        $this->record = $resolvedRecord;

        abort_unless(static::canAccess(['record' => $resolvedRecord]), 403);

        $this->initialContainerKey = $this->containerFromQuery(request()->query(self::CONTAINER_QUERY));
        $this->initialWidgetIndex = $this->initialContainerKey === null
            ? null
            : $this->widgetFromQuery(request()->query(self::WIDGET_QUERY));

        if (session()->pull(self::OWN_LAYOUT_NOTICE) === $resolvedRecord->getKey()) {
            Notification::make('page-has-own-layout')
                ->body(__('capell-layout-builder::message.page_only_layout_done'))
                ->success()
                ->send();
        }
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        return __('capell-layout-builder::heading.visual_editor_title', ['page' => $this->pageLabel()]);
    }

    public function pageLabel(): string
    {
        $label = $this->record->getAttribute('title') ?: $this->record->getAttribute('name');

        return is_string($label) && $label !== '' ? $label : __('capell-layout-builder::generic.page');
    }

    public function layout(): ?Layout
    {
        return static::layoutFor($this->record);
    }

    /**
     * The page's public address, only while visitors can see it. A page with addresses in several languages gives the
     * one in the site's own language, which is what the canvas shows.
     */
    public function publicPageUrl(): ?string
    {
        $state = $this->publishState();

        if ($this->record->trashed() || ! $state->isLive() || $state->enabled === false) {
            return null;
        }

        $siteLanguageId = $this->record->site?->language_id;

        $pageUrl = $this->record->pageUrls()
            ->where('site_id', $this->record->getAttribute('site_id'))
            ->whereNull('type')
            ->enabled()
            ->whereHas('siteDomain', static fn (Builder $domain): Builder => $domain->where('status', true))
            ->with('siteDomain')
            ->orderBy('id')
            ->get()
            ->whereInstanceOf(PageUrl::class)
            ->sortBy(static fn (PageUrl $url): int => $url->language_id === $siteLanguageId ? 0 : 1)
            ->first(static fn (PageUrl $url): bool => PageUrlIsPubliclyReadableAction::run($url));

        return PageUrlPresenter::fullUrl($pageUrl);
    }

    public function backUrl(): string
    {
        return static::getResource()::getUrl('edit', ['record' => $this->record]);
    }

    /**
     * @return array<string, mixed>
     */
    public function layoutBuilderParameters(): array
    {
        $layout = $this->layout();

        return [
            'siteId' => $this->record->getAttribute('site_id'),
            'layoutId' => $layout?->getKey(),
            'pageId' => $this->record->getKey(),
            'pageClass' => $this->record::class,
            // There is no page form here: the builder's own Save layout button saves.
            'fullScreen' => true,
            // The builder ignores a section or widget the layout does not have.
            'initialContainerKey' => $this->initialContainerKey,
            'initialWidgetIndex' => $this->initialWidgetIndex,
        ];
    }

    public function layoutBuilderComponent(): string
    {
        return LivewireComponentsEnum::LayoutBuilder->value;
    }

    /** One section key, of the length layouts store; the builder ignores a key the layout lacks. */
    private function containerFromQuery(mixed $value): ?string
    {
        return is_string($value) && $value !== '' && mb_strlen($value) <= 255 && preg_match('/[[:cntrl:]]/', $value) !== 1
            ? $value
            : null;
    }

    private function widgetFromQuery(mixed $value): ?int
    {
        return is_string($value) && preg_match('/\A\d{1,4}\z/', $value) === 1 ? (int) $value : null;
    }
}
