<?php

declare(strict_types=1);

namespace SolutionForest\FilamentImportWizard\Support;

use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;

/**
 * The queued job an {@see ImportJobContext} callback wraps: `review` (checking
 * rows, nothing written; `$import` is null) or `import` (writing rows).
 */
final readonly class JobRun
{
    public const REVIEW = 'review';

    public const IMPORT = 'import';

    /**
     * @param  class-string<Importer>  $importer
     * @param  array<string, mixed>  $options  the importer options of the run
     */
    public function __construct(
        public string $importer,
        public array $options,
        public ?Import $import,
        public string $stage,
    ) {}

    public function isImport(): bool
    {
        return $this->stage === self::IMPORT;
    }
}
