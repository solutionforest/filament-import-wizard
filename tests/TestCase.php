<?php

namespace SolutionForest\FilamentImportWizard\Tests;

use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Filament\Actions\ActionsServiceProvider;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Infolists\InfolistsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Livewire\LivewireServiceProvider;
use Maatwebsite\Excel\ExcelServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use SolutionForest\FilamentImportWizard\ImportWizardServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            BladeIconsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            LivewireServiceProvider::class,
            ...(class_exists(ExcelServiceProvider::class) ? [ExcelServiceProvider::class] : []),
            SupportServiceProvider::class,
            ActionsServiceProvider::class,
            FormsServiceProvider::class,
            InfolistsServiceProvider::class,
            NotificationsServiceProvider::class,
            SchemasServiceProvider::class,
            TablesServiceProvider::class,
            FilamentServiceProvider::class,
            ImportWizardServiceProvider::class,
            Fixtures\TestPanelProvider::class,
            Fixtures\StaffPanelProvider::class,
            Fixtures\PlainPanelProvider::class,
            Fixtures\ParallelPanelProvider::class,
            Fixtures\TeamsPanelProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app->bind(Authenticatable::class, User::class);
        // The package looks users up through the auth provider (Laravel's own binding of the
        // Authenticatable contract is the current user, which is null on a queue worker).
        $app['config']->set('auth.providers.users.model', User::class);
        // Filament 5.12+ restores the panel in queued import jobs and, for users that are not a
        // FilamentUser (the plain test user), only allows that in the local environment.
        $app['config']->set('app.env', 'local');
        $app['config']->set('database.default', 'testing');

        // CI also runs the suite on PostgreSQL and MySQL: DB_CONNECTION=pgsql|mysql plus DB_HOST etc.
        $driver = getenv('DB_CONNECTION');
        if (in_array($driver, ['pgsql', 'mysql'], true)) {
            $app['config']->set('database.connections.testing', [
                'driver' => $driver,
                'host' => getenv('DB_HOST') ?: '127.0.0.1',
                'port' => getenv('DB_PORT') ?: ($driver === 'pgsql' ? '5432' : '3306'),
                'database' => getenv('DB_DATABASE') ?: 'import_wizard_test',
                'username' => getenv('DB_USERNAME') ?: 'root',
                'password' => getenv('DB_PASSWORD') ?: '',
                'charset' => $driver === 'pgsql' ? 'utf8' : 'utf8mb4',
                'collation' => $driver === 'mysql' ? 'utf8mb4_unicode_ci' : null,
                'prefix' => '',
                'search_path' => 'public',
                'sslmode' => 'prefer',
            ]);
        }
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.batching.database', 'testing');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('filesystems.disks.imports', [
            'driver' => 'local',
            'root' => sys_get_temp_dir().'/import-wizard-tests',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // A server database keeps its tables between tests (SQLite in memory starts empty).
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            Schema::dropAllTables();
        }

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
        });
        Schema::create('teams', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('contacts', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->timestamps();
        });
        Schema::create('job_batches', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });

        // Filament's stubs in dependency order (failed rows reference imports; PostgreSQL and MySQL check that).
        $filament = array_map(
            fn (string $table): string => dirname(__DIR__)."/vendor/filament/actions/database/migrations/create_{$table}_table.php",
            ['imports', 'exports', 'failed_import_rows'],
        );

        foreach (array_merge($filament, glob(dirname(__DIR__).'/database/migrations/*.php') ?: []) as $migration) {
            (require $migration)->up();
        }

        @mkdir(sys_get_temp_dir().'/import-wizard-tests', recursive: true);
        File::cleanDirectory(sys_get_temp_dir().'/import-wizard-tests');
    }
}
