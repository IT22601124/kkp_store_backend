<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 50)->default('DSR_REP')->change();

            if (! Schema::hasColumn('users', 'branch_id')) {
                $table->foreignId('branch_id')->nullable()->after('role')->constrained('branches')->nullOnDelete();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('users')
            ->whereNotIn('role', ['AGENT', 'DSR_REP', 'SYSTEM_ADMIN'])
            ->update(['role' => 'DSR_REP']);

        $hasBranchForeignKey = collect(Schema::getForeignKeys('users'))
            ->contains(fn (array $fk) => ($fk['columns'] ?? []) === ['branch_id']);

        Schema::table('users', function (Blueprint $table) use ($hasBranchForeignKey) {
            if ($hasBranchForeignKey) {
                $table->dropForeign(['branch_id']);
            }

            if (Schema::hasColumn('users', 'branch_id')) {
                $table->dropColumn('branch_id');
            }

            $table->enum('role', ['AGENT', 'DSR_REP', 'SYSTEM_ADMIN'])->default('DSR_REP')->change();
        });
    }
};
