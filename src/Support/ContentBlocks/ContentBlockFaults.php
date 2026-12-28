<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\ContentBlocks;

use Capell\Admin\Support\Widgets\WidgetDiscovery;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Enums\FrontendRenderAudience;
use Capell\Frontend\Exceptions\WidgetLibraryException;
use Capell\Frontend\Support\Cache\PrivateFrontendResponse;
use Capell\Frontend\Support\Cache\PublicPageRenderDataCache;
use Capell\LayoutBuilder\Exceptions\ContentBlockNotShownException;
use Closure;
use ErrorException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Decides what happens to a page when one of its blocks cannot be shown. */
final readonly class ContentBlockFaults
{
    private const int LONGEST_TYPE = 100;

    /** Tests and local development see the fault itself, so nobody releases a broken block without noticing. */
    public function areLoud(): bool
    {
        return app()->environment(['local', 'testing']) === true;
    }

    /**
     * Draws a block so that a fault in it cannot reach the rest of the page. A block that ends the page on purpose, to
     * refuse it, to ask for a sign-in or to say that it is not there, still ends it.
     *
     * @param  Closure(): string  $draw
     * @param  Closure(Throwable): string  $orElse
     */
    public function shield(Closure $draw, Closure $orElse): string
    {
        $state = ViewRenderState::capture();
        $queries = ViewRenderState::queryCount();

        try {
            $html = $draw();

            // Frontend refuses the whole page when a view reads the database, unless it is set to log it only.
            throw_if(
                ViewRenderState::queryCount() > $queries && config('capell-frontend.public_view_query_guard.mode') !== 'log',
                WidgetLibraryException::class,
                'The view of this block reads the database. Load its data before the page is drawn.',
            );

            return $html;
        } catch (Throwable $throwable) {
            $this->endThePageIfAsked($throwable);
            $state->restore();

            return $orElse($throwable);
        }
    }

    /**
     * Leaves the block out of the page: visitors get nothing in its place, a person who previews the page is told.
     *
     * @param  string|null  $name  what the owner calls it, when that is known; it is shown in the preview and never logged
     * @return string what stands where the block would have been
     */
    public function leaveOut(mixed $type, Throwable $fault, ?string $name = null): string
    {
        $type = is_string($type) ? $this->withoutOddCharacters($type) : '';
        $this->keepThePageOutOfStoredPages();
        ViewRenderState::uncounted(fn () => $this->reportOnce($type, $fault));

        return $this->isPreview()
            ? view('capell-layout-builder::components.layout-widgets.block-not-shown', ['name' => $name ?? $this->name($type)])->render()
            : '';
    }

    /**
     * Frontend keeps the data it prepared for a page's blocks until the page changes. When that data lacks a block, it is
     * prepared again, at most once a minute, so the block returns by itself.
     */
    public function prepareThePageAgain(): void
    {
        ViewRenderState::uncounted($this->forgetThePreparedPage(...));
    }

    private function forgetThePreparedPage(): void
    {
        try {
            $context = app()->bound(FrontendContextReader::class) ? resolve(FrontendContextReader::class) : null;
            $page = $context?->page();
            $ids = array_map(
                static fn (?Model $model): int => is_numeric($model?->getKey()) ? (int) $model->getKey() : 0,
                [$page instanceof Model ? $page : null, $context?->site(), $context?->language()],
            );

            if ($page instanceof Model && ! in_array(0, $ids, true) && Cache::add('capell-layout-builder:prepared-again:' . $page::class . ':' . implode(':', $ids), true, now()->addMinute())) {
                resolve(PublicPageRenderDataCache::class)->invalidate($page::class, ...$ids);
            }
        } catch (Throwable) {
            // Without a cache there is nothing to prepare again.
        }
    }

    private function endThePageIfAsked(Throwable $throwable): void
    {
        // Blade wraps what a view throws in an ErrorException, once for each view round it.
        while ($throwable instanceof ErrorException && $throwable->getPrevious() instanceof Throwable) {
            $throwable = $throwable->getPrevious();
        }

        if (! $throwable instanceof HttpResponseException
            && ! $throwable instanceof AuthorizationException
            && ! $throwable instanceof AuthenticationException
            && (! $throwable instanceof HttpExceptionInterface || $throwable->getStatusCode() >= 500)) {
            return;
        }

        $this->keepThePageOutOfStoredPages();

        throw $throwable instanceof AuthenticationException ? $this->askForSignIn($throwable) : $throwable;
    }

    /** The views round the block would wrap an AuthenticationException again and make it a server error. */
    private function askForSignIn(AuthenticationException $exception): Throwable
    {
        try {
            return new HttpResponseException(resolve(ExceptionHandler::class)->render(request(), $exception));
        } catch (Throwable) {
            return new HttpException(401, $exception->getMessage(), $exception);
        }
    }

    /** Once the block works again the page has to show it, so no cache or export may keep the page without it. */
    private function keepThePageOutOfStoredPages(): void
    {
        PrivateFrontendResponse::mark(request());
    }

    private function reportOnce(string $type, Throwable $fault): void
    {
        try {
            $page = app()->bound(FrontendContextReader::class) ? resolve(FrontendContextReader::class)->page() : null;
            $pageType = $page instanceof Model ? $page->getMorphClass() : null;
            $pageKey = $page instanceof Model ? $page->getKey() : null;
            $pageId = is_int($pageKey) || is_string($pageKey) ? $pageKey : null;
            $origin = $fault;
            while ($origin->getPrevious() instanceof Throwable) {
                $origin = $origin->getPrevious();
            }

            // Every visit meets the same fault again. A different fault in the same block is news.
            if (! $this->isNews(implode('|', [$pageType, $pageId, $type, $origin::class, $origin->getFile(), $origin->getLine()]))) {
                return;
            }

            report(new ContentBlockNotShownException($type, $pageType, $pageId, $fault));
        } catch (Throwable) {
            // A log that cannot be written must not take the page down after all.
        }
    }

    private function isNews(string $fault): bool
    {
        try {
            return Cache::add('capell-layout-builder:block-not-shown:' . hash('xxh128', $fault), true, now()->addDay());
        } catch (Throwable) {
            return true;
        }
    }

    private function isPreview(): bool
    {
        return app()->bound(FrontendContextReader::class)
            && resolve(FrontendContextReader::class)->renderPayload()->renderAudience === FrontendRenderAudience::Preview;
    }

    private function name(string $type): string
    {
        if ($type === '') {
            return __('capell-layout-builder::message.block_unknown');
        }

        try {
            $block = resolve(WidgetDiscovery::class)->registeredWidgets()[$type] ?? null;
            $label = $block === null ? null : $block::make()->getLabel();
        } catch (Throwable) {
            $label = null;
        }

        return is_string($label) && $label !== '' ? $label : Str::headline($type);
    }

    private function withoutOddCharacters(string $type): string
    {
        return mb_substr((string) preg_replace('/[^\pL\pN._:\- ]+/u', '', $type), 0, self::LONGEST_TYPE);
    }
}
