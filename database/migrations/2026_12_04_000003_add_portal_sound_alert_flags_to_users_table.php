<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('users')) {
            return;
        }

        if (!Schema::hasColumn('users', 'notify_web_orders')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('notify_web_orders')->default(false);
            });
        }

        if (!Schema::hasColumn('users', 'notify_web_payments')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('notify_web_payments')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('users')) {
            return;
        }

        if (Schema::hasColumn('users', 'notify_web_orders')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('notify_web_orders');
            });
        }

        if (Schema::hasColumn('users', 'notify_web_payments')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('notify_web_payments');
            });
        }
    }
};
