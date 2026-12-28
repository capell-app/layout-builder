<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Rollback;

use Capell\Admin\Support\Activity\Readable\ReadableChanges;
use Capell\Admin\Support\EventSourcing\PageVersionChangeSummary;
use Capell\Admin\Support\EventSourcing\RollbackChangeSetMapper;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\EventSourcing\Rollback\VersionComparisonData;
use Capell\Core\EventSourcing\Support\PageChangeNote;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Support\StoredJson;

/**
 * The line History shows for one save in the visual editor. When another page or layout shows what changed too, the line
 * says so, and the version cannot be restored from this page.
 */
final readonly class EditorChangeNote
{
    public function __construct(
        private RollbackService $history,
        private RollbackChangeSetMapper $mapper,
        private ReadableChanges $readable,
        private PageVersionChangeSummary $summary,
        private LayoutContentSharing $sharing,
    ) {}

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function for(Page $page, array $before, array $after): PageChangeNote
    {
        $fields = $this->mapper->comparisonToChangeSet(new VersionComparisonData(0, 0, $this->history->diffStates($before, $after)), '', '')->fields;
        ['fields' => $names, 'sentences' => $sentences] = $this->summary->of($this->readable->from($fields, Page::class));
        $label = $names === [] && $sentences === [] ? null : $this->summary->summary($names, array_values(array_unique($sentences)));
        $shared = $this->shared($page, $before[LayoutContentPageStateContributor::KEY] ?? null, $after[LayoutContentPageStateContributor::KEY] ?? null);

        return $shared === null
            ? new PageChangeNote($label)
            : new PageChangeNote(implode('. ', array_filter([$label, $shared])), isRestorable: false);
    }

    /** Null when only this page shows what changed. */
    private function shared(Page $page, mixed $before, mixed $after): ?string
    {
        if (! is_array($before) || ! is_array($after) || ! is_numeric($after['layout_id'] ?? null) || ! is_numeric($before['layout_id'] ?? null) || (int) $before['layout_id'] !== (int) $after['layout_id'] || StoredJson::same($before, $after)) {
            return null;
        }

        $layoutId = (int) $after['layout_id'];
        $layouts = [$layoutId];
        $then = array_column(is_array($before['widgets'] ?? null) ? $before['widgets'] : [], null, 'id');

        foreach (is_array($after['widgets'] ?? null) ? $after['widgets'] : [] as $widget) {
            $id = is_array($widget) && is_numeric($widget['id'] ?? null) ? (int) $widget['id'] : 0;

            // One that was only placed here did not change on the other layouts.
            if (is_array($widget) && isset($then[$id]) && ! StoredJson::same($then[$id], $widget)) {
                $layouts = [...$layouts, ...$this->sharing->otherLayouts($layoutId, is_string($widget['key'] ?? null) ? $widget['key'] : '')];
            }
        }

        $layouts = array_values(array_unique($layouts));
        $pages = $this->sharing->otherPages($page, $layouts);

        return match (true) {
            $pages > 0 => trans_choice('capell-layout-builder::history.shared', $pages + 1),
            count($layouts) > 1 => (string) __('capell-layout-builder::history.shared_with_layout'),
            default => null,
        };
    }
}
