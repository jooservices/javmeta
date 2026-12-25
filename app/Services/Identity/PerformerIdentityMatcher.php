<?php

declare(strict_types=1);

namespace App\Services\Identity;

/** Matches only exact normalized names with a birth date or namespaced cross-link IDs. */
final class PerformerIdentityMatcher
{
    private int $scoredPairs = 0;

    /** Number of candidate pairs actually scored (not replayed from the run ledger) since construction. */
    public function scoredPairs(): int
    {
        return $this->scoredPairs;
    }

    /**
     * Streams the candidates without buffering them: one pass counts the strong matches and the reviewable
     * ones, and `review_candidates` is a lazy generator that re-reads the candidates, so state stays constant
     * however many candidates one source has. Strong matches come first, then weaker reviews, each in
     * candidate order. A single strong match merges and still reports the other candidates for review.
     *
     * @param array{id: int, names: list<string>, birth_dates: list<string>, cross_links: list<array{source: string, id: string}>} $incoming
     * @param array<array-key, array{id: int, names: list<string>, birth_dates: list<string>, cross_links: list<array{source: string, id: string}>}>|\Closure(): iterable<array{id: int, names: list<string>, birth_dates: list<string>, cross_links: list<array{source: string, id: string}>}> $candidates
     *        An array, or a factory returning a fresh iterable each call (read once, or again when a run has more matches than the ledger holds).
     * @return array{strong_count: int, decision: string, candidate_id: int|null, reason: string|null, similarity: float, review_candidates: iterable<array{id: int, reason: string, similarity: float}>}
     */
    public function evaluate(array $incoming, array|\Closure $candidates): array
    {
        $read = static fn(): iterable => $candidates instanceof \Closure ? $candidates() : $candidates;
        $ledger = new PerformerMatchLedger();

        $strongCount = 0;
        $reviewCount = 0;
        $first = null;
        foreach ($read() as $candidate) {
            $match = $this->classify($incoming, $candidate);
            if ($match === null) {
                continue;
            }
            $ledger->record((int) $candidate['id'], $match);
            if ($match['strong']) {
                $strongCount++;
                $first ??= ['id' => $candidate['id'], 'reason' => $match['reason'], 'similarity' => $match['similarity']];
            } else {
                $reviewCount++;
            }
        }

        $merge = $strongCount === 1;
        $reviews = $this->reviews($incoming, $read, $strongCount > 1, $ledger);
        if ($merge) {
            return [
                'decision' => 'merge',
                'strong_count' => $strongCount,
                'candidate_id' => $first['id'],
                'reason' => $first['reason'],
                'similarity' => $first['similarity'],
                'review_candidates' => $reviewCount > 0 ? $reviews : [],
            ];
        }

        return [
            'decision' => $strongCount + $reviewCount === 0 ? 'none' : 'review',
            'strong_count' => $strongCount,
            'candidate_id' => null,
            'reason' => null,
            'similarity' => 0.0,
            'review_candidates' => $strongCount + $reviewCount > 0 ? $reviews : [],
        ];
    }

    /**
     * @param array{id: int, names: list<string>, birth_dates: list<string>, cross_links: list<array{source: string, id: string}>} $incoming
     * @return array{strong: bool, reason: string, similarity: float}|null
     */
    private function classify(array $incoming, array $candidate): ?array
    {
        $this->scoredPairs++;
        $similarity = $this->nameSimilarity($incoming['names'], $candidate['names']);
        $sameCrossLink = $this->sharesCrossLink($incoming['cross_links'], $candidate['cross_links']);
        $incomingBirthDates = array_values(array_unique($incoming['birth_dates']));
        $candidateBirthDates = array_values(array_unique($candidate['birth_dates']));
        $sameBirthDate = count($incomingBirthDates) === 1
            && count($candidateBirthDates) === 1
            && $incomingBirthDates[0] === $candidateBirthDates[0];

        if ($sameCrossLink || ($similarity >= (float) config('performer_identity.merge_name_similarity', 1.0)
            && $similarity === 1.0 && $sameBirthDate)) {
            return [
                'strong' => true,
                'reason' => $sameCrossLink ? 'cross_link' : 'name_and_birth_date',
                'similarity' => $similarity,
            ];
        }

        if ($similarity === 1.0) {
            return [
                'strong' => false,
                'reason' => $sameBirthDate ? 'multiple_exact_name_matches' : 'birth_date_missing_or_conflicting',
                'similarity' => $similarity,
            ];
        }

        if ($similarity >= (float) config('performer_identity.review_name_similarity', 0.82)) {
            return ['strong' => false, 'reason' => 'weak_name_match', 'similarity' => $similarity];
        }

        return null;
    }

    /**
     * @param array{id: int, names: list<string>, birth_dates: list<string>, cross_links: list<array{source: string, id: string}>} $incoming
     * @return \Generator<int, array{id: int, reason: string, similarity: float}>
     */
    private function reviews(array $incoming, \Closure $read, bool $includeStrong, PerformerMatchLedger $ledger): \Generator
    {
        foreach ($includeStrong ? [true, false] : [false] as $strong) {
            foreach ($this->matchesOf($incoming, $read, $ledger) as $entry) {
                $match = $entry['match'];
                if ($match['strong'] === $strong) {
                    yield ['id' => $entry['id'], 'reason' => $strong ? 'multiple_strong_matches' : $match['reason'], 'similarity' => $match['similarity']];
                }
            }
        }
    }

