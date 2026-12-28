<?php

declare(strict_types=1);

namespace Capell\ContentSections\Http\Controllers;

use Capell\ContentSections\Actions\Fragments\RenderPublicSectionFragmentAction;
use Capell\ContentSections\Enums\PublicSectionFragmentOutcome;
use Capell\Core\Support\PublicRead\PublicReadProjectionHeaders;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class PublicSectionFragmentController
{
    public function __invoke(Request $request, string $reference): Response
    {
        $result = RenderPublicSectionFragmentAction::make()->result($reference);
        if ($result->outcome !== PublicSectionFragmentOutcome::Rendered) {
            return response('', $result->outcome->httpStatus());
        }

        $response = response($result->html)->header('Content-Type', 'text/html; charset=UTF-8')->header('X-Robots-Tag', 'noindex');

        if ($result->forThisVisitorOnly) {
            return $response->header('Cache-Control', 'private, no-store');
        }

        // Revalidate on every request: a fragment whose page was gated after publication must not outlive a shared cache copy.
        return PublicReadProjectionHeaders::apply($response, $request, (string) $result->html);
    }
}
