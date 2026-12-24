<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Crawl;

use App\Services\Crawl\FeedRunBudget;
use Tests\TestCase;

final class FeedRunBudgetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-02T12:34:00Z');
    }

    public function test_the_first_run_pays_for_one_interval(): void
    {
        self::assertSame(75, FeedRunBudget::sincePreviousRun(10)->rows(450));
    }

    public function test_irregular_runs_add_up_to_the_limit_without_a_rounding_loss(): void
    {
        $rows = 0;
        foreach ([0, 7, 6, 22, 5, 10, 10] as $wait) {
            $this->travel($wait)->seconds();
            $rows += FeedRunBudget::sincePreviousRun(10)->rows(50);
        }

        // 60 seconds after the first run, 70 seconds are paid: floor(50 * 70 / 60).
        self::assertSame(58, $rows);
    }

    public function test_a_long_gap_pays_one_minute_at_most(): void
    {
        FeedRunBudget::sincePreviousRun(10);
        $this->travel(2)->hours();

        self::assertSame(450, FeedRunBudget::sincePreviousRun(10)->rows(450));
        $this->travel(10)->seconds();
        self::assertSame(75, FeedRunBudget::sincePreviousRun(10)->rows(450));
    }

    public function test_a_shorter_interval_waits_until_the_paid_time_is_over(): void
    {
        FeedRunBudget::sincePreviousRun(60);
        $this->travel(10)->seconds();
        self::assertSame(0, FeedRunBudget::sincePreviousRun(10)->rows(450));
        $this->travel(50)->seconds();
        self::assertSame(75, FeedRunBudget::sincePreviousRun(10)->rows(450));
    }

    public function test_a_manual_run_gets_one_interval_and_leaves_the_scheduled_runs_alone(): void
    {
        FeedRunBudget::sincePreviousRun(10);
        $this->travel(10)->seconds();

        self::assertSame(75, FeedRunBudget::forOneInterval(10)->rows(450));
        self::assertSame(75, FeedRunBudget::forOneInterval(10)->rows(450));
        self::assertSame(75, FeedRunBudget::sincePreviousRun(10)->rows(450));
    }
}
