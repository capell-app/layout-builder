<?php

declare(strict_types=1);

use Capell\BlockLibrary\Contracts\BlockRenderer;
use Capell\BlockLibrary\Data\BlockDefinitionData;
use Capell\BlockLibrary\Support\BlockRegistry;
use Capell\Frontend\Support\Cache\PrivateFrontendResponse;
use Capell\LayoutBuilder\Exceptions\ContentBlockNotShownException;
use Capell\LayoutBuilder\Support\ContentBlocks\ContentBlockFaults;
use Capell\LayoutBuilder\Support\ContentBlocks\PublicContentBlocks;
use Capell\LayoutBuilder\Support\ContentBlocks\ViewRenderState;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\HtmlString;
use Illuminate\View\Factory;

it('puts back everything that Laravel keeps while it draws a view', function (): void {
    // Drawing a view leaves these as they are. A property on neither list is new in Laravel: decide where it belongs.
    $settled = [
        'engines', 'finder', 'events', 'container', 'shared', 'extensions', 'composers',
        'pathEngineCache', 'normalizedNameCache', 'parentPlaceholder', 'parentPlaceholderSalt', 'macros',
    ];
    $properties = array_map(static fn (ReflectionProperty $property): string => $property->getName(), new ReflectionClass(Factory::class)->getProperties());

    expect(array_values(array_diff($properties, $settled, ViewRenderState::FACTORY_PROPERTIES)))->toBe([])
        ->and(array_values(array_diff(ViewRenderState::FACTORY_PROPERTIES, $properties)))->toBe([]);
});

it('keeps the sections and stacks of the page when a block fails half way', function (): void {
    $view = resolve(Illuminate\Contracts\View\Factory::class);
    $view->startSection('sidebar', 'Words of the page');
    $view->startPush('scripts', 'page.js');
    $view->incrementRender();

    $html = resolve(ContentBlockFaults::class)->shield(function () use ($view): string {
        $view->startSection('sidebar', 'Words of the block');
        $view->startPush('scripts', 'block.js');
        $view->flushState();

        throw new RuntimeException('The block fails.');
    }, static fn (Throwable $fault): string => $fault->getMessage());

    expect($html)->toBe('The block fails.')
        ->and($view->getSection('sidebar'))->toBe('Words of the page')
        ->and($view->yieldPushContent('scripts'))->toBe('page.js');
});

it('leaves a block out, reports it and keeps the page unstored even while the cache is down', function (): void {
    Exceptions::fake();
    Cache::shouldReceive('add')->andThrow(new RuntimeException('The cache is down.'));

    expect(resolve(ContentBlockFaults::class)->leaveOut('cards', new RuntimeException('No view.')))->toBe('');
    Exceptions::assertReported(static fn (ContentBlockNotShownException $exception): bool => $exception->context()['block_type'] === 'cards');
    expect(PrivateFrontendResponse::isMarked(request()))->toBeTrue();
});

it('counts a block as visible when its package draws it, and only when that is safe for visitors', function (bool $drawn, bool $safe, bool $visible): void {
    $renderer = new class implements BlockRenderer
    {
        /** @param array<string, mixed> $state */
        public function render(BlockDefinitionData $definition, array $state = []): Htmlable
        {
            return new HtmlString('Drawn');
        }
    };
    resolve(BlockRegistry::class)->register(new BlockDefinitionData(
        key: 'drawn-block',
        label: 'Drawn',
        description: 'Drawn by its package',
        category: 'content',
        view: 'drawn-block',
        renderer: $drawn ? $renderer::class : null,
        safeForPublicOutput: $safe,
    ));

    expect(resolve(PublicContentBlocks::class)->canBeShown('drawn-block'))->toBe($visible)
        ->and(resolve(PublicContentBlocks::class)->isUnknown('drawn-block'))->toBeFalse()
        ->and(resolve(PublicContentBlocks::class)->isUnknown('drawn-elsewhere'))->toBeTrue();
})->with([
    'drawn by its package' => [true, true, true],
    'not safe for visitors' => [true, false, false],
    'without a renderer' => [false, true, false],
]);
