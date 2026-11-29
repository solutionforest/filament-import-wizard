<?php

declare(strict_types=1);

namespace SolutionForest\FilamentImportWizard\Jobs;

use Filament\Actions\Imports\Events\ImportChunkProcessed;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\Jobs\ImportCsv;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use SolutionForest\FilamentImportWizard\Contracts\CommitsRowsIndividually;
use SolutionForest\FilamentImportWizard\Support\ImportJobContext;
use SolutionForest\FilamentImportWizard\Support\JobRun;
use SolutionForest\FilamentImportWizard\Support\Slice;
use Throwable;

/**
 * Filament's ImportCsv job, but instead of carrying a serialized chunk of rows
 * in its payload it carries a {@see Slice} (a byte range) and reads its own rows
 * from the stored file. The queue payload stays tiny however big the file is.
 *
 * ImportDispatcher builds the job with `rows` = base64(serialize(descriptor)).
 */
class ImportCsvSlice extends ImportCsv
{
    /** Seconds before the queue worker kills the slice (Horizon honours this per job). */
    public int $timeout = 600;

    protected Slice $slice;

    /**
     * @param  array<array<string, string>>|string  $rows
     * @param  array<string, string>  $columnMap
     * @param  array<string, mixed>  $options
     */
    public function __construct(Import $import, array|string $rows, array $columnMap, array $options = [])
    {
        $descriptor = is_string($rows) ? unserialize(base64_decode($rows), ['allowed_classes' => false]) : $rows;

        if (! is_array($descriptor)) {
            throw new InvalidArgumentException('Invalid import slice descriptor.');
        }

        $this->slice = Slice::fromChunk($descriptor);

        $timeout = config('import-wizard.job_timeout', 600);
        $this->timeout = is_numeric($timeout) ? max(1, (int) $timeout) : 600;

        parent::__construct($import, [], $columnMap, $options);
    }

    public function handle(): void
    {
        ImportJobContext::run($this->import->importer, $this->options, $this->import, JobRun::IMPORT, function (): void {
            $this->rows = $this->slice->rows();

            $this->importer instanceof CommitsRowsIndividually ? $this->handleRowByRow() : parent::handle();
        });
    }

    /**
     * Filament's ImportCsv::handle(), without one transaction around the whole slice:
     * each row commits on its own (see CommitsRowsIndividually); the counters and the
     * failed rows are written together at the end, as Filament does.
     */
    protected function handleRowByRow(): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $user = $this->import->user;
        $guard = auth()->guard();
        $previousUser = $guard->user();

        if (! $previousUser && ! method_exists($guard, 'forgetUser')) {
            throw new LogicException('The import auth guard must implement [forgetUser()] to restore its guest state.');
        }

        try {
            $guard->setUser($user);

            $processedRows = 0;
            $successfulRows = 0;
            $rows = is_array($this->rows) ? $this->rows : [];

            foreach ($rows as $row) {
                $encoded = $this->utf8Encode($row);
                $row = [];

                foreach (is_array($encoded) ? $encoded : [] as $key => $value) {
                    $row[(string) $key] = $value;
                }

                try {
                    ($this->importer)($row);
                    $successfulRows++;
                } catch (RowImportFailedException $exception) {
                    $this->logFailedRow($row, $exception->getMessage());
                } catch (ValidationException $exception) {
                    $this->logFailedRow($row, collect($exception->errors())->flatten()->implode(' '));
                } catch (Throwable $exception) {
                    report($exception);

                    $this->logFailedRow($row);
                }

                $processedRows++;
            }

            DB::transaction(function () use ($processedRows, $successfulRows): void {
                $this->import::query()->whereKey($this->import)->lockForUpdate()->incrementEach([
                    'processed_rows' => $processedRows,
                    'successful_rows' => $successfulRows,
                ]);
                $this->import::query()->whereKey($this->import)->whereColumn('processed_rows', '>', 'total_rows')->lockForUpdate()
                    ->update(['processed_rows' => new Expression('total_rows')]);
                $this->import::query()->whereKey($this->import)->whereColumn('successful_rows', '>', 'total_rows')->lockForUpdate()
                    ->update(['successful_rows' => new Expression('total_rows')]);
                $this->import->failedRows()->createMany($this->failedRows);
            });

            $this->import->refresh();

            event(new ImportChunkProcessed($this->import, $this->columnMap, $this->options, $processedRows, $successfulRows));
        } finally {
            if ($previousUser) {
                $guard->setUser($previousUser);
            } else {
                $guard->forgetUser();
            }
        }
    }
}
