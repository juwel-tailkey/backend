<?php

namespace App\Services\BigQuery;

use App\Models\Project;
use App\Models\Segment;
use Carbon\Carbon;
use Google\Cloud\Core\Exception\ServiceException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Headline numbers for the Dashboard and Performance data, read straight from
 * the project's GA4 export (used when report_source = bigquery).
 *
 * Definitions, per period:
 *  - sessions: sessions with a GA4 session id (the denominator for conversion rate)
 *  - conversions: sessions that reached the goal (same unit as Top converting paths)
 *  - conversion rate: conversions ÷ sessions, as a fraction (0.034 = 3.4%)
 *  - avg touchpoints to convert: pages viewed before the goal in converting
 *    sessions, with repeated consecutive views of a page counted once (as in
 *    Top converting paths)
 *  - median time to convert: days from a converting user's first visit
 *    (user_first_touch_timestamp) to their first conversion in the period
 *  - top converting channel: the source / medium with the most conversions,
 *    and its share of all conversions (fraction)
 * Changes compare to the previous period of the same length.
 */
class DashboardSummaryQueryService
{
    public function __construct(
        private readonly BigQueryClientFactory $clientFactory,
        private readonly SegmentFilterBuilder $segmentFilter
    ) {
    }

    /**
     * @return array<string, mixed> the same shape DashboardSummaryController returns for the model service
     */
    public function fetch(Project $project, Carbon $start, Carbon $end, ?Segment $segment = null, ?string $sourceChannel = null): array
    {
        if (! $project->goal_path || ! $project->goal_event_type) {
            throw new RuntimeException('Set a conversion goal for this project before viewing the dashboard.');
        }

        $sourceChannel = $sourceChannel !== null && $sourceChannel !== '' ? $sourceChannel : null;
        $ttl = (int) config('bigquery.dashboard_summary_cache_ttl', config('bigquery.country_sessions_cache_ttl', 3600));
        $run = fn () => $this->build($project, $start, $end, $segment, $sourceChannel);

        if ($ttl <= 0) {
            return $run();
        }

        $project->loadMissing('bigQueryConnection');
        $key = sprintf(
            'dashboard_summary:v1:%d:%s:%s:%s:%s:%d:%d:%d:%s',
            $project->id,
            $start->toDateString(),
            $end->toDateString(),
            $project->goal_path,
            $project->goal_event_type,
            $project->bigQueryConnection?->updated_at?->timestamp ?? 0,
            $segment?->id ?? 0,
            $segment?->updated_at?->timestamp ?? 0,
            $sourceChannel ?? 'all'
        );

        return Cache::remember($key, $ttl, $run);
    }

