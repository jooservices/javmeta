<?php

declare(strict_types=1);

namespace Tests\Feature\Downloads;

use App\Services\Downloads\QBittorrentClient;
use RuntimeException;
use App\Models\User;
use App\Services\Downloads\FileLinkService;
use App\Services\Settings\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use JOOservices\LaravelConfig\Contracts\ConfigStore;
use JOOservices\LaravelConfig\Testing\FakeConfigStore;
use Tests\TestCase;

final class DownloadsTest extends TestCase
{
    use RefreshDatabase;

    private const HASH = 'aabbccddeeff00112233445566778899aabbccdd';
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        SettingsService::forgetDefaults();
        $this->app->instance(ConfigStore::class, new FakeConfigStore());
        $this->app->forgetInstance(SettingsService::class);
        $this->dir = sys_get_temp_dir() . '/javmeta-dl-' . uniqid();
        mkdir($this->dir . '/movie', 0777, true);
        file_put_contents($this->dir . '/movie/video.mp4', '0123456789');
        file_put_contents(sys_get_temp_dir() . '/javmeta-outside-' . basename($this->dir) . '.txt', 'secret');
        $s = app(SettingsService::class);
        $s->set('downloads.save_path', $this->dir);
        $this->actingAs(User::factory()->create(['role' => 'super_administrator']));
    }

    protected function tearDown(): void
    {
        SettingsService::forgetDefaults();
        exec('rm -rf ' . escapeshellarg($this->dir) . ' ' . escapeshellarg(sys_get_temp_dir() . '/javmeta-outside-' . basename($this->dir) . '.txt'));
        parent::tearDown();
    }

    public function test_a_path_outside_the_served_folders_never_gets_a_link_or_a_file(): void
    {
        $s = app(SettingsService::class);
        $s->set('files.enabled', true);
        $links = app(FileLinkService::class);
        $outside = sys_get_temp_dir() . '/javmeta-outside-' . basename($this->dir) . '.txt';

        $this->assertNull($links->resolve($outside));
        $this->assertNull($links->resolve($this->dir . '/movie/../../' . basename($outside)));
        $this->expectException(RuntimeException::class);
        $links->url($outside);
    }

    public function test_file_types_are_extension_based_and_sandboxed_including_ranges(): void
    {
        app(SettingsService::class)->set('files.enabled', true);
        foreach (['html', 'svg', 'xml', 'js', 'pdf', 'txt', 'unknown', 'MP4'] as $extension) {
            $path = $this->dir . '/movie/payload.' . $extension;
            file_put_contents($path, '<script>alert(document.cookie)</script>');
            $url = app(FileLinkService::class)->url($path);
            foreach ([[], ['Range' => 'bytes=0-3'], ['Range' => 'bytes=9999-10000']] as $headers) {
                $response = $this->get($url, $headers);
                $response->assertStatus($headers === [] ? 200 : ($headers['Range'] === 'bytes=0-3' ? 206 : 416));
                $response->assertHeader('X-Content-Type-Options', 'nosniff');
                $response->assertHeader('Content-Security-Policy', "sandbox; default-src 'none'; media-src 'self'; img-src 'self'");
                $response->assertHeader('Content-Type', $extension === 'MP4' ? 'video/mp4' : 'application/octet-stream');
                $this->assertStringStartsWith($extension === 'MP4' ? 'inline;' : 'attachment;', $response->headers->get('Content-Disposition'));
            }
        }
    }

    public function test_magnet_hash_parser_accepts_only_complete_valid_btih_values(): void
    {
        $client = app(QBittorrentClient::class);
        foreach ([self::HASH, strtoupper(self::HASH)] as $hash) {
            $this->assertSame(self::HASH, $client->hashOf('magnet:?xt=urn:btih:' . $hash));
        }
        foreach (['AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'] as $hash) {
            $this->assertSame(str_repeat('0', 40), $client->hashOf('magnet:?xt=urn:btih:' . $hash));
        }
        $this->assertSame('00443214c74254b635cf84653a56d7c675be77df', $client->hashOf('magnet:?xt=urn:btih:ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'));
        $this->assertSame(self::HASH, $client->hashOf('magnet:?xt=urn:sha1:wrong&xt=urn:btih:bad&xt=urn%3Abtih%3A' . self::HASH . '&xt=urn:btih:' . str_repeat('A', 32)));
        foreach ([...range(33, 39), 44] as $length) {
            $this->assertInvalidMagnet($client, 'magnet:?xt=urn:btih:' . str_repeat('a', $length));
        }
        foreach ([str_repeat('0', 32), str_repeat('Z', 40), str_repeat('A', 31) . '8', ''] as $hash) {
            $this->assertInvalidMagnet($client, 'magnet:?xt=urn:btih:' . $hash);
        }
        $this->assertInvalidMagnet($client, 'magnet:?dn=no-btih');
    }

    private function assertInvalidMagnet(QBittorrentClient $client, string $magnet): void
    {
        try {
            $client->hashOf($magnet);
            $this->fail('Invalid magnet accepted.');
        } catch (RuntimeException $error) {
            $this->assertSame('Not a magnet link.', $error->getMessage());
        }
    }
}
