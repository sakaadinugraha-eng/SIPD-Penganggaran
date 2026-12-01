<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('data_sumber_dana') && Schema::hasColumn('data_sumber_dana', 'sumber_dana')) {
            Schema::table('data_sumber_dana', function (Blueprint $table) {
                $table->text('sumber_dana')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('data_sumber_dana') && Schema::hasColumn('data_sumber_dana', 'sumber_dana')) {
            Schema::table('data_sumber_dana', function (Blueprint $table) {
                $table->string('sumber_dana', 100)->nullable()->change();
            });
        }
    }
};
