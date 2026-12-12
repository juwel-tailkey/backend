<?php

namespace Database\Seeders;

use App\Models\BillingPrice;
use App\Models\BillingProduct;
use App\Models\Setting;
use App\Services\Settings\AppSettingsService;
use Illuminate\Database\Seeder;

class BillingCatalogSeeder extends Seeder
{
    public function run(): void
    {
        Setting::query()->firstOrCreate(
            ['key' => AppSettingsService::TRIAL_DAYS],
            ['value' => '15']
        );

        foreach (config('billing.products', []) as $product) {
            $record = BillingProduct::query()->updateOrCreate(
                ['key' => $product['key']],
                ['name' => $product['name'], 'active' => true]
            );

            foreach ($product['prices'] as $price) {
                BillingPrice::query()->updateOrCreate(
                    ['key' => $price['key']],
                    [
                        'billing_product_id' => $record->id,
                        'unit_amount' => $price['unit_amount'],
                        'currency' => $price['currency'],
                        'interval' => $price['interval'],
                        'interval_count' => $price['interval_count'] ?? 1,
                        'active' => true,
                    ]
                );
            }
        }
    }
};
