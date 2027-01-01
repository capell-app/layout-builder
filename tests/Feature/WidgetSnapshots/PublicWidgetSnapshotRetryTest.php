<?php

declare(strict_types=1);

use Capell\Core\Actions\PageSavedAction;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\EventSourcing\Enums\PageWorkflowStatus;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageWorkflowState;
use Capell\Core\Models\Site;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Frontend\Enums\CacheEnum;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\LayoutBuilder\Jobs\RebuildPublicWidgetSnapshotsJob;
use Capell\LayoutBuilder\Listeners\MaintainPublicWidgetSnapshotsListener;
use Capell\LayoutBuilder\Models\PublicWidgetSnapshot;
use Capell\LayoutBuilder\Support\WidgetExtensions\WidgetExtensionRegistry;
use Capell\LayoutBuilder\Tests\Fixtures\WidgetExtensions\ExampleWidgetExtensionDefinition;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    resolve(WidgetExtensionRegistry::class)->register(ExampleWidgetExtensionDefinition::make());
});

/** @return array{Page, Page, Layout} two pages on one layout that holds a widget with a button */
function snapshotRetryPages(): array
{
    $language = Language::factory()->createOne(['code' => 'en']);
    $site = Site::factory()->createOne(['language_id' => $language->id]);
    $layout = Layout::factory()->site($site)->createOne();
    $pages = [];

    foreach (['First', 'Second'] as $name) {
        $page = Page::factory()->site($site)->layout($layout)
            ->state(['content_structure_override' => ContentStructure::Blocks->value])
            ->withTranslations($language, ['content' => []], contentStructure: ContentStructure::Blocks)
            ->createOne(['name' => $name]);
        PageWorkflowState::query()->updateOrCreate(
            ['page_uuid' => $page->uuid],
            ['status' => PageWorkflowStatus::Published, 'aggregate_version' => 1],
        );
        $pages[] = $page;
    }

    $layout->forceFill(['containers' => ['main' => ['widgets' => [[
        'type' => 'capell-app.slideshow',
        'data' => ['title' => 'With a button', '__capell' => ['instance_id' => 'retry-target', 'state_version' => 2]],
    ]]]]])->saveQuietly();

    return [...$pages, $layout];
}

/** The store refuses the snapshots of one page until it is told to take them. */
function refuseSnapshotsOf(Page $page): Closure
{
    $refused = new ArrayObject([$page->getKey()]);
    PublicWidgetSnapshot::creating(static function (PublicWidgetSnapshot $snapshot) use ($page, $refused): void {
        if (count($refused) > 0 && $snapshot->pageable_id === $page->getKey()) {
            throw new QueryException('testing', 'insert', [], new RuntimeException('The database is busy.'));
        }
    });

    return static function () use ($refused): void {
        $refused->exchangeArray([]);
    };
}

it('fails the job when a page could not get its buttons, so that it is tried again', function (): void {
    // Bug caught: the fault was only logged, the job counted as done, and the button stayed away until a cache clear.
    [$first, $second, $layout] = snapshotRetryPages();
    $accept = refuseSnapshotsOf($first);
    $run = fn () => new RebuildPublicWidgetSnapshotsJob('layout_id', $layout->id)->handle(resolve(MaintainPublicWidgetSnapshotsListener::class));

    expect($run)->toThrow(QueryException::class)
        // One page that fails does not keep the others waiting.
        ->and(PublicWidgetSnapshot::query()->pluck('pageable_id')->all())->toBe([$second->getKey()]);

    $accept();
    $run();

    expect(PublicWidgetSnapshot::query()->whereNotNull('current_key')->pluck('pageable_id')->all())
        ->toEqualCanonicalizing([$first->getKey(), $second->getKey()]);
});

it('keeps the save of a page and makes its buttons later when they cannot be made at once', function (): void {
    [$first] = snapshotRetryPages();
    $accept = refuseSnapshotsOf($first);
    $queue = Queue::fake();
    Exceptions::fake();

    PageSavedAction::run($first);

    Exceptions::assertReported(QueryException::class);
    Queue::assertPushed(RebuildPublicWidgetSnapshotsJob::class, static fn (RebuildPublicWidgetSnapshotsJob $job): bool => $job->column === 'id' && $job->value === $first->getKey());

    $accept();
    $job = $queue->pushed(RebuildPublicWidgetSnapshotsJob::class)->first();
    assert($job instanceof RebuildPublicWidgetSnapshotsJob);
    $job->handle(resolve(MaintainPublicWidgetSnapshotsListener::class));

    expect(PublicWidgetSnapshot::query()->sole()->pageable_id)->toBe($first->getKey());
});

it('keeps the save of a layout when no worker runs and the buttons cannot be made', function (): void {
    [$first, , $layout] = snapshotRetryPages();
    refuseSnapshotsOf($first);
    config()->set('queue.default', 'sync');
    Exceptions::fake();

    $layout->update(['containers' => [...$layout->containers ?? [], 'side' => ['widgets' => []]]]);

    expect($layout->fresh()?->containers)->toHaveKey('side');
    Exceptions::assertReported(QueryException::class);
});

it('has a page drawn again once its buttons exist', function (): void {
    // Bug caught: a visitor came before the job, and the copy of the page without its button was kept.
    [$first, $second, $layout] = snapshotRetryPages();
    $languageId = $first->translations()->firstOrFail()->language_id;
    // Part of the name under which the prepared page is stored, so another number means that it is prepared again.
    $stored = static fn (): mixed => resolve(CapellCacheManager::class)->getFromCache(CacheEnum::publicRenderDataGeneration(Page::class, $first->id, (int) $first->site_id, $languageId)) ?? 0;
    $rebuild = fn () => new RebuildPublicWidgetSnapshotsJob('layout_id', $layout->id)->handle(resolve(MaintainPublicWidgetSnapshotsListener::class));
    $before = $stored();
    CapellCore::forcePackageInstalled('capell-app/html-cache', true);
    Queue::fake();
    // Each page has a stored copy, made while its button was missing.
    $storeBothPages = static function () use ($first, $second): void {
        foreach ([$first, $second] as $page) {
            $url = 'https://buttons.example.test/' . $page->id;
            CachedModelUrl::query()->create(['url' => $url, 'url_hash' => CachedModelUrl::hashUrl($url), 'path' => '/' . $page->id, 'site_id' => $page->site_id, 'cacheable_type' => $page->getMorphClass(), 'cacheable_id' => $page->id, 'cached_at' => now(), 'last_seen_at' => now()]);
        }
    };
    $storeBothPages();

    $rebuild();
    $after = $stored();

    expect($after)->not->toBe($before)
        ->and(CachedModelUrl::query()->count())->toBe(0);

    // Nothing new: the stored copies stay.
    $storeBothPages();
    $rebuild();

    expect($stored())->toBe($after)
        ->and(CachedModelUrl::query()->count())->toBe(2);
});
