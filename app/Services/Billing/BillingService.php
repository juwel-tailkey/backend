<?php

namespace App\Services\Billing;

use App\Models\BillingAccount;
use App\Models\BillingPrice;
use App\Models\User;
use App\Services\Settings\AppSettingsService;
use Laravel\Cashier\Subscription;
use Stripe\Exception\ApiErrorException;

class BillingService
{
    public function __construct(
        private readonly TrialService $trial,
        private readonly AppSettingsService $settings
    ) {
    }

    public function accountFor(User $user): BillingAccount
    {
        return $user->billingAccount()->firstOrCreate([]);
    }

    /**
     * Start the free trial for a user who has not been billed yet. Used by the
     * first setup step, before any project exists.
     */
    public function startTrial(User $user): array
    {
        $this->trial->startForUser($user);

        return $this->status($user->fresh());
    }

    public function allows(?BillingAccount $account): bool
    {
        if (! $account) {
            return false;
        }

        $subscription = $account->subscription($this->subscriptionType());

        if ($subscription) {
            if (in_array($subscription->stripe_status, ['active', 'trialing'], true) && ! $subscription->ended()) {
                return true;
            }

            return $subscription->onGracePeriod();
        }

        return $account->trial_ends_at !== null && $account->trial_ends_at->isFuture();
    }

    public function status(User $user): array
    {
        $payload = $this->statusPayload($user->billingAccount);
        $payload['needsProject'] = $this->needsProject($user);

        return $payload;
    }

    public function canUseSetup(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        if ($this->allows($user->billingAccount)) {
            return true;
        }

        return $this->needsProject($user);
    }

    public function needsProject(User $user): bool
    {
        return ! $user->organizations()->whereHas('projects')->exists();
    }

    public function summary(User $user): array
    {
        $account = $this->accountFor($user);
        $payload = $this->statusPayload($account);
        $payload['needsProject'] = $this->needsProject($user);
        $payload['publishableKey'] = config('cashier.key');
        $payload['stripeReady'] = filled(config('cashier.secret'));
        $payload['plans'] = $this->plans();
        $payload['paymentMethod'] = null;
        $payload['billingDetails'] = null;
        $payload['invoices'] = [];
        $payload['stripeError'] = null;

        if (! $account->hasStripeId()) {
            return $payload;
        }

        try {
            $payload['paymentMethod'] = $this->paymentMethodPayload($account);
            $payload['billingDetails'] = $this->billingDetailsPayload($account);
            $payload['invoices'] = $this->invoicePayloads($account);
        } catch (ApiErrorException $exception) {
            report($exception);
            $payload['stripeError'] = 'Billing details are unavailable right now.';
        }

        return $payload;
    }

    public function createSetupIntent(User $user): string
    {
        $this->ensureStripeConfigured();
        $account = $this->accountFor($user);
        $intent = $account->createSetupIntent();

        return (string) $intent->client_secret;
    }

    public function savePaymentMethod(User $user, string $paymentMethodId): void
    {
        $this->ensureStripeConfigured();
        $account = $this->accountFor($user);
        $account->createOrGetStripeCustomer();
        $account->updateDefaultPaymentMethod($paymentMethodId);
        $this->payOpenInvoiceIfPastDue($account->subscription($this->subscriptionType()));
    }

    public function updateBillingDetails(User $user, array $details): void
    {
        $this->ensureStripeConfigured();
        $account = $this->accountFor($user);
        $account->createOrGetStripeCustomer();
        $account->updateStripeCustomer([
            'name' => $details['name'],
            'email' => $details['email'],
            'address' => [
                'line1' => $details['line1'],
                'line2' => $details['line2'] ?? '',
                'city' => $details['city'],
                'state' => $details['state'] ?? '',
                'postal_code' => $details['postalCode'],
                'country' => strtoupper($details['country']),
            ],
        ]);
    }

