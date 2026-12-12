<?php

namespace App\Console\Commands;

use App\Models\BillingPrice;
use App\Models\BillingProduct;
use Illuminate\Console\Command;
use Stripe\StripeClient;

class SyncStripePrices extends Command
{
    protected $signature = 'billing:sync-prices';

    protected $description = 'Create Stripe products and prices for catalog rows that do not have Stripe ids yet';

    public function handle(): int
    {
        $secret = config('cashier.secret');

        if (! filled($secret)) {
            $this->error('Set STRIPE_SECRET before syncing prices.');

            return self::FAILURE;
        }

        $stripe = new StripeClient((string) $secret);

        BillingProduct::query()->where('active', true)->orderBy('id')->each(function (BillingProduct $product) use ($stripe): void {
            if (! $product->stripe_product_id) {
                $created = $stripe->products->create([
                    'name' => $product->name,
                    'metadata' => ['key' => $product->key],
                ]);
                $product->forceFill(['stripe_product_id' => $created->id])->save();
                $this->info("Created Stripe product {$created->id} for {$product->key}.");
            }

            $product->prices()->where('active', true)->whereNull('stripe_price_id')->orderBy('id')->each(
                function (BillingPrice $price) use ($stripe, $product): void {
                    $created = $stripe->prices->create([
                        'product' => $product->stripe_product_id,
                        'unit_amount' => $price->unit_amount,
                        'currency' => $price->currency,
                        'recurring' => [
                            'interval' => $price->interval,
                            'interval_count' => $price->interval_count,
                        ],
                        'metadata' => ['key' => $price->key],
                    ]);
                    $price->forceFill(['stripe_price_id' => $created->id])->save();
                    $this->info("Created Stripe price {$created->id} for {$price->key}.");
                }
            );
        });

        return self::SUCCESS;
    }
}