    /**
     * The period before [start, end], of the same number of days.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function priorPeriod(Carbon $start, Carbon $end): array
    {
        $days = $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1;

        return [$start->copy()->subDays($days), $start->copy()->subDay()];
    }

    private function build(Project $project, Carbon $start, Carbon $end, ?Segment $segment, ?string $sourceChannel): array
    {
        [$priorStart, $priorEnd] = self::priorPeriod($start, $end);
        $current = $this->period($project, $start, $end, $segment, $sourceChannel);
        $prior = $this->period($project, $priorStart, $priorEnd, $segment, $sourceChannel);

        return self::shape($current, $prior);
    }

    /**
     * Turns two periods' raw figures into the dashboard-summary response.
     *
     * @param  array{sessions: int, conversions: int, avgTouchpoints: ?float, medianDays: ?float, topSource: ?string, topMedium: ?string, topConversions: int}  $current
     * @param  array{sessions: int, conversions: int, avgTouchpoints: ?float, medianDays: ?float, topSource: ?string, topMedium: ?string, topConversions: int}  $prior
     */
    public static function shape(array $current, array $prior): array
    {
        $rate = fn (array $p): ?float => $p['sessions'] > 0 ? $p['conversions'] / $p['sessions'] : null;
        $percentChange = fn (?float $now, ?float $before): ?float => $now === null || $before === null || $before == 0.0
            ? null
            : round(($now - $before) / $before * 100, 1);
        $delta = fn (?float $now, ?float $before, int $digits): ?float => $now === null || $before === null ? null : round($now - $before, $digits);

        $currentRate = $rate($current);
        $priorRate = $rate($prior);

        $channel = $current['topSource'] !== null
            ? trim($current['topSource']).' / '.trim((string) $current['topMedium'])
            : null;

        $performance = [
            'goalBoundSessions' => (float) $current['sessions'],
            'goalBoundSessionsChangePercent' => $percentChange((float) $current['sessions'], (float) $prior['sessions']),
            'conversions' => (float) $current['conversions'],
            'conversionsChangePercent' => $percentChange((float) $current['conversions'], (float) $prior['conversions']),
            'conversionRate' => $currentRate === null ? null : round($currentRate, 6),
            'conversionRateChangePoints' => $delta($currentRate, $priorRate, 6),
            'topConvertingChannel' => $channel,
            'topConvertingChannelShare' => $channel !== null && $current['conversions'] > 0
                ? round($current['topConversions'] / $current['conversions'], 4)
                : null,
        ];

        $touch = $current['avgTouchpoints'] === null ? null : round($current['avgTouchpoints'], 1);
        $priorTouch = $prior['avgTouchpoints'] === null ? null : round($prior['avgTouchpoints'], 1);
        $days = $current['medianDays'] === null ? null : round($current['medianDays'], 1);
        $priorDays = $prior['medianDays'] === null ? null : round($prior['medianDays'], 1);

        return [
            'journeyOverview' => [
                'conversions' => (float) $current['conversions'],
                'conversionChangePercent' => $performance['conversionsChangePercent'],
                'conversionRate' => $performance['conversionRate'],
                'conversionRateChangePoints' => $performance['conversionRateChangePoints'],
                'avgTouchpointsToConvert' => $touch,
                'avgTouchpointsChange' => $delta($touch, $priorTouch, 1),
                'medianDaysToConvert' => $days,
                'medianDaysChange' => $delta($days, $priorDays, 1),
            ],
            'performanceData' => $performance,
            ...$performance,
            'source' => 'bigquery',
        ];
    }

    public function buildSql(string $tableFqn, ?array $segmentConditions, bool $sourceFilter): string
    {
        $segmentPredicate = $this->segmentFilter->sessionPredicate(
            $segmentConditions,
            $tableFqn,
            '@start_suffix',
            '@end_suffix',
            'session_key'
        );
        $sourcePredicate = $sourceFilter ? "\n    AND source = @filter_source AND medium = @filter_medium" : '';

        return <<<SQL
WITH ev AS (
  SELECT
    user_pseudo_id,
    CONCAT(user_pseudo_id, '-', COALESCE(CAST((SELECT value.int_value FROM UNNEST(event_params) WHERE key = 'ga_session_id') AS STRING), '')) AS session_key,
    COALESCE(CAST((SELECT value.int_value FROM UNNEST(event_params) WHERE key = 'ga_session_id') AS STRING), '') AS ga_session_id,
    event_name,
    event_timestamp,
    user_first_touch_timestamp,
    COALESCE(traffic_source.source, '(direct)') AS source,
    COALESCE(traffic_source.medium, '(none)') AS medium,
    COALESCE(
      NULLIF(REGEXP_EXTRACT((SELECT value.string_value FROM UNNEST(event_params) WHERE key = @page_param), r'https?://[^/]+(/[^?#]*)'), ''),
      NULLIF((SELECT value.string_value FROM UNNEST(event_params) WHERE key = @page_param), '')
    ) AS page_path
  FROM {$tableFqn}
  WHERE _TABLE_SUFFIX BETWEEN @start_suffix AND @end_suffix
),
sess AS (
  SELECT
    session_key,
    user_pseudo_id,
    ANY_VALUE(source) AS source,
    ANY_VALUE(medium) AS medium,
    MIN(user_first_touch_timestamp) AS first_touch,
    MIN(IF(
      (@goal_is_event AND event_name = @goal_path) OR (NOT @goal_is_event AND event_name = 'page_view' AND page_path = @goal_path),
      event_timestamp,
      NULL
    )) AS goal_ts
  FROM ev
  WHERE ga_session_id != ''{$segmentPredicate}
  GROUP BY session_key, user_pseudo_id
),
filtered AS (
  SELECT * FROM sess WHERE TRUE{$sourcePredicate}
),
before_goal AS (
  SELECT
    e.session_key,
    e.page_path,
    LAG(e.page_path) OVER (PARTITION BY e.session_key ORDER BY e.event_timestamp) AS prev_path
  FROM ev e
  JOIN filtered f ON f.session_key = e.session_key
  WHERE f.goal_ts IS NOT NULL
    AND e.event_name = 'page_view'
    AND e.page_path IS NOT NULL
    AND e.event_timestamp < f.goal_ts
),
touch AS (
  SELECT f.session_key, COALESCE(t.touchpoints, 0) AS touchpoints
  FROM filtered f
  LEFT JOIN (
    SELECT session_key, COUNTIF(prev_path IS NULL OR prev_path != page_path) AS touchpoints
    FROM before_goal
    GROUP BY session_key
  ) t ON t.session_key = f.session_key
  WHERE f.goal_ts IS NOT NULL
),
converters AS (
  SELECT user_pseudo_id, MIN(goal_ts) AS goal_ts, MIN(first_touch) AS first_touch
  FROM filtered
  WHERE goal_ts IS NOT NULL
  GROUP BY user_pseudo_id
),
channels AS (
  SELECT source, medium, COUNTIF(goal_ts IS NOT NULL) AS conversions
  FROM filtered
  GROUP BY source, medium
)
SELECT
  (SELECT COUNT(*) FROM filtered) AS sessions,
  (SELECT COUNTIF(goal_ts IS NOT NULL) FROM filtered) AS conversions,
  (SELECT AVG(touchpoints) FROM touch) AS avg_touchpoints,
  (
    SELECT APPROX_QUANTILES((goal_ts - first_touch) / 86400000000, 100)[OFFSET(50)]
    FROM converters
    WHERE first_touch IS NOT NULL AND goal_ts >= first_touch
  ) AS median_days,
  (SELECT AS STRUCT source, medium, conversions FROM channels WHERE conversions > 0 ORDER BY conversions DESC, source, medium LIMIT 1) AS top_channel
SQL;
    }

