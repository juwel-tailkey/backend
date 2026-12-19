<?php

namespace App\Services\BigQuery;

use App\Models\Project;
use Carbon\Carbon;
use Google\Cloud\Core\Exception\ServiceException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * How many users match a set of segment conditions, out of all users, over
 * a recent window. Uses SegmentFilterBuilder, so the count matches what the
 * reports include when the segment is applied: users with at least one
 * qualifying session in the window.
 */
class SegmentEstimateQueryService
{
    public function __construct(
        private readonly BigQueryClientFactory $clientFactory,
        private readonly SegmentFilterBuilder $segmentFilter
    ) {
    }

    /**
     * @param  array<int, array{attribute: string, operator: string, value: mixed}>  $conditions  already normalised
     * @return array{users: int, totalUsers: int, days: int}
     */
    public function estimate(Project $project, array $conditions): array
    {
        $days = max(1, (int) config('bigquery.segment_estimate_lookback_days', 30));
        $end = Carbon::today();
        $start = $end->copy()->subDays($days - 1);

        $run = fn () => $this->fetchFromBigQuery($project, $conditions, $start, $end) + ['days' => $days];
        $ttl = (int) config('bigquery.segment_estimate_cache_ttl', 3600);

        if ($ttl <= 0) {
            return $run();
        }

        $project->loadMissing('bigQueryConnection');
        $key = sprintf(
            'segment_estimate:%d:%s:%s:%d',
            $project->id,
            md5(json_encode($conditions)),
            $end->toDateString(),
            $project->bigQueryConnection?->updated_at?->timestamp ?? 0
        );

        return Cache::remember($key, $ttl, $run);
    }

    public function buildSql(string $tableFqn, array $conditions): string
    {
        $predicate = $this->segmentFilter->sessionPredicate(
            $conditions,
            $tableFqn,
            '@start_suffix',
            '@end_suffix',
            "CONCAT(user_pseudo_id, '-', ga_session_id)"
        );

        return <<<SQL
WITH base AS (
  SELECT
    user_pseudo_id,
    COALESCE(CAST((SELECT value.int_value FROM UNNEST(event_params) WHERE key = 'ga_session_id') AS STRING), '') AS ga_session_id
  FROM {$tableFqn}
  WHERE _TABLE_SUFFIX BETWEEN @start_suffix AND @end_suffix
)
SELECT
  (SELECT COUNT(DISTINCT user_pseudo_id) FROM base) AS total_users,
  (
    SELECT COUNT(DISTINCT user_pseudo_id)
    FROM base
    WHERE ga_session_id != ''{$predicate}
  ) AS users
SQL;
    }

    private function fetchFromBigQuery(Project $project, array $conditions, Carbon $start, Carbon $end): array
    {
        $connection = $this->clientFactory->connectionFor($project);
        $client = $this->clientFactory->forProject($project);

        $tableFqn = sprintf(
            '`%s.%s.%s`',
            $connection->gcp_project_id,
            $connection->dataset_id,
            config('bigquery.ga4.events_table', 'events_*')
        );

        $parameters = [
            'start_suffix' => $start->format('Ymd'),
            'end_suffix' => $end->format('Ymd'),
            ...$this->segmentFilter->params($conditions),
        ];

        try {
            $results = $client->runQuery($client->query($this->buildSql($tableFqn, $conditions))->parameters($parameters));
        } catch (ServiceException $exception) {
            throw new RuntimeException('BigQuery query failed: '.$exception->getMessage(), previous: $exception);
        }

        foreach ($results as $row) {
            return ['users' => (int) $row['users'], 'totalUsers' => (int) $row['total_users']];
        }

        return ['users' => 0, 'totalUsers' => 0];
    }
}
