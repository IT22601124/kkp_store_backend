<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            if (!Schema::hasColumn('branches', 'opening_cash_in_hand')) {
                $table->decimal('opening_cash_in_hand', 15, 2)->default(0)->after('total_warehouse_stock_value');
            }
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            if (Schema::hasColumn('branches', 'opening_cash_in_hand')) {
                $table->dropColumn('opening_cash_in_hand');
            }
        });
    }
};
