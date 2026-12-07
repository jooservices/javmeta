<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** JOOXCR-733: the counter must hold every movie code, and the derived codes are 78 to 81 characters. */
final class WidenMovieViewCountCodeTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_08_000001_widen_movie_view_count_code.php';

    public function test_the_counter_code_column_is_text_like_the_movie_codes_it_counts(): void
    {
        self::assertSame('text', $this->column('movie_view_counts', 'code')['type_name']);
        self::assertSame('text', $this->column('movie_codes', 'code')['type_name']);
    }

    public function test_the_code_is_still_the_primary_key(): void
    {
        $primary = collect(Schema::getIndexes('movie_view_counts'))->firstWhere('primary', true);

        self::assertSame(['code'], $primary['columns']);
    }

    public function test_a_derived_code_of_79_characters_is_stored_and_counted_twice(): void
    {
        $code = 'JAVBTC-DERIVED-' . strtoupper(hash('sha256', '/movie/1'));
        self::assertSame(79, strlen($code));

        DB::table('movie_view_counts')->insert(['code' => $code, 'views' => 1, 'updated_at' => now()]);
        DB::table('movie_view_counts')->where('code', $code)->increment('views');

        self::assertSame(2, (int) DB::table('movie_view_counts')->where('code', $code)->value('views'));
    }

    public function test_running_the_migration_again_keeps_every_existing_row(): void
    {
        DB::table('movie_view_counts')->insert([
            ['code' => 'AAA-001', 'views' => 5, 'updated_at' => now()],
            ['code' => 'FFJAV-DERIVED-' . strtoupper(hash('sha256', 'x')), 'views' => 3, 'updated_at' => now()],
        ]);

        (require database_path(self::MIGRATION))->up();

        self::assertSame(2, DB::table('movie_view_counts')->count());
        self::assertSame(5, (int) DB::table('movie_view_counts')->where('code', 'AAA-001')->value('views'));
    }

    public function test_the_rollback_does_not_narrow_the_column_again(): void
    {
        (require database_path(self::MIGRATION))->down();

        self::assertSame('text', $this->column('movie_view_counts', 'code')['type_name']);
    }

    /** @return array<string, mixed> */
    private function column(string $table, string $name): array
    {
        return collect(Schema::getColumns($table))->firstWhere('name', $name);
    }
}
