<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('targets', function (Blueprint $table) {
            if (!Schema::hasColumn('targets', 'item_lines')) {
                $table->json('item_lines')->nullable()->after('achieved_units');
            }
            if (!Schema::hasColumn('targets', 'notes')) {
                $table->text('notes')->nullable()->after('status');
            }
        });
    }

    public function down(): void
    {
        Schema::table('targets', function (Blueprint $table) {
            if (Schema::hasColumn('targets', 'item_lines')) {
                $table->dropColumn('item_lines');
            }
            if (Schema::hasColumn('targets', 'notes')) {
                $table->dropColumn('notes');
            }
        });
    }
};
