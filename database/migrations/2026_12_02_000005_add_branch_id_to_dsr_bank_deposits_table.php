<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dsr_bank_deposits', function (Blueprint $table) {
            if (!Schema::hasColumn('dsr_bank_deposits', 'branch_id')) {
                $table->foreignId('branch_id')
                    ->nullable()
                    ->after('bank_account_id')
                    ->constrained('branches')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('dsr_bank_deposits', function (Blueprint $table) {
            if (Schema::hasColumn('dsr_bank_deposits', 'branch_id')) {
                $table->dropConstrainedForeignId('branch_id');
            }
        });
    }
};
