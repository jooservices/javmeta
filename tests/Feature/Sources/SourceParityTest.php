<?php

declare(strict_types=1);

namespace Tests\Feature\Sources;

use App\Support\Sources\SourceParityChecker;
use JOOservices\CrawlerX\Registry\FileAdapterManifestRegistry;
use Tests\TestCase;

/**
 * Fails when crawlerx gains, loses or changes an adapter without javmeta following.
 */
final class SourceParityTest extends TestCase
{
    /**
     * Documented, deliberate gaps. Each needs a reason; a gap that is no longer a gap fails the build.
     *
     * @var array<string, array<string, string>>
     */
    private const KNOWN_GAPS = [
        'attackers' => [SourceParityChecker::PERFORMER => 'Maker CMS adapters read an actress profile by its detail URL only (no performer listing exists); javmeta reaches profiles from movie casts (README site matrix).'],
        'dasdas' => [SourceParityChecker::PERFORMER => 'Maker CMS adapters read an actress profile by its detail URL only (no performer listing exists); javmeta reaches profiles from movie casts (README site matrix).'],
        'fitch' => [SourceParityChecker::PERFORMER => 'Maker CMS adapters read an actress profile by its detail URL only (no performer listing exists); javmeta reaches profiles from movie casts (README site matrix).'],
        'ideapocket' => [SourceParityChecker::PERFORMER => 'Maker CMS adapters read an actress profile by its detail URL only (no performer listing exists); javmeta reaches profiles from movie casts (README site matrix).'],
        'kawaiikawaii' => [SourceParityChecker::PERFORMER => 'Maker CMS adapters read an actress profile by its detail URL only (no performer listing exists); javmeta reaches profiles from movie casts (README site matrix).'],
        'madonna' => [SourceParityChecker::PERFORMER => 'Maker CMS adapters read an actress profile by its detail URL only (no performer listing exists); javmeta reaches profiles from movie casts (README site matrix).'],
        'moodyz' => [SourceParityChecker::PERFORMER => 'Maker CMS adapters read an actress profile by its detail URL only (no performer listing exists); javmeta reaches profiles from movie casts (README site matrix).'],
        'premiumbeauty' => [SourceParityChecker::PERFORMER => 'Maker CMS adapters read an actress profile by its detail URL only (no performer listing exists); javmeta reaches profiles from movie casts (README site matrix).'],
        's1' => [SourceParityChecker::PERFORMER => 'Maker CMS adapters read an actress profile by its detail URL only (no performer listing exists); javmeta reaches profiles from movie casts (README site matrix).'],
        'befreebe' => [SourceParityChecker::PERFORMER => 'Maker CMS adapters read an actress profile by its detail URL only (no performer listing exists); javmeta reaches profiles from movie casts (README site matrix).'],
        'bi' => [SourceParityChecker::PERFORMER => 'Maker CMS adapters read an actress profile by its detail URL only (no performer listing exists); javmeta reaches profiles from movie casts (README site matrix).'],
        'bibian' => [SourceParityChecker::PERFORMER => 'Maker CMS adapters read an actress profile by its detail URL only (no performer listing exists); javmeta reaches profiles from movie casts (README site matrix).'],
        'dahlia' => [SourceParityChecker::PERFORMER => 'The adapter can list performers; javmeta seeds the movie listing only and reaches profiles from movie casts (README site matrix).'],
        'ebody' => [SourceParityChecker::PERFORMER => 'Maker CMS adapters read an actress profile by its detail URL only (no performer listing exists); javmeta reaches profiles from movie casts (README site matrix).'],
        'honnaka' => [SourceParityChecker::PERFORMER => 'Maker CMS adapters read an actress profile by its detail URL only (no performer listing exists); javmeta reaches profiles from movie casts (README site matrix).'],
        'indies' => [SourceParityChecker::PERFORMER => 'The adapter can list performers; javmeta seeds the movie listing only and reaches profiles from movie casts (README site matrix).'],
        'jav321' => [SourceParityChecker::PERFORMER => 'The adapter can list performers; javmeta seeds the movie listing only and reaches profiles from movie casts (README site matrix).'],
        'javmenu' => [SourceParityChecker::PERFORMER => 'The adapter can list performers; javmeta seeds the movie listing only and reaches profiles from movie casts (README site matrix).'],
        'kirakira' => [SourceParityChecker::PERFORMER => 'Maker CMS adapters read an actress profile by its detail URL only (no performer listing exists); javmeta reaches profiles from movie casts (README site matrix).'],
        'mko' => [SourceParityChecker::PERFORMER => 'Maker CMS adapters read an actress profile by its detail URL only (no performer listing exists); javmeta reaches profiles from movie casts (README site matrix).'],
        'oppai' => [SourceParityChecker::PERFORMER => 'Maker CMS adapters read an actress profile by its detail URL only (no performer listing exists); javmeta reaches profiles from movie casts (README site matrix).'],
        'rookie' => [SourceParityChecker::PERFORMER => 'Maker CMS adapters read an actress profile by its detail URL only (no performer listing exists); javmeta reaches profiles from movie casts (README site matrix).'],
        'tameikegoro' => [SourceParityChecker::PERFORMER => 'Maker CMS adapters read an actress profile by its detail URL only (no performer listing exists); javmeta reaches profiles from movie casts (README site matrix).'],
        'wanz' => [SourceParityChecker::PERFORMER => 'Maker CMS adapters read an actress profile by its detail URL only (no performer listing exists); javmeta reaches profiles from movie casts (README site matrix).'],
        'minnanoav' => [SourceParityChecker::MOVIE => 'Movie capability exists in crawlerx; javmeta seeds the performer index only (README site matrix).'],
    ];

