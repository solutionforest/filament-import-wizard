<?php

declare(strict_types=1);

namespace SolutionForest\FilamentImportWizard\Support;

use Closure;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;

/**
 * Callbacks wrapped around every queued review and import job, so the host app
 * can set up its context before rows are read or written: a tenant, a database
 * connection, a locale. Register them once at boot:
 *
 * ```php
 * ImportJobContext::around(function (JobRun $run, Closure $next): mixed {
 *     $team = Team::find($run->options['team_id'] ?? null);
 *
 *     return $team ? $team->run($next) : null; // skip rows of an unknown team
 * });
 * ```
 *
 * A callback that doesn't call `$next` skips the job. Callbacks are app-wide
 * configuration, not request state, so they are safe on Octane. They belong to
 * the application they were registered on (kept in its container, not in a
 * static), so an app booted again — as every test does — starts without them.
 */
final class ImportJobContext
{
    /** @var list<Closure(JobRun, Closure(): mixed): mixed> */
    private array $callbacks = [];

    /**
     * @param  Closure(JobRun, Closure(): mixed): mixed  $callback
     */
    public static function around(Closure $callback): void
    {
        self::registry()->callbacks[] = $callback;
    }

    /**
     * Forget every callback (for tests).
     */
    public static function flush(): void
    {
        self::registry()->callbacks = [];
    }

    /**
     * Run `$job` inside every registered callback, the first registered outermost.
     *
     * @param  class-string<Importer>  $importer
     * @param  array<string, mixed>  $options
     * @param  Closure(): mixed  $job
     */
    public static function run(string $importer, array $options, ?Import $import, string $stage, Closure $job): mixed
    {
        $run = new JobRun($importer, $options, $import, $stage);
        $next = $job;

        foreach (array_reverse(self::registry()->callbacks) as $callback) {
            $inner = $next;
            $next = static fn (): mixed => $callback($run, $inner);
        }

        return $next();
    }

    private static function registry(): self
    {
        $app = app();

        if (! $app->bound(self::class)) {
            $app->instance(self::class, new self);
        }

        $registry = $app->make(self::class);

        return $registry instanceof self ? $registry : new self;
    }
}