    public function subscribe(User $user, string $priceKey): void
    {
        $this->ensureStripeConfigured();
        $account = $this->accountFor($user);
        $price = $this->requirePrice($priceKey);
        $paymentMethodId = $this->requirePaymentMethodId($account);
        $subscription = $account->subscription($this->subscriptionType());

        if ($subscription && ! $subscription->ended()) {
            if ($subscription->onGracePeriod()) {
                $subscription->resume();
                $subscription = $account->fresh()->subscription($this->subscriptionType());
            }

            if ($subscription && $subscription->stripe_price !== $price->stripe_price_id) {
                $subscription->swap($price->stripe_price_id);
            }

            $this->payOpenInvoiceIfPastDue($account->fresh()->subscription($this->subscriptionType()));

            return;
        }

        $hadSubscription = $account->subscriptions()->exists();
        $builder = $account->newSubscription($this->subscriptionType(), $price->stripe_price_id);

        if (! $hadSubscription && $account->trial_ends_at?->isFuture()) {
            $builder->trialUntil($account->trial_ends_at);
        }

        $builder->create($paymentMethodId);
    }

    public function cancel(User $user): void
    {
        $this->ensureStripeConfigured();
        $subscription = $this->requireOpenSubscription($this->accountFor($user));

        if ($subscription->onGracePeriod()) {
            throw new BillingException('This subscription is already set to cancel.');
        }

        $subscription->cancel();
    }

    public function resume(User $user): void
    {
        $this->ensureStripeConfigured();
        $subscription = $this->accountFor($user)->subscription($this->subscriptionType());

        if (! $subscription || ! $subscription->onGracePeriod()) {
            throw new BillingException('There is no subscription to resume.');
        }

        $subscription->resume();
    }

    public function downloadInvoice(User $user, string $invoiceId)
    {
        $this->ensureStripeConfigured();
        $account = $this->accountFor($user);

        if (! $account->hasStripeId()) {
            throw new BillingException('Invoice not found.', 404);
        }

        return $account->downloadInvoice($invoiceId, [
            'vendor' => config('app.name', 'Tailkey'),
            'product' => 'Tailkey',
        ]);
    }

    private function statusPayload(?BillingAccount $account): array
    {
        $subscription = $account?->subscription($this->subscriptionType());
        $price = $subscription?->stripe_price
            ? BillingPrice::query()->with('product')->where('stripe_price_id', $subscription->stripe_price)->first()
            : null;

        $trialEnd = null;
        if ($subscription && $subscription->stripe_status === 'trialing') {
            $trialEnd = $subscription->trial_ends_at;
        } elseif (! $subscription && $account?->trial_ends_at) {
            $trialEnd = $account->trial_ends_at;
        }

        return [
            'access' => $this->allows($account),
            'status' => $this->statusName($account, $subscription),
            'trialDays' => $this->settings->trialDays(),
            'trialEndsAt' => $trialEnd?->toIso8601String(),
            'daysLeft' => $this->daysLeft($trialEnd),
            'planName' => $price?->product?->name,
            'planInterval' => $price?->interval,
            'priceKey' => $price?->key,
            'onGracePeriod' => (bool) $subscription?->onGracePeriod(),
            'cancelAt' => $subscription && $subscription->onGracePeriod()
                ? $subscription->ends_at?->toIso8601String()
                : null,
        ];
    }

    private function statusName(?BillingAccount $account, ?Subscription $subscription): string
    {
        if ($subscription) {
            if ($subscription->onGracePeriod() && ! in_array($subscription->stripe_status, ['trialing'], true)) {
                return 'active';
            }

            return match ($subscription->stripe_status) {
                'active' => 'active',
                'trialing' => 'trialing',
                'past_due' => 'past_due',
                'incomplete', 'incomplete_expired' => 'incomplete',
                default => 'locked',
            };
        }

        if ($account?->trial_ends_at?->isFuture()) {
            return 'trialing';
        }

        return 'locked';
    }

