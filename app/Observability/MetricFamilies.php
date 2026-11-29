<?php

declare(strict_types=1);

namespace App\Observability;

/** The metric families of obs:publish-metrics and whether each is switched on. */
final class MetricFamilies
{
    public const NAMES = ['fetch', 'queue', 'workers', 'politeness', 'feed', 'host', 'quality', 'browser'];

    public static function enabled(string $family): bool
    {
        return (bool) config("javmeta_observability.families.{$family}", true);
    }

    /**
     * @template T
     * @param  callable(): list<T>  $points
     * @return list<T>
     */
    public static function when(string $family, callable $points): array
    {
        return self::enabled($family) ? $points() : [];
    }
}
