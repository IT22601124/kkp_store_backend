<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rep_advances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referrer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->date('advance_date');
            $table->decimal('amount', 12, 2);
            $table->decimal('recovered_amount', 12, 2)->default(0.00);
            $table->string('status', 30)->default('OUTSTANDING');
            $table->string('description', 500)->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('rep_advance_recoveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rep_advance_id')->constrained('rep_advances')->cascadeOnDelete();
            $table->foreignId('payroll_id')->constrained('payrolls')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->timestamps();
        });

        Schema::table('payrolls', function (Blueprint $table) {
            $table->decimal('advance_recovery', 12, 2)->default(0.00)->after('fuel_advances');
        });
    }

    public function down(): void
    {
        Schema::table('payrolls', function (Blueprint $table) {
            $table->dropColumn('advance_recovery');
        });
        Schema::dropIfExists('rep_advance_recoveries');
        Schema::dropIfExists('rep_advances');
    }
};
