<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Bridges\HtmlCache;

use Capell\Core\Facades\CapellCore;
use Capell\HtmlCache\Actions\ClearCachedUrlsForModelAction;
use Capell\HtmlCache\Actions\MarkCachedUrlsForModelStaleAction;
use Capell\HtmlCache\Support\Cache\OutdatedStoredPages;
use Illuminate\Database\Eloquent\Model;

/** Clears cached public pages that show a changed model; nothing when HTML Cache is not available. */
final class LayoutBuilderHtmlCacheBridge
{
    public static function clearForModel(Model $model, bool $refresh): void
    {
        if (! CapellCore::isPackageAvailable('capell-app/html-cache')) {
            return;
        }

        // Its files alone are not enough: before HTML Cache is installed its table is absent, and clearing fails.
        if (! CapellCore::isPackageInstalled('capell-app/html-cache')) {
            return;
        }

        ClearCachedUrlsForModelAction::run($model, refresh: $refresh);
    }

    /** Does the same once the current transaction commits, following how the site refreshes its stored pages. */
    public static function clearForModelAfterCommit(Model $model): void
    {
        $modelId = $model->getKey();

        if (CapellCore::isPackageAvailable('capell-app/html-cache') && CapellCore::isPackageInstalled('capell-app/html-cache') && is_numeric($modelId)) {
            $app = app();

            match (true) {
                // Part of the save itself, so that it does not wait for a queue worker. An older HTML Cache does not bind it.
                $app->bound(OutdatedStoredPages::class) => $app->make(OutdatedStoredPages::class)->modelChanged($model->getMorphClass(), (int) $modelId),
                config('capell-html-cache.invalidation.mode', 'instant') === 'scheduled' => MarkCachedUrlsForModelStaleAction::dispatch($model->getMorphClass(), (int) $modelId)->afterCommit(),
                default => ClearCachedUrlsForModelAction::dispatch($model->getMorphClass(), (int) $modelId)->afterCommit(),
            };
        }
    }
}
