<?php

use App\Services\Billing\TrialService;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        (new BillingCatalogSeeder())->run();

        app(TrialService::class)->backfillExistingAccounts();
    }

    public function down(): void
    {
        DB::table('billing_prices')->delete();
        DB::table('billing_products')->delete();
        DB::table('settings')->where('key', 'trial_days')->delete();
    }
};
