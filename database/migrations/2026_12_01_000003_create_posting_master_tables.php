<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('posting_unit')) {
            Schema::create('posting_unit', function (Blueprint $table) {
                $table->id();
                $table->foreignId('posting_id')->constrained('posting_sessions')->cascadeOnDelete();
                $table->unsignedBigInteger('id_skpd')->index();
                $table->unsignedBigInteger('id_unit')->nullable();
                $table->string('kode_skpd', 100)->nullable()->index();
                $table->string('nama_skpd', 255);
                $table->string('nama_kepala', 255)->nullable();
                $table->string('nip_kepala', 100)->nullable();
                $table->string('pangkat_kepala', 255)->nullable();
                $table->string('status_kepala', 100)->nullable();
                $table->tinyInteger('is_skpd')->default(1);
                $table->tinyInteger('is_pendapatan')->default(0);
                $table->tinyInteger('is_pembiayaan')->default(0);
                $table->unsignedBigInteger('id_kecamatan')->nullable();
                $table->string('nama_kecamatan', 255)->nullable();
                $table->string('nama_induk', 255)->nullable();
                $table->tinyInteger('kepala_saja')->default(0);
                $table->integer('tahun_anggaran')->index();
                $table->tinyInteger('active')->default(1);
                $table->timestamps();

                $table->index(['posting_id', 'id_skpd']);
                $table->index(['posting_id', 'kode_skpd']);
            });
        }

        if (!Schema::hasTable('posting_akun')) {
            Schema::create('posting_akun', function (Blueprint $table) {
                $table->id();
                $table->foreignId('posting_id')->constrained('posting_sessions')->cascadeOnDelete();
                $table->unsignedBigInteger('id_akun')->index();
                $table->string('kode_akun', 100)->index();
                $table->text('nama_akun');
                $table->string('ket_akun', 100)->nullable();
                $table->unsignedTinyInteger('level')->default(1);
                $table->unsignedTinyInteger('belanja')->default(0);
                $table->unsignedTinyInteger('pendapatan')->default(0);
                $table->unsignedTinyInteger('pembiayaan')->default(0);
                $table->unsignedTinyInteger('is_bl')->default(0);
                $table->unsignedTinyInteger('is_pendapatan')->default(0);
                $table->unsignedTinyInteger('is_pembiayaan')->default(0);
                $table->unsignedTinyInteger('is_barjas')->default(0);
                $table->unsignedTinyInteger('is_bagi_hasil')->default(0);
                $table->unsignedTinyInteger('is_bankeu_khusus')->default(0);
                $table->unsignedTinyInteger('is_bankeu_umum')->default(0);
                $table->unsignedTinyInteger('is_bos')->default(0);
                $table->unsignedTinyInteger('is_btt')->default(0);
                $table->unsignedTinyInteger('is_bunga')->default(0);
                $table->unsignedTinyInteger('is_gaji_asn')->default(0);
                $table->unsignedTinyInteger('is_hibah_brg')->default(0);
                $table->unsignedTinyInteger('is_hibah_uang')->default(0);
                $table->unsignedTinyInteger('is_locked')->default(0);
                $table->unsignedTinyInteger('is_modal_tanah')->default(0);
                $table->unsignedTinyInteger('is_sosial_brg')->default(0);
                $table->unsignedTinyInteger('is_sosial_uang')->default(0);
                $table->unsignedTinyInteger('is_subsidi')->default(0);
                $table->string('kode_akun_lama', 100)->nullable();
                $table->string('kode_akun_revisi', 100)->nullable();
                $table->integer('kunci_tahun')->default(0);
                $table->integer('mulai_tahun')->nullable();
                $table->unsignedTinyInteger('set_input')->default(0);
                $table->unsignedTinyInteger('set_kab_kota')->default(0);
                $table->unsignedTinyInteger('set_lokus')->default(0);
                $table->unsignedTinyInteger('set_prov')->default(0);
                $table->string('status', 50)->nullable();
                $table->integer('tahun_anggaran')->index();
                $table->unsignedTinyInteger('active')->default(1);
                $table->timestamps();

                $table->index(['posting_id', 'kode_akun']);
            });
        }

        if (!Schema::hasTable('posting_sumber_dana')) {
            Schema::create('posting_sumber_dana', function (Blueprint $table) {
                $table->id();
                $table->foreignId('posting_id')->constrained('posting_sessions')->cascadeOnDelete();
                $table->unsignedBigInteger('id_dana')->index();
                $table->string('id_unik', 100)->nullable();
                $table->unsignedBigInteger('id_daerah')->nullable();
                $table->string('kode_dana', 100)->index();
                $table->text('nama_dana');
                $table->text('sumber_dana')->nullable();
                $table->unsignedTinyInteger('is_locked')->default(0);
                $table->unsignedTinyInteger('set_input')->default(0);
                $table->integer('tahun_anggaran')->index();
                $table->unsignedTinyInteger('active')->default(1);
                $table->timestamps();

                $table->index(['posting_id', 'id_dana']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('posting_sumber_dana');
        Schema::dropIfExists('posting_akun');
        Schema::dropIfExists('posting_unit');
    }
};
