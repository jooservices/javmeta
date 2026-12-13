<?php

declare(strict_types=1);

namespace Tests\Unit\Workers;

use App\Services\Workers\WorkerLayoutBudgetFitter;
use InvalidArgumentException;
use Tests\TestCase;

final class WorkerLayoutBudgetFitterTest extends TestCase
{
    public function test_layout_that_already_fits_is_returned_unchanged(): void
    {
        $supervisors = $this->productionFixture();
        $fitter = new WorkerLayoutBudgetFitter();

        self::assertSame($supervisors, $fitter->fit($supervisors, 57));
        self::assertSame($supervisors, $fitter->fit($supervisors, 100));
    }

    public function test_ceiling_of_forty_returns_the_deterministic_fitted_map(): void
    {
        $supervisors = $this->productionFixture();
        $expected = $supervisors;

        foreach ([
            'crawler-detail',
            'crawler-gallery',
            'crawler-listing',
            'api-observability',
            'crawler-performer_detail',
            'crawler-performer_listing',
            'crawler-search',
        ] as $name) {
            $expected[$name]['maxProcesses'] = 4;
        }
        $expected['crawler-browser_detail']['maxProcesses'] = 2;
        $expected['crawler-browser_gallery']['maxProcesses'] = 2;
        $expected['crawler-browser_listing']['maxProcesses'] = 1;
        $expected['crawler-browser_performer_detail']['maxProcesses'] = 1;
        $expected['crawler-browser_performer_listing']['maxProcesses'] = 1;

        $fitted = (new WorkerLayoutBudgetFitter())->fit($supervisors, 40);

        self::assertSame($expected, $fitted);
        self::assertSame(40, $this->totalProcesses($fitted));
    }

    public function test_ceiling_of_fifty_six_returns_fifty_six_with_one_direct_supervisor_at_five(): void
    {
        $supervisors = $this->productionFixture();
        $fitted = (new WorkerLayoutBudgetFitter())->fit($supervisors, 56);

        self::assertNotNull($fitted);
        self::assertSame(56, $this->totalProcesses($fitted));

        foreach ($fitted as $name => $supervisor) {
            self::assertGreaterThanOrEqual(1, $supervisor['maxProcesses']);
            self::assertLessThanOrEqual($supervisors[$name]['maxProcesses'], $supervisor['maxProcesses']);
        }

        $directSupervisors = [
            'crawler-detail',
            'crawler-gallery',
            'crawler-listing',
            'api-observability',
            'crawler-performer_detail',
            'crawler-performer_listing',
            'crawler-search',
        ];
        $atFive = array_values(array_filter(
            $directSupervisors,
            static fn(string $name): bool => $fitted[$name]['maxProcesses'] === 5,
        ));

        self::assertSame(['crawler-search'], $atFive);
        self::assertSame(6, count(array_filter(
            $directSupervisors,
            static fn(string $name): bool => $fitted[$name]['maxProcesses'] === 6,
        )));
    }

    public function test_ceiling_equal_to_supervisor_count_gives_each_one_process(): void
    {
        $fitted = (new WorkerLayoutBudgetFitter())->fit($this->productionFixture(), 17);

        self::assertNotNull($fitted);
        self::assertSame(17, $this->totalProcesses($fitted));
        self::assertSame([1], array_values(array_unique(array_column($fitted, 'maxProcesses'))));
    }

    public function test_zero_process_supervisor_is_treated_as_one_when_fitting(): void
    {
        $supervisors = [
            'zero' => ['maxProcesses' => 0],
            'six' => ['maxProcesses' => 6],
        ];
        $fitted = (new WorkerLayoutBudgetFitter())->fit($supervisors, 2);

        self::assertSame(1, $fitted['zero']['maxProcesses']);
        self::assertSame(1, $fitted['six']['maxProcesses']);
        self::assertSame(2, $this->totalProcesses($fitted));
    }

    public function test_ceiling_below_supervisor_count_returns_null(): void
    {
        self::assertNull((new WorkerLayoutBudgetFitter())->fit($this->productionFixture(), 16));
    }

    public function test_zero_ceiling_fits_only_an_empty_map(): void
    {
        $fitter = new WorkerLayoutBudgetFitter();

        self::assertNull($fitter->fit($this->productionFixture(), 0));
        self::assertSame([], $fitter->fit([], 0));
    }

    public function test_negative_ceiling_throws_with_the_contract_message(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Process ceiling cannot be negative.');

        (new WorkerLayoutBudgetFitter())->fit([], -1);
    }

    public function test_fitting_is_deterministic(): void
    {
        $supervisors = $this->productionFixture();
        $fitter = new WorkerLayoutBudgetFitter();

        self::assertSame($fitter->fit($supervisors, 40), $fitter->fit($supervisors, 40));
    }

