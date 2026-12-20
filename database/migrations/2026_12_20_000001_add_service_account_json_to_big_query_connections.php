<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('big_query_connections', 'service_account_json')) {
            return;
        }

        Schema::table('big_query_connections', function (Blueprint $table) {
            $table->json('service_account_json')->nullable()->after('service_account_filename');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('big_query_connections', 'service_account_json')) {
            return;
        }

        Schema::table('big_query_connections', function (Blueprint $table) {
            $table->dropColumn('service_account_json');
        });
    }
};
