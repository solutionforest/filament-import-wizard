<?php

use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use SolutionForest\FilamentImportWizard\ImportWizardPlugin;
use SolutionForest\FilamentImportWizard\Tests\Fixtures\ImportContacts;
use SolutionForest\FilamentImportWizard\Tests\Fixtures\Team;
use SolutionForest\FilamentImportWizard\Tests\Fixtures\TeamMember;

/** Send a file through the three chunked-upload endpoints under $prefix and return the stored path. */
function chunkedUploadThrough($test, string $prefix, string $content): string
{
    $start = $test->postJson("{$prefix}/import-wizard/upload/start", ['name' => 'web.csv', 'size' => strlen($content)])->assertOk();

    foreach (str_split($content, $start->json('chunkSize')) as $index => $part) {
        $test->post("{$prefix}/import-wizard/upload/chunk", [
            'id' => $start->json('id'),
            'index' => $index,
            'chunk' => UploadedFile::fake()->createWithContent('chunk', $part),
        ], ['Accept' => 'application/json'])->assertOk();
    }

    return $test->postJson("{$prefix}/import-wizard/upload/complete", ['id' => $start->json('id')])->assertOk()->json('path');
}

it('stores chunked uploads in the current tenant\'s folder, so that tenant\'s wizard accepts them', function () {
    [$a, $b] = [Team::query()->create(['name' => 'A']), Team::query()->create(['name' => 'B'])];
    $member = TeamMember::query()->create(['name' => 'Maker', 'team_id' => $a->getKey()]);
    $this->actingAs($member);

    $path = chunkedUploadThrough($this, '/teams/'.$a->getKey(), "name,email\nAna,ana@x.com\n");

    expect($path)->toStartWith('team-imports/teams/tenant-'.$a->getKey().'/');

    Filament::setCurrentPanel(Filament::getPanel('teams'));
    Filament::setTenant($a, isQuiet: true);

    // The wizard links to the tenant's own endpoints and continues with the upload.
    $page = Livewire::test(ImportContacts::class);
    expect($page->instance()->getChunkedUploadUrls()['start'])->toEndWith('/teams/'.$a->getKey().'/import-wizard/upload/start');
    $page->call('chunkedUploadFinished', $path)->assertSet('step', 2);

    // Another tenant's wizard ignores it.
    Filament::setTenant($b, isQuiet: true);
    Livewire::test(ImportContacts::class)->call('chunkedUploadFinished', $path)->assertSet('step', 1);
})->group('security');

it('refuses chunked uploads into a tenant the user cannot access', function () {
    [$a, $b] = [Team::query()->create(['name' => 'A']), Team::query()->create(['name' => 'B'])];
    $this->actingAs(TeamMember::query()->create(['name' => 'Maker', 'team_id' => $a->getKey()]));

    $this->postJson('/teams/'.$b->getKey().'/import-wizard/upload/start', ['name' => 'a.csv', 'size' => 5])->assertNotFound();
    $this->postJson('/teams/import-wizard/upload/start', ['name' => 'a.csv', 'size' => 5])->assertNotFound();
})->group('security');

it('never lets a tenant key leave the tenant\'s upload folder', function (string $key) {
    $tenant = new StringKeyedTeam;
    $tenant->setAttribute('id', $key);
    Filament::setCurrentPanel(Filament::getPanel('teams'));
    Filament::setTenant($tenant, isQuiet: true);

    $directory = ImportWizardPlugin::current()->getDirectory();

    expect($directory)->toMatch('#^team-imports/teams/tenant-[A-Za-z0-9_-]+$#')
        ->and($directory)->not->toBe('team-imports/teams/tenant-');

    Filament::setTenant(null, isQuiet: true);
})->with(['../other', 'a/b', '..', 'x y', str_repeat('k', 80)])->group('security');

it('keeps plain tenant keys readable in folder names', function () {
    $tenant = new StringKeyedTeam;
    $tenant->setAttribute('id', '0190a7d2-7c1e-7b52-9f4e-3c2b1a0d9e8f');

    expect(ImportWizardPlugin::tenantFolder($tenant))->toBe('tenant-0190a7d2-7c1e-7b52-9f4e-3c2b1a0d9e8f');
});

/** A tenant with a string primary key (UUIDs, slugs). */
class StringKeyedTeam extends Team
{
    public $incrementing = false;

    protected $keyType = 'string';
}
