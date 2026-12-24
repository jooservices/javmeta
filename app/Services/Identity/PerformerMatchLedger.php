<?php

declare(strict_types=1);

namespace App\Services\Identity;

/**
 * Remembers, for one match run, the candidates the first pass found reviewable or strong, so the later passes
 * replay them instead of re-reading and re-scoring every candidate. Bounded: past the limit the run is
 * marked incomplete and the later passes fall back to re-reading the candidates.
 */
final class PerformerMatchLedger
{
    public const LIMIT = 2048;

    /** @var list<array{id: int, match: array{strong: bool, reason: string, similarity: float}}> */
    private array $matches = [];

    private bool $complete = true;

    /** @param array{strong: bool, reason: string, similarity: float} $match */
    public function record(int $candidateId, array $match): void
    {
        if (count($this->matches) >= self::LIMIT) {
            $this->complete = false;

            return;
        }

        $this->matches[] = ["id" => $candidateId, "match" => $match];
    }

    public function isComplete(): bool
    {
        return $this->complete;
    }

    /** @return list<array{id: int, match: array{strong: bool, reason: string, similarity: float}}> in candidate order, a candidate that was read twice appears twice */
    public function matches(): array
    {
        return $this->matches;
    }
}
