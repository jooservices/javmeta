<?php

declare(strict_types=1);

namespace App\Services\Workers;

use InvalidArgumentException;

final class WorkerLayoutBudgetFitter
{
    /**
     * @param array<string, array<string, mixed>> $supervisors
     * @return array<string, array<string, mixed>>|null
     */
    public function fit(array $supervisors, int $processCeiling): ?array
    {
        $names = array_keys($supervisors);
        $count = count($supervisors);

        if ($processCeiling < 0) {
            throw new InvalidArgumentException('Process ceiling cannot be negative.');
        }

        if ($count === 0) {
            return $supervisors;
        }

        $configured = [];
        $demand = 0;

        foreach ($names as $name) {
            // A declared supervisor is worth at least one process.
            $configured[$name] = max(1, (int) $supervisors[$name]['maxProcesses']);
            $demand += $configured[$name];
        }

        if ($demand <= $processCeiling) {
            return $supervisors;
        }

        if ($count > $processCeiling) {
            return null;
        }

        $rest = $processCeiling - $count;
        $weight = [];
        $weightTotal = 0;

        foreach ($names as $name) {
            $weight[$name] = max(0, $configured[$name] - 1);
            $weightTotal += $weight[$name];
        }

        $extra = [];
        $remainder = [];

        foreach ($names as $name) {
            $weightedRest = $rest * $weight[$name];
            $extra[$name] = intdiv($weightedRest, $weightTotal);
            $remainder[$name] = $weightedRest % $weightTotal;
        }

        $left = $rest - array_sum($extra);
        usort($names, static function (string $leftName, string $rightName) use ($remainder, $supervisors): int {
            $remainderOrder = $remainder[$rightName] <=> $remainder[$leftName];
            if ($remainderOrder !== 0) {
                return $remainderOrder;
            }

            $leftQueue = (string) ($supervisors[$leftName]['queue'][0] ?? $leftName);
            $rightQueue = (string) ($supervisors[$rightName]['queue'][0] ?? $rightName);
            $queueOrder = strcmp($leftQueue, $rightQueue);

            return $queueOrder !== 0 ? $queueOrder : strcmp($leftName, $rightName);
        });

        foreach ($names as $name) {
            if ($left > 0) {
                $extra[$name]++;
                $left--;
            }
        }

        foreach (array_keys($supervisors) as $name) {
            $supervisors[$name]['maxProcesses'] = 1 + $extra[$name];
        }

        return $supervisors;
    }
}
