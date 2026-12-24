<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Crawl;

use App\Services\Crawl\CatalogTotalReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CatalogTotalReaderTest extends TestCase
{
    /**
     * @param array{text?: string, json?: string, header?: string} $rule
     * @param array<string, list<string>> $headers
     */
    #[DataProvider('pages')]
    public function test_it_reads_only_a_total_the_page_states_once(array $rule, string $body, array $headers, ?int $expected): void
    {
        self::assertSame($expected, (new CatalogTotalReader())->read($rule, $body, $headers));
    }

    /** @return array<string, array{array{text?: string, json?: string, header?: string}, string, array<string, list<string>>, ?int}> */
    public static function pages(): array
    {
        $text = ['text' => '/全 ?([\d,]+) ?件/u'];

        return [
            'text split by tags' => [$text, '<p>全 <b>4,565</b> 件</p>', [], 4565],
            'same total twice' => [$text, '<p>全10件</p><p>全10件</p>', [], 10],
            'two different totals are ambiguous' => [$text, '<p>全10件</p><p>全11件</p>', [], null],
            'text inside a script is not the page' => [$text, '<script>"全10件"</script>', [], null],
            'text inside a comment is not the page' => [$text, '<!-- 全10件 -->', [], null],
            'text absent' => [$text, '<p>nothing</p>', [], null],
            'zero is not a catalogue' => [$text, '<p>全0件</p>', [], null],
            'json number' => [['json' => 'TotalRows'], '{"TotalRows": 3420}', [], 3420],
            'json key absent' => [['json' => 'TotalRows'], '{"Rows": []}', [], null],
            'json broken' => [['json' => 'TotalRows'], '<html>', [], null],
            'header in any case' => [['header' => 'X-WP-Total'], '[]', ['x-wp-total' => ['191763']], 191763],
            'header absent' => [['header' => 'X-WP-Total'], '[]', [], null],
            'no rule' => [[], '全10件', [], null],
        ];
    }
}
