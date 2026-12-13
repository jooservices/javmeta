<?php

declare(strict_types=1);

namespace Tests\Unit\Workers;

use App\Services\Workers\HorizonWorkerLayout;
use App\Services\Observability\PostgresConnectionUsage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

final class HorizonWorkerLayoutTest extends TestCase
{
    public function test_worker_counts_apply_lane_queue_role_and_hostname_precedence(): void
    {
        config([
            'javmeta_workers.role' => 'main',
            'sentry.node' => 'node.one',
            'javmeta_queues.workers_per_queue' => 2,
            'javmeta_queues.direct_workers_per_queue' => 3,
            'javmeta_queues.browser_workers_per_queue' => 4,
            'javmeta_queues.worker_queue_overrides' => ['listing' => 5],
            'javmeta_queues.worker_node_overrides' => [
                'main' => ['default' => 6, 'browser' => 7, 'queues' => ['search' => 8]],
                'main@node.one' => ['direct' => 9, 'retry' => 10, 'queues' => ['observability' => 3]],
            ],
        ]);

        $supervisors = app(HorizonWorkerLayout::class)->supervisors();

        $this->assertSame(5, $supervisors['crawler-listing']['maxProcesses']);
        $this->assertSame(7, $supervisors['crawler-browser_listing']['maxProcesses']);
        $this->assertSame(9, $supervisors['crawler-search']['maxProcesses']);
        $this->assertSame(['search', 'download_search'], $supervisors['crawler-search']['queue']);
        $this->assertSame(9, $supervisors['crawler-detail']['maxProcesses']);
        $this->assertSame(10, $supervisors['crawler-retry_listing']['maxProcesses']);
        $this->assertSame(3, $supervisors['api-observability']['maxProcesses']);
    }

    public function test_node_overrides_do_not_leak_to_a_different_node(): void
    {
        config([
            'javmeta_workers.role' => 'worker',
            'sentry.node' => 'node.two',
            'javmeta_queues.workers_per_queue' => 2,
            'javmeta_queues.browser_workers_per_queue' => 3,
            'javmeta_queues.worker_node_overrides' => [
                'main' => ['default' => 6],
                'worker@node.one' => ['queues' => ['listing' => 8]],
            ],
        ]);

        $supervisors = app(HorizonWorkerLayout::class)->supervisors();

        $this->assertSame(2, $supervisors['crawler-listing']['maxProcesses']);
        $this->assertSame(3, $supervisors['crawler-browser_listing']['maxProcesses']);
        $this->assertSame(2, $supervisors['crawler-search']['maxProcesses']);
    }

    public function test_every_queue_keeps_at_least_one_worker_after_bad_counts_are_clamped(): void
    {
        config([
            'javmeta_queues.workers_per_queue' => 0,
            'javmeta_queues.direct_workers_per_queue' => 0,
            'javmeta_queues.browser_workers_per_queue' => 0,
            'javmeta_queues.worker_queue_overrides' => ['listing' => 0],
            'javmeta_queues.worker_node_overrides' => ['main' => ['default' => 0, 'queues' => ['search' => 0]]],
        ]);

        $counts = HorizonWorkerLayout::workerCounts(app(HorizonWorkerLayout::class)->supervisors());

        $this->assertNotEmpty($counts);
        $this->assertSame([1], array_values(array_unique($counts)));
    }

    public function test_configured_fleet_worker_count_sums_role_and_node_specific_overrides(): void
    {
        config([
            'javmeta_queues.workers_per_queue' => 1,
            'javmeta_queues.browser_workers_per_queue' => 2,
            'javmeta_queues.retry.workers_per_queue' => 1,
            'javmeta_queues.worker_queue_overrides' => [],
            'javmeta_queues.worker_node_overrides' => [
                'main' => ['default' => 2],
                'worker' => ['default' => 2],
                'worker@node.one' => ['default' => 3],
                'worker@node-two' => ['queues' => ['listing' => 4]],
                'worker@' => ['default' => 5],
                123 => [],
            ],
            'javmeta_queues.postgres_connection_budget.worker_nodes' => 3,
            'javmeta_queues.postgres_connection_budget.primary_nodes' => 1,
            'javmeta_queues.postgres_connection_budget.role_limit' => 200,
            'javmeta_queues.postgres_connection_budget.reserve' => 80,
        ]);

        $workerCount = app(HorizonWorkerLayout::class)->configuredFleetWorkerCount();

        self::assertSame(125, $workerCount);
        self::assertSame(118, app(HorizonWorkerLayout::class)->fittedFleetWorkerCount());
    }

