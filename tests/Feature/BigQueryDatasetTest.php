<?php

namespace Tests\Feature;

use App\Models\BigQueryConnection;
use App\Models\Organization;
use App\Models\User;
use App\Services\BigQuery\BigQueryDatasetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BigQueryDatasetTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_user_on_trial_can_list_datasets_during_setup(): void
    {
        $user = User::query()->create([
            'first_name' => 'New',
            'last_name' => 'User',
            'email' => 'datasets.'.Str::uuid().'@example.com',
            'password' => 'password',
        ]);

        // Dataset listing is part of setup step 3, so it requires an active
        // trial or subscription.
        app(\App\Services\Billing\TrialService::class)->startForUser($user);

        $this->mock(BigQueryDatasetService::class, function ($mock) {
            $mock->shouldReceive('listForRequest')
                ->once()
                ->andReturn([
                    ['id' => 'analytics_100', 'location' => 'US'],
                    ['id' => 'analytics_200', 'location' => 'EU'],
                ]);
        });

        Sanctum::actingAs($user->fresh());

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

    public function test_connecting_stores_the_service_account_json_on_the_connection(): void
    {
        $user = User::query()->create([
            'first_name' => 'New',
            'last_name' => 'User',
            'email' => 'datasets.'.Str::uuid().'@example.com',
            'password' => 'password',
        ]);
        app(\App\Services\Billing\TrialService::class)->startForUser($user);

        $organization = Organization::query()->create([
            'user_id' => $user->id,
            'name' => 'New',
            'industry' => 'SaaS',
        ]);
        $organization->projects()->create([
            'name' => 'First',
            'timezone' => 'UTC',
            'setup_step' => 2,
            'setup_completed' => false,
        ]);

        $payload = json_encode([
            'type' => 'service_account',
            'project_id' => 'demo-gcp',
            'client_email' => 'sa@demo.iam.gserviceaccount.com',
        ], JSON_THROW_ON_ERROR);

        Sanctum::actingAs($user->fresh());

        $this->post('/api/setup/connect', [
            'gcp_project_id' => 'demo-gcp',
            'dataset_id' => 'analytics_1',
            'location' => 'US',
            'service_account' => UploadedFile::fake()->createWithContent('service-account.json', $payload),
        ])->assertOk();

        $connection = BigQueryConnection::query()->first();
        $this->assertNotNull($connection);
        $this->assertSame('service-account.json', $connection->service_account_filename);
        $this->assertTrue($connection->is_connected);

        $stored = $connection->service_account_json;
        $this->assertIsArray($stored);
        $this->assertSame('demo-gcp', $stored['project_id']);
    }
}
