<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\HtmlCache\Providers\HtmlCacheServiceProvider;
use Capell\LayoutBuilder\Bridges\HtmlCache\LayoutBuilderHtmlCacheBridge;
use Capell\LayoutBuilder\Models\Widget;
use Illuminate\Support\Facades\DB;

it('looks for the stored pages of a saved widget only while HTML Cache is installed', function (bool $isInstalled): void {
    $widget = Widget::factory()->create();
    CapellCore::forcePackageInstalled(HtmlCacheServiceProvider::$packageName, $isInstalled);
    expect(CapellCore::isPackageAvailable(HtmlCacheServiceProvider::$packageName))->toBeTrue();
    DB::flushQueryLog();
    DB::enableQueryLog();

    LayoutBuilderHtmlCacheBridge::clearForModel($widget, refresh: false);

    $queries = json_encode(DB::getQueryLog(), JSON_THROW_ON_ERROR);
    DB::disableQueryLog();
    expect(str_contains($queries, 'cached_model_urls'))->toBe($isInstalled);
})->with(['installed' => [true], 'in the code base only' => [false]]);
