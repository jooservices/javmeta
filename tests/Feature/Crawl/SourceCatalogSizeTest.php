<?php

declare(strict_types=1);

namespace Tests\Feature\Crawl;

use App\Models\Source;
use App\Services\Crawl\SourceCatalogSize;
use Illuminate\Foundation\Testing\RefreshDatabase;
use JOOservices\Client\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RunsCrawlerxFixtures;
use Tests\TestCase;

/** The size of a catalogue is the number the source itself states on its listing. */
final class SourceCatalogSizeTest extends TestCase
{
    use RefreshDatabase;
    use RunsCrawlerxFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('cache.default', 'array');
        $this->fakeCrawlerxHttp();
    }

    protected function tearDown(): void
    {
        $this->stopFakingCrawlerxHttp();
        parent::tearDown();
    }

    /** AC2 */
    #[DataProvider('statedTotals')]
    public function test_the_measured_size_is_the_total_the_source_states(string $slug, string $fixture, int $total): void
    {
        $this->source($slug);
        $sizes = app(SourceCatalogSize::class);
        $this->respondWithFixture($sizes->url($slug) ?? '', base_path("tests/Fixtures/crawlerx/{$slug}/{$fixture}"));

        self::assertSame(['source' => $slug, 'status' => 'measured', 'total' => $total, 'reason' => null], $sizes->measure($slug));
        self::assertSame($total, $sizes->stored()[$slug]['total']);
        self::assertCount(1, $this->requestedUrls(), 'One request per source.');
    }

    /** @return array<string, array{string, string, int}> */
    public static function statedTotals(): array
    {
        return [
            '10musume' => ['10musume', 'list-newest-0.json', 3420],
            'avwiki' => ['avwiki', 'listing-page1.json', 191763],
            'caribbeancompr' => ['caribbeancompr', 'listing.html', 6938],
            'deeps' => ['deeps', 'list.html', 2662],
            'digitalark' => ['digitalark', 'listing-page-1.html', 1992],
            'gravidia' => ['gravidia', 'listing-page-1.html', 3783],
            'hiyoko' => ['hiyoko', 'listing-page1.html', 240],
            'jable' => ['jable', 'listing-new-release.html', 38986],
            'muramura' => ['muramura', 'list-newest-0.json', 1742],
            'naturalhigh' => ['naturalhigh', 'listing-page-1.html', 4565],
            'onepondo' => ['onepondo', 'list-newest-0.json', 4834],
            'pacopacomama' => ['pacopacomama', 'list-newest-0.json', 3119],
            'tokyohot' => ['tokyohot', 'listing-products.html', 39032],
            'yuira' => ['yuira', 'listing-page1.html', 563],
        ];
    }

    public function test_every_source_with_a_rule_has_a_fixture_that_proves_it(): void
    {
        self::assertEqualsCanonicalizing(array_keys(self::statedTotals()), array_map('strval', array_keys((array) config('javmeta_catalog_size.sources'))));
    }

    public function test_a_source_without_a_stated_total_is_unknown_and_is_not_requested(): void
    {
        $this->source('minnanoav');

        self::assertSame('unknown', app(SourceCatalogSize::class)->measure('minnanoav')['status'], 'Its pages never end, so no page number is a total.');
        self::assertSame([], $this->requestedUrls());
        self::assertSame([], app(SourceCatalogSize::class)->stored());
    }

    public function test_a_page_that_no_longer_states_the_total_or_fails_keeps_the_last_measurement_until_it_is_too_old(): void
    {
        $this->source('hiyoko');
        $sizes = app(SourceCatalogSize::class);
        $url = (string) $sizes->url('hiyoko');
        $page = (string) file_get_contents(base_path('tests/Fixtures/crawlerx/hiyoko/listing-page1.html'));
        $html = ['Content-Type' => 'text/html; charset=utf-8'];
        $this->respondWith($url, TestResponse::make(200, $html, $page), TestResponse::make(200, $html, str_replace('全240件', '', $page)), TestResponse::make(404, [], 'gone'));

        self::assertSame('measured', $sizes->measure('hiyoko')['status']);
        self::assertSame('not_stated', $sizes->measure('hiyoko')['status']);
        self::assertSame('failed', $sizes->measure('hiyoko')['status']);
        self::assertSame(240, $sizes->stored()['hiyoko']['total']);

        $this->travel(SourceCatalogSize::MAX_AGE_DAYS + 1)->days();
        self::assertSame([], $sizes->stored());
    }

    public function test_the_command_asks_only_enabled_sources_whose_circuit_is_closed(): void
    {
        $this->source('hiyoko');
        Source::factory()->create(['slug' => 'deeps', 'enabled' => false]);
        Source::factory()->create(['slug' => 'yuira', 'enabled' => true, 'circuit_state' => 'open']);
        $this->respondWithFixture('https://www.hiyoko-av.com/title/', base_path('tests/Fixtures/crawlerx/hiyoko/listing-page1.html'));

        $this->artisan('crawler:measure-catalog-sizes --delay=0')
            ->expectsTable(['Source', 'Result', 'Stated total', 'Reason'], [['hiyoko', 'measured', 240, '']])
            ->assertSuccessful();
        self::assertSame(['https://www.hiyoko-av.com/title/'], $this->requestedUrls());
        $this->artisan('crawler:measure-catalog-sizes --source=deeps')->expectsOutputToContain('No enabled source to measure.')->assertFailed();
    }
}
