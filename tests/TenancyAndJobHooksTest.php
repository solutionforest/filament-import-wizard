<?php

use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use SolutionForest\FilamentImportWizard\Audit\AuditRecorder;
use SolutionForest\FilamentImportWizard\Audit\ImportApprovals;
use SolutionForest\FilamentImportWizard\Checks\Stores\DatabaseSeenStore;
use SolutionForest\FilamentImportWizard\Checks\Stores\SqliteSeenStore;
use SolutionForest\FilamentImportWizard\Checks\UniqueInFile;
use SolutionForest\FilamentImportWizard\Contracts\CommitsRowsIndividually;
use SolutionForest\FilamentImportWizard\Headless\HeadlessImport;
use SolutionForest\FilamentImportWizard\ImportWizardPlugin;
use SolutionForest\FilamentImportWizard\Models\AuditStatus;
use SolutionForest\FilamentImportWizard\Models\ImportAudit;
use SolutionForest\FilamentImportWizard\Pages\ImportAuditsPage;
use SolutionForest\FilamentImportWizard\Support\ImportJobContext;
use SolutionForest\FilamentImportWizard\Support\JobRun;
use SolutionForest\FilamentImportWizard\Support\LocaleColumns;
use SolutionForest\FilamentImportWizard\Tests\Fixtures\Contact;
use SolutionForest\FilamentImportWizard\Tests\Fixtures\ContactImporter;
use SolutionForest\FilamentImportWizard\Tests\Fixtures\ImportContacts;
use SolutionForest\FilamentImportWizard\Tests\Fixtures\Team;

afterEach(fn () => ImportJobContext::flush());

function pendingAuditFor(?Team $team, User $maker): ImportAudit
{
    Storage::disk('imports')->put('team-imports/t.csv', "name,email\nAna,ana@x.com\n");
    $recorder = app(AuditRecorder::class);
    $audit = $recorder->uploaded('teams', $maker, ContactImporter::class, 't.csv', 'imports', 'team-imports/t.csv', 'team-imports/t.csv', ',', null, $team);
    $recorder->reviewed($audit, ['name' => 'name', 'email' => 'email'], [], 1, 0, []);
    $recorder->submitted($audit, $maker);

    return $audit->refresh();
}

it('records the Filament tenant of a run and scopes audits to it', function () {
    $maker = User::forceCreate(['name' => 'Maker']);
    [$a, $b] = [Team::query()->create(['name' => 'A']), Team::query()->create(['name' => 'B'])];

    $ofA = pendingAuditFor($a, $maker);
    $ofB = pendingAuditFor($b, $maker);
    $untenanted = pendingAuditFor(null, $maker);

    expect($ofA->tenant_type)->toBe($a->getMorphClass())
        ->and($ofA->tenant_id)->toBe((string) $a->getKey())
        ->and($untenanted->tenant_id)->toBeNull()
        ->and(ImportAudit::query()->forTenant($a)->pluck('id')->all())->toBe([$ofA->id])
        ->and(ImportAudit::query()->forTenant(null)->pluck('id')->all())->toBe([$untenanted->id])
        ->and($ofA->belongsToTenant($a))->toBeTrue()
        ->and($ofA->belongsToTenant($b))->toBeFalse()
        ->and($untenanted->belongsToTenant(null))->toBeTrue();
});

it('shows and lets approvers decide only the current tenant\'s runs', function () {
    $maker = User::forceCreate(['name' => 'Maker']);
    $checker = User::forceCreate(['name' => 'Checker']);
    [$a, $b] = [Team::query()->create(['name' => 'A']), Team::query()->create(['name' => 'B'])];
    $ofA = pendingAuditFor($a, $maker);
    $ofB = pendingAuditFor($b, $maker);

    $this->actingAs($checker);
    Filament::setCurrentPanel(Filament::getPanel('teams'));
    Filament::setTenant($a, isQuiet: true);

    Livewire::test(ImportAuditsPage::class)
        ->assertCanSeeTableRecords([$ofA])
        ->assertCanNotSeeTableRecords([$ofB]);

    $approvals = app(ImportApprovals::class);
    expect($approvals->canDecide($ofA, $checker))->toBeTrue()
        ->and($approvals->canDecide($ofB, $checker))->toBeFalse()
        ->and(fn () => $approvals->reject($ofB, $checker, 'not yours'))->toThrow(AuthorizationException::class)
        ->and($ofB->refresh()->status)->toBe(AuditStatus::PendingApproval);

    Filament::setTenant($b, isQuiet: true);
    expect($approvals->canDecide($ofB, $checker))->toBeTrue();
})->group('security');

