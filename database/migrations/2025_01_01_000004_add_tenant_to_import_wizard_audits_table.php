<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Filament tenant a run belongs to, so panels with tenancy only list,
 * approve and reject the current tenant's imports. Null on panels without tenancy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_wizard_audits', function (Blueprint $table): void {
            $table->string('tenant_type')->nullable()->after('panel_id');
            $table->string('tenant_id', 64)->nullable()->after('tenant_type');
            $table->index(['panel_id', 'tenant_type', 'tenant_id'], 'import_wizard_audits_tenant_index');
        });
    }

    public function down(): void
    {
        Schema::table('import_wizard_audits', function (Blueprint $table): void {
            $table->dropIndex('import_wizard_audits_tenant_index');
            $table->dropColumn(['tenant_type', 'tenant_id']);
        });
    }
};
