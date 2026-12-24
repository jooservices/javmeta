<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('alert_events', static function (Blueprint $table): void {
            $table->timestampTz('last_sampled_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('alert_events', static function (Blueprint $table): void {
            $table->dropColumn('last_sampled_at');
        });
    }
};
