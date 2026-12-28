<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * A copy of a layout's areas that keeps their order.
 *
 * The order of the areas is the order of their keys, and MySQL sorts the keys of a JSON object. Each stored area
 * therefore holds its position, as it does in the layout itself. Areas stored without one keep the order the database
 * returns. Give the key the areas are under when they are only a part of the value.
 *
 * @implements CastsAttributes<array<array-key, mixed>|null, array<array-key, mixed>|null>
 */
final readonly class OrderedAreas implements CastsAttributes
{
    private const string POSITION = 'position';

    public function __construct(private ?string $under = null) {}

    #[Override]
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        $decoded = is_string($value) ? json_decode($value, true) : null;

        return is_array($decoded) ? $this->change($decoded, static function (array $areas): array {
            uasort($areas, static fn (mixed $one, mixed $other): int => self::position($one) <=> self::position($other));

            return array_map(static fn (mixed $area): mixed => is_array($area) ? array_diff_key($area, [self::POSITION => true]) : $area, $areas);
        }) : null;
    }

    #[Override]
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return is_array($value) ? json_encode($this->change($value, static function (array $areas): array {
            $position = 0;

            foreach ($areas as $key => $area) {
                $areas[$key] = is_array($area) ? [...$area, self::POSITION => $position] : $area;
                $position++;
            }

            return $areas;
        }), JSON_THROW_ON_ERROR) : null;
    }

    private static function position(mixed $area): int
    {
        $position = is_array($area) ? ($area[self::POSITION] ?? null) : null;

        return is_int($position) ? $position : PHP_INT_MAX;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  callable(array<array-key, mixed>): array<array-key, mixed>  $change
     * @return array<array-key, mixed>
     */
    private function change(array $value, callable $change): array
    {
        if ($this->under === null) {
            return $change($value);
        }

        if (is_array($value[$this->under] ?? null)) {
            $value[$this->under] = $change($value[$this->under]);
        }

        return $value;
    }
}
