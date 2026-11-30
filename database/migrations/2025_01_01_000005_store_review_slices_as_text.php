<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MySQL's JSON type reorders object keys (shortest first), which scrambled the
 * order of the preview's columns and of the error counts per column. Review
 * slices are short-lived working rows, so keep their JSON exactly as written.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_wizard_review_slices', function (Blueprint $table): void {
            $table->longText('errors_by_column')->change();
            $table->longText('sample')->change();
            $table->longText('preview')->nullable()->change();
        });
    }

    public function down(): void
    {
        // PostgreSQL won't turn text into json without being told how.
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            foreach (['errors_by_column', 'sample', 'preview'] as $column) {
                DB::statement("alter table import_wizard_review_slices alter column {$column} type json using {$column}::json");
            }

            return;
        }

        Schema::table('import_wizard_review_slices', function (Blueprint $table): void {
            $table->json('errors_by_column')->change();
            $table->json('sample')->change();
            $table->json('preview')->nullable()->change();
        });
    }
};
