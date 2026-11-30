<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('master_tahapan_posting', function (Blueprint $table) {
            $table->integer('tahun_anggaran')->nullable()->after('id')->index();
        });

        // Tetapkan tahun_anggaran untuk data tahapan yang sudah ada
        // Jika nama_tahap mengandung tahun (mis. 2025/2026/2027), gunakan tahun tersebut; selain itu default ke 2026
        $existing = DB::table('master_tahapan_posting')->get();
        foreach ($existing as $row) {
            $tahun = 2026;
            if (preg_match('/\b(20\d{2})\b/', (string) $row->nama_tahap, $matches)) {
                $tahun = (int) $matches[1];
            }
            DB::table('master_tahapan_posting')
                ->where('id', $row->id)
                ->update(['tahun_anggaran' => $tahun]);
        }

        // Ubah unique constraint dari global (nama_tahap) menjadi per tahun (tahun_anggaran, nama_tahap)
        Schema::table('master_tahapan_posting', function (Blueprint $table) {
            $table->dropUnique(['nama_tahap']);
            $table->unique(['tahun_anggaran', 'nama_tahap'], 'master_tahapan_tahun_nama_unique');
        });
    }

    public function down(): void
    {
        Schema::table('master_tahapan_posting', function (Blueprint $table) {
            $table->dropUnique('master_tahapan_tahun_nama_unique');
            $table->unique('nama_tahap');
            $table->dropColumn('tahun_anggaran');
        });
    }
};
