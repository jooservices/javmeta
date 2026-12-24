<?php

declare(strict_types=1);

namespace App\Services\Crawl;

/**
 * Shares the rows of one lane between its queues, one row per turn, so that no queue can use the whole budget while
 * another one has due rows. A queue that is full or has nothing to claim drops out and leaves its share to the others.
 */
final class FeedPoolTurns
{
    /**
     * @param int $rows rows the lane may dispatch in this run
     * @param int $earlierRuns runs of the lane before this one; each run starts with the next queue, so a run with fewer
     *                         rows than queues, or a source with one free request, does not always serve the same queue
     * @param array<string, int> $capacities queue => rows it can still take, in turn order
     * @param callable(string): ?string $dispatchNext dispatches one row of the queue; returns why it could not, or null
     * @return array{dispatched: int, stop_reasons: array<string, string>} the reasons keep the order of $capacities
     */
    public static function share(int $rows, int $earlierRuns, array $capacities, callable $dispatchNext): array
    {
        if ($capacities === []) {
            return ['dispatched' => 0, 'stop_reasons' => []];
        }

        $offset = $earlierRuns % count($capacities);
        $open = [...array_slice($capacities, $offset, null, true), ...array_slice($capacities, 0, $offset, true)];
        $stopReasons = array_fill_keys(array_keys($capacities), 'global_cap');
        $dispatched = 0;
        while ($open !== [] && $dispatched < $rows) {
            $queue = array_key_first($open);
            $capacity = $open[$queue];
            unset($open[$queue]);
            $stopReason = $capacity > 0 ? $dispatchNext($queue) : 'depth';
            if ($stopReason !== null) {
                $stopReasons[$queue] = $stopReason;
                continue;
            }

            $dispatched++;
            $open[$queue] = $capacity - 1;
        }

        return ['dispatched' => $dispatched, 'stop_reasons' => $stopReasons];
    }
}
