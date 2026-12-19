<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Http\Controllers;

use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\LayoutBuilder\Capabilities\LayoutBuilderWidgetHost;
use Capell\LayoutBuilder\Support\Canvas\LayoutCanvasDraftStore;
use Capell\LayoutBuilder\Support\Canvas\LayoutCanvasRenderScope;
use Capell\LayoutBuilder\Support\LayoutContainerVisibility;
use Filament\Facades\Filament;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Renders a page through its real theme, with the signed-in editor's unsaved layout, for the visual editor canvas.
 */
final class LayoutCanvasController extends BaseController
{
    public function __invoke(string $token, LayoutCanvasDraftStore $drafts, LayoutCanvasRenderScope $scope): Response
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

        $page->loadMissing(['site.theme', 'site.language', 'translations.language']);
        $site = $page->site;
        abort_unless($site instanceof Site, Response::HTTP_NOT_FOUND);
        abort_unless(SiteAccess::forActor($actor, acrossAssignedSites: true)->can($site), Response::HTTP_FORBIDDEN);

        $theme = $site->theme;
        $language = $site->language;
        $layout = Layout::query()->find($draft['layout_id']);
        abort_unless($theme instanceof Theme && $language instanceof Language && $layout instanceof Layout, Response::HTTP_NOT_FOUND);

        // A hidden section still has to be on the canvas to be shown again; the editor dims it.
        $containers = array_map(static function (mixed $container): mixed {
            if (is_array($container) && is_array($container['meta'] ?? null) && LayoutContainerVisibility::isHidden($container)) {
                unset($container['meta'][LayoutContainerVisibility::META_KEY]);
            }

            return $container;
        }, $draft['containers']);

        $layout->setAttribute('containers', $containers);
        $page->setRelation('layout', $layout);

        $response = $scope->run(fn (): Response => resolve(LayoutBuilderWidgetHost::class)->withPreviewWidgets(
            $page,
            $language,
            $containers,
            $draft['assets'],
            fn (): Response => resolve(ThemePreviewRendererInterface::class)->render($theme, $site, $page, $language),
        ));

        $response->headers->set('Cache-Control', 'private, no-cache, no-store, must-revalidate');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'self'");
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');

        return $response;
    }
}
