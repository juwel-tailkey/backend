<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Services\BigQuery\BigQueryDatasetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BigQueryDatasetTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_user_can_list_datasets_before_billing(): void
    {
        $user = User::query()->create([
            'first_name' => 'New',
            'last_name' => 'User',
            'email' => 'datasets.'.Str::uuid().'@example.com',
            'password' => 'password',
        ]);

        $this->mock(BigQueryDatasetService::class, function ($mock) {
            $mock->shouldReceive('listForRequest')
                ->once()
                ->andReturn([
                    ['id' => 'analytics_100', 'location' => 'US'],
                    ['id' => 'analytics_200', 'location' => 'EU'],
                ]);
        });

        Sanctum::actingAs($user);

        $this->postJson('/api/bigquery/datasets')
            ->assertOk()
            ->assertJsonPath('datasets.0.id', 'analytics_100')
            ->assertJsonPath('datasets.1.id', 'analytics_200');
    }

    public function test_dataset_listing_requires_a_key_when_none_is_stored(): void
    {
        $user = User::query()->create([
            'first_name' => 'New',
            'last_name' => 'User',
            'email' => 'datasets.'.Str::uuid().'@example.com',
            'password' => 'password',
        ]);
        $organization = Organization::query()->create([
            'user_id' => $user->id,
            'name' => 'New',
            'industry' => 'SaaS',
        ]);
        $organization->projects()->create([
            'name' => 'First',
            'timezone' => 'UTC',
            'setup_step' => 1,
            'setup_completed' => false,
        ]);

        Sanctum::actingAs($user->fresh());

        $this->postJson('/api/bigquery/datasets')
            ->assertStatus(422)
            ->assertJsonPath('error', 'Upload a service account JSON key to load datasets.');
    }

    public function test_expired_trial_cannot_list_datasets(): void
    {
        $user = User::query()->create([
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'datasets.'.Str::uuid().'@example.com',
            'password' => 'password',
        ]);
        $organization = Organization::query()->create([
            'user_id' => $user->id,
            'name' => 'Ada',
            'industry' => 'Software',
        ]);
        $organization->projects()->create([
            'name' => 'First',
            'timezone' => 'UTC',
            'setup_step' => 1,
            'setup_completed' => false,
        ]);

        $user->fresh()->billingAccount->forceFill(['trial_ends_at' => now()->subDay()])->save();

        Sanctum::actingAs($user->fresh());

        $this->postJson('/api/bigquery/datasets')->assertStatus(402);
    }
}
