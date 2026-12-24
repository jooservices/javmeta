<?php

declare(strict_types=1);

namespace App\Services\Crawl;

use Carbon\CarbonImmutable;
use Closure;

/** The request budget and the gap of every source during one feeder run, shared by all queues that feed the source. */
final class FeedSourcePacing
{
    /** @var array<string, int> */
    private array $dispatched = [];

    /**
     * @param array<string, array{waiting: int, started: int, latest_started_at: ?CarbonImmutable}> $activity
     * @param Closure(string): float $gapOf seconds between two requests of a source
     */
    public function __construct(private readonly array $activity, private readonly int $horizonSeconds, private readonly Closure $gapOf) {}

    /** Requests a source may have waiting or started within the horizon. */
    public function budget(string $source): int
    {
        return max(1, (int) floor($this->horizonSeconds / ($this->gapOf)($source)));
    }

    /** @return list<string> sources whose budget is used up */
    public function exhaustedSources(): array
    {
        $exhausted = [];
        foreach (array_keys($this->activity + $this->dispatched) as $source) {
            $source = (string) $source;
            $used = ($this->activity[$source]['waiting'] ?? 0) + ($this->activity[$source]['started'] ?? 0) + ($this->dispatched[$source] ?? 0);
            if ($used >= $this->budget($source)) {
                $exhausted[] = $source;
            }
        }

        return $exhausted;
    }

    /** Counts one more row of the source and returns the seconds its job must wait to keep the gap. */
    public function reserve(string $source): int
    {
        $gap = ($this->gapOf)($source);
        $ahead = ($this->activity[$source]['waiting'] ?? 0) + ($this->dispatched[$source] ?? 0);
        $this->dispatched[$source] = ($this->dispatched[$source] ?? 0) + 1;

        return (int) ceil($this->delayBeforeNextStart($source, $gap) + ($ahead * $gap));
    }

    /** @return array<string, int> rows dispatched in this run by source */
    public function dispatchedBySource(): array
    {
        return $this->dispatched;
    }

    private function delayBeforeNextStart(string $source, float $gap): int
    {
        $latestStartedAt = $this->activity[$source]['latest_started_at'] ?? null;
        if ($latestStartedAt === null) {
            return 0;
        }

        $elapsed = max(0, $latestStartedAt->diffInMicroseconds(now()) / 1_000_000);

        return max(0, (int) ceil($gap - $elapsed));
    }
}
