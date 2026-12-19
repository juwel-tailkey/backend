<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Services\BigQuery\BigQueryClientFactory;
use App\Services\BigQuery\SegmentEstimateQueryService;
use App\Services\BigQuery\SegmentFilterBuilder;
use App\Services\BigQuery\SegmentValuesQueryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class SegmentInsightsTest extends TestCase
{
    use RefreshDatabase;

    public function test_values_requires_sign_in(): void
    {
        $this->getJson('/api/segments/values?attribute=country')->assertStatus(401);
    }

    public function test_values_returns_countries_from_the_query_service(): void
    {
        [$user, $project] = $this->makeConnectedProject();
        Sanctum::actingAs($user);

        $values = Mockery::mock(SegmentValuesQueryService::class);
        $values->shouldReceive('fetch')
            ->once()
            ->withArgs(fn ($p, $attribute, $country, $search, $limit) => $p->is($project)
                && $attribute === 'country' && $country === null && $search === null && $limit === 50)
            ->andReturn([
                'values' => [['value' => 'United States', 'sessions' => 155887], ['value' => 'Côte d’Ivoire', 'sessions' => 4]],
                'total' => 2,
                'days' => 90,
            ]);
        $this->app->instance(SegmentValuesQueryService::class, $values);

        $this->getJson('/api/segments/values?attribute=country')
            ->assertOk()
            ->assertExactJson([
                'values' => [['value' => 'United States', 'sessions' => 155887], ['value' => 'Côte d’Ivoire', 'sessions' => 4]],
                'total' => 2,
                'days' => 90,
            ]);
    }

    public function test_values_passes_country_search_and_limit_for_cities(): void
    {
        [$user] = $this->makeConnectedProject();
        Sanctum::actingAs($user);

        $values = Mockery::mock(SegmentValuesQueryService::class);
        $values->shouldReceive('fetch')
            ->once()
            ->withArgs(fn ($p, $attribute, $country, $search, $limit) => $attribute === 'city'
                && $country === 'United States' && $search === 'san' && $limit === 20)
            ->andReturn(['values' => [['value' => 'San Jose', 'sessions' => 2987]], 'total' => 18, 'days' => 90]);
        $this->app->instance(SegmentValuesQueryService::class, $values);

        $this->getJson('/api/segments/values?attribute=city&country=United%20States&search=san&limit=20')
            ->assertOk()
            ->assertJsonPath('values.0.value', 'San Jose')
            ->assertJsonPath('total', 18);
    }

    public function test_values_rejects_attributes_that_have_no_value_list(): void
    {
        [$user] = $this->makeConnectedProject();
        Sanctum::actingAs($user);
        $this->app->instance(SegmentValuesQueryService::class, Mockery::mock(SegmentValuesQueryService::class)->shouldNotReceive('fetch')->getMock());

        $this->getJson('/api/segments/values?attribute=sessions')->assertStatus(422);
        $this->getJson('/api/segments/values?attribute=country&limit=5000')->assertStatus(422);
    }

    public function test_values_needs_a_connected_bigquery_project(): void
    {
        [$user, $project] = $this->makeConnectedProject();
        $project->bigQueryConnection->update(['is_connected' => false]);
        Sanctum::actingAs($user);
        $this->app->instance(SegmentValuesQueryService::class, Mockery::mock(SegmentValuesQueryService::class)->shouldNotReceive('fetch')->getMock());

        $this->getJson('/api/segments/values?attribute=country')
            ->assertStatus(422)
            ->assertJsonPath('error', 'Connect BigQuery for the current project first.');
    }

    public function test_estimate_normalises_conditions_like_saving_a_segment(): void
    {
        [$user, $project] = $this->makeConnectedProject();
        Sanctum::actingAs($user);

        $estimates = Mockery::mock(SegmentEstimateQueryService::class);
        $estimates->shouldReceive('estimate')
            ->once()
            ->withArgs(fn ($p, $conditions) => $p->is($project) && $conditions === [
                ['attribute' => 'device_type', 'operator' => '=', 'value' => 'mobile'],
                ['attribute' => 'sessions', 'operator' => '>=', 'value' => 2],
                ['attribute' => 'city', 'operator' => '=', 'value' => 'São Paulo'],
            ])
            ->andReturn(['users' => 20897, 'totalUsers' => 270154, 'days' => 30]);
        $this->app->instance(SegmentEstimateQueryService::class, $estimates);

        $this->postJson('/api/segments/estimate', ['conditions' => [
            ['attribute' => 'device_type', 'operator' => '=', 'value' => 'Mobile'],
            ['attribute' => 'sessions', 'operator' => '>=', 'value' => '2'],
            ['attribute' => 'city', 'operator' => '=', 'value' => ' São Paulo '],
        ]])
            ->assertOk()
            ->assertExactJson(['users' => 20897, 'totalUsers' => 270154, 'days' => 30]);
    }

    public function test_estimate_rejects_invalid_conditions(): void
    {
        [$user] = $this->makeConnectedProject();
        Sanctum::actingAs($user);
        $this->app->instance(SegmentEstimateQueryService::class, Mockery::mock(SegmentEstimateQueryService::class)->shouldNotReceive('estimate')->getMock());

        $this->postJson('/api/segments/estimate', ['conditions' => []])->assertStatus(422);
        $this->postJson('/api/segments/estimate', ['conditions' => [['attribute' => 'region', 'operator' => '=', 'value' => 'x']]])->assertStatus(422);
        $this->postJson('/api/segments/estimate', ['conditions' => [['attribute' => 'country', 'operator' => '>', 'value' => 'Japan']]])
            ->assertStatus(422)
            ->assertJsonPath('error', 'Operator ">" is not valid for attribute "country".');
        $this->postJson('/api/segments/estimate', ['conditions' => [['attribute' => 'sessions', 'operator' => '>', 'value' => 'lots']]])
            ->assertStatus(422);
    }

    public function test_values_sql_matches_the_segment_filter_columns_and_keeps_inputs_as_parameters(): void
    {
        $service = new SegmentValuesQueryService(Mockery::mock(BigQueryClientFactory::class));
        $sql = $service->buildSql('`p.d.events_*`', 'city', true, true);

        $this->assertStringContainsString('geo.city AS value', $sql);
        $this->assertStringContainsString('AND geo.country = @country', $sql);
        $this->assertStringContainsString('STRPOS(LOWER(geo.city), LOWER(@search)) > 0', $sql);
        $this->assertStringContainsString("!= '(not set)'", $sql);
        $this->assertStringContainsString('LIMIT @row_limit', $sql);

        $plain = $service->buildSql('`p.d.events_*`', 'country', false, false);
        $this->assertStringContainsString('geo.country AS value', $plain);
        $this->assertStringNotContainsString('@country', $plain);
        $this->assertStringNotContainsString('@search', $plain);
    }

    public function test_estimate_sql_uses_the_same_session_filter_as_the_reports(): void
    {
        $filter = new SegmentFilterBuilder();
        $service = new SegmentEstimateQueryService(Mockery::mock(BigQueryClientFactory::class), $filter);
        $conditions = [
            ['attribute' => 'country', 'operator' => '=', 'value' => 'United States'],
            ['attribute' => 'sessions', 'operator' => '>=', 'value' => 2],
        ];

        $sql = $service->buildSql('`p.d.events_*`', $conditions);
        $expectedPredicate = $filter->sessionPredicate($conditions, '`p.d.events_*`', '@start_suffix', '@end_suffix', "CONCAT(user_pseudo_id, '-', ga_session_id)");

        $this->assertStringContainsString(trim($expectedPredicate), $sql);
        $this->assertStringContainsString('COUNT(DISTINCT user_pseudo_id) FROM base) AS total_users', $sql);
        $this->assertStringNotContainsString('United States', $sql, 'condition values must be query parameters');
    }

    public function test_query_services_send_every_parameter_the_sql_uses(): void
    {
        [, $project] = $this->makeConnectedProject();
        config([
            'bigquery.segment_values_cache_ttl' => 0,
            'bigquery.segment_estimate_cache_ttl' => 0,
        ]);
        $this->travelTo(now()->setDate(2026, 12, 19));

        $captured = [];
        $client = Mockery::mock(\Google\Cloud\BigQuery\BigQueryClient::class);
        $client->shouldReceive('query')->andReturnUsing(function (string $sql) use (&$captured) {
            $config = Mockery::mock(\Google\Cloud\BigQuery\QueryJobConfiguration::class);
            $config->shouldReceive('parameters')->andReturnUsing(function (array $params) use ($sql, $config, &$captured) {
                $captured[] = ['sql' => $sql, 'params' => $params];

                return $config;
            });

            return $config;
        });
        $client->shouldReceive('runQuery')->andReturn(
            [['value' => 'San Jose', 'sessions' => 2987, 'total' => 18]],
            [['users' => 20897, 'total_users' => 270154]]
        );
        $factory = Mockery::mock(BigQueryClientFactory::class);
        $factory->shouldReceive('forProject')->andReturn($client);
        $factory->shouldReceive('connectionFor')->andReturn($project->bigQueryConnection);

        $values = (new SegmentValuesQueryService($factory))->fetch($project, 'city', 'United States', 'san', 20);
        $estimate = (new SegmentEstimateQueryService($factory, new SegmentFilterBuilder()))->estimate($project, [
            ['attribute' => 'country', 'operator' => '=', 'value' => 'United States'],
            ['attribute' => 'sessions', 'operator' => '>=', 'value' => 2],
        ]);

        $this->assertSame(['values' => [['value' => 'San Jose', 'sessions' => 2987]], 'total' => 18, 'days' => 90], $values);
        $this->assertSame(['users' => 20897, 'totalUsers' => 270154, 'days' => 30], $estimate);

        $this->assertCount(2, $captured);
        foreach ($captured as $run) {
            preg_match_all('/@([a-z_0-9]+)/', $run['sql'], $used);
            $this->assertEqualsCanonicalizing(array_unique($used[1]), array_keys($run['params']));
            $this->assertStringContainsString('`customer-project.analytics_123.events_*`', $run['sql']);
        }
        $this->assertSame('20260921', $captured[0]['params']['start_suffix']);
        $this->assertSame('20261219', $captured[0]['params']['end_suffix']);
        $this->assertSame('20261120', $captured[1]['params']['start_suffix']);
    }

    /**
     * @return array{0: User, 1: Project}
     */
    private function makeConnectedProject(): array
    {
        $user = User::query()->create([
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada.'.Str::uuid().'@example.com',
            'password' => 'password',
        ]);
        $organization = Organization::query()->create([
            'user_id' => $user->id,
            'name' => 'Ada',
            'industry' => 'Software',
        ]);
        $project = $organization->projects()->create([
            'name' => 'First',
            'timezone' => 'UTC',
            'setup_step' => 1,
            'setup_completed' => false,
        ]);
        $project->bigQueryConnection()->create([
            'gcp_project_id' => 'customer-project',
            'dataset_id' => 'analytics_123',
            'location' => 'US',
            'is_connected' => true,
        ]);

        return [$user->fresh(), $project->fresh('bigQueryConnection')];
    }
}