    /**
     * CrawlerX adapters that exist but are deliberately not enabled in JavMeta yet (staged source enablement:
     * each source is verified and registered on its own). A new CrawlerX adapter that is in neither config nor
     * this list fails the build; an entry that is enabled later or disappears from CrawlerX fails it too.
     */
    private const NOT_ENABLED_REASON = 'Available in CrawlerX; JavMeta enables sources one at a time after live verification.';

    /** @var list<string> */
    private const NOT_ENABLED = [
        // JOOXCR-755: their listings return category members or people that the listing job does not enqueue yet.
        'commons',
        'wikidata',
    ];

    public function test_every_crawlerx_adapter_has_a_matching_javmeta_source_and_capabilities(): void
    {
        $registry = new FileAdapterManifestRegistry();
        $capabilities = [];
        foreach ($registry->slugs() as $slug) {
            $capabilities[$slug] = array_values($registry->get($slug)->capabilities ?? []);
        }

        $problems = (new SourceParityChecker())->problems(
            $capabilities,
            (array) config('javmeta_sources.sources'),
            self::KNOWN_GAPS,
            array_fill_keys(self::NOT_ENABLED, self::NOT_ENABLED_REASON),
        );

        self::assertSame([], $problems, "Source parity problems:\n" . implode("\n", $problems));
        self::assertGreaterThanOrEqual(25, count($capabilities));
    }

    public function test_the_readme_site_matrix_lists_exactly_the_configured_sources(): void
    {
        $readme = (string) file_get_contents(base_path('README.md'));
        // Only the table right under the "Site capability matrix" heading, up to the next heading.
        self::assertSame(1, preg_match('/^## Site capability matrix\R(.*?)(?=^## )/ms', $readme, $section), 'README is missing the "Site capability matrix" section.');
        preg_match_all('/^\| `([a-z0-9_]+)` \|/m', $section[1], $matches);

        $documented = array_values(array_unique($matches[1]));
        $configured = array_keys((array) config('javmeta_sources.sources'));
        sort($documented);
        sort($configured);

        self::assertSame($configured, $documented, 'README "Site capability matrix" must list exactly the sources in config/javmeta_sources.php.');
    }
}
