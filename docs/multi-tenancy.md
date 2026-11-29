# Multi-tenancy and job context

## Panels with tenancy

On a panel with [Filament tenancy](https://filamentphp.com/docs/panels/tenancy), every run records the tenant it was started in (`tenant_type` and `tenant_id` on `import_wizard_audits`). Then:

- the **Import audit** page lists only the current tenant's runs, even for users allowed to see every run (`canViewAllAuditsUsing()`);
- approving or rejecting a run of another tenant is refused (`ImportApprovals::canDecide()` returns false, and the actions are hidden);
- uploads are stored per tenant (`{directory}/{panel}/tenant-{key}`), so one tenant's files are never accepted in another's wizard; `import-wizard:prune-uploads` cleans every tenant folder;
- runs from panels without tenancy keep `null` and behave as before.

Headless runs record a tenant when you give one:

```php
HeadlessImport::for(ProductImporter::class)->file($path)->autoMap()->user($user)->tenant($team)->audit()->start();
```

Run `php artisan migrate` after upgrading: it adds the two columns and an index.

Filament itself (5.12+) restores the panel and tenant inside queued import jobs, and refuses users who can no longer access them, so `Filament::getTenant()` is the run's tenant while rows are written.

## Code around every queued job

Some apps need context that Filament doesn't restore: a tenant database connection, a locale, or a "current site" service that refuses queries without one. Register a callback once at boot, for example in a service provider:

```php
use SolutionForest\FilamentImportWizard\Support\ImportJobContext;
use SolutionForest\FilamentImportWizard\Support\JobRun;

ImportJobContext::around(function (JobRun $run, Closure $next): mixed {
    $team = Filament::getTenant();

    return $team instanceof Team ? $team->run($next) : null; // no team: skip the job
});
```

It wraps every queued **review** slice (`$run->stage === JobRun::REVIEW`, nothing is written, `$run->import` is null) and every **import** slice (`JobRun::IMPORT`, with the Filament `Import`). `$run->importer` and `$run->options` (the importer options of the run) are there too. Several callbacks nest, with the first registered outermost. A callback that doesn't call `$next` skips that slice.

When the whole import is done, Filament fires `Filament\Actions\Imports\Events\ImportCompleted`. Listen to it for work that should happen once per import, such as clearing caches or rebuilding a search index.

The callbacks are app-wide configuration set at boot, not request state, so they are safe on Octane. `ImportJobContext::flush()` removes them (for tests).
