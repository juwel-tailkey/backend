<?php

namespace App\Http\Middleware;

use App\Services\Billing\BillingService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSetupAccess
{
    public function __construct(private readonly BillingService $billing)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->billing->canUseSetup($request->user())) {
            return $next($request);
        }

        return response()->json([
            'error' => 'A subscription is required to use Tailkey.',
            'code' => 'subscription_required',
        ], 402);
    }
}
