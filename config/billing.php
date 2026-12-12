<?php

return [

    /*
    | Subscription name stored on Cashier subscription rows. Extra products
    | (such as additional users) are further items on this same subscription.
    */
    'subscription_type' => 'default',

    /*
    | Catalog seeded into billing_products / billing_prices. Amounts are cents.
    | Stripe prices are immutable: a price change is a new key, then deactivate
    | the old row. `billing:sync-prices` creates Stripe ids only when missing.
    */
    'products' => [
        [
            'key' => 'platform',
            'name' => 'Platform fee',
            'prices' => [
                [
                    'key' => 'platform_monthly',
                    'unit_amount' => 9900,
                    'currency' => 'usd',
                    'interval' => 'month',
                    'interval_count' => 1,
                ],
                [
                    'key' => 'platform_yearly',
                    'unit_amount' => 106920,
                    'currency' => 'usd',
                    'interval' => 'year',
                    'interval_count' => 1,
                ],
            ],
        ],
    ],

];
