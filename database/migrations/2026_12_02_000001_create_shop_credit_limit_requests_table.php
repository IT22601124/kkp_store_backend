<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_credit_limit_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('requested_by')->constrained('users')->cascadeOnDelete();
            $table->decimal('current_credit_limit', 15, 2)->default(0);
            $table->decimal('requested_credit_limit', 15, 2);
            $table->decimal('approved_credit_limit', 15, 2)->nullable();
            $table->text('reason')->nullable();
            $table->string('status', 20)->default('PENDING');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'status'], 'sclr_shop_status_idx');
            $table->index(['branch_id', 'status'], 'sclr_branch_status_idx');
            $table->index(['requested_by', 'status'], 'sclr_requester_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_credit_limit_requests');
    }
};
