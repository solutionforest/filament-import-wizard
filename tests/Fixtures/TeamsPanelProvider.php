<?php

namespace SolutionForest\FilamentImportWizard\Tests\Fixtures;

use Filament\Panel;
use Filament\PanelProvider;
use SolutionForest\FilamentImportWizard\ImportWizardPlugin;

/** A panel with tenancy, whose approvers may see every run of their tenant. */
class TeamsPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel->id('teams')->path('teams')->tenant(Team::class)->plugin(
            ImportWizardPlugin::make()
                ->pages([ImportContacts::class])
                ->disk('imports')
                ->directory('team-imports')
                ->chunkedUploads()
                ->requireApproval()
                ->canViewAllAuditsUsing(fn (): bool => true)
                ->canApproveUsing(fn (): bool => true),
        );
    }
}
