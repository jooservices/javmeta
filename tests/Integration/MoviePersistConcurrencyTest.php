<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Models\Movie;
use App\Models\Performer;
use Illuminate\Support\Facades\DB;

/**
 * Crawl workers persist movies that credit the same people at the same time (JOOXCR-291). The performers share a name,
 * so every persist also writes review candidates and marks the others for review. PostgreSQL counts the deadlocks it
 * resolves, so a deadlock that a retry would hide still fails this test.
 */
final class MoviePersistConcurrencyTest extends IntegrationTestCase
{
    private const WORKERS = 4;

    private const MOVIES_PER_WORKER = 15;

    public function test_ac1_workers_that_share_a_cast_never_deadlock_and_lose_nothing(): void
    {
        $this->runWorkers(1, 1);
        $before = $this->deadlocks();

        $outputs = $this->runWorkers(self::WORKERS, self::MOVIES_PER_WORKER);

        self::assertSame(array_fill(0, self::WORKERS, 'done'), $outputs);
        self::assertSame($before, $this->deadlocks(), 'PostgreSQL had to resolve a deadlock between movie persists.');
        self::assertSame(self::WORKERS * self::MOVIES_PER_WORKER, Movie::query()->count());
        self::assertSame(8, Performer::query()->count());
        self::assertSame(8, Performer::query()->where('needs_review', true)->count(), 'Every look-alike must be marked for review.');
        self::assertSame(self::WORKERS * self::MOVIES_PER_WORKER * 8, DB::table('movie_performers')->count());
    }

    /** @return list<string> */
    private function runWorkers(int $workers, int $movies): array
    {
        $processes = [];
        for ($worker = 0; $worker < $workers; $worker++) {
            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, 'tests/Integration/Support/persist-shared-cast.php', (string) $worker, (string) $movies],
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
            $outputs[] = substr(trim((string) stream_get_contents($pipe)), -600);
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
