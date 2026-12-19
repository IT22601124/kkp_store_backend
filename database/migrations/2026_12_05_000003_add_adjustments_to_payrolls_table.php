<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payrolls', function (Blueprint $table) {
            $table->decimal('additional_additions', 12, 2)->default(0.00)->after('earned_commission');
            $table->decimal('additional_deductions', 12, 2)->default(0.00)->after('epf_etf_deduction');
            $table->json('adjustments')->nullable()->after('commission_breakdown');
        });
    }

    public function down(): void
    {
        Schema::table('payrolls', function (Blueprint $table) {
            $table->dropColumn(['additional_additions', 'additional_deductions', 'adjustments']);
        });
    }
};
