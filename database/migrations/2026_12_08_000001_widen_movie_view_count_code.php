<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * JOOXCR-733: the counter held 64 characters, but movie codes are text and the derived codes
 * (SITE-DERIVED-<sha256>) are 78 to 81 characters, so recording a view of those movies failed.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('movie_view_counts', static function (Blueprint $table): void {
            $table->text('code')->change();
        });
    }

    /** Never narrowed again: once codes longer than 64 characters are stored, narrowing would fail or lose them. */
    public function down(): void {}
};
