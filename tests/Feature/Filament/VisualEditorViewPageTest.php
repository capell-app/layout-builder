<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\LayoutBuilder\Filament\Resources\Pages\Pages\VisualEditorPage;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/**
 * A page on a site with English as its own language and German as its second.
 *
 * @param  list<string>  $pageLanguages
 */
function viewPageFixture(array $pageLanguages = ['en']): Page
{
    $languages = ['en' => Language::factory()->english()->create(), 'de' => Language::factory()->german()->create()];
    $site = Site::factory()->language($languages['en'])->withTranslations(
        [$languages['en'], $languages['de']],
        siteDomainData: ['domain' => 'localhost', 'path' => null],
    )->create();
    $layout = Layout::factory()->site($site)->create(['containers' => ['main' => ['widgets' => []]]]);

    return Page::factory()->site($site)->layout($layout)->withTranslations(
        array_map(static fn (string $code): Language => $languages[$code], $pageLanguages),
        slug: 'spring-workshop',
    )->create(['visible_from' => now()->subDay(), 'visible_until' => null]);
}

function viewPageAddress(Page $page, string $languageCode): string
{
    $languageId = Language::query()->where('code', $languageCode)->value('id');

    return PageUrl::query()
        ->where('pageable_id', $page->getKey())
        ->where('pageable_type', $page->getMorphClass())
        ->where('language_id', $languageId)
        ->firstOrFail()
        ->fullUrl();
}

/** @return list<array{href: string, target: string}> */
function viewPageLinks(Testable $editor): array
{
    preg_match_all('/<a\b[^>]*data-layout-builder-action="view-page"[^>]*>/s', $editor->html(), $matches);

    return array_map(static function (string $tag): array {
        preg_match('/\bhref="([^"]*)"/', $tag, $href);
        preg_match('/\btarget="([^"]*)"/', $tag, $target);

        return ['href' => html_entity_decode($href[1] ?? ''), 'target' => $target[1] ?? ''];
    }, $matches[0]);
}

/** The notification the editor sent, as the browser would receive it. */
function viewPageNotification(): Notification
{
    resolve(NotificationMailbox::class)->flush();
    $notifications = new Notifications;
    $notifications->mount();
    $notifications->pullNotifications();

    $notification = $notifications->notifications->last();
    throw_unless($notification instanceof Notification, RuntimeException::class, 'No notification was sent.');

    return $notification;
}

/** @return list<array{url: ?string, newTab: bool}> */
function viewPageNotificationLinks(Notification $notification): array
{
    return array_values(array_map(static function (mixed $action): array {
        throw_unless($action instanceof Action, RuntimeException::class, 'Expected a notification action.');

        return ['url' => $action->getUrl(), 'newTab' => $action->shouldOpenUrlInNewTab()];
    }, $notification->getActions()));
}

it('links a live page from the top bar to its public address in a new tab', function (): void {
    $page = viewPageFixture();

    $links = viewPageLinks(livewire(VisualEditorPage::class, ['record' => $page->getRouteKey()]));

    expect($links)->toBe([['href' => viewPageAddress($page, 'en'), 'target' => '_blank']]);
});

it('offers no link to a page visitors cannot see', function (array $state): void {
    $page = viewPageFixture();
    $page->forceFill($state)->saveQuietly();

    $editor = livewire(VisualEditorPage::class, ['record' => $page->getRouteKey()])
        ->assertDontSeeText(__('capell-admin::button.view_page'));

    expect(viewPageLinks($editor))->toBe([]);
})->with([
    'a draft' => [fn (): array => ['visible_from' => PublishSentinel::draftValue()]],
    'a scheduled page' => [fn (): array => ['visible_from' => now()->addWeek()]],
    'an expired page' => [fn (): array => ['visible_until' => now()->subHour()]],
]);

it('uses the address in the second language for a page written only in that language', function (): void {
    $page = viewPageFixture(['de']);
    // The factory always adds the site's own language, so take that one away again.
    $siteLanguageId = Language::query()->where('code', 'en')->value('id');
    $page->translations()->where('language_id', $siteLanguageId)->delete();
    PageUrl::query()->where('pageable_id', $page->getKey())->where('language_id', $siteLanguageId)->delete();

    $links = viewPageLinks(livewire(VisualEditorPage::class, ['record' => $page->getRouteKey()]));

    expect(viewPageAddress($page, 'de'))->toContain('/de/')
        ->and(array_column($links, 'href'))->toBe([viewPageAddress($page, 'de')]);
});

it('uses the address in the language the editor shows for a page written in both', function (): void {
    $page = viewPageFixture(['de', 'en']);

    $links = viewPageLinks(livewire(VisualEditorPage::class, ['record' => $page->getRouteKey()]));

    expect(array_column($links, 'href'))->toBe([viewPageAddress($page, 'en')]);
});

it('skips an address that is switched off', function (): void {
    $page = viewPageFixture(['en', 'de']);
    $siteLanguageId = Language::query()->where('code', 'en')->value('id');
    PageUrl::query()->where('pageable_id', $page->getKey())->where('language_id', $siteLanguageId)->update(['status' => false]);

    $links = viewPageLinks(livewire(VisualEditorPage::class, ['record' => $page->getRouteKey()]));

    expect(array_column($links, 'href'))->toBe([viewPageAddress($page, 'de')]);
});

it('puts the same link on the published notification', function (): void {
    $page = viewPageFixture();
    $page->forceFill(['visible_from' => PublishSentinel::draftValue()])->saveQuietly();

    $editor = livewire(VisualEditorPage::class, ['record' => $page->getRouteKey()]);
    expect(viewPageLinks($editor))->toBe([]);

    $editor->callAction('publishPage')->assertHasNoActionErrors();

    expect(viewPageNotificationLinks(viewPageNotification()))->toBe([['url' => viewPageAddress($page, 'en'), 'newTab' => true]])
        ->and(array_column(viewPageLinks($editor), 'href'))->toBe([viewPageAddress($page, 'en')]);
});

it('gives no link with a scheduled notification, because the page is not live yet', function (): void {
    $page = viewPageFixture();
    $page->forceFill(['visible_from' => PublishSentinel::draftValue()])->saveQuietly();

    livewire(VisualEditorPage::class, ['record' => $page->getRouteKey()])
        ->callAction('schedulePage', ['publish_at' => now()->addWeek()->toDateTimeString()])
        ->assertHasNoActionErrors();

    $notification = viewPageNotification();

    expect($notification->getTitle())->toBe(__('capell-admin::message.scheduled_publish_notification'))
        ->and(viewPageNotificationLinks($notification))->toBe([]);
});
