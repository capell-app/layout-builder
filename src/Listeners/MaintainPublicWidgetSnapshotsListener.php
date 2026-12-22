<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Listeners;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Events\PageDeleted;
use Capell\Core\Events\PageSaved;
use Capell\Core\EventSourcing\Enums\PageWorkflowStatus;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageWorkflowState;
use Capell\Core\Models\Site;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\LayoutBuilder\Actions\WidgetSnapshots\RebuildPublicWidgetSnapshotsAction;
use Capell\LayoutBuilder\Actions\WidgetSnapshots\RevokePublicWidgetSnapshotsAction;
use Capell\LayoutBuilder\Jobs\RebuildPublicWidgetSnapshotsJob;
use Capell\LayoutBuilder\LayoutBuilderServiceProvider;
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
            $page = $event->page;
            if (! $page instanceof Model || $this->isNotPublic($page)) {
                RevokePublicWidgetSnapshotsAction::run($page);

                return;
            }

            $site = Site::query()->find($page->getAttribute('site_id'));
            if (! $site instanceof Site) {
                return;
            }

            $layoutIdentifier = $page->getAttribute('layout_id');
            $layout = is_int($layoutIdentifier) ? Layout::query()->find($layoutIdentifier) : null;
            if (! $layout instanceof Layout) {
                $layout = null;
            }

            // Rendering prefers the layout's theme, so the snapshot must be built for the same one.
            $theme = $layout?->theme()->first() ?? $site->theme()->first();

            foreach ($page->translations()->get() as $translation) {
                $language = Language::query()->find($translation->getAttribute('language_id'));
                if (! $language instanceof Language) {
                    continue;
                }

                $page->setRelation('translation', $translation);
                RebuildPublicWidgetSnapshotsAction::run(new FrontendRenderContextData($page, $site, $language, $layout, $theme));
            }
        } catch (Throwable $throwable) {
            // Snapshot generation is auxiliary. Publishing ordinary public HTML
            // must remain available if it fails.
            report($throwable);
        }
    }

    public function handleLayoutSaved(Layout $layout): void
    {
        if (! $layout->wasChanged(['containers', 'site_id', 'theme_id'])) {
            return;
        }

        // Read fresh contexts only after widget assets and the layout commit
        // together. Rolled-back changes must not publish snapshots.
        $layout->getConnection()->afterCommit(function () use ($layout): void {
            dispatch(new RebuildPublicWidgetSnapshotsJob('layout_id', $layout->id));
        });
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

        $site->getConnection()->afterCommit(function () use ($site): void {
            dispatch(new RebuildPublicWidgetSnapshotsJob('site_id', $site->id));
        });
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

    public function rebuildPagesWhere(string $column, int $value): void
    {
        try {
            $types = [Page::class];
            foreach (CapellCore::getPageTypes() as $type) {
                if (is_string($type->model) && is_a($type->model, Model::class, true) && is_a($type->model, Pageable::class, true)) {
                    $types[] = $type->model;
                }
            }

            foreach (array_unique($types) as $modelClass) {
                $modelClass::query()->where($column, $value)->eachById(function (Model $page): void {
                    if ($page instanceof Pageable) {
                        $this->handleSaved(new PageSaved($page));
                    }
                });
            }
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    private function isNotPublic(Model $page): bool
    {
        $pageUuid = $page->getAttribute('uuid');
        if (is_string($pageUuid) && $pageUuid !== '') {
            $workflow = PageWorkflowState::query()->where('page_uuid', $pageUuid)->first();
            if ($workflow instanceof PageWorkflowState && $workflow->status !== PageWorkflowStatus::Published) {
                return true;
            }
        }

        return (method_exists($page, 'isPending') && $page->isPending())
            || (method_exists($page, 'isExpired') && $page->isExpired())
            || $page->getAttribute('deleted_at') !== null;
    }
}
