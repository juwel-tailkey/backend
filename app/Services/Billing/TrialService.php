<?php

namespace App\Services\Billing;

use App\Models\BillingAccount;
use App\Models\Project;
use App\Models\User;
use App\Services\Settings\AppSettingsService;

class TrialService
{
    public function __construct(private readonly AppSettingsService $settings)
    {
    }

    public function startIfNeeded(Project $project): void
    {
        $user = $project->organization()->first()?->user;

        if (! $user) {
            return;
        }

        $this->startForUser($user);
    }

    /**
     * Start a fresh trial for a user who has never been billed and has no
     * trial yet. Returns the billing account either way.
     */
    public function startForUser(User $user): BillingAccount
    {
        $account = BillingAccount::query()->firstOrCreate(['user_id' => $user->id]);

        if ($account->trial_ends_at !== null || $account->subscriptions()->exists()) {
            return $account;
        }

        $account->forceFill([
            'trial_ends_at' => now()->addDays($this->settings->trialDays()),
        ])->save();

        return $account;
    }

    /**
     * One fresh trial for every account that already has a project and has
     * never been billed. Users with no project wait until they create one.
     */
    public function backfillExistingAccounts(): void
    {
        $trialEndsAt = now()->addDays($this->settings->trialDays());

        User::query()
            ->whereHas('organizations.projects')
            ->whereDoesntHave('billingAccount')
            ->orderBy('id')
            ->each(function (User $user) use ($trialEndsAt): void {
                $account = BillingAccount::query()->create(['user_id' => $user->id]);
                $account->forceFill(['trial_ends_at' => $trialEndsAt])->save();
            });
    }
}