    public function test_fitted_fleet_worker_count_is_120_for_the_production_budget(): void
    {
        $this->configureProductionWorkerLayout(80);
        $layout = app(HorizonWorkerLayout::class);

        self::assertSame(171, $layout->configuredFleetWorkerCount());
        self::assertSame(120, $layout->fittedFleetWorkerCount());
    }

    public function test_fitted_fleet_worker_count_equals_configured_count_when_the_layout_fits(): void
    {
        $this->configureProductionWorkerLayout(80);
        config([
            'javmeta_queues.workers_per_queue' => 1,
            'javmeta_queues.browser_workers_per_queue' => 2,
            'javmeta_queues.retry.workers_per_queue' => 1,
        ]);
        $layout = app(HorizonWorkerLayout::class);

        self::assertSame($layout->configuredFleetWorkerCount(), $layout->fittedFleetWorkerCount());
    }

    public function test_configured_fleet_worker_count_skips_a_role_with_no_nodes(): void
    {
        config([
            'javmeta_queues.horizon_names' => ['listing'],
            'javmeta_queues.browser_names' => [],
            'javmeta_queues.retry_names' => [],
            'javmeta_queues.workers_per_queue' => 3,
            'javmeta_queues.worker_queue_overrides' => [],
            'javmeta_queues.worker_node_overrides' => [],
            'javmeta_queues.postgres_connection_budget.primary_nodes' => 0,
            'javmeta_queues.postgres_connection_budget.worker_nodes' => 2,
            'javmeta_queues.postgres_connection_budget.role_limit' => 5,
            'javmeta_queues.postgres_connection_budget.reserve' => 0,
        ]);

        $layout = app(HorizonWorkerLayout::class);

        self::assertSame(6, $layout->configuredFleetWorkerCount());
        self::assertSame(4, $layout->fittedFleetWorkerCount());
    }

