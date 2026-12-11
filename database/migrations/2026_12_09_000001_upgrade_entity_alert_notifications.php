<?php

declare(strict_types=1);

use App\Services\Notifications\NotificationRegistry;
use App\Services\Notifications\NotificationTemplateService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('notification_policy_events') && ! Schema::hasColumn('notification_policy_events', 'warning_sent_at')) {
            Schema::table('notification_policy_events', static function (Blueprint $table): void {
                $table->timestampTz('warning_sent_at')->nullable();
            });
        }

        app(NotificationTemplateService::class)->seed();

        $templates = app(NotificationRegistry::class)->all();
        $historicalBodies = [
            'crawl.success_rate_low.movies' => 'Movie crawl success rate is {success_rate}% over the last {window_minutes} minutes (minimum {minimum_rate}%).' . "\n\n🕒 {time} · node: {node}",
            'crawl.success_rate_low.performers' => 'Performer crawl success rate is {success_rate}% over the last {window_minutes} minutes (minimum {minimum_rate}%).' . "\n\n🕒 {time} · node: {node}",
        ];
        foreach ($historicalBodies as $key => $oldBody) {
            $newBody = $templates[$key]['body_template'] ?? null;
            if (! is_string($newBody)) {
                continue;
            }

            DB::table('notification_templates')
                ->where('key', $key)
                ->where('body_template', $oldBody)
                ->update(['body_template' => $newBody]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('notification_policy_events') && Schema::hasColumn('notification_policy_events', 'warning_sent_at')) {
            Schema::table('notification_policy_events', static function (Blueprint $table): void {
                $table->dropColumn('warning_sent_at');
            });
        }
    }
};
