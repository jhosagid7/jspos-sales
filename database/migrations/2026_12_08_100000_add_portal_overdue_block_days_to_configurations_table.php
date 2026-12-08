<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('configurations', 'portal_overdue_block_days')) {
            Schema::table('configurations', function (Blueprint $table) {
                $table->unsignedInteger('portal_overdue_block_days')->default(0)->after('global_credit_days');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('configurations', 'portal_overdue_block_days')) {
            Schema::table('configurations', function (Blueprint $table) {
                $table->dropColumn('portal_overdue_block_days');
            });
        }
    }
};
