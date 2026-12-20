<?php

namespace App\Http\Controllers;

use App\Services\BigQuery\BigQueryDatasetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class BigQueryDatasetController extends Controller
{
    public function __construct(private readonly BigQueryDatasetService $datasets)
    {
    }

    public function index(Request $request): JsonResponse
    {
        try {
            return response()->json([
                'datasets' => $this->datasets->listForRequest($request->user(), $request),
            ]);
        } catch (RuntimeException $exception) {
            return response()->json(['error' => $exception->getMessage()], 422);
        }
    }
}
