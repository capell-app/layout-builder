<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Jobs;

use Capell\LayoutBuilder\Listeners\MaintainPublicWidgetSnapshotsListener;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Rebuilds the interaction snapshots of every page on one site or one layout, or of one page. A theme switch or layout save can
 * cover many pages, so this runs off the request and is deduplicated until it starts: a second request for the same scope while one is
 * waiting is dropped, because the waiting job reads the pages when it runs. A request made while one is running is kept,
 * because the running job may already have read the pages.
 */
final class RebuildPublicWidgetSnapshotsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    /** @param 'id'|'site_id'|'layout_id' $column */
    public function __construct(
        public readonly string $column,
        public readonly int $value,
    ) {}

    public function uniqueId(): string
    {
        return $this->column . ':' . $this->value;
    }

    public function handle(MaintainPublicWidgetSnapshotsListener $listener): void
    {
        $listener->rebuildPagesWhere($this->column, $this->value);
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('Public widget snapshots were not rebuilt.', [
            'column' => $this->column,
            'value' => $this->value,
            'error' => $exception?->getMessage(),
        ]);
    }
}
