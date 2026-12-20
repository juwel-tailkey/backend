<?php

namespace App\Http\Controllers;

use App\Services\Billing\BillingException;
use App\Services\Billing\BillingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Cashier\Exceptions\IncompletePayment;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\CardException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class BillingController extends Controller
{
    public function __construct(private readonly BillingService $billing)
    {
    }

    public function status(Request $request): JsonResponse
    {
        return response()->json($this->billing->status($request->user()));
    }

    public function startTrial(Request $request): JsonResponse
    {
        return response()->json($this->billing->startTrial($request->user()));
    }

    public function show(Request $request): JsonResponse
    {
        try {
            return response()->json($this->billing->summary($request->user()));
        } catch (ApiErrorException $exception) {
            report($exception);

            return response()->json(['error' => 'The payment service could not complete that request.'], 502);
        }
    }

    public function setupIntent(Request $request): JsonResponse
    {
        return $this->attempt(function () use ($request) {
            return response()->json([
                'clientSecret' => $this->billing->createSetupIntent($request->user()),
            ]);
        });
    }

    public function updatePaymentMethod(Request $request): JsonResponse
    {
        $data = $request->validate([
            'paymentMethodId' => ['required', 'string', 'max:255'],
        ]);

        return $this->attempt(function () use ($request, $data) {
            $this->billing->savePaymentMethod($request->user(), $data['paymentMethodId']);

            return response()->json($this->billing->summary($request->user()));
        });
    }

    public function updateCustomer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'line1' => ['required', 'string', 'max:255'],
            'line2' => ['nullable', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:255'],
            'state' => ['nullable', 'string', 'max:255'],
            'postalCode' => ['required', 'string', 'max:32'],
            'country' => ['required', 'string', 'size:2'],
        ]);

        return $this->attempt(function () use ($request, $data) {
            $this->billing->updateBillingDetails($request->user(), $data);

            return response()->json($this->billing->summary($request->user()));
        });
    }

    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'priceKey' => ['required', 'string', 'max:100'],
        ]);

        return $this->attempt(function () use ($request, $data) {
            $this->billing->subscribe($request->user(), $data['priceKey']);

            return response()->json($this->billing->summary($request->user()));
        });
    }

    public function cancel(Request $request): JsonResponse
    {
        return $this->attempt(function () use ($request) {
            $this->billing->cancel($request->user());

            return response()->json($this->billing->summary($request->user()));
        });
    }

    public function resume(Request $request): JsonResponse
    {
        return $this->attempt(function () use ($request) {
            $this->billing->resume($request->user());

            return response()->json($this->billing->summary($request->user()));
        });
    }

    public function downloadInvoice(Request $request, string $invoice)
    {
        try {
            return $this->billing->downloadInvoice($request->user(), $invoice);
        } catch (BillingException $exception) {
            return response()->json(['error' => $exception->getMessage()], $exception->status);
        } catch (HttpException $exception) {
            if (in_array($exception->getStatusCode(), [403, 404], true)) {
                return response()->json(['error' => 'Invoice not found.'], 404);
            }

            throw $exception;
        } catch (CardException $exception) {
            return response()->json(['error' => $exception->getMessage()], 422);
        } catch (ApiErrorException $exception) {
            report($exception);

            return response()->json(['error' => 'The payment service could not complete that request.'], 502);
        }
    }

    private function attempt(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (BillingException $exception) {
            return response()->json(['error' => $exception->getMessage()], $exception->status);
        } catch (IncompletePayment $exception) {
            return response()->json(['error' => 'The payment needs additional confirmation.'], 402);
        } catch (CardException $exception) {
            return response()->json(['error' => $exception->getMessage()], 422);
        } catch (ApiErrorException $exception) {
            report($exception);

            return response()->json(['error' => 'The payment service could not complete that request.'], 502);
        }
    }
}
