<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The metric publisher counts the events of the last one and five minutes every minute, and the table had no index on its
 * time, so each count read all 6.3 million rows. The key grows with time, so every insert lands on the rightmost page of the
 * tree: the write cost is one appended entry per event, with no page split away from the end.
 */
return new class extends Migration {
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            Schema::table('crawl_events', function (Blueprint $table): void {
                $table->index('created_at', 'crawl_events_created_at_idx');
            });

            return;
        }

        $existing = DB::selectOne(
            'SELECT CASE WHEN NOT i.indisvalid THEN 1 ELSE 0 END AS invalid FROM pg_class AS c JOIN pg_index AS i ON i.indexrelid = c.oid WHERE c.oid = to_regclass(?)',
            ['crawl_events_created_at_idx'],
        );

        if ((int) ($existing->invalid ?? 0) === 1) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS crawl_events_created_at_idx');
        }

        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS crawl_events_created_at_idx ON crawl_events (created_at)');
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS crawl_events_created_at_idx');

            return;
        }

        Schema::table('crawl_events', function (Blueprint $table): void {
            $table->dropIndex('crawl_events_created_at_idx');
        });
    }
};
