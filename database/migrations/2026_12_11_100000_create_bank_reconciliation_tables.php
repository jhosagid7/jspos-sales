<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('bank_reconciliation_batches')) {
            Schema::create('bank_reconciliation_batches', function (Blueprint $table) {
                $table->id();
                $table->string('account_type', 20)->default('bank'); // bank, zelle, usdt
                $table->unsignedBigInteger('bank_id')->nullable()->index();
                $table->string('account_label', 191);
                $table->string('currency_code', 10)->default('VED');
                $table->string('parser_used', 40)->default('auto');
                $table->string('file_name', 255);
                $table->date('period_start')->nullable();
                $table->date('period_end')->nullable();
                $table->decimal('total_pdf_credits', 16, 2)->default(0);
                $table->decimal('total_reconciled', 16, 2)->default(0);
                $table->decimal('total_pending_pos', 16, 2)->default(0);
                $table->unsignedInteger('credits_count')->default(0);
                $table->unsignedInteger('reconciled_count')->default(0);
                $table->unsignedInteger('suggested_count')->default(0);
                $table->unsignedInteger('unmatched_count')->default(0);
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('bank_reconciliation_items')) {
            Schema::create('bank_reconciliation_items', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('batch_id')->index();
                $table->string('line_hash', 64)->index();
                $table->date('transaction_date')->index();
                $table->string('reference', 120)->nullable()->index();
                $table->text('description')->nullable();
                $table->string('sender_name', 191)->nullable();
                $table->decimal('amount', 16, 2);
                $table->string('status', 30)->default('unmatched')->index(); // reconciled, suggested, unmatched, ignored
                $table->string('match_confidence', 40)->nullable();
                $table->string('matched_record_type', 40)->nullable(); // bank_record, zelle_record, usdt_record
                $table->unsignedBigInteger('matched_record_id')->nullable();
                $table->string('matched_summary', 255)->nullable();
                $table->unsignedBigInteger('reconciled_by')->nullable();
                $table->timestamp('reconciled_at')->nullable();
                $table->timestamps();

                $table->index(['matched_record_type', 'matched_record_id'], 'bri_matched_record_idx');
                $table->foreign('batch_id')
                    ->references('id')
                    ->on('bank_reconciliation_batches')
                    ->onDelete('cascade');
            });
        }

        try {
            if (Schema::hasTable('permissions') && Schema::hasTable('roles')) {
                $perm = Permission::firstOrCreate([
                    'name' => 'reconciliation.manage',
                    'guard_name' => 'web',
                ]);

                foreach (['Super Admin', 'Admin', 'Administrador'] as $roleName) {
                    $role = Role::where('name', $roleName)->where('guard_name', 'web')->first();
                    if ($role && !$role->hasPermissionTo($perm)) {
                        $role->givePermissionTo($perm);
                    }
                }
            }
        } catch (\Throwable $e) {
            // Do not fail migration if permission tables are not initialized yet
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_reconciliation_items');
        Schema::dropIfExists('bank_reconciliation_batches');
    }
};
