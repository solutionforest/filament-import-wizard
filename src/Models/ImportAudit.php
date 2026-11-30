<?php

declare(strict_types=1);

namespace SolutionForest\FilamentImportWizard\Models;

use Filament\Actions\Imports\Importer;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use SolutionForest\FilamentImportWizard\Support\Users;

/**
 * One row per wizard run: who uploaded which file (with checksum), what the
 * Review found, who approved it, and how the import ended.
 *
 * @property int $id
 * @property string|null $panel_id
 * @property string|null $tenant_type Morph class of the Filament tenant (null without tenancy)
 * @property string|null $tenant_id
 * @property int|null $user_id
 * @property class-string<Importer> $importer
 * @property string $file_name
 * @property string $disk
 * @property string $upload_path
 * @property string $file_path
 * @property string $delimiter
 * @property string|null $checksum
 * @property AuditStatus $status
 * @property int $total_rows
 * @property int $invalid_rows
 * @property array<string, string>|null $column_map
 * @property array<string, mixed>|null $options
 * @property array<string, mixed>|null $error_summary
 * @property int|null $import_id
 * @property int $successful_rows
 * @property int $failed_rows
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $decision_note
 * @property string|null $ip_address
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $created_at
 */
class ImportAudit extends Model
{
    protected $table = 'import_wizard_audits';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => AuditStatus::class,
            'column_map' => 'array',
            'options' => 'array',
            'error_summary' => 'array',
            'decided_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<ImportAuditEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(ImportAuditEvent::class, 'audit_id')->orderBy('id');
    }

    /**
     * @return BelongsTo<covariant Model, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(Users::model(Filament::getCurrentPanel()?->getAuthGuard()), 'user_id');
    }

    public function isPendingApproval(): bool
    {
        return $this->status === AuditStatus::PendingApproval;
    }

    /**
     * Only runs of this Filament tenant; with no tenant, only runs recorded without one.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForTenant(Builder $query, ?Model $tenant): Builder
    {
        if (! $tenant instanceof Model) {
            return $query->whereNull('tenant_type')->whereNull('tenant_id');
        }

        return $query
            ->where('tenant_type', $tenant->getMorphClass())
            ->where('tenant_id', self::tenantKey($tenant));
    }

    public static function tenantKey(Model $tenant): string
    {
        $key = $tenant->getKey();

        return is_int($key) || is_string($key) ? (string) $key : '';
    }

    /**
     * Whether this run belongs to the given tenant (or to no tenant, when null).
     */
    public function belongsToTenant(?Model $tenant): bool
    {
        if (! $tenant instanceof Model) {
            return $this->tenant_type === null && $this->tenant_id === null;
        }

        return $this->tenant_type === $tenant->getMorphClass() && $this->tenant_id === self::tenantKey($tenant);
    }
}