it('records the tenant of a headless run', function () {
    $team = Team::query()->create(['name' => 'A']);
    Storage::disk('imports')->put('api/t.csv', "name,email\nAna,ana@x.com\n");

    HeadlessImport::for(ContactImporter::class)->file('api/t.csv', disk: 'imports')->autoMap()
        ->user(User::forceCreate(['name' => 'Api']))->tenant($team)->audit()->start();

    expect(ImportAudit::query()->sole()->belongsToTenant($team))->toBeTrue();
});

it('wraps every queued import job in the registered callbacks, outermost first', function () {
    $calls = [];
    ImportJobContext::around(function (JobRun $run, Closure $next) use (&$calls): mixed {
        $calls[] = ['outer', $run->stage, $run->import instanceof Import, $run->importer];

        return $next();
    });
    ImportJobContext::around(function (JobRun $run, Closure $next) use (&$calls): mixed {
        $calls[] = ['inner', $run->stage];

        return $next();
    });
    Storage::disk('imports')->put('api/w.csv', "name,email\nAna,ana@x.com\nBen,ben@x.com\nCy,cy@x.com\n");

    HeadlessImport::for(ContactImporter::class)->file('api/w.csv', disk: 'imports')->autoMap()
        ->user(User::forceCreate(['name' => 'Api']))->chunkSize(2)->start();

    // Two slices of two and one row, each wrapped by both callbacks.
    expect(Contact::count())->toBe(3)
        ->and($calls)->toBe([
            ['outer', JobRun::IMPORT, true, ContactImporter::class], ['inner', JobRun::IMPORT],
            ['outer', JobRun::IMPORT, true, ContactImporter::class], ['inner', JobRun::IMPORT],
        ]);
});

it('wraps queued review jobs too, and skips a job whose callback does not continue', function () {
    $stages = [];
    ImportJobContext::around(function (JobRun $run, Closure $next) use (&$stages): mixed {
        $stages[] = $run->stage;

        return $run->isImport() ? null : $next();
    });

    $this->actingAs(User::forceCreate(['name' => 'Admin']));
    Filament::setCurrentPanel(Filament::getPanel('parallel'));
    $lines = ['name,email'];
    foreach (range(1, 25) as $i) {
        $lines[] = "Person {$i},".($i === 7 ? 'bad' : ($i === 22 ? '' : "p{$i}@x.com"));
    }
    Storage::disk('imports')->put('import-wizard/parallel/h.csv', implode("\n", $lines)."\n");
    $page = Livewire::test(ImportContacts::class)
        ->set('data.file', ['uuid' => 'import-wizard/parallel/h.csv'])
        ->call('analyzeUpload')
        ->call('confirmMapping');
    for ($guard = 0; ! $page->get('reviewFinished') && $guard < 10; $guard++) {
        $page->call('reviewNextSlice');
    }

    expect($page->get('reviewFinished'))->toBeTrue()
        ->and($page->get('invalidRows'))->toBe(2)
        ->and($stages)->not->toBeEmpty()
        ->and(array_unique($stages))->toBe([JobRun::REVIEW]);

    $page->call('startImport');

    expect(array_values(array_unique($stages)))->toBe([JobRun::REVIEW, JobRun::IMPORT])
        ->and(Contact::count())->toBe(0);
});

it('writes translated columns through a custom writer', function () {
    $importer = new WriterStubImporter(new Import, ['title_en' => 'title_en', 'title_zh_HK' => 'title_zh_HK'], []);
    $record = $importer->fill(['title_en' => 'Hello', 'title_zh_HK' => ''], new WriterStub);

    // Only the writer saw the value; blank values are skipped.
    expect($record->written)->toBe(['en' => 'Hello'])
        ->and($record->getAttributes())->toBe([]);
});

