<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_settlements', function (Blueprint $table) {
            $table->foreignId('agent_approved_by')->nullable()->after('audited_at')->constrained('users')->nullOnDelete();
            $table->timestamp('agent_approved_at')->nullable()->after('agent_approved_by');
            $table->timestamp('financial_posted_at')->nullable()->after('agent_approved_at');
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->foreignId('daily_settlement_id')->nullable()->after('dsr_trip_id')->constrained('daily_settlements')->nullOnDelete();
            $table->string('ledger_status', 32)->default('POSTED')->after('status');
            $table->timestamp('posted_at')->nullable()->after('ledger_status');
        });

        Schema::table('sale_payments', function (Blueprint $table) {
            $table->foreignId('daily_settlement_id')->nullable()->after('sale_id')->constrained('daily_settlements')->nullOnDelete();
            $table->string('ledger_status', 32)->default('POSTED')->after('status');
            $table->timestamp('posted_at')->nullable()->after('ledger_status');
        });

        Schema::table('dsr_bank_deposits', function (Blueprint $table) {
            $table->string('ledger_status', 32)->default('POSTED')->after('status');
            $table->timestamp('posted_at')->nullable()->after('ledger_status');
        });

        // Backfill already-approved settlements (excluding Branch-Admin-only sign-offs)
        $approvedRows = DB::table('daily_settlements')
            ->leftJoin('users', 'users.id', '=', 'daily_settlements.audited_by')
            ->where('daily_settlements.status', 'APPROVED')
            ->where(function ($q) {
                $q->whereNull('daily_settlements.audited_by')
                    ->orWhereIn('users.role', ['AGENT', 'SYSTEM_ADMIN']);
            })
            ->select(
                'daily_settlements.id',
                'daily_settlements.audited_by',
                'daily_settlements.audited_at',
                'daily_settlements.updated_at',
                'daily_settlements.created_at'
            )
            ->get();

        foreach ($approvedRows as $row) {
            $postedAt = $row->audited_at ?? $row->updated_at ?? $row->created_at ?? now();
            DB::table('daily_settlements')
                ->where('id', $row->id)
                ->update([
                    'agent_approved_by' => $row->audited_by,
                    'agent_approved_at' => $postedAt,
                    'financial_posted_at' => $postedAt,
                ]);
        }

        // Preserve existing historical posted records cleanly
        $now = now();
        DB::table('sales')->whereNull('posted_at')->update(['posted_at' => $now]);
        DB::table('sale_payments')->whereNull('posted_at')->update(['posted_at' => $now]);
        DB::table('dsr_bank_deposits')->whereNull('posted_at')->update(['posted_at' => $now]);
    }

    public function down(): void
    {
        Schema::table('dsr_bank_deposits', function (Blueprint $table) {
            $table->dropColumn(['ledger_status', 'posted_at']);
        });

        Schema::table('sale_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('daily_settlement_id');
            $table->dropColumn(['ledger_status', 'posted_at']);
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('daily_settlement_id');
            $table->dropColumn(['ledger_status', 'posted_at']);
        });

        Schema::table('daily_settlements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('agent_approved_by');
            $table->dropColumn(['agent_approved_at', 'financial_posted_at']);
        });
    }
};
