<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class CacheController extends Controller
{
    /**
     * Flush the default cache store. Public so it can be called without a
     * session; the store follows CACHE_DRIVER (file today, redis later).
     */
    public function clear(): JsonResponse
    {
        Cache::flush();

        return response()->json([
            'cleared' => true,
            'store' => config('cache.default'),
        ]);
    }
}