    public function test_fitting_never_inflates_supervisors_already_configured_at_one(): void
    {
        $supervisors = [
            'first' => ['maxProcesses' => 1],
            'second' => ['maxProcesses' => 1],
        ];

        self::assertSame($supervisors, (new WorkerLayoutBudgetFitter())->fit($supervisors, 100));
    }

    public function test_other_supervisor_keys_survive_fitting_unchanged(): void
    {
        $supervisors = $this->productionFixture();
        $fitted = (new WorkerLayoutBudgetFitter())->fit($supervisors, 40);

        self::assertNotNull($fitted);
        self::assertSame($supervisors['crawler-detail']['connection'], $fitted['crawler-detail']['connection']);
        self::assertSame($supervisors['crawler-detail']['queue'], $fitted['crawler-detail']['queue']);
        self::assertSame($supervisors['crawler-detail']['balance'], $fitted['crawler-detail']['balance']);
    }

    public function test_string_process_count_is_coerced_to_an_integer(): void
    {
        $supervisors = ['crawler-detail' => ['maxProcesses' => '6']];

        self::assertSame($supervisors, (new WorkerLayoutBudgetFitter())->fit($supervisors, 6));
    }

    public function test_exact_equal_remainders_are_ordered_by_queue_name(): void
    {
        $supervisors = [
            'crawler-detail' => ['maxProcesses' => 5, 'queue' => ['detail']],
            'crawler-gallery' => ['maxProcesses' => 2, 'queue' => ['gallery']],
            'crawler-listing' => ['maxProcesses' => 2, 'queue' => ['listing']],
        ];

        $fitted = (new WorkerLayoutBudgetFitter())->fit($supervisors, 5);

        self::assertSame(3, $fitted['crawler-detail']['maxProcesses']);
        self::assertSame(1, $fitted['crawler-gallery']['maxProcesses']);
        self::assertSame(1, $fitted['crawler-listing']['maxProcesses']);
    }

    public function test_equal_remainders_use_primary_queue_name_before_supervisor_key(): void
    {
        $supervisors = [
            'api-observability' => ['maxProcesses' => 2, 'queue' => ['observability']],
            'crawler-detail' => ['maxProcesses' => 2, 'queue' => ['detail']],
        ];

        $fitted = (new WorkerLayoutBudgetFitter())->fit($supervisors, 3);

        self::assertSame(2, $fitted['crawler-detail']['maxProcesses']);
        self::assertSame(1, $fitted['api-observability']['maxProcesses']);
    }

    public function test_equal_remainders_fall_back_to_supervisor_key_when_queue_is_absent(): void
    {
        $supervisors = [
            'zulu' => ['maxProcesses' => 2],
            'alpha' => ['maxProcesses' => 2],
        ];

        $fitted = (new WorkerLayoutBudgetFitter())->fit($supervisors, 3);

        self::assertSame(1, $fitted['zulu']['maxProcesses']);
        self::assertSame(2, $fitted['alpha']['maxProcesses']);
    }

    public function test_equal_primary_queue_names_use_supervisor_key_as_secondary_order(): void
    {
        $supervisors = [
            'zulu' => ['maxProcesses' => 2, 'queue' => ['same']],
            'alpha' => ['maxProcesses' => 2, 'queue' => ['same']],
        ];

        $fitted = (new WorkerLayoutBudgetFitter())->fit($supervisors, 3);

        self::assertSame(1, $fitted['zulu']['maxProcesses']);
        self::assertSame(2, $fitted['alpha']['maxProcesses']);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function productionFixture(): array
    {
        $fixture = [];
        $processCounts = [
            'crawler-detail' => 6,
            'crawler-gallery' => 6,
            'crawler-listing' => 6,
            'api-observability' => 6,
            'crawler-performer_detail' => 6,
            'crawler-performer_listing' => 6,
            'crawler-search' => 6,
            'crawler-browser_detail' => 2,
            'crawler-browser_gallery' => 2,
            'crawler-browser_listing' => 2,
            'crawler-browser_performer_detail' => 2,
            'crawler-browser_performer_listing' => 2,
            'crawler-retry_detail' => 1,
            'crawler-retry_gallery' => 1,
            'crawler-retry_listing' => 1,
            'crawler-retry_performer_detail' => 1,
            'crawler-retry_performer_listing' => 1,
        ];

        foreach ($processCounts as $name => $maxProcesses) {
            $fixture[$name] = [
                'maxProcesses' => $maxProcesses,
                'connection' => 'redis',
                'queue' => [$name],
                'balance' => false,
            ];
        }

        return $fixture;
    }

    /**
     * @param array<string, array<string, mixed>> $supervisors
     */
    private function totalProcesses(?array $supervisors): int
    {
        self::assertNotNull($supervisors);

        return array_sum(array_map(
            static fn(array $supervisor): int => (int) $supervisor['maxProcesses'],
            $supervisors,
        ));
    }
}
