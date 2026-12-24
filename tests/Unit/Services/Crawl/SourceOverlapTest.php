<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Crawl;

use App\Services\Crawl\SourceOverlap;
use PHPUnit\Framework\TestCase;

final class SourceOverlapTest extends TestCase
{
    /** AC3 */
    public function test_the_overlap_of_two_sources_matches_the_known_overlap_of_the_sampled_codes(): void
    {
        // 100 codes: alpha has all of them, beta has 40 of them, gamma has 2 of them.
        $sample = [];
        for ($movie = 1; $movie <= 100; $movie++) {
            $sample[$movie] = ['alpha', ...($movie <= 40 ? ['beta'] : []), ...($movie <= 2 ? ['gamma'] : [])];
        }

        $overlap = (new SourceOverlap())->estimate($sample);

        self::assertSame(['sampled' => 100, 'only_here' => 0.6, 'shared_with' => ['beta' => 0.4, 'gamma' => 0.02]], $overlap['alpha']);
        self::assertSame(['sampled' => 40, 'only_here' => 0.0, 'shared_with' => ['alpha' => 1.0, 'gamma' => 0.05]], $overlap['beta']);
    }

    public function test_too_few_sampled_codes_give_no_figure(): void
    {
        $overlap = (new SourceOverlap())->estimate(array_fill(1, SourceOverlap::MINIMUM_SAMPLE - 1, ['tiny']));

        self::assertSame(['sampled' => SourceOverlap::MINIMUM_SAMPLE - 1, 'only_here' => null, 'shared_with' => []], $overlap['tiny']);
    }
}