    /**
     * The matches of the first pass in candidate order: replayed from the ledger when it holds them all, else
     * the candidates are read and scored again.
     *
     * @param array{id: int, names: list<string>, birth_dates: list<string>, cross_links: list<array{source: string, id: string}>} $incoming
     * @return iterable<int, array{id: int, match: array{strong: bool, reason: string, similarity: float}}>
     */
    private function matchesOf(array $incoming, \Closure $read, PerformerMatchLedger $ledger): iterable
    {
        if ($ledger->isComplete()) {
            yield from $ledger->matches();

            return;
        }

        foreach ($read() as $candidate) {
            $match = $this->classify($incoming, $candidate);
            if ($match !== null) {
                yield ['id' => (int) $candidate['id'], 'match' => $match];
            }
        }
    }

    public function normalizeName(string $name): string
    {
        $normalized = trim($name);
        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($normalized, \Normalizer::FORM_KC) ?: $normalized;
        }

        $normalized = function_exists('mb_strtolower')
            ? mb_strtolower($normalized, 'UTF-8')
            : strtolower($normalized);
        $normalized = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $normalized) ?? '';
        $tokens = preg_split('/\s+/u', trim($normalized), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        sort($tokens, SORT_STRING);

        return implode(' ', $tokens);
    }

    /** @param list<string> $left @param list<string> $right */
    private function nameSimilarity(array $left, array $right): float
    {
        $left = array_values(array_unique(array_filter(array_map($this->normalizeName(...), $left))));
        $right = array_values(array_unique(array_filter(array_map($this->normalizeName(...), $right))));
        if ($left === [] || $right === []) {
            return 0.0;
        }

        $maximum = 0.0;
        foreach ($left as $leftName) {
            $leftTokens = array_fill_keys(explode(' ', $leftName), true);
            foreach ($right as $rightName) {
                if ($leftName === $rightName) {
                    return 1.0;
                }

                $rightTokens = array_fill_keys(explode(' ', $rightName), true);
                $intersection = count(array_intersect_key($leftTokens, $rightTokens));
                $union = count($leftTokens + $rightTokens);
                $maximum = max($maximum, $intersection / $union);
                $maximum = max($maximum, $this->editSimilarity($leftName, $rightName));
            }
        }

        // Only identical normalized names score 1.0; token overlap alone must stay reviewable.
        return min($maximum, 0.99);
    }

    private function editSimilarity(string $left, string $right): float
    {
        if (! mb_check_encoding($left, 'UTF-8') || ! mb_check_encoding($right, 'UTF-8')) {
            return 0.0; // Invalid UTF-8 has no characters, which is how the previous implementation scored it.
        }

        $leftLength = mb_strlen($left, 'UTF-8');
        $rightLength = mb_strlen($right, 'UTF-8');
        $maximumLength = max($leftLength, $rightLength);
        if ($maximumLength === 0) {
            return 0.0;
        }

        return 1 - ($this->editDistance($left, $right) / $maximumLength);
    }

    /**
     * Character-based Levenshtein distance. The native function is byte-based, so every distinct character is
     * first mapped to one byte (identity for ASCII); more than 255 distinct characters fall back to the
     * multibyte-safe PHP implementation.
     */
    private function editDistance(string $left, string $right): int
    {
        if (! preg_match('/[^\x00-\x7F]/', $left . $right)) {
            return levenshtein($left, $right);
        }

        $leftCharacters = preg_split('//u', $left, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $rightCharacters = preg_split('//u', $right, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $map = [];
        foreach ([...$leftCharacters, ...$rightCharacters] as $character) {
            if (! isset($map[$character])) {
                if (count($map) === 256) {
                    return $this->phpEditDistance($leftCharacters, $rightCharacters);
                }
                $map[$character] = chr(count($map));
            }
        }

        return levenshtein(
            implode('', array_map(static fn(string $c): string => $map[$c], $leftCharacters)),
            implode('', array_map(static fn(string $c): string => $map[$c], $rightCharacters)),
        );
    }

    /**
     * @param list<string> $leftCharacters
     * @param list<string> $rightCharacters
     */
    private function phpEditDistance(array $leftCharacters, array $rightCharacters): int
    {
        $previous = range(0, count($rightCharacters));
        foreach ($leftCharacters as $leftIndex => $leftCharacter) {
            $current = [$leftIndex + 1];
            foreach ($rightCharacters as $rightIndex => $rightCharacter) {
                $cost = $leftCharacter === $rightCharacter ? 0 : 1;
                $current[] = min(
                    $current[$rightIndex] + 1,
                    $previous[$rightIndex + 1] + 1,
                    $previous[$rightIndex] + $cost,
                );
            }
            $previous = $current;
        }

        return $previous[count($rightCharacters)];
    }

    /** @param list<array{source: string, id: string}> $left @param list<array{source: string, id: string}> $right */
    private function sharesCrossLink(array $left, array $right): bool
    {
        foreach ($left as $link) {
            foreach ($right as $candidateLink) {
                if ($link['source'] === $candidateLink['source'] && $link['id'] === $candidateLink['id']) {
                    return true;
                }
            }
        }

        return false;
    }
}
