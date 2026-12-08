<?php

declare(strict_types=1);

namespace Tests\Feature\Report;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ReportUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_setting_registry_defines_database_defaults_and_vietnamese_help(): void
    {
        $definitions = config('javmeta_settings.definitions');

        self::assertSame('report', $definitions['report.enabled']['group']);
        self::assertSame(['javmeta_report.enabled'], $definitions['report.enabled']['config']);
        self::assertSame([15, 30, 60, 120, 180, 360, 720, 1440], $definitions['report.interval_minutes']['options']);
        self::assertSame(['movies', 'performers', 'crawl', 'sources', 'fleet', 'workers', 'servers', 'services'], $definitions['report.sections']['item_options']);
        self::assertSame(30, config('javmeta_report.history_days'));
        self::assertSame('America/Mexico_City', config('javmeta_report.timezone'));
        self::assertMatchesRegularExpression('/[\p{L}]/u', $definitions['report.interval_minutes']['label']);
        self::assertStringContainsString('Báo cáo', config('javmeta_settings.groups.report'));
    }
}
