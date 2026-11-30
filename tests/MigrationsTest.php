<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('rolls the 0.14 migrations back and forth with rows in place', function () {
    DB::table('import_wizard_review_slices')->insert([
        'run_key' => 'k', 'slice_index' => 0, 'first_row' => 1, 'rows' => 1, 'invalid' => 1,
        'errors_by_column' => '{"zeta":1,"a":2}', 'sample' => '[]', 'preview' => null,
    ]);
    DB::table('import_wizard_audits')->insert([
        'panel_id' => 'admin', 'importer' => 'X', 'file_name' => 'a.csv', 'disk' => 'imports',
        'upload_path' => 'a.csv', 'file_path' => 'a.csv', 'status' => 'uploaded', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $migrations = dirname(__DIR__).'/database/migrations';
    $tenant = require $migrations.'/2025_01_01_000004_add_tenant_to_import_wizard_audits_table.php';
    $text = require $migrations.'/2025_01_01_000005_store_review_slices_as_text.php';

    $text->down();
    $tenant->down();
    expect(Schema::hasColumn('import_wizard_audits', 'tenant_id'))->toBeFalse();

    $tenant->up();
    $text->up();

    // Existing runs belong to no tenant; slice JSON survives the round trip.
    expect(DB::table('import_wizard_audits')->value('tenant_id'))->toBeNull()
        ->and(json_decode((string) DB::table('import_wizard_review_slices')->value('errors_by_column'), true))->toEqual(['zeta' => 1, 'a' => 2]);
});
