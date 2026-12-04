<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('customers')) {
            return;
        }

        if (!Schema::hasColumn('customers', 'can_upload_payments')) {
            $hasDispatchRoute = Schema::hasColumn('customers', 'dispatch_route_id');

            Schema::table('customers', function (Blueprint $table) use ($hasDispatchRoute) {
                $col = $table->boolean('can_upload_payments')->default(false);
                if ($hasDispatchRoute) {
                    $col->after('dispatch_route_id');
                }
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('customers')) {
            return;
        }

        if (Schema::hasColumn('customers', 'can_upload_payments')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->dropColumn('can_upload_payments');
            });
        }
    }
};
