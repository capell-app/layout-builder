<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Http\Controllers;

use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\LayoutBuilder\Capabilities\LayoutBuilderWidgetHost;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Canvas\LayoutCanvasDraftStore;
use Capell\LayoutBuilder\Support\Canvas\LayoutCanvasRenderScope;
use Capell\LayoutBuilder\Support\Canvas\UnsavedPanelValues;
use Capell\LayoutBuilder\Support\ContentRights\WidgetContentAccess;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftPart;
use Capell\LayoutBuilder\Support\EditorDraft\EditorDraftWorld;
use Capell\LayoutBuilder\Support\LayoutContainerVisibility;
use Capell\LayoutBuilder\Support\SharedWidgetAccess;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Renders a page through its real theme, with the signed-in editor's unsaved layout and what they have typed in
 * the panel, for the visual editor canvas. Nothing is stored.
 *
 * @phpstan-import-type PanelValues from UnsavedPanelValues
 */
final class LayoutCanvasController extends BaseController
{
    public function __invoke(string $token, LayoutCanvasDraftStore $drafts, LayoutCanvasRenderScope $scope, EditorDraftWorld $world): Response
    {
        try {
            return $this->draw($token, $drafts, $scope, $world);
        } finally {
            $world->abandon();
        }
    }

    private function draw(string $token, LayoutCanvasDraftStore $drafts, LayoutCanvasRenderScope $scope, EditorDraftWorld $world): Response
    {
        $actor = Filament::auth()->user();
        abort_unless($actor !== null, Response::HTTP_FORBIDDEN);

        $draft = $drafts->get($token);
        abort_unless($draft !== null, Response::HTTP_NOT_FOUND);
        $actorId = $actor->getAuthIdentifier();
        abort_unless((is_int($actorId) || is_string($actorId)) && hash_equals($draft['user_id'], (string) $actorId), Response::HTTP_FORBIDDEN);

        $page = Page::query()->find($draft['page_id']);
        abort_unless($page instanceof Page, Response::HTTP_NOT_FOUND);
        abort_unless(Gate::forUser($actor)->allows('update', $page), Response::HTTP_FORBIDDEN);

        // The widgets, words and pictures the editor saved are in the page's draft.
        if ($draft['in_page_draft']) {
            $world->enter($page, $draft['layout_id'], PageDraft::of($page)?->part(EditorDraftPart::KEY));
        }

        $page->loadMissing(['site.theme', 'site.language', 'translations.language']);
        $site = $page->site;
        abort_unless($site instanceof Site, Response::HTTP_NOT_FOUND);
        abort_unless(SiteAccess::forActor($actor, acrossAssignedSites: true)->can($site), Response::HTTP_FORBIDDEN);

        $language = $site->language;
        $layout = Layout::query()->find($draft['layout_id']);
        // A layout can bring its own theme, and a visitor sees the page in that one, with its stylesheet.
        $theme = $layout->theme ?? $site->theme;
        abort_unless($theme instanceof Theme && $language instanceof Language && $layout instanceof Layout, Response::HTTP_NOT_FOUND);

        // What is hidden still has to be on the canvas to be shown again; the editor marks it there.
        $containers = LayoutContainerVisibility::allShown($draft['containers']);

        $layout->setAttribute('containers', $containers);
        $page->setRelation('layout', $layout);

        $unsaved = $this->unsavedValues($drafts->typed($token)['values'], $actor, $layout, $draft['in_page_draft'] && WidgetContentAccess::allows($actor, $page, $layout));
        $stored = $page->translations->firstWhere('language_id', $language->getKey());
        $words = $stored instanceof Translation ? $unsaved?->pageWords($stored) : null;

        if ($words instanceof Translation) {
            $page->setRelation('translation', $words);
        }

        $response = $scope->run(fn (): Response => resolve(LayoutBuilderWidgetHost::class)->withPreviewWidgets(
            $page,
            $language,
            $containers,
            $draft['assets'],
            fn (): Response => resolve(ThemePreviewRendererInterface::class)->render($theme, $site, $page, $language),
        ), $unsaved, $draft['assets']);

        $response->headers->set('Cache-Control', 'private, no-cache, no-store, must-revalidate');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'self'");
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');

        return $response;
    }

    /**
     * What is typed in the panel, as far as this person may change it at this moment.
     *
     * @param  PanelValues  $values
     */
    private function unsavedValues(array $values, Authenticatable $actor, Layout $layout, bool $mayEditContent): ?UnsavedPanelValues
    {
        if ($values === []) {
            return null;
        }

        return new UnsavedPanelValues($values)->allowedFor(
            $actor,
            // Whoever may change only the content of a widget typed nothing else: the editor took no more from them.
            static fn (Widget $widget): bool => (Gate::forUser($actor)->allows('update', $layout) && SharedWidgetAccess::canChange($actor, $widget))
                || ($mayEditContent && WidgetContentAccess::reachesOnlyOwnSites($actor, $widget)),
            $mayEditContent,
        );
    }
}
