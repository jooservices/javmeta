<?php

declare(strict_types=1);

namespace Tests\Integration\Api\V2;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/** JOOXCR-733: a movie whose code is longer than 64 characters must be countable on real PostgreSQL. */
final class LongMovieCodeViewTest extends DiscoveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        RateLimiter::clear('movies-views');
    }

    public function test_a_view_of_a_movie_with_a_79_character_derived_code_is_counted(): void
    {
        $code = $this->derivedCode();
        $this->movie(2000, $code, 'Derived code movie');

        $this->postJson('/api/v2/movies/' . $code . '/views')->assertCreated()->assertJsonPath('data.count', 1);
        $this->postJson('/api/v2/movies/' . $code . '/views')->assertCreated()->assertJsonPath('data.count', 2);
        $this->getJson('/api/v2/movies/views?codes=' . $code)->assertOk()->assertJsonPath('data.' . $code, 2);
    }

    public function test_a_view_of_a_movie_with_a_short_code_is_still_counted_as_before(): void
    {
        $this->postJson('/api/v2/movies/AAA-001/views')->assertCreated()->assertJsonPath('data.count', 1);
    }

    private function derivedCode(): string
    {
        $code = 'JAVBTC-DERIVED-' . strtoupper(hash('sha256', '/movie/1'));
        self::assertSame(79, strlen($code));

        return $code;
    }
}
