<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && !Schema::hasColumn('users', 'can_view_usd_exchange_rate')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('can_view_usd_exchange_rate')->default(false)->after('can_place_web_orders');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'can_view_usd_exchange_rate')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('can_view_usd_exchange_rate');
            });
        }
    }
};
