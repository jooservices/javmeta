<?php

declare(strict_types=1);

namespace App\Services\Crawl;

/** Estimates, from a random sample of movies (one per canonical code), which share of a source's movies other sources also have. */
final class SourceOverlap
{
    /** Below this many sampled movies of a source a share says too little and is left unknown. */
    public const MINIMUM_SAMPLE = 30;

    /**
     * @param array<int, list<string>> $sample the sources of each sampled movie
     * @return array<string, array{sampled: int, only_here: float|null, shared_with: array<string, float>}> shares from 0 to 1, largest first
     */
    public function estimate(array $sample): array
    {
        $sampled = [];
        $onlyHere = [];
        $shared = [];
        foreach ($sample as $sources) {
            foreach ($sources as $source) {
                $sampled[$source] = ($sampled[$source] ?? 0) + 1;
                $onlyHere[$source] = ($onlyHere[$source] ?? 0) + (count($sources) === 1 ? 1 : 0);
                foreach (array_diff($sources, [$source]) as $other) {
                    $shared[$source][$other] = ($shared[$source][$other] ?? 0) + 1;
                }
            }
        }

        $overlap = [];
        foreach ($sampled as $source => $count) {
            $enough = $count >= self::MINIMUM_SAMPLE;
            $with = $enough ? array_map(static fn(int $both): float => round($both / $count, 4), $shared[$source] ?? []) : [];
            arsort($with);
            $overlap[(string) $source] = ['sampled' => $count, 'only_here' => $enough ? round($onlyHere[$source] / $count, 4) : null, 'shared_with' => $with];
        }

        return $overlap;
    }
}
