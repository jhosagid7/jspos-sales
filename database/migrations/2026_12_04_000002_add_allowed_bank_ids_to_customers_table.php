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

        if (!Schema::hasColumn('customers', 'allowed_bank_ids')) {
            $hasCanUpload = Schema::hasColumn('customers', 'can_upload_payments');

            Schema::table('customers', function (Blueprint $table) use ($hasCanUpload) {
                $col = $table->json('allowed_bank_ids')->nullable();
                if ($hasCanUpload) {
                    $col->after('can_upload_payments');
                }
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('customers')) {
            return;
        }

        if (Schema::hasColumn('customers', 'allowed_bank_ids')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->dropColumn('allowed_bank_ids');
            });
        }
    }
};
