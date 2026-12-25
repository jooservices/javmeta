<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Identity;

use App\Services\Identity\PerformerIdentityMatcher;
use Tests\TestCase;

final class PerformerIdentitySimilarityTest extends TestCase
{
    /** Verbatim copy of the pure PHP implementation that shipped before JOOXCR-771: the oracle. */
    private static function oracle(string $left, string $right): float
    {
        $leftCharacters = preg_split('//u', $left, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $rightCharacters = preg_split('//u', $right, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $maximumLength = max(count($leftCharacters), count($rightCharacters));
        if ($maximumLength === 0) {
            return 0.0;
        }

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

        return 1 - ($previous[count($rightCharacters)] / $maximumLength);
    }

    /** @return list<string> */
    private static function names(): array
    {
        $many = [];
        for ($i = 0; $i < 300; $i++) {
            $many[] = mb_chr(0x3041 + ($i % 80), 'UTF-8');
        }
        // More than 255 distinct characters: forces the multibyte-safe fallback path.
        $distinct = [];
        for ($i = 0; $i < 300; $i++) {
            $distinct[] = mb_chr(0x4E00 + $i, 'UTF-8');
        }

        return [
            '', "\xff\xfe", "a\xff", 'a', 'aoi sakura', 'sakura aoi', 'yamada aaa', 'yamada aab', 'yamada', 'kitten', 'sitting',
            '蒼井そら', '蒼井 そら', '三上悠亜', '三上 悠亜', 'あおい そら', 'アオイ ソラ',
            'éloïse', 'eloise', 'zoë', 'zoe', 'aoi そら', 'aoi 蒼井', 'naïve café', 'naive cafe',
            str_repeat('a', 300), str_repeat('a', 299) . 'b', str_repeat('ab', 200), str_repeat('é', 260), str_repeat('e', 260),
            implode('', $many), implode('', array_reverse($many)), substr(implode('', $many), 0, 240),
            implode('', $distinct), implode('', array_reverse($distinct)), implode('', array_slice($distinct, 0, 100)),
        ];
    }

    public function test_new_similarity_equals_the_old_implementation_for_every_pair(): void
    {
        $matcher = new PerformerIdentityMatcher();
        $method = new \ReflectionMethod($matcher, 'editSimilarity');
        $pairs = 0;
        foreach (self::names() as $left) {
            foreach (self::names() as $right) {
                self::assertSame(self::oracle($left, $right), $method->invoke($matcher, $left, $right), bin2hex($left) . ' / ' . bin2hex($right));
                $pairs++;
            }
        }

        self::assertGreaterThan(1000, $pairs);
    }

    public function test_one_pair_is_scored_once_in_one_match_run(): void
    {
        $matcher = new PerformerIdentityMatcher();
        $result = $matcher->evaluate(
            ['id' => 1, 'names' => ['yamada aaa'], 'birth_dates' => [], 'cross_links' => []],
            [['id' => 2, 'names' => ['yamada aab'], 'birth_dates' => [], 'cross_links' => []]],
        );

        self::assertSame('review', $result['decision']);
        self::assertCount(1, iterator_to_array($result['review_candidates']));
        self::assertSame(1, $matcher->scoredPairs());
    }

    public function test_a_candidate_read_twice_is_reviewed_twice_as_before_the_ledger(): void
    {
        $incoming = ['id' => 1, 'names' => ['Yua Mikami'], 'birth_dates' => [], 'cross_links' => []];
        $candidate = ['id' => 7, 'names' => ['Yua Mikamy'], 'birth_dates' => [], 'cross_links' => []];

        $result = (new PerformerIdentityMatcher())->evaluate($incoming, [$candidate, $candidate]);
        $reviews = iterator_to_array($result['review_candidates'], false);

        self::assertCount(2, $reviews);
        self::assertSame([7, 7], array_column($reviews, 'id'));
    }
}
