<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('big_query_connections', 'service_account_json')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement('ALTER TABLE big_query_connections MODIFY service_account_json JSON NULL');
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('big_query_connections', 'service_account_json')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement('ALTER TABLE big_query_connections MODIFY service_account_json LONGTEXT NULL');
        }
    }
};
