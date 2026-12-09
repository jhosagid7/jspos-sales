<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('configurations')) {
            return;
        }

        Schema::table('configurations', function (Blueprint $table) {
            if (!Schema::hasColumn('configurations', 'smtp_enabled')) {
                $table->boolean('smtp_enabled')->default(false);
            }
            if (!Schema::hasColumn('configurations', 'smtp_host')) {
                $table->string('smtp_host', 191)->nullable();
            }
            if (!Schema::hasColumn('configurations', 'smtp_port')) {
                $table->unsignedInteger('smtp_port')->nullable()->default(587);
            }
            if (!Schema::hasColumn('configurations', 'smtp_encryption')) {
                $table->string('smtp_encryption', 20)->nullable()->default('tls');
            }
            if (!Schema::hasColumn('configurations', 'smtp_username')) {
                $table->string('smtp_username', 191)->nullable();
            }
            if (!Schema::hasColumn('configurations', 'smtp_password')) {
                $table->text('smtp_password')->nullable();
            }
            if (!Schema::hasColumn('configurations', 'smtp_from_address')) {
                $table->string('smtp_from_address', 191)->nullable();
            }
            if (!Schema::hasColumn('configurations', 'smtp_from_name')) {
                $table->string('smtp_from_name', 191)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('configurations')) {
            return;
        }

        Schema::table('configurations', function (Blueprint $table) {
            $cols = [
                'smtp_enabled',
                'smtp_host',
                'smtp_port',
                'smtp_encryption',
                'smtp_username',
                'smtp_password',
                'smtp_from_address',
                'smtp_from_name',
            ];
            $existing = array_filter($cols, fn ($c) => Schema::hasColumn('configurations', $c));
            if (!empty($existing)) {
                $table->dropColumn($existing);
            }
        });
    }
};
