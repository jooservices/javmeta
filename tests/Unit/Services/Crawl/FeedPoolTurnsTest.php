<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Crawl;

use App\Services\Crawl\FeedPoolTurns;
use PHPUnit\Framework\TestCase;

final class FeedPoolTurnsTest extends TestCase
{
    /** @var list<string> */
    private array $order = [];

    public function test_queues_take_one_row_per_turn_until_the_rows_are_used(): void
    {
        $result = FeedPoolTurns::share(5, 0, ['a' => 10, 'b' => 10], $this->due(['a' => 10, 'b' => 10]));

        self::assertSame(['a', 'b', 'a', 'b', 'a'], $this->order);
        self::assertSame(['dispatched' => 5, 'stop_reasons' => ['a' => 'global_cap', 'b' => 'global_cap']], $result);
    }

    public function test_an_empty_queue_and_a_full_queue_leave_their_share_to_the_others(): void
    {
        $result = FeedPoolTurns::share(6, 0, ['empty' => 10, 'full' => 0, 'filling' => 1, 'open' => 10], $this->due(['filling' => 9, 'open' => 9]));

        self::assertSame(['filling', 'open', 'open', 'open', 'open', 'open'], $this->order);
        self::assertSame(['empty' => 'no_due_rows', 'full' => 'depth', 'filling' => 'depth', 'open' => 'global_cap'], $result['stop_reasons']);
    }

    public function test_each_run_starts_with_the_next_queue(): void
    {
        foreach (range(0, 3) as $earlierRuns) {
            FeedPoolTurns::share(1, $earlierRuns, ['a' => 1, 'b' => 1, 'c' => 1], $this->due(['a' => 9, 'b' => 9, 'c' => 9]));
        }

        self::assertSame(['a', 'b', 'c', 'a'], $this->order);
    }

    public function test_the_run_ends_when_no_queue_can_take_a_row(): void
    {
        $result = FeedPoolTurns::share(100, 0, ['a' => 10, 'b' => 10], $this->due(['a' => 2]));

        self::assertSame(['dispatched' => 2, 'stop_reasons' => ['a' => 'no_due_rows', 'b' => 'no_due_rows']], $result);
    }

    public function test_nothing_is_dispatched_without_rows_or_without_queues(): void
    {
        self::assertSame(['dispatched' => 0, 'stop_reasons' => ['a' => 'global_cap']], FeedPoolTurns::share(0, 0, ['a' => 10], $this->due(['a' => 1])));
        self::assertSame(['dispatched' => 0, 'stop_reasons' => []], FeedPoolTurns::share(5, 3, [], $this->due([])));
        self::assertSame([], $this->order);
    }

    /** @param array<string, int> $rows */
    private function due(array $rows): callable
    {
        return function (string $queue) use (&$rows): ?string {
            if (($rows[$queue] ?? 0) === 0) {
                return 'no_due_rows';
            }
            $rows[$queue]--;
            $this->order[] = $queue;

            return null;
        };
    }
}
