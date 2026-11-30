<?php

namespace SolutionForest\FilamentImportWizard\Tests\Fixtures;

use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Collection;

/** A user of exactly one team (`team_id`), for the tenancy tests. */
class TeamMember extends User implements FilamentUser, HasTenants
{
    protected $table = 'users';

    protected $guarded = [];

    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return (string) $tenant->getKey() === (string) $this->getAttribute('team_id');
    }

    /** @return Collection<int, Team> */
    public function getTenants(Panel $panel): Collection
    {
        return Team::query()->whereKey($this->getAttribute('team_id'))->get();
    }
}
