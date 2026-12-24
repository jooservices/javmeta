<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Models\Movie;
use App\Models\MovieObservation;
use App\Models\Performer;
use App\Models\PerformerSource;
use Illuminate\Support\Facades\DB;

/**
 * A listing job and the detail jobs of the same source store the same new movies and performers at the same time. A failed
 * detail job would request its page again, so neither side may fail, wait in a circle or remove a value.
 */
final class ListedMovieConcurrencyTest extends IntegrationTestCase
{
    private const MOVIES = 40;

    public function test_a_listing_and_a_detail_job_store_the_same_movies_without_a_failure_or_a_deadlock(): void
    {
        $before = $this->deadlocks();

        $outputs = $this->runTogether(['listing', 'detail', 'listing', 'detail']);

        self::assertSame(array_fill(0, 4, 'done'), $outputs);
        self::assertSame($before, $this->deadlocks(), 'PostgreSQL had to resolve a deadlock between a listing and a detail job.');
        self::assertSame(self::MOVIES, Movie::query()->count());
        self::assertSame(self::MOVIES, Movie::query()->whereNotNull('cover_url')->where('maker', 'Maker')->where('needs_review', false)->count());
        self::assertSame(self::MOVIES, Performer::query()->count());
        self::assertSame(self::MOVIES, PerformerSource::query()->count());
        self::assertSame(self::MOVIES * 2, DB::table('movie_performers')->count());
        self::assertSame(0, MovieObservation::query()->where('field', 'cover_url')->whereNull('value')->count());
    }

    /**
     * @param  list<string>  $roles
     * @return list<string>
     */
    private function runTogether(array $roles): array
    {
        $start = (string) (microtime(true) + 3);
        $processes = [];
        foreach ($roles as $role) {
            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, 'tests/Integration/Support/persist-listed-and-detail.php', $role, (string) self::MOVIES, $start],
                [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
                $pipes,
                base_path(),
                [...getenv(), 'JAVMETA_SEARCH_ENABLED' => 'false'],
            );
            self::assertIsResource($process);
            $processes[] = [$process, $pipes[1]];
        }

        $outputs = [];
        foreach ($processes as [$process, $pipe]) {
            $outputs[] = substr(trim((string) stream_get_contents($pipe)), 0, 600);
            fclose($pipe);
            proc_close($process);
        }

        return $outputs;
    }

    private function deadlocks(): int
    {
        // Backends flush their statistics when they exit; clear this session's cached snapshot before reading.
        usleep(1_500_000);
        DB::statement('SELECT pg_stat_clear_snapshot()');

        return (int) DB::selectOne('SELECT deadlocks FROM pg_stat_database WHERE datname = current_database()')->deadlocks;
    }
}
