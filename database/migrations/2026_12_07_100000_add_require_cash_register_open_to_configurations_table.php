<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('configurations', 'require_cash_register_open')) {
            Schema::table('configurations', function (Blueprint $table) {
                $table->boolean('require_cash_register_open')->default(false)->after('enable_shared_cash_register');
            });

            // Preserve strict shift behavior for existing production databases that
            // already have closed cash register history; fresh installs stay OFF (false).
            if (Schema::hasTable('cash_registers') && DB::table('cash_registers')->where('status', 'closed')->exists()) {
                DB::table('configurations')->update(['require_cash_register_open' => true]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('configurations', 'require_cash_register_open')) {
            Schema::table('configurations', function (Blueprint $table) {
                $table->dropColumn('require_cash_register_open');
            });
        }
    }
};
