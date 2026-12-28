<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\ContentBlocks;

use Capell\Frontend\Support\Render\PublicViewQueryCapture;
use Capell\Frontend\Support\Render\PublicViewQueryGuard;
use Closure;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\View\Factory;
use Livewire\Blaze\Runtime\BlazeRuntime;
use Livewire\Mechanisms\ExtendBlade\ExtendBlade;

/**
 * What the view layer holds while a page is being drawn.
 *
 * When a view fails, Laravel forgets the sections, stacks, slots and components of the whole page, not only those of
 * the view that failed. Putting back what was held before the block started lets the rest of the page be drawn as if
 * the block were not there.
 */
final readonly class ViewRenderState
{
    /** Every property of the view factory that drawing a view changes. */
    public const array FACTORY_PROPERTIES = [
        'renderCount', 'renderedOnce',
        'sections', 'sectionStack',
        'pushes', 'prepends', 'pushStack',
        'componentStack', 'componentData', 'currentComponentData', 'slots', 'slotStack',
        'fragments', 'fragmentStack',
        'loopsStack', 'translationReplacements',
    ];

    private const array BLAZE_PROPERTIES = ['dataStack', 'slotsStack'];

    /** @param list<array{object|class-string, string, mixed}> $values */
    private function __construct(private array $values) {}

    public static function capture(): self
    {
        $values = [];

        foreach (self::holders() as [$holder, $properties]) {
            foreach ($properties as $property) {
                if (property_exists($holder, $property)) {
                    $values[] = [$holder, $property, self::read($holder, $property)];
                }
            }
        }

        return new self($values);
    }

    /** How many database queries the page's views have run so far, while that is watched. */
    public static function queryCount(): int
    {
        return count(self::queries()?->all() ?? []);
    }

    /**
     * Does work that no view asked for while the page is being drawn. Its queries, such as those of a cache or a log that
     * is kept in the database, do not count as the page's own, or Frontend would refuse the whole page.
     *
     * @param  Closure(): void  $work
     */
    public static function uncounted(Closure $work): void
    {
        $queries = self::queries();
        $counted = $queries instanceof PublicViewQueryCapture ? self::read($queries, 'queries') : null;

        try {
            $work();
        } finally {
            if ($queries instanceof PublicViewQueryCapture) {
                self::write($queries, 'queries', $counted);
            }
        }
    }

    public function restore(): void
    {
        foreach ($this->values as [$holder, $property, $value]) {
            self::write($holder, $property, $value);
        }
    }

    /** @return list<array{object|class-string, list<string>}> */
    private static function holders(): array
    {
        $holders = [];
        $factory = resolve(ViewFactory::class);

        if ($factory instanceof Factory) {
            $holders[] = [$factory, self::FACTORY_PROPERTIES];
        }

        if (class_exists(BlazeRuntime::class) && app()->resolved(BlazeRuntime::class)) {
            $holders[] = [resolve(BlazeRuntime::class), self::BLAZE_PROPERTIES];
        }

        if (class_exists(ExtendBlade::class)) {
            $holders[] = [ExtendBlade::class, ['livewireComponents']];
        }

        $queries = self::queries();

        if ($queries instanceof PublicViewQueryCapture) {
            $holders[] = [$queries, ['queries']];
        }

        return $holders;
    }

    private static function queries(): ?PublicViewQueryCapture
    {
        $guard = resolve(PublicViewQueryGuard::class);

        if (! $guard->isActive() || ! property_exists($guard, 'capture')) {
            return null;
        }

        $capture = self::read($guard, 'capture');

        return $capture instanceof PublicViewQueryCapture ? $capture : null;
    }

    /** @param object|class-string $holder */
    private static function read(object|string $holder, string $property): mixed
    {
        return is_object($holder)
            ? Closure::bind(fn (): mixed => $this->{$property}, $holder, $holder::class)()
            : Closure::bind(static fn (): mixed => self::${$property}, null, $holder)();
    }

    /** @param object|class-string $holder */
    private static function write(object|string $holder, string $property, mixed $value): void
    {
        is_object($holder)
            ? Closure::bind(function () use ($property, $value): void {
                $this->{$property} = $value;
            }, $holder, $holder::class)()
            : Closure::bind(static function () use ($property, $value): void {
                static::${$property} = $value;
            }, null, $holder)();
    }
}