    public function test_configured_fleet_worker_count_rejects_zero_worker_nodes(): void
    {
        config([
            'javmeta_queues.postgres_connection_budget.primary_nodes' => 1,
            'javmeta_queues.postgres_connection_budget.worker_nodes' => 0,
        ]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('PostgreSQL Horizon node counts are invalid.');

        app(HorizonWorkerLayout::class)->configuredFleetWorkerCount();
    }

    public function test_apply_keeps_the_configured_layout_when_it_is_within_budget(): void
    {
        $this->configureProductionWorkerLayout(80);
        config([
            'javmeta_queues.workers_per_queue' => 1,
            'javmeta_queues.browser_workers_per_queue' => 2,
            'javmeta_queues.retry.workers_per_queue' => 1,
        ]);
        Log::spy();
        $layout = app(HorizonWorkerLayout::class);
        $configured = $layout->supervisors();

        $snapshot = $layout->apply();

        self::assertSame($configured, $snapshot['supervisors']);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_effective_layout_returns_the_unfitted_snapshot_and_budget_summary(): void
    {
        $this->configureProductionWorkerLayout(80);
        config([
            'javmeta_queues.workers_per_queue' => 1,
            'javmeta_queues.browser_workers_per_queue' => 2,
            'javmeta_queues.retry.workers_per_queue' => 1,
        ]);
        $layout = app(HorizonWorkerLayout::class);
        $snapshot = $layout->snapshot();
        $defaults = config('horizon.defaults');

        $effective = $layout->effectiveLayout();

        self::assertSame($snapshot, $effective['snapshot']);
        self::assertTrue($effective['summary']['within_budget']);
        self::assertFalse($effective['fitted']);
        self::assertSame(40, $effective['per_node_ceiling']);
        self::assertSame($defaults, config('horizon.defaults'));
    }

    public function test_effective_layout_returns_the_fitted_snapshot_when_demand_exceeds_budget(): void
    {
        $this->configureProductionWorkerLayout(80);

        $effective = app(HorizonWorkerLayout::class)->effectiveLayout();

        self::assertSame(171, $effective['summary']['demand']);
        self::assertSame(120, $effective['summary']['budget_limit']);
        self::assertSame(40, $effective['per_node_ceiling']);
        self::assertTrue($effective['fitted']);
        self::assertSame(40, array_sum(HorizonWorkerLayout::workerCounts($effective['snapshot']['supervisors'])));
    }

    public function test_apply_fits_the_layout_to_the_database_connection_budget(): void
    {
        $defaults = (array) config('horizon.defaults');
        $this->configureProductionWorkerLayout(80);
        Log::spy();

        $snapshot = app(HorizonWorkerLayout::class)->apply();

        self::assertSame(40, array_sum(HorizonWorkerLayout::workerCounts($snapshot['supervisors'])));
        self::assertNotSame($defaults, $snapshot['supervisors']);
        self::assertSame($snapshot['supervisors'], config('horizon.defaults'));
        Log::shouldHaveReceived('warning')->once()->withArgs(static function (string $message, array $context): bool {
            return $message === 'Horizon worker settings exceed the PostgreSQL connection budget; fitting the layout to it.'
                && is_string($context['node'] ?? null)
                && ($context['configured_demand'] ?? null) === 171
                && ($context['budget_limit'] ?? null) === 120
                && ($context['process_ceiling'] ?? null) === 120
                && ($context['per_node_ceiling'] ?? null) === 40
                && ($context['fitted_processes'] ?? null) === 40;
        });
    }

    public function test_apply_refuses_a_budget_that_cannot_hold_one_process_per_supervisor(): void
    {
        $this->configureProductionWorkerLayout(199);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The PostgreSQL connection budget allows 0 worker processes per node, fewer than the 17 Horizon supervisors this node declares.');

        app(HorizonWorkerLayout::class)->apply();
    }

    public function test_apply_writes_the_warning_once_for_the_same_layout(): void
    {
        $this->configureProductionWorkerLayout(80);
        Log::spy();
        $layout = app(HorizonWorkerLayout::class);

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $snapshot = $layout->apply();
        }

        self::assertSame(40, array_sum(HorizonWorkerLayout::workerCounts($snapshot['supervisors'])));
        Log::shouldHaveReceived('warning')->once()->withArgs(static function (string $message, array $context): bool {
            return $message === 'Horizon worker settings exceed the PostgreSQL connection budget; fitting the layout to it.'
                && ($context['configured_demand'] ?? null) === 171
                && ($context['budget_limit'] ?? null) === 120
                && ($context['process_ceiling'] ?? null) === 120
                && ($context['per_node_ceiling'] ?? null) === 40
                && ($context['fitted_processes'] ?? null) === 40;
        });
    }

    public function test_apply_fails_open_and_logs_when_the_cache_write_fails(): void
    {
        $this->configureProductionWorkerLayout(80);
        Cache::shouldReceive('add')->once()->andThrow(new RuntimeException('cache unavailable'));
        Log::shouldReceive('warning')->once()->withArgs(static function (string $message, array $context): bool {
            return $message === 'Horizon worker settings exceed the PostgreSQL connection budget; fitting the layout to it.'
                && ($context['configured_demand'] ?? null) === 171
                && ($context['per_node_ceiling'] ?? null) === 40
                && ($context['fitted_processes'] ?? null) === 40;
        });

        $snapshot = app(HorizonWorkerLayout::class)->apply();

        self::assertSame(40, array_sum(HorizonWorkerLayout::workerCounts($snapshot['supervisors'])));
        self::assertSame($snapshot, config('javmeta_workers.booted_layout'));
    }

    private function configureProductionWorkerLayout(int $reserve): void
    {
        config([
            'cache.default' => 'array',
            'javmeta_workers.role' => 'worker',
            'javmeta_queues.workers_per_queue' => 6,
            'javmeta_queues.direct_workers_per_queue' => null,
            'javmeta_queues.browser_workers_per_queue' => 2,
            'javmeta_queues.retry.workers_per_queue' => 1,
            'javmeta_queues.worker_queue_overrides' => [],
            'javmeta_queues.worker_node_overrides' => [],
            'javmeta_queues.postgres_connection_budget' => [
                'role_limit' => 200,
                'reserve' => $reserve,
                'worker_nodes' => 2,
                'primary_nodes' => 1,
            ],
            'database.default' => 'pgsql',
            'database.connections' => ['pgsql' => ['driver' => 'pgsql']],
        ]);
        Cache::setDefaultDriver('array');
        Cache::store('array')->flush();
        Cache::put('javmeta:postgres:role-connection-limit:pgsql', 200, 300);
        $this->app->instance(PostgresConnectionUsage::class, new PostgresConnectionUsage());
    }
}
