<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bigquery_connections') && ! Schema::hasTable('big_query_connections')) {
            Schema::rename('bigquery_connections', 'big_query_connections');
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('big_query_connections') && ! Schema::hasTable('bigquery_connections')) {
            Schema::rename('big_query_connections', 'bigquery_connections');
        }
    }
};
