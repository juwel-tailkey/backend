<?php

namespace Tests\Feature;

use App\Models\BillingAccount;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Services\Billing\TrialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;
use Tests\TestCase;

class BillingAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());
        parent::tearDown();
    }

    public function test_trial_starts_once_when_the_first_project_is_created(): void
    {
        [$user, $organization, $account] = $this->makeAccount();
        $endsAt = $account->trial_ends_at->getTimestamp();

        $this->travel(2)->days();

        $organization->projects()->create([
            'name' => 'Second',
            'timezone' => 'UTC',
            'setup_step' => 1,
            'setup_completed' => false,
        ]);

        $this->assertSame($endsAt, $account->fresh()->trial_ends_at->getTimestamp());
        $this->assertSame(1, BillingAccount::query()->where('user_id', $user->id)->count());
    }

    public function test_backfill_grants_a_trial_only_to_users_who_already_have_a_project(): void
    {
        $withProject = $this->makeUser('Ada', 'Lovelace');
        $withoutProject = $this->makeUser('Grace', 'Hopper');
        $organization = Organization::query()->create([
            'user_id' => $withProject->id,
            'name' => 'Ada',
            'industry' => 'Software',
        ]);

        Project::withoutEvents(function () use ($organization): void {
            $organization->projects()->create([
                'name' => 'Existing',
                'timezone' => 'UTC',
                'setup_step' => 1,
                'setup_completed' => false,
            ]);
        });

        $withProject->billingAccount()?->delete();

        app(TrialService::class)->backfillExistingAccounts();

        $this->assertNotNull($withProject->fresh()->billingAccount->trial_ends_at);
        $this->assertTrue($withProject->fresh()->billingAccount->trial_ends_at->isFuture());
        $this->assertNull($withoutProject->fresh()->billingAccount);
    }

    public function test_a_new_user_sees_the_billing_step_without_an_automatic_trial(): void
    {
        $user = $this->makeUser('New', 'User');
        Sanctum::actingAs($user);

        $this->getJson('/api/billing/status')
            ->assertOk()
            ->assertJsonPath('access', false)
            ->assertJsonPath('needsProject', true);

        $this->getJson('/api/segments')->assertStatus(402);

        // Reading setup state is always allowed and must land on the billing
        // step without silently starting a trial or creating a project.
        $this->getJson('/api/setup')
            ->assertOk()
            ->assertJsonPath('currentStep', 1);

        $this->assertNull($user->fresh()->billingAccount?->trial_ends_at);
        $this->assertSame(0, Project::query()->count());
    }

    public function test_starting_the_trial_unlocks_the_project_step(): void
    {
        $user = $this->makeUser('New', 'User');
        Sanctum::actingAs($user);

        $this->postJson('/api/billing/trial')
            ->assertOk()
            ->assertJsonPath('access', true);

        $this->assertNotNull($user->fresh()->billingAccount?->trial_ends_at);

        Sanctum::actingAs($user->fresh());
        $this->getJson('/api/setup')
            ->assertOk()
            ->assertJsonPath('currentStep', 2);
    }

    public function test_expired_trial_locks_product_routes_but_leaves_setup_readable(): void
    {
        [$user] = $this->makeAccount();
        $user->billingAccount->forceFill(['trial_ends_at' => now()->subDay()])->save();

        Sanctum::actingAs($user);

        $this->getJson('/api/segments')->assertStatus(402);
        // Setup state stays readable, but setup mutations require access.
        $this->getJson('/api/setup')->assertOk();
        $this->postJson('/api/setup/connect', [])->assertStatus(402);
        $this->postJson('/api/projects', [])->assertStatus(402);
        $this->getJson('/api/projects')->assertOk();
        $this->getJson('/api/billing/status')
            ->assertOk()
            ->assertJsonPath('access', false)
            ->assertJsonPath('status', 'locked');
    }

    public function test_active_subscription_allows_product_routes_after_the_trial(): void
    {
        [$user] = $this->makeAccount();
        $account = $user->billingAccount;
        $account->forceFill(['trial_ends_at' => now()->subDay()])->save();
        $account->subscriptions()->create([
            'type' => 'default',
            'stripe_id' => 'sub_active',
            'stripe_status' => 'active',
            'stripe_price' => 'price_monthly',
            'quantity' => 1,
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/segments')->assertOk();
    }

    public function test_past_due_subscription_is_locked(): void
    {
        [$user] = $this->makeAccount();
        $account = $user->billingAccount;
        $account->subscriptions()->create([
            'type' => 'default',
            'stripe_id' => 'sub_past_due',
            'stripe_status' => 'past_due',
            'stripe_price' => 'price_monthly',
            'quantity' => 1,
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/segments')->assertStatus(402);
    }

    public function test_invoice_download_rejects_another_customers_invoice(): void
    {
        config([
            'cashier.secret' => 'sk_test_secret',
            'cashier.key' => 'pk_test_key',
        ]);

        [$user] = $this->makeAccount();
        $user->billingAccount->forceFill(['stripe_id' => 'cus_owner'])->save();

        $client = Mockery::mock(ClientInterface::class);
        $client->shouldReceive('request')->once()->andReturn([
            json_encode([
                'id' => 'in_other',
                'object' => 'invoice',
                'customer' => 'cus_other',
                'status' => 'paid',
                'total' => 9900,
                'currency' => 'usd',
                'number' => 'INV-0001',
                'created' => 1_710_000_000,
                'livemode' => false,
            ]),
            200,
            ['request-id' => 'req_test'],
        ]);
        ApiRequestor::setHttpClient($client);

        Sanctum::actingAs($user);

        $this->getJson('/api/billing/invoices/in_other/download')->assertNotFound();
    }

    private function makeUser(string $firstName, string $lastName): User
    {
        return User::query()->create([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => Str::lower($firstName).'.'.Str::uuid().'@example.com',
            'password' => 'password',
        ]);
    }

    /**
     * @return array{0: User, 1: Organization, 2: BillingAccount}
     */
    private function makeAccount(): array
    {
        $user = $this->makeUser('Ada', 'Lovelace');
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

        $account = $user->fresh()->billingAccount;
        $this->assertNotNull($account);
        $this->assertTrue($account->trial_ends_at->isFuture());

        return [$user->fresh(), $organization, $account];
    }
}
