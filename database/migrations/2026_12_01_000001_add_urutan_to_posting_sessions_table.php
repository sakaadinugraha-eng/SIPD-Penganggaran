<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('posting_sessions', 'urutan')) {
            Schema::table('posting_sessions', function (Blueprint $table) {
                $table->integer('urutan')->default(0)->after('tahap');
            });
        }

        // Backfill urutan per tahun_anggaran berdasarkan id ascending
        $years = DB::table('posting_sessions')
            ->select('tahun_anggaran')
            ->distinct()
            ->pluck('tahun_anggaran');

        foreach ($years as $tahun) {
            $ids = DB::table('posting_sessions')
                ->where('tahun_anggaran', $tahun)
                ->orderBy('id', 'asc')
                ->pluck('id');

            foreach ($ids as $idx => $id) {
                DB::table('posting_sessions')
                    ->where('id', $id)
                    ->update(['urutan' => $idx + 1]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('posting_sessions', 'urutan')) {
            Schema::table('posting_sessions', function (Blueprint $table) {
                $table->dropColumn('urutan');
            });
        }
    }
};
