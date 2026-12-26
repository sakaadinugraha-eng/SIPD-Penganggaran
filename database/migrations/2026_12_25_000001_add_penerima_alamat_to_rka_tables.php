<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['data_rka', 'posting_rka'] as $tableName) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (!Schema::hasColumn($tableName, 'penerima')) {
                    $table->text('penerima')->nullable()->after('spek_komponen');
                }
                if (!Schema::hasColumn($tableName, 'alamat')) {
                    $table->text('alamat')->nullable()->after('penerima');
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['data_rka', 'posting_rka'] as $tableName) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                $cols = [];
                if (Schema::hasColumn($tableName, 'penerima')) {
                    $cols[] = 'penerima';
                }
                if (Schema::hasColumn($tableName, 'alamat')) {
                    $cols[] = 'alamat';
                }
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
