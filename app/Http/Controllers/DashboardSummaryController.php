<?php

namespace App\Http\Controllers;

use App\Services\Project\ActiveProjectService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class DashboardSummaryController extends Controller
{
    public function __construct(private readonly ActiveProjectService $activeProject)
    {
    }

    public function show(Request $request): JsonResponse
    {
        $data = $request->validate([
            'project_id' => ['required', 'integer'],
            'start' => ['required', 'date_format:Y-m-d'],
            'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:start'],
        ]);

        try {
            $project = $this->activeProject->findProjectForUser($request->user(), (int) $data['project_id']);
        } catch (\Throwable) {
            return response()->json(['error' => 'Project not found.'], 404);
        }

        $accessKey = config('services.custom_model_report.access_key');
        $url = $this->summaryUrl();

        if (! is_string($accessKey) || $accessKey === '' || $url === null) {
            return response()->json(['error' => 'Dashboard summary is not configured.'], 500);
        }

        try {
            $response = Http::asJson()
                ->timeout(30)
                ->post($url, [
                    'access_key' => $accessKey,
                    'project_id' => $project->id,
                    'start' => $data['start'],
                    'end' => $data['end'],
                    'compareTo' => 'previous_period',
                    'segmentId' => null,
                ]);
        } catch (\Throwable) {
            return response()->json(['error' => 'Unable to reach the dashboard summary service.'], 502);
        }

        if (! $response->successful()) {
            return response()->json([
                'error' => 'Dashboard summary service returned '.$response->status().'.',
            ], 502);
        }

        $body = $response->json();
        if (! is_array($body)) {
            return response()->json(['error' => 'Unable to load dashboard summary.'], 502);
        }

        return response()->json($this->normalize($body));
    }

    private function summaryUrl(): ?string
    {
        $configured = config('services.custom_model_report.summary_url');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $endpoint = config('services.custom_model_report.endpoint_url');
        if (! is_string($endpoint) || $endpoint === '') {
            return null;
        }

        $parts = parse_url($endpoint);
        if (! is_array($parts) || empty($parts['host'])) {
            return null;
        }

        $scheme = $parts['scheme'] ?? 'http';
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return $scheme.'://'.$parts['host'].$port.'/api/dashboard-summary';
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function normalize(array $body): array
    {
        if (isset($body['data']) && is_array($body['data'])) {
            $body = $body['data'];
        } elseif (isset($body['summary']) && is_array($body['summary'])) {
            $body = $body['summary'];
        }

        $performance = isset($body['performanceData']) && is_array($body['performanceData'])
            ? $body['performanceData']
            : $body;

        $performanceData = [
            'goalBoundSessions' => $this->metricValue($performance, ['goalBoundSessions', 'goal_bound_sessions']),
            'goalBoundSessionsChangePercent' => $this->metricChange($performance, ['goalBoundSessionsChangePercent', 'goal_bound_sessions_change_percent'], ['goalBoundSessions', 'goal_bound_sessions']),
            'conversions' => $this->metricValue($performance, ['conversions']),
            'conversionsChangePercent' => $this->metricChange($performance, ['conversionsChangePercent', 'conversionChangePercent', 'conversions_change_percent'], ['conversions']),
            'conversionRate' => $this->metricValue($performance, ['conversionRate', 'conversion_rate', 'goalConversionRate']),
            'conversionRateChangePoints' => $this->metricChange($performance, ['conversionRateChangePoints', 'conversion_rate_change_points'], ['conversionRate', 'conversion_rate', 'goalConversionRate'], ['changePoints', 'change_points']),
            'topConvertingChannel' => $this->channelName($performance),
            'topConvertingChannelShare' => $this->channelShare($performance),
        ];

        return [
            'journeyOverview' => $this->journeyOverview($body),
            'performanceData' => $performanceData,
            ...$performanceData,
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function journeyOverview(array $body): array
    {
        $overview = $body['journeyOverview'] ?? $body['journey_overview'] ?? null;
        if (! is_array($overview)) {
            $overview = [];
        }

        return [
            'conversions' => $this->metricValue($overview, ['conversions']),
            'conversionChangePercent' => $this->metricChange($overview, ['conversionChangePercent', 'conversionsChangePercent', 'conversions_change_percent'], ['conversions']),
            'conversionRate' => $this->metricValue($overview, ['conversionRate', 'conversion_rate']),
            'conversionRateChangePoints' => $this->metricChange($overview, ['conversionRateChangePoints', 'conversion_rate_change_points'], ['conversionRate', 'conversion_rate'], ['changePoints', 'change_points']),
            'avgTouchpointsToConvert' => $this->metricValue($overview, ['avgTouchpointsToConvert', 'avg_touchpoints_to_convert']),
            'avgTouchpointsChange' => $this->metricChange($overview, ['avgTouchpointsChange', 'avg_touchpoints_change'], ['avgTouchpointsToConvert', 'avg_touchpoints_to_convert'], ['change', 'delta']),
            'medianDaysToConvert' => $this->metricValue($overview, ['medianDaysToConvert', 'median_days_to_convert']),
            'medianDaysChange' => $this->metricChange($overview, ['medianDaysChange', 'median_days_change'], ['medianDaysToConvert', 'median_days_to_convert'], ['change', 'delta']),
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  list<string>  $keys
     */
    private function metricValue(array $body, array $keys): ?float
    {
        foreach ($keys as $key) {
            if (! array_key_exists($key, $body)) {
                continue;
            }

            $value = $body[$key];
            if (is_array($value)) {
                $number = $this->number($value['value'] ?? $value['current'] ?? $value['amount'] ?? null);

                return $number;
            }

            return $this->number($value);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  list<string>  $keys
     * @param  list<string>  $metricKeys
     * @param  list<string>  $nestedKeys
     */
    private function metricChange(array $body, array $keys, array $metricKeys, array $nestedKeys = ['changePercent', 'change_percent', 'delta']): ?float
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $body)) {
                return $this->number($body[$key]);
            }
        }

        foreach ($metricKeys as $key) {
            $metric = $body[$key] ?? null;
            if (! is_array($metric)) {
                continue;
            }

            foreach ($nestedKeys as $nestedKey) {
                if (array_key_exists($nestedKey, $metric)) {
                    return $this->number($metric[$nestedKey]);
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function channelName(array $body): ?string
    {
        foreach (['topConvertingChannel', 'top_converting_channel', 'topChannel', 'channel'] as $key) {
            $value = $body[$key] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
            if (is_array($value)) {
                foreach (['label', 'name', 'channel', 'value'] as $nestedKey) {
                    $nested = $value[$nestedKey] ?? null;
                    if (is_string($nested) && $nested !== '') {
                        return $nested;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function channelShare(array $body): ?float
    {
        foreach (['topConvertingChannelShare', 'top_converting_channel_share', 'topChannelConversionShare', 'channelShare'] as $key) {
            if (array_key_exists($key, $body)) {
                return $this->number($body[$key]);
            }
        }

        foreach (['topConvertingChannel', 'top_converting_channel', 'topChannel'] as $key) {
            $value = $body[$key] ?? null;
            if (! is_array($value)) {
                continue;
            }

            foreach (['share', 'percentage', 'shareOfConversions'] as $nestedKey) {
                if (array_key_exists($nestedKey, $value)) {
                    return $this->number($value[$nestedKey]);
                }
            }
        }

        return null;
    }

    private function number(mixed $value): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }

        $number = (float) $value;

        return is_finite($number) ? $number : null;
    }
}
