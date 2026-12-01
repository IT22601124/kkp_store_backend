<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            if (!Schema::hasColumn('sales', 'request_key')) {
                $table->uuid('request_key')->nullable()->unique()->after('sale_code');
            }
        });

        Schema::table('sale_payments', function (Blueprint $table) {
            if (!Schema::hasColumn('sale_payments', 'request_key')) {
                $table->string('request_key', 64)->nullable()->index()->after('sale_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            if (Schema::hasColumn('sales', 'request_key')) {
                $table->dropUnique(['request_key']);
                $table->dropColumn('request_key');
            }
        });

        Schema::table('sale_payments', function (Blueprint $table) {
            if (Schema::hasColumn('sale_payments', 'request_key')) {
                $table->dropIndex(['request_key']);
                $table->dropColumn('request_key');
            }
        });
    }
};
