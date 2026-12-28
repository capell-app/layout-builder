<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Listeners;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Events\PageDeleted;
use Capell\Core\Events\PageSaved;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Support\Cache\CacheInvalidationRegistry;
use Capell\LayoutBuilder\Actions\WidgetSnapshots\RebuildPublicWidgetSnapshotsAction;
use Capell\LayoutBuilder\Actions\WidgetSnapshots\RevokePublicWidgetSnapshotsAction;
use Capell\LayoutBuilder\Bridges\HtmlCache\LayoutBuilderHtmlCacheBridge;
use Capell\LayoutBuilder\Jobs\RebuildPublicWidgetSnapshotsJob;
use Capell\LayoutBuilder\LayoutBuilderServiceProvider;
use Capell\LayoutBuilder\Models\PublicWidgetSnapshot;
use Illuminate\Database\Eloquent\Model;
use Throwable;

final readonly class MaintainPublicWidgetSnapshotsListener
{
    public function handleSaved(PageSaved $event): void
    {
        if (! CapellCore::isPackageInstalled(LayoutBuilderServiceProvider::$packageName)) {
            return;
        }

        try {
            $this->rebuildPage($event->page);
        } catch (Throwable $throwable) {
            // Ordinary public HTML stays available without them, so the save goes on and they are made again later.
            report($throwable);

            $page = $event->page;
            $id = $page instanceof Model ? $page->getKey() : null;

            if ($page instanceof Model && is_int($id)) {
                $page->getConnection()->afterCommit(fn () => $this->rebuildLater('id', $id));
            }
        }
    }

    public function handleLayoutSaved(Layout $layout): void
    {
        if (! $layout->wasChanged(['containers', 'site_id', 'theme_id'])) {
            return;
        }

        // Read fresh contexts only after widget assets and the layout commit
        // together. Rolled-back changes must not publish snapshots.
        $layout->getConnection()->afterCommit(fn () => $this->rebuildLater('layout_id', $layout->id));
    }

    /**
     * A site's theme decides which theme its snapshots are stored under, so a switch leaves every interaction locator
     * pointing at the old one until the pages are rebuilt.
     */
    public function handleSiteSaved(Site $site): void
    {
        if (! $site->wasChanged('theme_id')) {
            return;
        }

        $site->getConnection()->afterCommit(fn () => $this->rebuildLater('site_id', $site->id));
    }

    public function handleDeleted(PageDeleted $event): void
    {
        if (! CapellCore::isPackageInstalled(LayoutBuilderServiceProvider::$packageName)) {
            return;
        }

        try {
            RevokePublicWidgetSnapshotsAction::run($event->page);
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    /**
     * Rebuilds every page it can, then fails with the first fault, so that the job that asked tries again.
     *
     * @throws Throwable
     */
    public function rebuildPagesWhere(string $column, int $value): void
    {
        $types = [Page::class];
        foreach (CapellCore::getPageTypes() as $type) {
            if (is_string($type->model) && is_a($type->model, Model::class, true) && is_a($type->model, Pageable::class, true)) {
                $types[] = $type->model;
            }
        }

        $fault = null;

        foreach (array_unique($types) as $modelClass) {
            $modelClass::query()->where($column, $value)->eachById(function (Model $page) use (&$fault): void {
                try {
                    // A visitor may have come before this ran, and that copy of the page has no button.
                    if ($page instanceof Pageable && $this->rebuildPage($page)) {
                        resolve(CacheInvalidationRegistry::class)->invalidateChangedModel($page);
                        LayoutBuilderHtmlCacheBridge::clearForModelAfterCommit($page);
                    }
                } catch (Throwable $throwable) {
                    $fault ??= $throwable;
                }
            });
        }

        if ($fault instanceof Throwable) {
            throw $fault;
        }
    }

    /** @return bool whether the page has a snapshot it did not have before */
    private function rebuildPage(Pageable $page): bool
    {
        if (! CapellCore::isPackageInstalled(LayoutBuilderServiceProvider::$packageName)) {
            return false;
        }

        if (! $page instanceof Model || $this->isNotPublic($page)) {
            RevokePublicWidgetSnapshotsAction::run($page);

            return false;
        }

        $site = Site::query()->find($page->getAttribute('site_id'));
        if (! $site instanceof Site) {
            return false;
        }

        $layoutIdentifier = $page->getAttribute('layout_id');
        $layout = is_int($layoutIdentifier) ? Layout::query()->find($layoutIdentifier) : null;
        if (! $layout instanceof Layout) {
            $layout = null;
        }

        // Rendering prefers the layout's theme, so the snapshot must be built for the same one.
        $theme = $layout?->theme()->first() ?? $site->theme()->first();
        $isNew = false;

        foreach ($page->translations()->get() as $translation) {
            $language = Language::query()->find($translation->getAttribute('language_id'));
            if (! $language instanceof Language) {
                continue;
            }

            $page->setRelation('translation', $translation);
            $snapshots = RebuildPublicWidgetSnapshotsAction::run(new FrontendRenderContextData($page, $site, $language, $layout, $theme));
            $isNew = $isNew || array_any($snapshots, static fn (PublicWidgetSnapshot $snapshot): bool => $snapshot->wasRecentlyCreated);
        }

        return $isNew;
    }

    /** @param 'id'|'site_id'|'layout_id' $column */
    private function rebuildLater(string $column, int $value): void
    {
        try {
            dispatch(new RebuildPublicWidgetSnapshotsJob($column, $value));
        } catch (Throwable $throwable) {
            // Without a queue worker the job runs here, and its failure must not undo the person's save.
            report($throwable);
        }
    }

    /**
     * Its dates decide, as everywhere else. The state of its review does not: a live page whose next change is a draft
     * or in review stays live. Who may read a page is asked again at each press of a button.
     */
    private function isNotPublic(Model $page): bool
    {
        return (method_exists($page, 'isPending') && $page->isPending())
            || (method_exists($page, 'isExpired') && $page->isExpired())
            || $page->getAttribute('deleted_at') !== null;
    }
}
