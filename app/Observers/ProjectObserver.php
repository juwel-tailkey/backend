<?php

namespace App\Observers;

use App\Models\Project;
use App\Services\Billing\TrialService;

class ProjectObserver
{
    public function created(Project $project): void
    {
        app(TrialService::class)->startIfNeeded($project);
    }
}
