<?php

use Filament\Pages\Page;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use SolutionForest\FilamentImportWizard\Headless\HeadlessImport;
use SolutionForest\FilamentImportWizard\Support\ImportJobContext;
use SolutionForest\FilamentImportWizard\Tests\Fixtures\ContactImporter;

/*
 * Laravel Octane keeps one application in memory for many requests, so nothing may keep
 * per-request state (a user, a tenant, a file) in a static property. The only mutable static
 * state allowed is configuration registered once at boot.
 */
it('keeps no per-request state in static properties', function () {
    $allowed = [];
    $found = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__).'/src')) as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $class = 'SolutionForest\\FilamentImportWizard\\'.str_replace(['/', '.php'], ['\\', ''], Str::after($file->getPathname(), '/src/'));

        if (! class_exists($class) && ! trait_exists($class)) {
            continue;
        }

        foreach ((new ReflectionClass($class))->getProperties(ReflectionProperty::IS_STATIC) as $property) {
            if ($property->getDeclaringClass()->getName() !== $class) {
                continue;
            }

            // Filament page/resource configuration (`$slug`, `$navigationIcon`, `$importer`) is set in code, not per request.
            $isFilamentConfig = is_subclass_of($class, Page::class);
            $name = $class.'::'.$property->getName();

            if (! $isFilamentConfig && ! in_array($name, $allowed, true)) {
                $found[] = $name;
            }
        }
    }

    expect($found)->toBe([]);
});

it('runs one tenant\'s jobs without leaking its context into the next', function () {
    $seen = [];
    ImportJobContext::around(function ($run, Closure $next) use (&$seen): mixed {
        $seen[] = $run->import?->getKey();

        return $next();
    });

    $user = User::forceCreate(['name' => 'Api']);

    foreach (['a', 'b'] as $name) {
        Storage::disk('imports')->put("api/{$name}.csv", "name,email\n{$name},{$name}@x.com\n");
        HeadlessImport::for(ContactImporter::class)
            ->file("api/{$name}.csv", disk: 'imports')->autoMap()->user($user)->start();
    }

    // Each job saw its own import, never the previous one.
    expect($seen)->toHaveCount(2)
        ->and($seen[0])->not->toBe($seen[1]);

    ImportJobContext::flush();
});

it('keeps job callbacks with the application they were registered on', function () {
    ImportJobContext::around(fn ($run, Closure $next): string => 'wrapped');

    expect(ImportJobContext::run(ContactImporter::class, [], null, 'review', fn (): string => 'ran'))->toBe('wrapped');

    // A freshly booted application (the next test, a new Octane worker) starts without them,
    // so callbacks registered in a service provider's boot() never pile up.
    $this->refreshApplication();

    expect(ImportJobContext::run(ContactImporter::class, [], null, 'review', fn (): string => 'ran'))->toBe('ran');
});
