<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('configurations', 'multi_branch_warehouse_mode')) {
            Schema::table('configurations', function (Blueprint $table) {
                $table->boolean('multi_branch_warehouse_mode')->default(false)->after('default_warehouse_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('configurations', 'multi_branch_warehouse_mode')) {
            Schema::table('configurations', function (Blueprint $table) {
                $table->dropColumn('multi_branch_warehouse_mode');
            });
        }
    }
};
