<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payrolls', function (Blueprint $table) {
            $table->string('payment_method', 30)->nullable()->after('payment_status');
            $table->foreignId('payment_branch_id')->nullable()->after('payment_method')->constrained('branches')->nullOnDelete();
            $table->foreignId('bank_account_id')->nullable()->after('payment_branch_id')->constrained('bank_accounts')->nullOnDelete();
            $table->string('payment_reference', 150)->nullable()->after('bank_account_id');
            $table->text('payment_notes')->nullable()->after('payment_reference');
        });
    }

    public function down(): void
    {
        Schema::table('payrolls', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bank_account_id');
            $table->dropConstrainedForeignId('payment_branch_id');
            $table->dropColumn(['payment_method', 'payment_reference', 'payment_notes']);
        });
    }
};
