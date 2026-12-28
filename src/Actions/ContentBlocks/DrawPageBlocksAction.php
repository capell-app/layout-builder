<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\ContentBlocks;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Support\Cache\PrivateFrontendResponse;
use Capell\Frontend\Support\Render\PublicRenderDataContributorRegistry;
use Capell\Frontend\Support\State\FrontendState;
use Capell\LayoutBuilder\Actions\WidgetExtensions\BuildPublicWidgetPayloadsAction;
use Capell\LayoutBuilder\Actions\WidgetExtensions\RenderPublicWidgetExtensionAction;
use Capell\LayoutBuilder\Support\BuilderBlockPublicRenderDataContributor;
use Capell\LayoutBuilder\Support\ContentBlocks\WithoutVisitor;
use Capell\LayoutBuilder\Support\FullPageAddress;
use Capell\LayoutBuilder\Support\WidgetExtensions\WidgetExtensionRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\View\ComponentAttributeBag;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Draws blocks of a page's own text as visitors see them, for a copy that is made outside the page.
 *
 * Only a block knows which of its fields are words and which are settings, so a copy takes the words from here. A copy
 * is for everybody: a block that is made for the visitor who is asking, or that cannot be drawn, is left out.
 *
 * Needs the page's `translation` in the language asked for.
 *
 * @experimental
 *
 * @method static list<string> run(Model&Pageable $page, array<array-key, mixed> $blocks, Site $site, Language $language)
 */
final class DrawPageBlocksAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly WidgetExtensionRegistry $extensions,
        private readonly BuildPublicWidgetPayloadsAction $payloads,
        private readonly RenderPublicWidgetExtensionAction $extensionRenderer,
        private readonly PublicRenderDataContributorRegistry $contributors,
        private readonly FrontendState $state,
    ) {}

    /**
     * @param  Model&Pageable<Model>  $page
     * @param  array<array-key, mixed>  $blocks
     * @return list<string> the HTML of each block that says something; empty when a block refuses the page to a stranger
     */
    public function handle(Model&Pageable $page, array $blocks, Site $site, Language $language): array
    {
        $address = FullPageAddress::of($page->pageUrl) ?? $site->siteDomain->full_url ?? request()->url();

        return WithoutVisitor::run($address, fn (): array => $this->state->preserving(function () use ($page, $blocks, $site, $language): array {
            $this->state->withSite($site)->withLanguage($language)->withPage($page);
            $context = new FrontendRenderContextData($page, $site, $language, layout: null, theme: null);
            $prepared = $this->contributors->all()['builder_blocks'] ?? null;
            $prepared = $prepared instanceof BuilderBlockPublicRenderDataContributor ? $prepared : null;
            $prepared?->contribute($context);
            $payloads = $this->payloads->buildForSources([$blocks], $context);
            $drawn = [];

            foreach ($blocks as $block) {
                $type = is_array($block) ? $block['type'] ?? null : null;

                if (! is_string($type)) {
                    continue;
                }

                $data = is_array($block['data'] ?? null) ? $block['data'] : [];
                $drawn[] = $this->forEverybody(fn (): string => $this->extensions->definition($type) === null
                    ? RenderContentBlockAction::run($block, ['record' => $page], new ComponentAttributeBag, $prepared?->renderData()->get($page, $type, $data))
                    : $this->extensionRenderer->render($block, $payloads));
            }

            return in_array(null, $drawn, true) ? [] : array_values(array_filter($drawn, static fn (?string $html): bool => trim((string) $html) !== ''));
        }));
    }

    /**
     * @param  callable(): string  $draw
     * @return string|null null when the block ends the page on purpose, such as to ask for a sign-in
     */
    private function forEverybody(callable $draw): ?string
    {
        request()->attributes->remove(PrivateFrontendResponse::ATTRIBUTE);

        try {
            $html = $draw();

            return PrivateFrontendResponse::isMarked(request()) ? '' : $html;
        } catch (HttpResponseException|AuthorizationException|HttpExceptionInterface) {
            return null;
        } catch (Throwable $throwable) {
            // Tests and local development show the fault on the page itself. A copy does without the block.
            report($throwable);

            return '';
        }
    }
}
