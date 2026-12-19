<?php

namespace App\Http\Controllers;

use App\Services\BigQuery\SegmentEstimateQueryService;
use App\Services\BigQuery\SegmentValuesQueryService;
use App\Services\Project\ActiveProjectService;
use App\Services\Segment\SegmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * Read-only helpers for the Segment inputs page:
 *   GET  /api/segments/values    values for the Country / City dropdowns
 *   POST /api/segments/estimate  how many users match a set of conditions
 * Both use the active project's BigQuery connection, like the reports.
 */
class SegmentInsightsController extends Controller
{
    public function __construct(
        private readonly ActiveProjectService $activeProject,
        private readonly SegmentService $segments,
        private readonly SegmentValuesQueryService $values,
        private readonly SegmentEstimateQueryService $estimates
    ) {
    }

    public function values(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'attribute' => ['required', 'string', 'in:country,city'],
            'country' => ['nullable', 'string', 'max:255'],
            'search' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => 'Invalid request.', 'errors' => $validator->errors()], 422);
        }
        $data = $validator->validated();

        $project = $this->activeProject->resolve($request->user());
        if (! $project) {
            return response()->json(['error' => 'No project selected'], 422);
        }
        if (! $project->bigQueryConnection?->is_connected) {
            return response()->json(['error' => 'Connect BigQuery for the current project first.'], 422);
        }

        try {
            return response()->json($this->values->fetch(
                $project,
                $data['attribute'],
                $data['country'] ?? null,
                $data['search'] ?? null,
                (int) ($data['limit'] ?? 50)
            ));
        } catch (RuntimeException $exception) {
            return response()->json(['error' => $exception->getMessage()], 422);
        }
    }

    public function estimate(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'conditions' => ['required', 'array', 'min:1', 'max:20'],
            'conditions.*.attribute' => ['required', 'string', 'in:'.implode(',', $this->segments->supportedAttributes())],
            'conditions.*.operator' => ['required', 'string'],
            'conditions.*.value' => ['required'],
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => 'Invalid request.', 'errors' => $validator->errors()], 422);
        }

        $project = $this->activeProject->resolve($request->user());
        if (! $project) {
            return response()->json(['error' => 'No project selected'], 422);
        }
        if (! $project->bigQueryConnection?->is_connected) {
            return response()->json(['error' => 'Connect BigQuery for the current project first.'], 422);
        }

        try {
            $conditions = $this->segments->normalizeConditions($validator->validated()['conditions']);

            return response()->json($this->estimates->estimate($project, $conditions));
        } catch (RuntimeException $exception) {
            return response()->json(['error' => $exception->getMessage()], 422);
        }
    }
}