    private function daysLeft($trialEnd): ?int
    {
        if (! $trialEnd) {
            return null;
        }

        $seconds = now()->diffInSeconds($trialEnd, false);

        if ($seconds <= 0) {
            return 0;
        }

        return (int) ceil($seconds / 86400);
    }

    private function plans(): array
    {
        return BillingPrice::query()
            ->with('product')
            ->where('active', true)
            ->whereHas('product', fn ($query) => $query->where('active', true))
            ->orderBy('unit_amount')
            ->get()
            ->map(fn (BillingPrice $price) => [
                'key' => $price->key,
                'name' => $price->product->name,
                'unitAmount' => $price->unit_amount,
                'currency' => $price->currency,
                'interval' => $price->interval,
                'available' => filled($price->stripe_price_id),
            ])
            ->all();
    }

    private function paymentMethodPayload(BillingAccount $account): ?array
    {
        $method = $account->defaultPaymentMethod();

        if (! $method) {
            return $account->pm_last_four ? [
                'brand' => $account->pm_type,
                'last4' => $account->pm_last_four,
                'expMonth' => null,
                'expYear' => null,
            ] : null;
        }

        $card = $method->card;

        return [
            'brand' => $card?->brand ?? $account->pm_type,
            'last4' => $card?->last4 ?? $account->pm_last_four,
            'expMonth' => $card?->exp_month ?? null,
            'expYear' => $card?->exp_year ?? null,
        ];
    }

    private function billingDetailsPayload(BillingAccount $account): array
    {
        $customer = $account->asStripeCustomer();
        $address = $customer->address;

        return [
            'name' => $customer->name ?? '',
            'email' => $customer->email ?? '',
            'line1' => $address->line1 ?? '',
            'line2' => $address->line2 ?? '',
            'city' => $address->city ?? '',
            'state' => $address->state ?? '',
            'postalCode' => $address->postal_code ?? '',
            'country' => $address->country ?? '',
        ];
    }

    private function invoicePayloads(BillingAccount $account): array
    {
        return $account->invoicesIncludingPending()->map(function ($invoice) {
            return [
                'id' => $invoice->id,
                'number' => $invoice->number,
                'status' => $invoice->status,
                'total' => $invoice->rawTotal(),
                'currency' => $invoice->currency,
                'date' => $invoice->date()->toIso8601String(),
            ];
        })->values()->all();
    }

    private function requirePrice(string $priceKey): BillingPrice
    {
        $price = BillingPrice::query()->where('key', $priceKey)->where('active', true)->first();

        if (! $price || ! $price->stripe_price_id) {
            throw new BillingException('That plan is not available yet.');
        }

        return $price;
    }

    private function requirePaymentMethodId(BillingAccount $account): string
    {
        if (! $account->hasStripeId()) {
            throw new BillingException('Add a payment method before subscribing.');
        }

        $method = $account->defaultPaymentMethod();

        if (! $method) {
            throw new BillingException('Add a payment method before subscribing.');
        }

        return $method->id;
    }

    private function requireOpenSubscription(BillingAccount $account): Subscription
    {
        $subscription = $account->subscription($this->subscriptionType());

        if (! $subscription || $subscription->ended()) {
            throw new BillingException('There is no subscription to cancel.');
        }

        return $subscription;
    }

    private function payOpenInvoiceIfPastDue(?Subscription $subscription): void
    {
        if (! $subscription || $subscription->stripe_status !== 'past_due') {
            return;
        }

        $invoice = $subscription->latestInvoice();

        if ($invoice && $invoice->isOpen()) {
            $invoice->pay();
        }
    }

    private function ensureStripeConfigured(): void
    {
        if (! filled(config('cashier.secret'))) {
            throw new BillingException('Stripe is not configured.', 503);
        }
    }

    private function subscriptionType(): string
    {
        return (string) config('billing.subscription_type', 'default');
    }
}
