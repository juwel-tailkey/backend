<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Project;
use App\Models\ReportGenerator;
use App\Models\User;
use App\Services\BigQuery\BigQueryClientFactory;
use App\Services\BigQuery\BlockFlowQueryService;
use App\Services\BigQuery\DashboardSummaryQueryService;
use App\Services\BigQuery\PageImpactQueryService;
use App\Services\BigQuery\TopConvertingPathsQueryService;
use App\Services\Settings\AppSettingsService;
use Carbon\Carbon;
use Google\Cloud\BigQuery\BigQueryClient;
use Google\Cloud\BigQuery\QueryJobConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

/**
 * The BigQuery versions of the Dashboard's data (report_source = bigquery):
 * the shapes the dashboard screens read, with BigQuery itself faked.
 */
class DashboardBigQueryTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{sql: string, params: array<string, mixed>}> */
    private array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'bigquery.dashboard_summary_cache_ttl' => 0,
            'bigquery.block_flow_cache_ttl' => 0,
            'bigquery.converting_paths_cache_ttl' => 0,
            'bigquery.page_impact_cache_ttl' => 0,
        ]);
    }

    /* ---------- headline numbers ---------- */

    public function test_summary_shape_uses_fractions_and_previous_period_changes(): void
    {
        $current = ['sessions' => 40000, 'conversions' => 1360, 'avgTouchpoints' => 4.24, 'medianDays' => 3.38, 'topSource' => 'google', 'topMedium' => 'organic', 'topConversions' => 408];
        $prior = ['sessions' => 38000, 'conversions' => 1200, 'avgTouchpoints' => 4.41, 'medianDays' => 3.52, 'topSource' => 'google', 'topMedium' => 'organic', 'topConversions' => 380];

        $summary = DashboardSummaryQueryService::shape($current, $prior);
        $overview = $summary['journeyOverview'];

        $this->assertSame(1360.0, $overview['conversions']);
        $this->assertSame(13.3, $overview['conversionChangePercent']);
        $this->assertEqualsWithDelta(0.034, $overview['conversionRate'], 1e-6);
        $this->assertEqualsWithDelta(0.034 - 1200 / 38000, $overview['conversionRateChangePoints'], 1e-6);
        $this->assertSame(4.2, $overview['avgTouchpointsToConvert']);
        $this->assertSame(-0.2, $overview['avgTouchpointsChange']);
        $this->assertSame(3.4, $overview['medianDaysToConvert']);
        $this->assertSame(-0.1, $overview['medianDaysChange']);
        $this->assertSame('google / organic', $summary['performanceData']['topConvertingChannel']);
        $this->assertSame(0.3, $summary['performanceData']['topConvertingChannelShare']);
        $this->assertSame($summary['performanceData']['conversions'], $summary['conversions'], 'top-level copy kept for the Performance data page');
    }

    public function test_summary_handles_an_empty_previous_period(): void
    {
        $current = ['sessions' => 10, 'conversions' => 1, 'avgTouchpoints' => 2.0, 'medianDays' => 0.0, 'topSource' => '(direct)', 'topMedium' => '(none)', 'topConversions' => 1];
        $empty = ['sessions' => 0, 'conversions' => 0, 'avgTouchpoints' => null, 'medianDays' => null, 'topSource' => null, 'topMedium' => null, 'topConversions' => 0];

        $overview = DashboardSummaryQueryService::shape($current, $empty)['journeyOverview'];

        $this->assertNull($overview['conversionChangePercent']);
        $this->assertNull($overview['conversionRateChangePoints']);
        $this->assertNull($overview['avgTouchpointsChange']);
    }

    public function test_prior_period_is_the_same_length_just_before(): void
    {
        [$start, $end] = DashboardSummaryQueryService::priorPeriod(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-19'));

        $this->assertSame('2026-11-12', $start->toDateString());
        $this->assertSame('2026-11-30', $end->toDateString());
    }

    public function test_summary_endpoint_reads_bigquery_when_that_source_is_on(): void
    {
        [$user, $project] = $this->makeProject();
        app(AppSettingsService::class)->set(AppSettingsService::REPORT_SOURCE, AppSettingsService::REPORT_SOURCE_BIGQUERY);
        Sanctum::actingAs($user);
        $this->fakeBigQuery([
            [['sessions' => 40000, 'conversions' => 1360, 'avg_touchpoints' => 4.2, 'median_days' => 3.4, 'top_channel' => ['source' => 'google', 'medium' => 'organic', 'conversions' => 408]]],
            [['sessions' => 38000, 'conversions' => 1200, 'avg_touchpoints' => 4.4, 'median_days' => 3.5, 'top_channel' => ['source' => 'google', 'medium' => 'organic', 'conversions' => 380]]],
        ]);
        $segment = $project->segments()->create(['user_id' => $user->id, 'name' => 'Mobile', 'color' => '#257de0', 'status' => 'active', 'conditions' => [['attribute' => 'device_type', 'operator' => '=', 'value' => 'mobile']]]);

        $this->postJson('/api/dashboard-summary', ['project_id' => $project->id, 'start' => '2026-12-01', 'end' => '2026-12-19', 'segmentId' => $segment->id])
            ->assertOk()
            ->assertJsonPath('journeyOverview.conversions', 1360)
            ->assertJsonPath('journeyOverview.conversionChangePercent', 13.3)
            ->assertJsonPath('performanceData.topConvertingChannel', 'google / organic')
            ->assertJsonPath('source', 'bigquery');

        $this->assertCount(2, $this->queries);
        $this->assertSame('20261201', $this->queries[0]['params']['start_suffix']);
        $this->assertSame('20261112', $this->queries[1]['params']['start_suffix']);
        $this->assertSame('mobile', $this->queries[0]['params']['seg_v0'], 'the segment is applied');
        $this->assertStringContainsString('seg_device', $this->queries[0]['sql']);
        $this->assertEveryParameterIsSent();
    }

    public function test_summary_endpoint_still_forwards_to_the_model_with_the_segment(): void
    {
        [$user, $project] = $this->makeProject();
        app(AppSettingsService::class)->set(AppSettingsService::REPORT_SOURCE, AppSettingsService::REPORT_SOURCE_CUSTOM_MODEL);
        config(['services.custom_model_report.access_key' => 'test-key', 'services.custom_model_report.summary_url' => 'https://model.test/api/dashboard-summary']);
        Http::fake(['model.test/*' => Http::response(['journeyOverview' => ['conversions' => 5]])]);
        $segment = $project->segments()->create(['user_id' => $user->id, 'name' => 'Mobile', 'color' => '#257de0', 'status' => 'active', 'conditions' => [['attribute' => 'device_type', 'operator' => '=', 'value' => 'mobile']]]);
        Sanctum::actingAs($user);

        $this->postJson('/api/dashboard-summary', ['project_id' => $project->id, 'start' => '2026-12-01', 'end' => '2026-12-19', 'segmentId' => $segment->id])
            ->assertOk()
            ->assertJsonPath('journeyOverview.conversions', 5);

        Http::assertSent(fn ($request) => $request['segmentId'] === $segment->id && $request['start'] === '2026-12-01');
    }

    /* ---------- journey flow ---------- */

    public function test_flow_returns_the_shape_the_dashboard_reads(): void
    {
        [, $project] = $this->makeProject();
        config(['bigquery.block_flow_pages_per_step' => 4]);

        // Six entry pages so step 1 returns 4 and groups 2; /pricing and /docs follow.
        $flowRows = [];
        $entries = ['/' => 900, '/features' => 700, '/blog' => 500, '/about' => 300, '/careers' => 200, '/press' => 100];
        foreach ($entries as $page => $count) {
            $flowRows[] = ['from_state' => '__start__', 'to_state' => $page, 'cnt' => $count];
            $flowRows[] = ['from_state' => $page, 'to_state' => '/pricing', 'cnt' => (int) ($count * 0.6)];
            $flowRows[] = ['from_state' => $page, 'to_state' => '__null__', 'cnt' => (int) ($count * 0.4)];
            $flowRows[] = ['from_state' => $page, 'to_state' => '__views__', 'cnt' => $count];
            $flowRows[] = ['from_state' => $page, 'to_state' => '__users__', 'cnt' => (int) ($count * 0.8)];
        }
        $flowRows[] = ['from_state' => '/pricing', 'to_state' => '/docs', 'cnt' => 400];
        $flowRows[] = ['from_state' => '/pricing', 'to_state' => '__conversion__', 'cnt' => 900];
        $flowRows[] = ['from_state' => '/pricing', 'to_state' => '__null__', 'cnt' => 260];
        $flowRows[] = ['from_state' => '/docs', 'to_state' => '__conversion__', 'cnt' => 300];
        $flowRows[] = ['from_state' => '/docs', 'to_state' => '__null__', 'cnt' => 100];
        $flowRows[] = ['from_state' => '/pricing', 'to_state' => '__views__', 'cnt' => 1560];
        $flowRows[] = ['from_state' => '/docs', 'to_state' => '__views__', 'cnt' => 400];
        $flowRows[] = ['from_state' => '/pricing', 'to_state' => '__users__', 'cnt' => 1200];
        $flowRows[] = ['from_state' => '/docs', 'to_state' => '__users__', 'cnt' => 350];
        $this->fakeBigQuery([$flowRows, [['source' => 'google', 'medium' => 'organic', 'sessions' => 2700]]]);

        $data = app(BlockFlowQueryService::class)->fetch($project, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-19'));

        $this->assertSame(3, $data['maxVisiblePagesPerStep']);
        $this->assertSame('goal_bound_sessions', $data['nodeMetric']);
        $this->assertEqualsWithDelta(1200 / 2700, $data['goalConversionRate'], 1e-6);
        $this->assertSame(3, $data['totalSteps']);
        $this->assertSame([1, 2, 3], array_column($data['steps'], 'step'));
        $this->assertSame(['totalPages' => 6, 'visiblePages' => 3, 'groupedPages' => 2], array_intersect_key($data['steps'][0], array_flip(['totalPages', 'visiblePages', 'groupedPages'])));

        $byPage = collect($data['nodes'])->keyBy('page');
        $this->assertCount(4 + 1 + 1, $data['nodes']);
        $this->assertSame(1, $byPage['/']['step']);
        $this->assertSame(2, $byPage['/pricing']['step']);
        $this->assertSame(900, $byPage['/']['sessions']);
        $this->assertSame(720, $byPage['/']['users']);
        $this->assertSame(360, $byPage['/']['dropOffs']);
        $this->assertNull($byPage['/']['contentBlock']);
        $this->assertArrayHasKey('attributionValue', $byPage['/']);

        foreach ($data['edges'] as $edge) {
            $this->assertArrayHasKey('sessions', $edge);
        }
        // Every node after step 1 has at least one incoming link, so expanding never shows it unconnected.
        $incoming = array_count_values(array_column($data['edges'], 'toNodeId'));
        foreach ($data['nodes'] as $node) {
            if ($node['step'] > 1) {
                $this->assertArrayHasKey($node['id'], $incoming, $node['page'].' has an incoming link');
            }
        }
        $this->assertStringContainsString("'__users__'", $this->queries[0]['sql']);
    }

    /* ---------- top converting paths ---------- */

    public function test_paths_have_share_change_vs_prior_limit_and_source_channel(): void
    {
        [, $project] = $this->makeProject();
        $current = [
            ['source' => 'google', 'medium' => 'organic', 'pages' => ['/', '/pricing'], 'conversions' => 300, 'total_conversions' => 1000],
            ['source' => 'linkedin', 'medium' => 'paid', 'pages' => ['/blog'], 'conversions' => 120, 'total_conversions' => 1000],
        ];
        $prior = [
            ['source' => 'google', 'medium' => 'organic', 'pages' => ['/', '/pricing'], 'conversions' => 250, 'total_conversions' => 900],
        ];
        $this->fakeBigQuery([$current, $prior]);

        $data = app(TopConvertingPathsQueryService::class)->fetch($project, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-19'), null, 'google|organic', 40);

        $this->assertSame(30.0, $data['rows'][0]['share']);
        $this->assertSame(20.0, $data['rows'][0]['conversionChangePercent']);
        $this->assertNull($data['rows'][1]['conversionChangePercent'], 'no prior match → no change');
        $this->assertSame(1000, $data['totalConversions']);
        $this->assertSame(['entry', 'touchpoint', 'touchpoint', 'goal'], array_column($data['rows'][0]['nodes'], 'type'));
        $this->assertSame(40, $this->queries[0]['params']['row_limit']);
        $this->assertTrue($this->queries[0]['params']['source_filter']);
        $this->assertSame('google', $this->queries[0]['params']['filter_source']);
        $this->assertSame('organic', $this->queries[0]['params']['filter_medium']);
        $this->assertSame('20261112', $this->queries[1]['params']['start_suffix'], 'prior period queried');
        $this->assertEveryParameterIsSent();
    }

    /* ---------- page impact ---------- */

    public function test_page_impact_rows_have_goal_bound_sessions_and_impact_change(): void
    {
        [, $project] = $this->makeProject();
        $rows = [];
        foreach (['current', 'prior'] as $period) {
            $rows[] = ['period' => $period, 'from_state' => '__start__', 'to_state' => '/pricing', 'cnt' => 100];
            $rows[] = ['period' => $period, 'from_state' => '__start__', 'to_state' => '/blog', 'cnt' => 100];
            $rows[] = ['period' => $period, 'from_state' => '/blog', 'to_state' => '__null__', 'cnt' => $period === 'current' ? 90 : 60];
            $rows[] = ['period' => $period, 'from_state' => '/blog', 'to_state' => '/pricing', 'cnt' => $period === 'current' ? 10 : 40];
            $rows[] = ['period' => $period, 'from_state' => '/pricing', 'to_state' => '__conversion__', 'cnt' => 60];
            $rows[] = ['period' => $period, 'from_state' => '/pricing', 'to_state' => '__null__', 'cnt' => 50];
        }
        $rows[] = ['period' => '__views__', 'from_state' => '/pricing', 'to_state' => '', 'cnt' => 110];
        $rows[] = ['period' => '__views__', 'from_state' => '/blog', 'to_state' => '', 'cnt' => 100];
        $this->fakeBigQuery([$rows]);

        $data = app(PageImpactQueryService::class)->fetch($project, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-19'));
        $pricing = collect($data['rows'])->firstWhere('pageName', '/pricing');

        $this->assertSame(110, $pricing['goalBoundSessions']);
        $this->assertArrayHasKey('impactChange', $pricing);
        $this->assertNotNull($pricing['impactChange']);
        $this->assertSame(2, $data['totalPages']);
    }

    /* ---------- last updated ---------- */

    public function test_report_status_says_when_the_figures_were_produced(): void
    {
        [$user, $project] = $this->makeProject();
        Sanctum::actingAs($user);
        $this->createReportTables();
        $report = \App\Models\Report::query()->create(['title' => 'Block View', 'slug' => 'block-view', 'is_active' => true]);
        $generator = ReportGenerator::query()->create([
            'report_id' => $report->id,
            'project_id' => $project->id,
            'user_id' => $user->id,
            'request_object' => ['start' => '2026-12-01', 'end' => '2026-12-19'],
            'request_hash' => 'x',
            'status' => ReportGenerator::STATUS_COMPLETED,
            'progress_percentage' => 100,
            'response_object' => ['title' => 'Journey flow', 'nodes' => []],
        ]);

        $this->getJson('/api/reports/generate/'.$generator->id)
            ->assertOk()
            ->assertJsonPath('response_object.title', 'Journey flow')
            ->assertJsonPath('response_object.generatedAt', $generator->fresh()->updated_at->toIso8601String());
    }

    /* ---------- helpers ---------- */

    /** The repo has no create migrations for these two tables (they exist on the server), so tests make minimal ones. */
    private function createReportTables(): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('reports')) {
            \Illuminate\Support\Facades\Schema::create('reports', function ($table) {
                $table->id();
                $table->string('title');
                $table->string('slug')->nullable();
                $table->text('description')->nullable();
                $table->longText('sample_request_object')->nullable();
                $table->longText('sample_response_object')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }
        if (! \Illuminate\Support\Facades\Schema::hasTable('report_generators')) {
            \Illuminate\Support\Facades\Schema::create('report_generators', function ($table) {
                $table->id();
                $table->unsignedBigInteger('report_id');
                $table->unsignedBigInteger('project_id');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->longText('request_object')->nullable();
                $table->string('request_hash', 32)->nullable();
                $table->string('status');
                $table->integer('progress_percentage')->default(0);
                $table->longText('response_object')->nullable();
                $table->timestamps();
            });
        }
    }

    /**
     * @param  array<int, array<int, array<string, mixed>>>  $resultsInOrder  one result set per runQuery call
     */
    private function fakeBigQuery(array $resultsInOrder): void
    {
        $client = Mockery::mock(BigQueryClient::class);
        $client->shouldReceive('query')->andReturnUsing(function (string $sql) {
            $config = Mockery::mock(QueryJobConfiguration::class);
            $config->shouldReceive('parameters')->andReturnUsing(function (array $params) use ($sql, $config) {
                $this->queries[] = ['sql' => $sql, 'params' => $params];

                return $config;
            });

            return $config;
        });
        $client->shouldReceive('runQuery')->andReturn(...$resultsInOrder);

        $factory = Mockery::mock(BigQueryClientFactory::class);
        $factory->shouldReceive('forProject')->andReturn($client);
        $factory->shouldReceive('connectionFor')->andReturnUsing(fn (Project $project) => $project->bigQueryConnection);
        $this->app->instance(BigQueryClientFactory::class, $factory);
    }

    private function assertEveryParameterIsSent(): void
    {
        foreach ($this->queries as $query) {
            preg_match_all('/@([a-z_0-9]+)/', $query['sql'], $used);
            $missing = array_diff(array_unique($used[1]), array_keys($query['params']));
            $this->assertSame([], array_values($missing), 'every @parameter in the SQL is sent');
        }
    }

    /**
     * @return array{0: User, 1: Project}
     */
    private function makeProject(): array
    {
        $user = User::query()->create([
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada.'.Str::uuid().'@example.com',
            'password' => 'password',
        ]);
        $organization = Organization::query()->create(['user_id' => $user->id, 'name' => 'Ada', 'industry' => 'Software']);
        $project = $organization->projects()->create([
            'name' => 'First',
            'timezone' => 'UTC',
            'setup_step' => 1,
            'setup_completed' => true,
            'goal_path' => '/checkout',
            'goal_event_type' => 'Page load',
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
