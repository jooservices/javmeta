<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Crawl;

use App\Services\Crawl\FeedSourcePacing;
use Carbon\CarbonImmutable;
use Tests\TestCase;

final class FeedSourcePacingTest extends TestCase
{
    public function test_a_source_with_a_gap_of_ten_seconds_gets_its_budget_and_no_more(): void
    {
        $pacing = new FeedSourcePacing([], 60, static fn(): float => 10.0);
        $delays = [];

        while ($pacing->exhaustedSources() === []) {
            $delays[] = $pacing->reserve('slow');
        }

        self::assertSame([0, 10, 20, 30, 40, 50], $delays);
        self::assertSame(['slow'], $pacing->exhaustedSources());
        self::assertSame(['slow' => 6], $pacing->dispatchedBySource());
    }

    public function test_waiting_and_started_requests_use_the_budget_and_push_the_next_start_back(): void
    {
        $this->travelTo('2026-11-02T12:34:00Z');
        $activity = ['slow' => ['waiting' => 2, 'started' => 3, 'latest_started_at' => CarbonImmutable::now()->subSeconds(4)]];
        $pacing = new FeedSourcePacing($activity, 60, static fn(): float => 10.0);

        self::assertSame([], $pacing->exhaustedSources());
        self::assertSame(26, $pacing->reserve('slow'), 'Six seconds left of the current gap and two jobs ahead.');
        self::assertSame(['slow'], $pacing->exhaustedSources());
    }

    public function test_a_gap_longer_than_the_horizon_still_allows_one_request(): void
    {
        $pacing = new FeedSourcePacing([], 60, static fn(): float => 600.0);

        self::assertSame(1, $pacing->budget('slow'));
    }
}
