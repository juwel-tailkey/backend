<?php

namespace App\Services\BigQuery;

use App\Models\Project;
use Carbon\Carbon;
use Google\Cloud\Core\Exception\ServiceException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Distinct geo.country / geo.city values in a project's GA4 export, with
 * session counts. These are the exact strings SegmentFilterBuilder compares
 * segment conditions against, so the Segment inputs dropdowns only offer
 * values that can match.
 */
class SegmentValuesQueryService
{
    private const COLUMNS = [
        'country' => 'geo.country',
        'city' => 'geo.city',
    ];

    public function __construct(private readonly BigQueryClientFactory $clientFactory)
    {
    }

    /**
     * @return array{values: array<int, array{value: string, sessions: int}>, total: int, days: int}
     */
    public function fetch(Project $project, string $attribute, ?string $country, ?string $search, int $limit): array
    {
        if (! isset(self::COLUMNS[$attribute])) {
            throw new RuntimeException(sprintf('Values are not available for attribute "%s".', $attribute));
        }

        $days = max(1, (int) config('bigquery.segment_values_lookback_days', 90));
        $end = Carbon::today();
        $start = $end->copy()->subDays($days - 1);
        $country = $attribute === 'city' && $country !== null && trim($country) !== '' ? trim($country) : null;
        $search = $search !== null && trim($search) !== '' ? trim($search) : null;

        $run = fn () => $this->fetchFromBigQuery($project, $attribute, $country, $search, $limit, $start, $end) + ['days' => $days];
        $ttl = (int) config('bigquery.segment_values_cache_ttl', 3600);

        if ($ttl <= 0) {
            return $run();
        }

        $project->loadMissing('bigQueryConnection');
        $key = sprintf(
            'segment_values:%d:%s:%s:%s:%d:%s:%d',
            $project->id,
            $attribute,
            md5((string) $country),
            md5((string) $search),
            $limit,
            $end->toDateString(),
            $project->bigQueryConnection?->updated_at?->timestamp ?? 0
        );

        return Cache::remember($key, $ttl, $run);
    }

    public function buildSql(string $tableFqn, string $attribute, bool $hasCountry, bool $hasSearch): string
    {
        $column = self::COLUMNS[$attribute];
        $countryFilter = $hasCountry ? "\n  AND geo.country = @country" : '';
        // STRPOS rather than LIKE, so % and _ in the search text are matched literally.
        $searchFilter = $hasSearch ? "\n  AND STRPOS(LOWER({$column}), LOWER(@search)) > 0" : '';

        return <<<SQL
SELECT
  {$column} AS value,
  COUNT(1) AS sessions,
  COUNT(1) OVER () AS total
FROM {$tableFqn}
WHERE _TABLE_SUFFIX BETWEEN @start_suffix AND @end_suffix
  AND event_name = @session_event
  AND {$column} IS NOT NULL
  AND {$column} != ''
  AND {$column} != '(not set)'{$countryFilter}{$searchFilter}
GROUP BY value
ORDER BY sessions DESC, value
LIMIT @row_limit
SQL;
    }

    private function fetchFromBigQuery(
        Project $project,
        string $attribute,
        ?string $country,
        ?string $search,
        int $limit,
        Carbon $start,
        Carbon $end
    ): array {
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
            'session_event' => config('bigquery.ga4.session_event', 'session_start'),
            'row_limit' => $limit,
        ];
        if ($country !== null) {
            $parameters['country'] = $country;
        }
        if ($search !== null) {
            $parameters['search'] = $search;
        }

        try {
            $results = $client->runQuery(
                $client->query($this->buildSql($tableFqn, $attribute, $country !== null, $search !== null))->parameters($parameters)
            );
        } catch (ServiceException $exception) {
            throw new RuntimeException('BigQuery query failed: '.$exception->getMessage(), previous: $exception);
        }

        $values = [];
        $total = 0;
        foreach ($results as $row) {
            $values[] = [
                'value' => (string) $row['value'],
                'sessions' => (int) $row['sessions'],
            ];
            $total = (int) $row['total'];
        }

        return ['values' => $values, 'total' => $total];
    }
}
