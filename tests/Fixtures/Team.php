<?php

namespace SolutionForest\FilamentImportWizard\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

/** A Filament tenant for the tenancy tests. */
class Team extends Model
{
    protected $table = 'teams';

    protected $guarded = [];
}
