<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Actions\Fragments;

use Capell\Core\Actions\PublicRead\PageUrlIsPubliclyReadableAction;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\PublicRead\PublicPageReadEligibilityRegistry;
use Capell\LayoutBuilder\Enums\PageReader;
use Closure;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * A part of a page fetched from its own address is as private as the page. The
 * page is asked as a stranger first, then as this visitor when Access Gate is
 * installed. When the rules cannot be read, nobody is served.
 *
 * @method static PageReader run(Model $page, int|string $languageId)
 */
final class ResolvePageReaderAction
{
    use AsFake;
    use AsObject;

    private const string VISITOR_MAY_READ_PAGE = 'capell.access-gate.visitor-may-read-page';

    public function __construct(private readonly PublicPageReadEligibilityRegistry $rules) {}

    public function handle(Model $page, int|string $languageId): PageReader
    {
        if (! $this->rules->hasContributors()) {
            return PageReader::Anyone;
        }

        try {
            $address = $this->address($page, $languageId);

            if (! $address instanceof PageUrl) {
                return PageReader::Nobody;
            }

            if (PageUrlIsPubliclyReadableAction::run($address)) {
                return PageReader::Anyone;
            }

            return $this->visitorMayRead($page, $address) ? PageReader::ThisVisitor : PageReader::Nobody;
        } catch (Throwable $throwable) {
            report($throwable);

            return PageReader::Nobody;
        }
    }

    /** The page's address in the language of the part, or in another language when it is shown there as a fallback. */
    private function address(Model $page, int|string $languageId): ?PageUrl
    {
        $addresses = PageUrl::query()
            ->enabled()
            ->with('siteDomain')
            ->where('pageable_type', $page->getMorphClass())
            ->where('pageable_id', $page->getKey())
            ->where(static function (Builder $query): void {
                $query->whereNull('type')->orWhere('type', '!=', UrlTypeEnum::Redirect);
            })
            ->orderBy('id')
            ->get();

        return $addresses->firstWhere('language_id', $languageId) ?? $addresses->first();
    }

    private function visitorMayRead(Model $page, PageUrl $address): bool
    {
        if (! app()->bound(self::VISITOR_MAY_READ_PAGE)) {
            return false;
        }

        $mayRead = resolve(self::VISITOR_MAY_READ_PAGE);

        return $mayRead instanceof Closure
            && $mayRead(request(), $address->fullUrl(), $page->getMorphClass(), $page->getKey()) === true;
    }
}
