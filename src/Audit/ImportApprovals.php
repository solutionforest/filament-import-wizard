<?php

declare(strict_types=1);

namespace SolutionForest\FilamentImportWizard\Audit;

use Filament\Actions\Imports\Importer;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use RuntimeException;
use SolutionForest\FilamentImportWizard\ImportWizardPlugin;
use SolutionForest\FilamentImportWizard\Models\ImportAudit;
use SolutionForest\FilamentImportWizard\Support\CsvSource;
use SolutionForest\FilamentImportWizard\Support\ImportStarter;
use SolutionForest\FilamentImportWizard\Support\Users;

/**
 * The maker–checker step: an approver releases (or rejects) an import that
 * another user reviewed. The import runs as the original uploader, so their
 * completion notification and failed-rows download stay theirs.
 */
class ImportApprovals
{
    public function __construct(protected AuditRecorder $recorder) {}

    public function approve(ImportAudit $audit, Authenticatable $approver, ?string $note = null): void
    {
        $this->authorize($audit, $approver);

        $columnMap = $audit->column_map;

        if ($columnMap === null) {
            throw new RuntimeException(__('filament-import-wizard::audit.errors.no_column_map', ['id' => $audit->id]));
        }

        $importer = $audit->importer;

        if (! is_subclass_of($importer, Importer::class)) {
            throw new RuntimeException("[{$importer}] is not a Filament importer.");
        }

        $plugin = ImportWizardPlugin::current();

        $this->recorder->approved($audit, $approver, $note);

        $uploader = $this->uploader($audit);

        (new ImportStarter)->start(
            source: new CsvSource($audit->disk, $audit->file_path, $audit->delimiter),
            importer: $importer,
            fileName: $audit->file_name,
            columnMap: $columnMap,
            options: $audit->options ?? [],
            chunkSize: $plugin->getChunkSize(),
            user: $uploader,
            onCreated: fn ($import) => $this->recorder->started($audit, $import, $approver),
        );
    }

    public function reject(ImportAudit $audit, Authenticatable $approver, string $note): void
    {
        $this->authorize($audit, $approver);

        $this->recorder->rejected($audit, $approver, $note);
    }

    public function canDecide(ImportAudit $audit, Authenticatable $user): bool
    {
        if (! $audit->isPendingApproval()) {
            return false;
        }

        // On a panel with tenancy, only runs of the current tenant can be decided.
        if (Filament::hasTenancy() && ! $audit->belongsToTenant(Filament::getTenant())) {
            return false;
        }

        $plugin = ImportWizardPlugin::current();

        $approverId = $user->getAuthIdentifier();

        if (! $plugin->allowsSelfApproval() && $audit->user_id !== null && is_scalar($approverId) && (string) $audit->user_id === (string) $approverId) {
            return false;
        }

        return $plugin->userCanApprove($user, $audit);
    }

    protected function authorize(ImportAudit $audit, Authenticatable $user): void
    {
        if (! $this->canDecide($audit, $user)) {
            throw new AuthorizationException(__('filament-import-wizard::audit.notifications.cannot_decide'));
        }
    }

    protected function uploader(ImportAudit $audit): ?Authenticatable
    {
        if ($audit->user_id === null) {
            return null;
        }

        return Users::find($audit->user_id, Filament::getCurrentPanel()?->getAuthGuard());
    }
}