    /**
     * @return array{sessions: int, conversions: int, avgTouchpoints: ?float, medianDays: ?float, topSource: ?string, topMedium: ?string, topConversions: int}
     */
    private function period(Project $project, Carbon $start, Carbon $end, ?Segment $segment, ?string $sourceChannel): array
    {
        $connection = $this->clientFactory->connectionFor($project);
        $client = $this->clientFactory->forProject($project);

        $tableFqn = sprintf(
            '`%s.%s.%s`',
            $connection->gcp_project_id,
            $connection->dataset_id,
            config('bigquery.ga4.events_table', 'events_*')
        );

        [$filterSource, $filterMedium] = $sourceChannel !== null ? array_pad(explode('|', $sourceChannel, 2), 2, '') : ['', ''];
        $conditions = $segment?->conditions;

        $parameters = [
            'start_suffix' => $start->format('Ymd'),
            'end_suffix' => $end->format('Ymd'),
            'page_param' => config('bigquery.ga4.page_param', 'page_location'),
            'goal_path' => $project->goal_path,
            'goal_is_event' => $project->goal_event_type === 'Event',
            ...$this->segmentFilter->params($conditions),
        ];
        if ($sourceChannel !== null) {
            $parameters['filter_source'] = $filterSource;
            $parameters['filter_medium'] = $filterMedium;
        }

        try {
            $results = $client->runQuery($client->query($this->buildSql($tableFqn, $conditions, $sourceChannel !== null))->parameters($parameters));
        } catch (ServiceException $exception) {
            throw new RuntimeException('BigQuery query failed: '.$exception->getMessage(), previous: $exception);
        }

        foreach ($results as $row) {
            $top = $row['top_channel'] ?? null;

            return [
                'sessions' => (int) ($row['sessions'] ?? 0),
                'conversions' => (int) ($row['conversions'] ?? 0),
                'avgTouchpoints' => isset($row['avg_touchpoints']) ? (float) $row['avg_touchpoints'] : null,
                'medianDays' => isset($row['median_days']) ? (float) $row['median_days'] : null,
                'topSource' => is_array($top) ? (string) ($top['source'] ?? '') : null,
                'topMedium' => is_array($top) ? (string) ($top['medium'] ?? '') : null,
                'topConversions' => is_array($top) ? (int) ($top['conversions'] ?? 0) : 0,
            ];
        }

        return ['sessions' => 0, 'conversions' => 0, 'avgTouchpoints' => null, 'medianDays' => null, 'topSource' => null, 'topMedium' => null, 'topConversions' => 0];
    }
}
