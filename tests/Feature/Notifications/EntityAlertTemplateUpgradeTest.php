<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Services\Notifications\NotificationRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EntityAlertTemplateUpgradeTest extends TestCase
{
    use RefreshDatabase;

    public function test_upgrade_seeds_missing_entity_templates_and_updates_only_old_success_defaults(): void
    {
        $registry = app(NotificationRegistry::class)->all();
        $movieKey = 'crawl.success_rate_low.movies';
        $performerKey = 'crawl.success_rate_low.performers';
        $footer = "\n\n🕒 {time} · node: {node}";
        $historicalMovieBody = 'Movie crawl success rate is {success_rate}% over the last {window_minutes} minutes (minimum {minimum_rate}%).' . $footer;
        $historicalPerformerBody = 'Performer crawl success rate is {success_rate}% over the last {window_minutes} minutes (minimum {minimum_rate}%).' . $footer;
        $ownerBody = 'Owner-edited performer notification body.';

        DB::table('notification_templates')->where('key', $movieKey)->update(['body_template' => $historicalMovieBody]);
        DB::table('notification_templates')->where('key', $performerKey)->update(['body_template' => $historicalPerformerBody]);
        DB::table('notification_templates')->whereIn('key', [
            'crawl.blocked_ratio_high.movies',
            'crawl.blocked_ratio_high.performers',
        ])->delete();

        $migration = require database_path('migrations/2026_12_09_000001_upgrade_entity_alert_notifications.php');
        $migration->up();

        self::assertSame($registry[$movieKey]['body_template'], DB::table('notification_templates')->where('key', $movieKey)->value('body_template'));
        self::assertSame($registry[$performerKey]['body_template'], DB::table('notification_templates')->where('key', $performerKey)->value('body_template'));
        foreach (['crawl.blocked_ratio_high.movies', 'crawl.blocked_ratio_high.performers'] as $key) {
            self::assertDatabaseHas('notification_templates', ['key' => $key]);
            self::assertSame($registry[$key]['body_template'], DB::table('notification_templates')->where('key', $key)->value('body_template'));
        }

        DB::table('notification_templates')->where('key', $performerKey)->update(['body_template' => $ownerBody]);
        $migration->up();

        self::assertSame($ownerBody, DB::table('notification_templates')->where('key', $performerKey)->value('body_template'));
    }
}
