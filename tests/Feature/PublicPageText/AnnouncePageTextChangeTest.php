<?php

declare(strict_types=1);

use Capell\Core\Data\PublicModelWithdrawalData;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\Frontend\Actions\InvalidateDueScheduledPublicationCachesAction;
use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
use Capell\LayoutBuilder\Models\Widget;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\travelTo;

/** @param  list<string>  $widgets  one visible section for each */
function layoutShowing(array $widgets, ?Site $site = null): Layout
{
    return Layout::factory()->create([
        'site_id' => $site?->id,
        'containers' => array_combine($widgets, array_map(static fn (string $key): array => ['widgets' => [['widget_key' => $key]]], $widgets)),
    ]);
}

/**
 * Runs the sweep that Core runs each minute, at 14:00, and returns what it told the packages that keep copies of page text.
 *
 * @return list<string>|null
 */
function announcedAtTwo(): ?array
{
    travelTo('2031-06-01 14:00:00');
    Event::fake([FrontendSurrogateKeysInvalidated::class]);
    InvalidateDueScheduledPublicationCachesAction::run();

    // Only an event without a withdrawal clears by key; the other withdraws the pages that record the widget itself.
    $keys = null;
    Event::assertDispatched(FrontendSurrogateKeysInvalidated::class, static function (FrontendSurrogateKeysInvalidated $event) use (&$keys): bool {
        $keys = $event->withdrawal instanceof PublicModelWithdrawalData ? $keys : $event->surrogateKeys;

        return true;
    });

    return $keys;
}

beforeEach(function (): void {
    travelTo('2031-06-01 12:00:00');
});

it('names the layouts and sites whose page text is hidden when a widget expires', function (): void {
    [$site, $otherSite] = Site::factory()->count(2)->create()->all();
    Widget::factory()->create(['key' => 'page-content', 'component' => WidgetComponentEnum::PageContent->value, 'visible_until' => '2031-06-01 14:00:00']);
    Widget::factory()->create(['key' => 'banner']);
    $hides = layoutShowing(['page-content', 'banner'], $site);
    // The page prints its text itself when nothing else is left to show.
    layoutShowing(['page-content'], $otherSite);
    layoutShowing(['banner'], $otherSite);

    expect(announcedAtTwo())->toBe(['layout-' . $hides->id, 'site-' . $site->id]);
});

it('names every site for a layout they share', function (): void {
    $sites = Site::factory()->count(2)->create();
    Widget::factory()->create(['key' => 'page-content', 'component' => WidgetComponentEnum::PageContent->value, 'visible_until' => '2031-06-01 14:00:00']);
    Widget::factory()->create(['key' => 'banner']);
    $shared = layoutShowing(['page-content', 'banner']);

    expect(announcedAtTwo())->toEqualCanonicalizing(['layout-' . $shared->id, ...$sites->map(static fn (Site $site): string => 'site-' . $site->id)]);
});

it('announces a page that prints its text again because the only other widget expired', function (): void {
    $site = Site::factory()->create();
    Widget::factory()->create(['key' => 'page-content', 'component' => WidgetComponentEnum::PageContent->value, 'status' => false]);
    Widget::factory()->create(['key' => 'banner', 'visible_until' => '2031-06-01 14:00:00']);
    $layout = layoutShowing(['page-content', 'banner'], $site);

    expect(announcedAtTwo())->toBe(['layout-' . $layout->id, 'site-' . $site->id]);
});

it('announces nothing when the widget that expires changes no page text', function (): void {
    $site = Site::factory()->create();
    Widget::factory()->create(['key' => 'page-content', 'component' => WidgetComponentEnum::PageContent->value]);
    Widget::factory()->create(['key' => 'article', 'component' => WidgetComponentEnum::PageContent->value, 'visible_until' => '2031-06-01 14:00:00']);
    Widget::factory()->create(['key' => 'banner', 'visible_until' => '2031-06-01 14:00:00']);
    layoutShowing(['page-content', 'article', 'banner'], $site);

    expect(announcedAtTwo())->toBeNull();
});

it('announces nothing for a change to a widget that visitors cannot tell', function (): void {
    $site = Site::factory()->create();
    $widget = Widget::factory()->create(['key' => 'page-content', 'component' => WidgetComponentEnum::PageContent->value]);
    Widget::factory()->create(['key' => 'banner']);
    layoutShowing(['page-content', 'banner'], $site);
    $events = Event::fake([FrontendSurrogateKeysInvalidated::class]);

    $widget->update(['name' => 'Another name']);
    $events->assertNotDispatched(FrontendSurrogateKeysInvalidated::class);

    $widget->update(['status' => false]);
    $events->assertDispatchedTimes(FrontendSurrogateKeysInvalidated::class, 1);
});

it('announces a new widget for a key whose old one is gone, since the text no longer counts as hidden', function (): void {
    $site = Site::factory()->create();
    Widget::factory()->create(['key' => 'banner']);
    $layout = layoutShowing(['gone', 'banner'], $site);
    $events = Event::fake([FrontendSurrogateKeysInvalidated::class]);

    Widget::factory()->create(['key' => 'gone']);

    $events->assertDispatched(static fn (FrontendSurrogateKeysInvalidated $event): bool => $event->surrogateKeys === ['layout-' . $layout->id, 'site-' . $site->id]);
});
