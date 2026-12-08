<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('configurations', 'portal_orders_enabled')) {
            Schema::table('configurations', function (Blueprint $table) {
                $table->boolean('portal_orders_enabled')->default(true)->after('portal_overdue_block_days');
            });
        }

        Schema::table('customers', function (Blueprint $table) {
            if (!Schema::hasColumn('customers', 'can_place_web_orders')) {
                $table->boolean('can_place_web_orders')->default(true)->after('can_upload_payments');
            }
            if (!Schema::hasColumn('customers', 'portal_overdue_block_days')) {
                $table->unsignedInteger('portal_overdue_block_days')->nullable()->after('can_place_web_orders');
            }
            if (!Schema::hasColumn('customers', 'allow_overdue_web_orders')) {
                $table->boolean('allow_overdue_web_orders')->default(false)->after('portal_overdue_block_days');
            }
        });

        if (!Schema::hasColumn('users', 'can_place_web_orders')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('can_place_web_orders')->default(true)->after('notify_web_payments');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('configurations', 'portal_orders_enabled')) {
            Schema::table('configurations', function (Blueprint $table) {
                $table->dropColumn('portal_orders_enabled');
            });
        }

        Schema::table('customers', function (Blueprint $table) {
            $drop = array_values(array_filter(
                ['can_place_web_orders', 'portal_overdue_block_days', 'allow_overdue_web_orders'],
                fn ($col) => Schema::hasColumn('customers', $col)
            ));
            if (!empty($drop)) {
                $table->dropColumn($drop);
            }
        });

        if (Schema::hasColumn('users', 'can_place_web_orders')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('can_place_web_orders');
            });
        }
    }
};
