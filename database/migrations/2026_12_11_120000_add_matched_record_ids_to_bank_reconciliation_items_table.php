<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bank_reconciliation_items') && !Schema::hasColumn('bank_reconciliation_items', 'matched_record_ids')) {
            Schema::table('bank_reconciliation_items', function (Blueprint $table) {
                $table->json('matched_record_ids')->nullable()->after('matched_record_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('bank_reconciliation_items') && Schema::hasColumn('bank_reconciliation_items', 'matched_record_ids')) {
            Schema::table('bank_reconciliation_items', function (Blueprint $table) {
                $table->dropColumn('matched_record_ids');
            });
        }
    }
};
