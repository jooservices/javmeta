<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            Schema::table('crawl_queue', function (Blueprint $table): void {
                $table->index(['source_slug', 'claimed_lane'], 'crawl_queue_claimed_source_lane_idx');
            });

            return;
        }

        $existing = DB::selectOne(
            'SELECT CASE WHEN NOT i.indisvalid THEN 1 ELSE 0 END AS invalid FROM pg_class AS c JOIN pg_index AS i ON i.indexrelid = c.oid WHERE c.oid = to_regclass(?)',
            ['crawl_queue_claimed_source_lane_idx'],
        );

        if ((int) ($existing->invalid ?? 0) === 1) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS crawl_queue_claimed_source_lane_idx');
        }

        DB::statement("CREATE INDEX CONCURRENTLY IF NOT EXISTS crawl_queue_claimed_source_lane_idx ON crawl_queue (source_slug, claimed_lane) WHERE status = 'claimed'");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS crawl_queue_claimed_source_lane_idx');

            return;
        }

        Schema::table('crawl_queue', function (Blueprint $table): void {
            $table->dropIndex('crawl_queue_claimed_source_lane_idx');
        });
    }
};