it('uses SQLite for duplicate checks only when the extension is loaded, else the database', function () {
    config(['import-wizard.seen_store' => 'auto']);
    expect(UniqueInFile::defaultStore())->toBeInstanceOf(extension_loaded('pdo_sqlite') ? SqliteSeenStore::class : DatabaseSeenStore::class);

    config(['import-wizard.seen_store' => 'database']);
    expect(UniqueInFile::defaultStore())->toBeInstanceOf(DatabaseSeenStore::class);
});

class WriterStub extends Model
{
    /** @var array<string, mixed> */
    public array $written = [];
}

class WriterStubImporter extends Importer
{
    protected static ?string $model = WriterStub::class;

    public static function getColumns(): array
    {
        return LocaleColumns::make('title', ['en', 'zh_HK'])
            ->writeUsing(function (Model $record, string $locale, mixed $value): void {
                if ($record instanceof WriterStub) {
                    $record->written[$locale] = $value;
                }
            })
            ->columns();
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        return '';
    }

    /** @param array<string, mixed> $data */
    public function fill(array $data, WriterStub $record): WriterStub
    {
        $this->data = $data;
        $this->record = $record;
        $this->fillRecord();

        return $record;
    }
}

it('keeps each tenant\'s uploads in its own folder and prunes them all', function () {
    [$a, $b] = [Team::query()->create(['name' => 'A']), Team::query()->create(['name' => 'B'])];
    Filament::setCurrentPanel(Filament::getPanel('teams'));
    $plugin = ImportWizardPlugin::current();

    Filament::setTenant($a, isQuiet: true);
    $ofA = $plugin->getDirectory();
    Filament::setTenant($b, isQuiet: true);
    $ofB = $plugin->getDirectory();

    expect($ofA)->toBe('team-imports/teams/tenant-'.$a->getKey())
        ->and($ofB)->toBe('team-imports/teams/tenant-'.$b->getKey());

    Storage::disk('imports')->put($ofA.'/.chunks/old/manifest.json', json_encode(['created_at' => time() - 100 * 3600]));
    Filament::setTenant(null, isQuiet: true);

    $this->artisan('import-wizard:prune-uploads')->assertSuccessful();

    expect(Storage::disk('imports')->exists($ofA.'/.chunks/old/manifest.json'))->toBeFalse();
});

it('commits row by row for importers that opt in, and still counts once per slice', function () {
    Storage::disk('imports')->put('api/rows.csv', "name,email\nAna,ana@x.com\nBen,bad\nCy,cy@x.com\n");
    $user = User::forceCreate(['name' => 'Api']);
    RowLevelImporter::$levels = [];

    $import = HeadlessImport::for(RowLevelImporter::class)->file('api/rows.csv', disk: 'imports')->autoMap()->user($user)->start(allowInvalid: true);

    $rowByRow = RowLevelImporter::$levels;
    expect($import->refresh()->successful_rows)->toBe(2)
        ->and($import->processed_rows)->toBe(3)
        ->and($import->getFailedRowsCount())->toBe(1);

    // The same rows without the opt-in run one transaction deeper: inside the slice's transaction.
    // (On the sync queue Laravel runs batch jobs inside its own batch transaction, so compare levels.)
    PlainLevelImporter::$levels = [];
    HeadlessImport::for(PlainLevelImporter::class)->file('api/rows.csv', disk: 'imports')->autoMap()->user($user)->start(allowInvalid: true);
    expect($rowByRow)->toHaveCount(2)
        ->and(PlainLevelImporter::$levels)->toBe(array_map(fn (int $level): int => $level + 1, $rowByRow));
});

class PlainLevelImporter extends ContactImporter
{
    /** @var list<int> */
    public static array $levels = [];

    public function saveRecord(): void
    {
        static::$levels[] = DB::transactionLevel();
        parent::saveRecord();
    }
}

class RowLevelImporter extends PlainLevelImporter implements CommitsRowsIndividually {}
