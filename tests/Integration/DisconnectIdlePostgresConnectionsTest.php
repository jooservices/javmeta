<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Listeners\DisconnectIdlePostgresConnections;
use App\Listeners\PauseWorkerWhenHardDependencyUnavailable;
use App\Services\Dependencies\DependencyMonitor;
use App\Services\Workers\WorkerIdleTracker;
use Tests\Integration\Support\DatabaseProbeQueueJob;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Carbon;
use Laravel\Horizon\Events\MasterSupervisorLooped;
use Laravel\Horizon\Events\SupervisorLooped;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\Supervisor;
use Mockery;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

final class DisconnectIdlePostgresConnectionsTest extends IntegrationTestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_queue_loop_until_releases_idle_connection_after_healthy_dependency_check(): void
    {
        app()->instance(DependencyMonitor::class, new DependencyMonitor([]));
        app(WorkerIdleTracker::class)->jobFinished();
        Carbon::setTestNow(now()->addSeconds(30));
        $connection = DB::connection('pgsql');
        $backend = $connection->selectOne('SELECT pg_backend_pid() AS pid');
        $backendPid = (int) $backend->pid;
        self::assertNotNull($connection->getRawPdo());

        $listeners = Event::getRawListeners()[Looping::class] ?? [];
        self::assertCount(2, $listeners);
        self::assertSame(PauseWorkerWhenHardDependencyUnavailable::class . '@handle', $listeners[0], 'Laravel discovers the handle() listener once; it must not also be registered by hand.');
        self::assertSame([DisconnectIdlePostgresConnections::class, 'afterQueueLoop'], $listeners[1]);

        $result = app('events')->until(new Looping('redis', 'default'));

        self::assertNull($result);
        self::assertNull($connection->getRawPdo(), 'The worker must release its idle PostgreSQL PDO after all Looping listeners run.');
        $remaining = DB::connection('pgsql')->selectOne('SELECT COUNT(*)::integer AS total FROM pg_stat_activity WHERE pid = ?', [$backendPid]);
        self::assertSame(0, (int) $remaining->total, 'The completed worker connection must no longer be present in pg_stat_activity.');
        DB::disconnect('pgsql');
        self::assertNull($connection->getRawPdo());
    }

    public function test_real_worker_loop_completes_a_database_job_and_releases_its_idle_backend(): void
    {
        app()->instance(DependencyMonitor::class, new DependencyMonitor([]));
        $connection = DB::connection('pgsql');
        $connection->selectOne('SELECT 1');
        self::assertNotNull($connection->getRawPdo());

        $queue = Mockery::mock(QueueContract::class);
        $queue->shouldReceive('getConnectionName')->andReturn('scripted');
        $queue->shouldReceive('pop')->twice()->with('default', 0)
            ->andReturn(new DatabaseProbeQueueJob(), null);
        $manager = Mockery::mock(QueueManager::class);
        $manager->shouldReceive('connection')->twice()->with('scripted')->andReturn($queue);
        $processed = 0;
        $failed = 0;
        Event::listen(\Illuminate\Queue\Events\JobProcessed::class, static function () use (&$processed): void {
            $processed++;
        });
        // JobAttempted is the last event of an attempt and is the one that restarts the idle timer: the thirty seconds
        // must pass after it, as they would after the real last attempt.
        Event::listen(\Illuminate\Queue\Events\JobAttempted::class, static function (): void {
            Carbon::setTestNow(now()->addSeconds(30));
        });
        Event::listen(\Illuminate\Queue\Events\JobFailed::class, static function () use (&$failed): void {
            $failed++;
        });
        $previousPausable = Worker::$pausable;
        Worker::$pausable = false;

        try {
            $worker = new class ($manager, app('events'), app(ExceptionHandler::class), static fn(): bool => false) extends Worker {
                public function sleep($seconds): void {}
            };
            $exitCode = $worker->daemon('scripted', 'default', new WorkerOptions(
                name: 'connection-pool-test',
                force: true,
                stopWhenEmpty: true,
                sleep: 1,
            ));
        } finally {
            Worker::$pausable = $previousPausable;
        }

        self::assertSame(0, $exitCode);
        self::assertSame(1, $processed);
        self::assertSame(0, $failed);
        self::assertGreaterThan(0, DatabaseProbeQueueJob::$backendPid);
        self::assertNull($connection->getRawPdo());
        $remaining = DB::connection('pgsql')->selectOne('SELECT COUNT(*)::integer AS total FROM pg_stat_activity WHERE pid = ?', [DatabaseProbeQueueJob::$backendPid]);
        self::assertSame(0, (int) $remaining->total);
        DB::disconnect('pgsql');
        self::assertNull($connection->getRawPdo());
    }

    public function test_queue_loop_releases_idle_named_postgres_connections_and_keeps_active_transactions(): void
    {
        app(WorkerIdleTracker::class)->jobFinished();
        Carbon::setTestNow(now()->addSeconds(30));
        config([
            'database.connections.pgsql_read' => config('database.connections.pgsql'),
            'database.connections.pgsql_transaction' => config('database.connections.pgsql'),
        ]);

        $idleConnections = [DB::connection('pgsql'), DB::connection('pgsql_read')];
        foreach ($idleConnections as $connection) {
            $connection->selectOne('SELECT 1');
            self::assertNotNull($connection->getRawPdo());
        }
        $transaction = DB::connection('pgsql_transaction');
        $transaction->beginTransaction();
        self::assertSame(0, $idleConnections[0]->transactionLevel());
        self::assertSame(0, $idleConnections[1]->transactionLevel());
        self::assertNotEmpty(app('events')->getListeners(Looping::class));

        try {
            Event::dispatch(new Looping('redis', 'default'));

            foreach ($idleConnections as $connection) {
                self::assertNull($connection->getRawPdo(), 'Connection ' . $connection->getName() . ' should be released before the next job.');
            }
            self::assertNotNull($transaction->getRawPdo());
            self::assertSame(1, $transaction->transactionLevel());
        } finally {
            if ($transaction->transactionLevel() > 0) {
                $transaction->rollBack();
            }
        }
    }

    public function test_scheduler_success_and_failure_events_release_idle_postgres_connections(): void
    {
        $task = Mockery::mock(ScheduledEvent::class);
        $events = [
            new ScheduledTaskFinished($task, 0.1),
            new ScheduledTaskFailed($task, new RuntimeException('scheduled task failed'), 0.1),
        ];

        foreach ($events as $event) {
            $connection = DB::connection('pgsql');
            $connection->selectOne('SELECT 1');
            self::assertNotNull($connection->getRawPdo());

            Event::dispatch($event);

            self::assertNull($connection->getRawPdo());
        }
    }

    public function test_horizon_supervisor_and_master_loops_release_idle_postgres_connections(): void
    {
        self::assertTrue($this->disconnectListenerIsRegistered(SupervisorLooped::class, 'afterHorizonLoop'));
        self::assertTrue($this->disconnectListenerIsRegistered(MasterSupervisorLooped::class, 'afterHorizonLoop'));

        // Invoke the app listener directly: Event::dispatch also runs Horizon's Redis/memory
        // listeners, which terminate or fail against mocked supervisor objects in PHPUnit.
        $listener = app(DisconnectIdlePostgresConnections::class);
        $events = [
            new SupervisorLooped(Mockery::mock(Supervisor::class)),
            new MasterSupervisorLooped(Mockery::mock(MasterSupervisor::class)),
        ];

        foreach ($events as $event) {
            $connection = DB::connection('pgsql');
            $connection->selectOne('SELECT 1');
            self::assertNotNull($connection->getRawPdo());

            $listener->afterHorizonLoop($event);

            self::assertNull(
                $connection->getRawPdo(),
                $event::class . ' must release the idle PDO opened at supervisor boot.',
            );
        }
    }

    public function test_supervisor_reconnects_lazily_after_a_loop_releases_the_idle_connection(): void
    {
        $connection = DB::connection('pgsql');
        $connection->selectOne('SELECT 1');
        self::assertNotNull($connection->getRawPdo());

        app(DisconnectIdlePostgresConnections::class)->afterHorizonLoop(
            new SupervisorLooped(Mockery::mock(Supervisor::class)),
        );
        self::assertNull($connection->getRawPdo());

        $row = $connection->selectOne('SELECT 1 AS ok');
        self::assertNotNull($connection->getRawPdo());
        self::assertSame(1, (int) ($row->ok ?? 0));
    }

    public function test_schedule_work_command_starting_releases_the_boot_postgres_connection(): void
    {
        self::assertTrue($this->disconnectListenerIsRegistered(CommandStarting::class, 'afterScheduleWorkStarted'));

        $connection = DB::connection('pgsql');
        $connection->selectOne('SELECT 1');
        self::assertNotNull($connection->getRawPdo());

        Event::dispatch(new CommandStarting('schedule:work', new ArrayInput([]), new NullOutput()));

        self::assertNull($connection->getRawPdo());
    }

    private function disconnectListenerIsRegistered(string $event, string $method): bool
    {
        $expected = [DisconnectIdlePostgresConnections::class, $method];
        foreach (Event::getRawListeners()[$event] ?? [] as $registered) {
            if ($registered === $expected) {
                return true;
            }
        }

        return false;
    }
}
