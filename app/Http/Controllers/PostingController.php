<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use App\Models\PostingSession;
use App\Models\PostingTahapan;
use App\Models\DataUnit;
use App\Services\SystemLogService;

class PostingController extends Controller
{
    /**
     * Dapatkan daftar sesi posting & status ringkasan data aktif saat ini
     */
    public function index(Request $request)
    {
        $tahun = $request->query('tahun', 2027);

        // Ambil riwayat posting sesuai urutan kustom (lalu id)
        $sessions = PostingSession::where('tahun_anggaran', $tahun)
            ->orderBy('urutan', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        // Pastikan total_belanja & surplus_defisit tiap sesi memakai akumulasi real posting_rka
        if ($sessions->isNotEmpty()) {
            $postingRkaSums = DB::table('posting_rka')
                ->whereIn('posting_id', $sessions->pluck('id'))
                ->select('posting_id', DB::raw('COALESCE(SUM(total_harga), 0) as total_rka'))
                ->groupBy('posting_id')
                ->pluck('total_rka', 'posting_id');

            foreach ($sessions as $s) {
                if (isset($postingRkaSums[$s->id])) {
                    $realBelanja = (float) $postingRkaSums[$s->id];
                    $s->total_belanja = $realBelanja;
                    $s->surplus_defisit = (float) $s->total_pendapatan - $realBelanja;
                }
            }
        }

        $tahapanList = PostingTahapan::where('tahun_anggaran', $tahun)
            ->orderBy('urutan', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        // Hitung statistik data aktif saat ini untuk komparasi (real sum RKA)
        $activeBelanja = (float) DB::table('data_rka')
            ->where('tahun_anggaran', $tahun)
            ->sum('total_harga');

        $activePendapatan = (float) DB::table('data_pendapatan')
            ->where('tahun_anggaran', $tahun)
            ->sum('total');

        $activePenerimaan = (float) DB::table('data_pembiayaan')
            ->where('tahun_anggaran', $tahun)
            ->where('tipe', 'penerimaan')
            ->sum('total');

        $activePengeluaran = (float) DB::table('data_pembiayaan')
            ->where('tahun_anggaran', $tahun)
            ->where('tipe', 'pengeluaran')
            ->sum('total');

        $activeSkpdCount = DB::table('data_sub_keg_bl')
            ->where('tahun_anggaran', $tahun)
            ->distinct('id_skpd')
            ->count('id_skpd');

        $activeSubKegCount = DB::table('data_sub_keg_bl')
            ->where('tahun_anggaran', $tahun)
            ->count();

        $activeRkaCount = DB::table('data_rka')
            ->where('tahun_anggaran', $tahun)
            ->count();

        $activePendapatanCount = DB::table('data_pendapatan')
            ->where('tahun_anggaran', $tahun)
            ->count();

        $activePembiayaanCount = DB::table('data_pembiayaan')
            ->where('tahun_anggaran', $tahun)
            ->count();

        $activeStats = [
            'total_belanja' => $activeBelanja,
            'total_pendapatan' => $activePendapatan,
            'total_pembiayaan_penerimaan' => $activePenerimaan,
            'total_pembiayaan_pengeluaran' => $activePengeluaran,
            'total_pembiayaan_netto' => $activePenerimaan - $activePengeluaran,
            'surplus_defisit' => $activePendapatan - $activeBelanja,
            'jumlah_skpd' => $activeSkpdCount,
            'jumlah_sub_kegiatan' => $activeSubKegCount,
            'jumlah_rekening_rka' => $activeRkaCount,
            'jumlah_rekening_pendapatan' => $activePendapatanCount,
            'jumlah_rekening_pembiayaan' => $activePembiayaanCount,
        ];

        return response()->json([
            'status' => 'success',
            'data' => [
                'sessions' => $sessions,
                'active_stats' => $activeStats,
                'tahapan' => $tahapanList,
            ]
        ]);
    }

    /**
     * Buat Sesi Posting Baru dari Data Aktif
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'nama_posting' => 'nullable|string|max:255',
            'tahap' => 'required|string|max:100',
            'tahun_anggaran' => 'nullable|integer',
            'keterangan' => 'nullable|string',
        ]);

        $tahun = $validated['tahun_anggaran'] ?? 2027;
        $user = $request->user();
        $postedBy = $user ? $user->name : 'Administrator';
        $namaPosting = !empty($validated['nama_posting']) ? $validated['nama_posting'] : $validated['tahap'];

        // Hitung total dari data aktif (belanja dari real sum data_rka)
        $totalBelanja = (float) DB::table('data_rka')->where('tahun_anggaran', $tahun)->sum('total_harga');
        $totalPendapatan = (float) DB::table('data_pendapatan')->where('tahun_anggaran', $tahun)->sum('total');

        $totalPenerimaan = (float) DB::table('data_pembiayaan')->where('tahun_anggaran', $tahun)->where('tipe', 'penerimaan')->sum('total');
        $totalPengeluaran = (float) DB::table('data_pembiayaan')->where('tahun_anggaran', $tahun)->where('tipe', 'pengeluaran')->sum('total');
        $pembiayaanNetto = $totalPenerimaan - $totalPengeluaran;
        $surplusDefisit = $totalPendapatan - $totalBelanja;

        $skpdCount = DB::table('data_sub_keg_bl')->where('tahun_anggaran', $tahun)->distinct('id_skpd')->count('id_skpd');
        $subKegCount = DB::table('data_sub_keg_bl')->where('tahun_anggaran', $tahun)->count();
        $rkaCount = DB::table('data_rka')->where('tahun_anggaran', $tahun)->count();
        $pendapatanCount = DB::table('data_pendapatan')->where('tahun_anggaran', $tahun)->count();
        $pembiayaanCount = DB::table('data_pembiayaan')->where('tahun_anggaran', $tahun)->count();

        DB::beginTransaction();
        try {
            // 1. Simpan header sesi posting
            $maxUrutan = (int) PostingSession::where('tahun_anggaran', $tahun)->max('urutan');
            $session = PostingSession::create([
                'nama_posting' => $namaPosting,
                'tahap' => $validated['tahap'],
                'urutan' => $maxUrutan + 1,
                'tahun_anggaran' => $tahun,
                'keterangan' => $validated['keterangan'] ?? null,
                'total_belanja' => $totalBelanja,
                'total_pendapatan' => $totalPendapatan,
                'total_pembiayaan_penerimaan' => $totalPenerimaan,
                'total_pembiayaan_pengeluaran' => $totalPengeluaran,
                'total_pembiayaan_netto' => $pembiayaanNetto,
                'surplus_defisit' => $surplusDefisit,
                'jumlah_skpd' => $skpdCount,
                'jumlah_sub_kegiatan' => $subKegCount,
                'jumlah_rekening_rka' => $rkaCount,
                'jumlah_rekening_pendapatan' => $pendapatanCount,
                'jumlah_rekening_pembiayaan' => $pembiayaanCount,
                'posted_by' => $postedBy,
                'last_synced_at' => now(),
            ]);

            $postingId = $session->id;

            // 2. Salin Sub Kegiatan Belanja
            DB::insert("
                INSERT INTO posting_sub_keg_bl (
                    posting_id, id_sub_bl, id_unik_sub_bl, id_unit, id_skpd, id_sub_skpd, 
                    id_bidang_urusan, id_program, id_giat, id_bl, id_sub_giat,
                    kode_skpd, nama_skpd, kode_sub_skpd, nama_sub_skpd, 
                    kode_bidang_urusan, nama_bidang_urusan, kode_program, nama_program, 
                    kode_giat, nama_giat, kode_sub_giat, nama_sub_giat, kode_bl, kode_sbl,
                    pagu, pagu_indikatif, pagu_n_depan, pagu_n2_depan, 
                    id_dana, nama_dana, id_lokasi, nama_lokasi, waktu_awal, waktu_akhir,
                    indikator, satuan, target_1, sasaran, tahun_anggaran, created_at, updated_at
                )
                SELECT 
                    ?, id_sub_bl, id_unik_sub_bl, id_unit, id_skpd, id_sub_skpd, 
                    id_bidang_urusan, id_program, id_giat, id_bl, id_sub_giat,
                    kode_skpd, nama_skpd, kode_sub_skpd, nama_sub_skpd, 
                    kode_bidang_urusan, nama_bidang_urusan, kode_program, nama_program, 
                    kode_giat, nama_giat, kode_sub_giat, nama_sub_giat, kode_bl, kode_sbl,
                    pagu, pagu_indikatif, pagu_n_depan, pagu_n2_depan, 
                    id_dana, nama_dana, id_lokasi, nama_lokasi, waktu_awal, waktu_akhir,
                    indikator, satuan, target_1, sasaran, tahun_anggaran, NOW(), NOW()
                FROM data_sub_keg_bl 
                WHERE tahun_anggaran = ?
            ", [$postingId, $tahun]);

            // 3. Salin RKA Rincian Belanja
            DB::insert("
                INSERT INTO posting_rka (
                    posting_id, id_rinci_sub_bl, id_unik, id_sub_bl, id_bl, id_unit, id_skpd, id_sub_skpd,
                    kode_bl, kode_sbl, kode_akun, nama_akun, kode_standar_harga, nama_standar_harga,
                    nama_komponen, spek_komponen, penerima, alamat, koefisien, volume, satuan, harga_satuan, total_harga,
                    rincian, pajak, id_dana, nama_dana, is_paket, subs_bl_teks, ket_bl_teks, jenis_bl,
                    tahun_anggaran, created_at, updated_at
                )
                SELECT 
                    ?, id_rinci_sub_bl, id_unik, id_sub_bl, id_bl, id_unit, id_skpd, id_sub_skpd,
                    kode_bl, kode_sbl, kode_akun, nama_akun, kode_standar_harga, nama_standar_harga,
                    nama_komponen, spek_komponen, penerima, alamat, koefisien, volume, satuan, harga_satuan, total_harga,
                    rincian, pajak, id_dana, nama_dana, is_paket, subs_bl_teks, ket_bl_teks, jenis_bl,
                    tahun_anggaran, NOW(), NOW()
                FROM data_rka 
                WHERE tahun_anggaran = ?
            ", [$postingId, $tahun]);

            // 4. Salin Capaian Program
            DB::insert("
                INSERT INTO posting_capaian_prog (
                    posting_id, id_capaian_bl, id_bl, id_sub_bl, id_skpd, id_sub_skpd,
                    id_program, id_giat, kode_sbl, capaianteks, targetcapaian, targetcapaianteks,
                    satuancapaian, tahun_anggaran, created_at, updated_at
                )
                SELECT 
                    ?, id_capaian_bl, id_bl, id_sub_bl, id_skpd, id_sub_skpd,
                    id_program, id_giat, kode_sbl, capaianteks, targetcapaian, targetcapaianteks,
                    satuancapaian, tahun_anggaran, NOW(), NOW()
                FROM data_capaian_prog_sub_keg 
                WHERE tahun_anggaran = ?
            ", [$postingId, $tahun]);

            // 5. Salin Indikator Sub Kegiatan
            DB::insert("
                INSERT INTO posting_indikator (
                    posting_id, idoutputbl, id_sub_bl, id_giat, id_program, id_skpd, id_sub_skpd,
                    kode_sbl, outputteks, targetoutput, targetoutputteks, satuanoutput,
                    tolok_ukur_sub, target_sub, satuan_sub, tipe, tahun_anggaran, created_at, updated_at
                )
                SELECT 
                    ?, idoutputbl, id_sub_bl, id_giat, id_program, id_skpd, id_sub_skpd,
                    kode_sbl, outputteks, targetoutput, targetoutputteks, satuanoutput,
                    tolok_ukur_sub, target_sub, satuan_sub, tipe, tahun_anggaran, NOW(), NOW()
                FROM data_sub_keg_indikator 
                WHERE tahun_anggaran = ?
            ", [$postingId, $tahun]);

            // 6. Salin Pendapatan
            DB::insert("
                INSERT INTO posting_pendapatan (
                    posting_id, id_pendapatan, id_skpd, kode_skpd, nama_skpd,
                    id_akun, kode_akun, nama_akun, uraian, keterangan, total, nilaimurni,
                    volume, satuan, koefisien, is_locked, tahun_anggaran, created_at, updated_at
                )
                SELECT 
                    ?, id_pendapatan, id_skpd, kode_skpd, nama_skpd,
                    id_akun, kode_akun, nama_akun, uraian, keterangan, total, nilaimurni,
                    volume, satuan, koefisien, is_locked, tahun_anggaran, NOW(), NOW()
                FROM data_pendapatan 
                WHERE tahun_anggaran = ?
            ", [$postingId, $tahun]);

            // 7. Salin Pembiayaan
            DB::insert("
                INSERT INTO posting_pembiayaan (
                    posting_id, id_pembiayaan, tipe, id_skpd, kode_skpd, nama_skpd,
                    id_akun, kode_akun, nama_akun, uraian, keterangan, total,
                    tahun_anggaran, created_at, updated_at
                )
                SELECT 
                    ?, id_pembiayaan, tipe, id_skpd, kode_skpd, nama_skpd,
                    id_akun, kode_akun, nama_akun, uraian, keterangan, total,
                    ?, NOW(), NOW()
                FROM data_pembiayaan 
                WHERE tahun_anggaran = ?
            ", [$postingId, $tahun, $tahun]);

            $this->copyMasterTablesToPosting($postingId, $tahun);

            DB::commit();

            SystemLogService::logActivity([
                'category' => 'posting',
                'title' => 'Posting Data: ' . $session->nama_posting,
                'description' => "Tahap {$session->tahap} (TA {$tahun}) berhasil diposting.",
                'status' => 'success',
                'tahun_anggaran' => $tahun,
                'actor' => $session->posted_by ?: (auth()->user()?->name ?? 'Admin'),
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Data aktif berhasil diposting sebagai arsip baru!',
                'data' => $session
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal memposting data: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Menindih Data Posting yang Ada dengan Data Aktif Saat Ini
     */
    public function overwrite($id, Request $request)
    {
        $session = PostingSession::findOrFail($id);
        $tahun = $session->tahun_anggaran;
        $user = $request->user();

        // Hitung total dari data aktif terbaru (belanja dari real sum data_rka)
        $totalBelanja = (float) DB::table('data_rka')->where('tahun_anggaran', $tahun)->sum('total_harga');
        $totalPendapatan = (float) DB::table('data_pendapatan')->where('tahun_anggaran', $tahun)->sum('total');

        $totalPenerimaan = (float) DB::table('data_pembiayaan')->where('tahun_anggaran', $tahun)->where('tipe', 'penerimaan')->sum('total');
        $totalPengeluaran = (float) DB::table('data_pembiayaan')->where('tahun_anggaran', $tahun)->where('tipe', 'pengeluaran')->sum('total');
        $pembiayaanNetto = $totalPenerimaan - $totalPengeluaran;
        $surplusDefisit = $totalPendapatan - $totalBelanja;

        $skpdCount = DB::table('data_sub_keg_bl')->where('tahun_anggaran', $tahun)->distinct('id_skpd')->count('id_skpd');
        $subKegCount = DB::table('data_sub_keg_bl')->where('tahun_anggaran', $tahun)->count();
        $rkaCount = DB::table('data_rka')->where('tahun_anggaran', $tahun)->count();
        $pendapatanCount = DB::table('data_pendapatan')->where('tahun_anggaran', $tahun)->count();
        $pembiayaanCount = DB::table('data_pembiayaan')->where('tahun_anggaran', $tahun)->count();

        DB::beginTransaction();
        try {
            // Hapus isi data posting lama untuk posting_id ini
            DB::table('posting_sub_keg_bl')->where('posting_id', $id)->delete();
            DB::table('posting_rka')->where('posting_id', $id)->delete();
            DB::table('posting_capaian_prog')->where('posting_id', $id)->delete();
            DB::table('posting_indikator')->where('posting_id', $id)->delete();
            DB::table('posting_pendapatan')->where('posting_id', $id)->delete();
            DB::table('posting_pembiayaan')->where('posting_id', $id)->delete();
            if (Schema::hasTable('posting_unit')) {
                DB::table('posting_unit')->where('posting_id', $id)->delete();
            }
            if (Schema::hasTable('posting_akun')) {
                DB::table('posting_akun')->where('posting_id', $id)->delete();
            }
            if (Schema::hasTable('posting_sumber_dana')) {
                DB::table('posting_sumber_dana')->where('posting_id', $id)->delete();
            }

            // Salin data aktif terbaru ke tabel posting
            DB::insert("
                INSERT INTO posting_sub_keg_bl (
                    posting_id, id_sub_bl, id_unik_sub_bl, id_unit, id_skpd, id_sub_skpd, 
                    id_bidang_urusan, id_program, id_giat, id_bl, id_sub_giat,
                    kode_skpd, nama_skpd, kode_sub_skpd, nama_sub_skpd, 
                    kode_bidang_urusan, nama_bidang_urusan, kode_program, nama_program, 
                    kode_giat, nama_giat, kode_sub_giat, nama_sub_giat, kode_bl, kode_sbl,
                    pagu, pagu_indikatif, pagu_n_depan, pagu_n2_depan, 
                    id_dana, nama_dana, id_lokasi, nama_lokasi, waktu_awal, waktu_akhir,
                    indikator, satuan, target_1, sasaran, tahun_anggaran, created_at, updated_at
                )
                SELECT 
                    ?, id_sub_bl, id_unik_sub_bl, id_unit, id_skpd, id_sub_skpd, 
                    id_bidang_urusan, id_program, id_giat, id_bl, id_sub_giat,
                    kode_skpd, nama_skpd, kode_sub_skpd, nama_sub_skpd, 
                    kode_bidang_urusan, nama_bidang_urusan, kode_program, nama_program, 
                    kode_giat, nama_giat, kode_sub_giat, nama_sub_giat, kode_bl, kode_sbl,
                    pagu, pagu_indikatif, pagu_n_depan, pagu_n2_depan, 
                    id_dana, nama_dana, id_lokasi, nama_lokasi, waktu_awal, waktu_akhir,
                    indikator, satuan, target_1, sasaran, tahun_anggaran, NOW(), NOW()
                FROM data_sub_keg_bl 
                WHERE tahun_anggaran = ?
            ", [$id, $tahun]);

            DB::insert("
                INSERT INTO posting_rka (
                    posting_id, id_rinci_sub_bl, id_unik, id_sub_bl, id_bl, id_unit, id_skpd, id_sub_skpd,
                    kode_bl, kode_sbl, kode_akun, nama_akun, kode_standar_harga, nama_standar_harga,
                    nama_komponen, spek_komponen, penerima, alamat, koefisien, volume, satuan, harga_satuan, total_harga,
                    rincian, pajak, id_dana, nama_dana, is_paket, subs_bl_teks, ket_bl_teks, jenis_bl,
                    tahun_anggaran, created_at, updated_at
                )
                SELECT 
                    ?, id_rinci_sub_bl, id_unik, id_sub_bl, id_bl, id_unit, id_skpd, id_sub_skpd,
                    kode_bl, kode_sbl, kode_akun, nama_akun, kode_standar_harga, nama_standar_harga,
                    nama_komponen, spek_komponen, penerima, alamat, koefisien, volume, satuan, harga_satuan, total_harga,
                    rincian, pajak, id_dana, nama_dana, is_paket, subs_bl_teks, ket_bl_teks, jenis_bl,
                    tahun_anggaran, NOW(), NOW()
                FROM data_rka 
                WHERE tahun_anggaran = ?
            ", [$id, $tahun]);

            DB::insert("
                INSERT INTO posting_capaian_prog (
                    posting_id, id_capaian_bl, id_bl, id_sub_bl, id_skpd, id_sub_skpd,
                    id_program, id_giat, kode_sbl, capaianteks, targetcapaian, targetcapaianteks,
                    satuancapaian, tahun_anggaran, created_at, updated_at
                )
                SELECT 
                    ?, id_capaian_bl, id_bl, id_sub_bl, id_skpd, id_sub_skpd,
                    id_program, id_giat, kode_sbl, capaianteks, targetcapaian, targetcapaianteks,
                    satuancapaian, tahun_anggaran, NOW(), NOW()
                FROM data_capaian_prog_sub_keg 
                WHERE tahun_anggaran = ?
            ", [$id, $tahun]);

            DB::insert("
                INSERT INTO posting_indikator (
                    posting_id, idoutputbl, id_sub_bl, id_giat, id_program, id_skpd, id_sub_skpd,
                    kode_sbl, outputteks, targetoutput, targetoutputteks, satuanoutput,
                    tolok_ukur_sub, target_sub, satuan_sub, tipe, tahun_anggaran, created_at, updated_at
                )
                SELECT 
                    ?, idoutputbl, id_sub_bl, id_giat, id_program, id_skpd, id_sub_skpd,
                    kode_sbl, outputteks, targetoutput, targetoutputteks, satuanoutput,
                    tolok_ukur_sub, target_sub, satuan_sub, tipe, tahun_anggaran, NOW(), NOW()
                FROM data_sub_keg_indikator 
                WHERE tahun_anggaran = ?
            ", [$id, $tahun]);

            DB::insert("
                INSERT INTO posting_pendapatan (
                    posting_id, id_pendapatan, id_skpd, kode_skpd, nama_skpd,
                    id_akun, kode_akun, nama_akun, uraian, keterangan, total, nilaimurni,
                    volume, satuan, koefisien, is_locked, tahun_anggaran, created_at, updated_at
                )
                SELECT 
                    ?, id_pendapatan, id_skpd, kode_skpd, nama_skpd,
                    id_akun, kode_akun, nama_akun, uraian, keterangan, total, nilaimurni,
                    volume, satuan, koefisien, is_locked, tahun_anggaran, NOW(), NOW()
                FROM data_pendapatan 
                WHERE tahun_anggaran = ?
            ", [$id, $tahun]);

            DB::insert("
                INSERT INTO posting_pembiayaan (
                    posting_id, id_pembiayaan, tipe, id_skpd, kode_skpd, nama_skpd,
                    id_akun, kode_akun, nama_akun, uraian, keterangan, total,
                    tahun_anggaran, created_at, updated_at
                )
                SELECT 
                    ?, id_pembiayaan, tipe, id_skpd, kode_skpd, nama_skpd,
                    id_akun, kode_akun, nama_akun, uraian, keterangan, total,
                    ?, NOW(), NOW()
                FROM data_pembiayaan 
                WHERE tahun_anggaran = ?
            ", [$id, $tahun, $tahun]);

            $this->copyMasterTablesToPosting($id, $tahun);

            // Update metadata sesi posting
            $session->update([
                'total_belanja' => $totalBelanja,
                'total_pendapatan' => $totalPendapatan,
                'total_pembiayaan_penerimaan' => $totalPenerimaan,
                'total_pembiayaan_pengeluaran' => $totalPengeluaran,
                'total_pembiayaan_netto' => $pembiayaanNetto,
                'surplus_defisit' => $surplusDefisit,
                'jumlah_skpd' => $skpdCount,
                'jumlah_sub_kegiatan' => $subKegCount,
                'jumlah_rekening_rka' => $rkaCount,
                'jumlah_rekening_pendapatan' => $pendapatanCount,
                'jumlah_rekening_pembiayaan' => $pembiayaanCount,
                'last_synced_at' => now(),
            ]);

            DB::commit();

            SystemLogService::logActivity([
                'category' => 'posting',
                'title' => 'Perbarui Posting: ' . $session->nama_posting,
                'description' => "Arsip {$session->tahap} (TA {$tahun}) ditindih dengan data aktif terbaru.",
                'status' => 'info',
                'tahun_anggaran' => $tahun,
                'actor' => $session->posted_by ?: (auth()->user()?->name ?? 'Admin'),
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Data posting "' . $session->nama_posting . '" berhasil ditindih dengan data aktif terbaru!',
                'data' => $session
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal menindih data posting: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Unposting Data: Kembalikan / Gantikan Data Aktif dengan Data dari Posting ini
     */
    public function unposting($id, Request $request)
    {
        $session = PostingSession::findOrFail($id);
        $tahun = $session->tahun_anggaran;

        DB::beginTransaction();
        try {
            // 1. Kosongkan data aktif untuk tahun anggaran terkait
            DB::table('data_sub_keg_bl')->where('tahun_anggaran', $tahun)->delete();
            DB::table('data_rka')->where('tahun_anggaran', $tahun)->delete();
            DB::table('data_capaian_prog_sub_keg')->where('tahun_anggaran', $tahun)->delete();
            DB::table('data_sub_keg_indikator')->where('tahun_anggaran', $tahun)->delete();
            DB::table('data_pendapatan')->where('tahun_anggaran', $tahun)->delete();
            DB::table('data_pendapatan_skpd')->where('tahun_anggaran', $tahun)->delete();
            DB::table('data_pembiayaan')->where('tahun_anggaran', $tahun)->delete();
            DB::table('data_pembiayaan_skpd')->where('tahun_anggaran', $tahun)->delete();

            // 2. Salin Sub Kegiatan Belanja dari Snapshot Posting
            DB::insert("
                INSERT INTO data_sub_keg_bl (
                    id_sub_bl, id_unik_sub_bl, id_unit, id_skpd, id_sub_skpd, 
                    id_bidang_urusan, id_program, id_giat, id_bl, id_sub_giat,
                    kode_skpd, nama_skpd, kode_sub_skpd, nama_sub_skpd, 
                    kode_bidang_urusan, nama_bidang_urusan, kode_program, nama_program, 
                    kode_giat, nama_giat, kode_sub_giat, nama_sub_giat, kode_bl, kode_sbl,
                    pagu, pagu_indikatif, pagu_n_depan, pagu_n2_depan, 
                    id_dana, nama_dana, id_lokasi, nama_lokasi, waktu_awal, waktu_akhir,
                    indikator, satuan, target_1, sasaran, tahun_anggaran, active, created_at, updated_at
                )
                SELECT 
                    id_sub_bl, id_unik_sub_bl, id_unit, id_skpd, id_sub_skpd, 
                    id_bidang_urusan, id_program, id_giat, id_bl, id_sub_giat,
                    kode_skpd, nama_skpd, kode_sub_skpd, nama_sub_skpd, 
                    kode_bidang_urusan, nama_bidang_urusan, kode_program, nama_program, 
                    kode_giat, nama_giat, kode_sub_giat, nama_sub_giat, kode_bl, kode_sbl,
                    pagu, pagu_indikatif, pagu_n_depan, pagu_n2_depan, 
                    id_dana, nama_dana, id_lokasi, nama_lokasi, waktu_awal, waktu_akhir,
                    indikator, satuan, target_1, sasaran, tahun_anggaran, 1, NOW(), NOW()
                FROM posting_sub_keg_bl 
                WHERE posting_id = ?
            ", [$id]);

            // 3. Salin RKA dari Snapshot Posting
            DB::insert("
                INSERT INTO data_rka (
                    id_rinci_sub_bl, id_unik, id_sub_bl, id_bl, id_unit, id_skpd, id_sub_skpd,
                    kode_bl, kode_sbl, kode_akun, nama_akun, kode_standar_harga, nama_standar_harga,
                    nama_komponen, spek_komponen, penerima, alamat, koefisien, volume, satuan, harga_satuan, total_harga,
                    rincian, pajak, id_dana, nama_dana, is_paket, subs_bl_teks, ket_bl_teks, jenis_bl,
                    tahun_anggaran, active, created_at, updated_at
                )
                SELECT 
                    id_rinci_sub_bl, id_unik, id_sub_bl, id_bl, id_unit, id_skpd, id_sub_skpd,
                    kode_bl, kode_sbl, kode_akun, nama_akun, kode_standar_harga, nama_standar_harga,
                    nama_komponen, spek_komponen, penerima, alamat, koefisien, volume, satuan, harga_satuan, total_harga,
                    rincian, pajak, id_dana, nama_dana, is_paket, subs_bl_teks, ket_bl_teks, jenis_bl,
                    tahun_anggaran, 1, NOW(), NOW()
                FROM posting_rka 
                WHERE posting_id = ?
            ", [$id]);

            // 4. Salin Capaian Program
            DB::insert("
                INSERT INTO data_capaian_prog_sub_keg (
                    id_capaian_bl, id_bl, id_sub_bl, id_skpd, id_sub_skpd,
                    id_program, id_giat, kode_sbl, capaianteks, targetcapaian, targetcapaianteks,
                    satuancapaian, tahun_anggaran, active, created_at, updated_at
                )
                SELECT 
                    id_capaian_bl, id_bl, id_sub_bl, id_skpd, id_sub_skpd,
                    id_program, id_giat, kode_sbl, capaianteks, targetcapaian, targetcapaianteks,
                    satuancapaian, tahun_anggaran, 1, NOW(), NOW()
                FROM posting_capaian_prog 
                WHERE posting_id = ?
            ", [$id]);

            // 5. Salin Indikator
            DB::insert("
                INSERT INTO data_sub_keg_indikator (
                    idoutputbl, id_sub_bl, id_giat, id_program, id_skpd, id_sub_skpd,
                    kode_sbl, outputteks, targetoutput, targetoutputteks, satuanoutput,
                    tolok_ukur_sub, target_sub, satuan_sub, tipe, tahun_anggaran, active, created_at, updated_at
                )
                SELECT 
                    idoutputbl, id_sub_bl, id_giat, id_program, id_skpd, id_sub_skpd,
                    kode_sbl, outputteks, targetoutput, targetoutputteks, satuanoutput,
                    tolok_ukur_sub, target_sub, satuan_sub, tipe, tahun_anggaran, 1, NOW(), NOW()
                FROM posting_indikator 
                WHERE posting_id = ?
            ", [$id]);

            // 6. Salin Pendapatan
            DB::insert("
                INSERT INTO data_pendapatan (
                    id_pendapatan, id_skpd, kode_skpd, nama_skpd,
                    id_akun, kode_akun, nama_akun, uraian, keterangan, total, nilaimurni,
                    volume, satuan, koefisien, is_locked, tahun_anggaran, active, created_at, updated_at
                )
                SELECT 
                    id_pendapatan, id_skpd, kode_skpd, nama_skpd,
                    id_akun, kode_akun, nama_akun, uraian, keterangan, total, nilaimurni,
                    volume, satuan, koefisien, is_locked, tahun_anggaran, 1, NOW(), NOW()
                FROM posting_pendapatan 
                WHERE posting_id = ?
            ", [$id]);

            // Re-generate rekapitulasi data_pendapatan_skpd
            DB::insert("
                INSERT INTO data_pendapatan_skpd (
                    id_skpd, kode_skpd, nama_skpd, jumlah_rekening, total, tahun_anggaran, active, created_at, updated_at
                )
                SELECT 
                    id_skpd, MAX(kode_skpd), MAX(nama_skpd), COUNT(*), SUM(total), tahun_anggaran, 1, NOW(), NOW()
                FROM data_pendapatan
                WHERE tahun_anggaran = ?
                GROUP BY id_skpd, tahun_anggaran
            ", [$tahun]);

            // 7. Salin Pembiayaan
            DB::insert("
                INSERT INTO data_pembiayaan (
                    id_pembiayaan, tipe, id_skpd, kode_skpd, nama_skpd,
                    id_akun, kode_akun, nama_akun, uraian, keterangan, total,
                    tahun_anggaran, active, created_at, updated_at
                )
                SELECT 
                    id_pembiayaan, tipe, id_skpd, kode_skpd, nama_skpd,
                    id_akun, kode_akun, nama_akun, uraian, keterangan, total,
                    tahun_anggaran, 1, NOW(), NOW()
                FROM posting_pembiayaan 
                WHERE posting_id = ?
            ", [$id]);

            // Re-generate rekapitulasi data_pembiayaan_skpd
            DB::insert("
                INSERT INTO data_pembiayaan_skpd (
                    tipe, id_skpd, kode_skpd, nama_skpd, jumlah_rekening, total, tahun_anggaran, active, created_at, updated_at
                )
                SELECT 
                    tipe, id_skpd, MAX(kode_skpd), MAX(nama_skpd), COUNT(*), SUM(total), tahun_anggaran, 1, NOW(), NOW()
                FROM data_pembiayaan
                WHERE tahun_anggaran = ?
                GROUP BY tipe, id_skpd, tahun_anggaran
            ", [$tahun]);

            DB::commit();

            SystemLogService::logActivity([
                'category' => 'posting',
                'title' => 'Unposting Data: ' . $session->nama_posting,
                'description' => "Data aktif TA {$tahun} digantikan dari arsip {$session->nama_posting}.",
                'status' => 'warning',
                'tahun_anggaran' => $tahun,
                'actor' => auth()->user()?->name ?? 'Admin',
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Unposting berhasil! Data aktif saat ini telah digantikan dengan data dari posting "' . $session->nama_posting . '".',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal melakukan unposting: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Lihat Rincian Data di Dalam Sesi Posting Tertentu
     */
    public function show($id)
    {
        $session = PostingSession::findOrFail($id);

        $postingRkaSum = DB::table('posting_rka')
            ->where('posting_id', $id)
            ->select('kode_sbl', DB::raw('COALESCE(SUM(total_harga), 0) as total_rka'))
            ->groupBy('kode_sbl');

        // Rekapitulasi per SKPD dalam postingan ini (real sum posting_rka)
        $skpdBelanja = DB::table('posting_sub_keg_bl as psk')
            ->leftJoinSub($postingRkaSum, 'rka_sum', fn ($join) => $join->on('psk.kode_sbl', '=', 'rka_sum.kode_sbl'))
            ->where('psk.posting_id', $id)
            ->select(
                'psk.id_skpd',
                'psk.kode_skpd',
                'psk.nama_skpd',
                DB::raw('COUNT(*) as total_sub_kegiatan'),
                DB::raw('COALESCE(SUM(COALESCE(rka_sum.total_rka, 0)), 0) as total_pagu')
            )
            ->groupBy('psk.id_skpd', 'psk.kode_skpd', 'psk.nama_skpd')
            ->orderBy('psk.kode_skpd')
            ->get();

        // Rekapitulasi Pendapatan per SKPD dalam postingan ini
        $skpdPendapatan = DB::table('posting_pendapatan')
            ->where('posting_id', $id)
            ->select(
                'id_skpd',
                'kode_skpd',
                'nama_skpd',
                DB::raw('COUNT(*) as total_rekening'),
                DB::raw('SUM(total) as total_pendapatan')
            )
            ->groupBy('id_skpd', 'kode_skpd', 'nama_skpd')
            ->orderBy('kode_skpd')
            ->get();

        // Rekapitulasi Pembiayaan dalam postingan ini
        $pembiayaanList = DB::table('posting_pembiayaan')
            ->where('posting_id', $id)
            ->select(
                'tipe',
                'kode_akun',
                'nama_akun',
                'uraian',
                'total'
            )
            ->orderBy('tipe')
            ->orderBy('kode_akun')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'session' => $session,
                'skpd_belanja' => $skpdBelanja,
                'skpd_pendapatan' => $skpdPendapatan,
                'pembiayaan' => $pembiayaanList,
            ]
        ]);
    }

    /**
     * Hapus Sesi Posting
     */
    public function destroy($id)
    {
        $session = PostingSession::findOrFail($id);
        $nama = $session->nama_posting;
        $session->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Sesi posting "' . $nama . '" beserta data arsipnya berhasil dihapus.'
        ]);
    }

    /**
     * Dapatkan daftar tahapan posting
     */
    public function getTahapan(Request $request)
    {
        $tahun = (int) $request->query('tahun', 2027);
        $tahapan = PostingTahapan::where('tahun_anggaran', $tahun)
            ->orderBy('urutan', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $tahapan
        ]);
    }

    /**
     * Tambah Tahapan Baru
     */
    public function storeTahapan(Request $request)
    {
        $tahun = (int) $request->input('tahun_anggaran', 2027);

        $validated = $request->validate([
            'tahun_anggaran' => 'nullable|integer',
            'nama_tahap' => [
                'required',
                'string',
                'max:150',
                Rule::unique('master_tahapan_posting', 'nama_tahap')
                    ->where(fn ($query) => $query->where('tahun_anggaran', $tahun)),
            ],
            'keterangan' => 'nullable|string',
            'urutan' => 'nullable|integer',
        ]);

        $maxUrutan = PostingTahapan::where('tahun_anggaran', $tahun)->max('urutan') ?? 0;

        $tahapan = PostingTahapan::create([
            'tahun_anggaran' => $tahun,
            'nama_tahap' => trim($validated['nama_tahap']),
            'keterangan' => $validated['keterangan'] ?? null,
            'urutan' => $validated['urutan'] ?? ($maxUrutan + 1),
            'is_default' => false,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Tahapan baru "' . $tahapan->nama_tahap . '" (TA ' . $tahun . ') berhasil ditambahkan.',
            'data' => $tahapan
        ]);
    }

    /**
     * Hapus Tahapan
     */
    public function deleteTahapan($id)
    {
        $tahapan = PostingTahapan::findOrFail($id);
        $nama = $tahapan->nama_tahap;
        $tahapan->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Tahapan "' . $nama . '" berhasil dihapus.'
        ]);
    }

    /**
     * Posting Explorer: Ambil Daftar SKPD Belanja dalam Sesi Posting (Paginated + Search)
     */
    public function getPostingSkpdList($postingId, Request $request)
    {
        $session = PostingSession::findOrFail($postingId);

        $query = DB::table('posting_sub_keg_bl')
            ->where('posting_id', $postingId);

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('kode_skpd', 'like', "%{$search}%")
                  ->orWhere('nama_skpd', 'like', "%{$search}%");
            });
        }

        $postingRkaSum = DB::table('posting_rka')
            ->where('posting_id', $postingId)
            ->select('kode_sbl', DB::raw('COALESCE(SUM(total_harga), 0) as total_rka'))
            ->groupBy('kode_sbl');

        $baseQuery = DB::table('posting_sub_keg_bl as psk')
            ->leftJoinSub($postingRkaSum, 'rka_sum', fn ($join) => $join->on('psk.kode_sbl', '=', 'rka_sum.kode_sbl'))
            ->where('psk.posting_id', $postingId);

        if ($search !== '') {
            $baseQuery->where(function ($q) use ($search) {
                $q->where('psk.kode_skpd', 'like', "%{$search}%")
                  ->orWhere('psk.nama_skpd', 'like', "%{$search}%");
            });
        }

        $base = $baseQuery->select(
            'psk.id_skpd',
            'psk.kode_skpd',
            'psk.nama_skpd',
            DB::raw('COUNT(*) as total_sub_kegiatan'),
            DB::raw('COALESCE(SUM(COALESCE(rka_sum.total_rka, 0)), 0) as total_pagu')
        )->groupBy('psk.id_skpd', 'psk.kode_skpd', 'psk.nama_skpd')
         ->orderBy('psk.kode_skpd');

        $totalSkpd = DB::table('posting_sub_keg_bl')
            ->where('posting_id', $postingId)
            ->distinct('id_skpd')
            ->count('id_skpd');

        $totalPagu = (float) DB::table('posting_rka')
            ->where('posting_id', $postingId)
            ->sum('total_harga');

        // Struktur hirarki parent SKPD + sub-unit (Kantor Induk, RSUD, Puskesmas)
        $hierarchyRows = DB::table('posting_sub_keg_bl as psk')
            ->leftJoinSub($postingRkaSum, 'rka_sum', fn ($join) => $join->on('psk.kode_sbl', '=', 'rka_sum.kode_sbl'))
            ->where('psk.posting_id', $postingId)
            ->select(
                'psk.kode_skpd',
                'psk.nama_skpd',
                'psk.id_skpd',
                'psk.kode_sub_skpd',
                'psk.nama_sub_skpd',
                'psk.id_sub_skpd',
                DB::raw('COUNT(*) as count_sub'),
                DB::raw('COALESCE(SUM(COALESCE(rka_sum.total_rka, 0)), 0) as total_pagu')
            )
            ->groupBy('psk.kode_skpd', 'psk.nama_skpd', 'psk.id_skpd', 'psk.kode_sub_skpd', 'psk.nama_sub_skpd', 'psk.id_sub_skpd')
            ->orderBy('psk.kode_skpd')
            ->orderBy('psk.kode_sub_skpd')
            ->get();

        $hierarchyMap = [];
        foreach ($hierarchyRows as $r) {
            $parentCode = $r->kode_skpd ?: 'TANPA-KODE';
            if (!isset($hierarchyMap[$parentCode])) {
                $hierarchyMap[$parentCode] = [
                    'kode_skpd' => $r->kode_skpd,
                    'nama_skpd' => $r->nama_skpd,
                    'id_skpd' => $r->id_skpd,
                    'total_sub_keg' => 0,
                    'total_pagu' => 0,
                    'sub_units' => [],
                ];
            }

            $hierarchyMap[$parentCode]['total_sub_keg'] += (int) $r->count_sub;
            $hierarchyMap[$parentCode]['total_pagu'] += (float) $r->total_pagu;

            $lower = strtolower($r->nama_sub_skpd ?? '');
            $type = 'dinas';
            if (str_contains($lower, 'rsud') || str_contains($lower, 'rumah sakit')) {
                $type = 'rsud';
            } elseif (str_contains($lower, 'puskesmas') || str_contains($lower, 'uptd')) {
                $type = 'puskesmas';
            }

            $hierarchyMap[$parentCode]['sub_units'][] = [
                'kode_sub_skpd' => $r->kode_sub_skpd,
                'nama_sub_skpd' => $r->nama_sub_skpd,
                'id_sub_skpd' => $r->id_sub_skpd,
                'count_sub' => (int) $r->count_sub,
                'total_pagu' => (float) $r->total_pagu,
                'unit_type' => $type,
            ];
        }

        $hierarchy = array_values(array_map(function ($skpd) {
            $skpd['has_children'] = count($skpd['sub_units']) > 1
                || (count($skpd['sub_units']) === 1 && $skpd['sub_units'][0]['kode_sub_skpd'] !== $skpd['kode_skpd']);
            return $skpd;
        }, $hierarchyMap));

        $perPage = $request->input('per_page', 25);
        if ($perPage === 'all' || (int)$perPage === -1) {
            $data = $base->get();
        } else {
            $perPage = min(max((int) $perPage, 5), 200);
            $data = $base->paginate($perPage);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'hierarchy' => $hierarchy,
            'summary' => [
                'total_skpd' => $totalSkpd,
                'total_pagu' => $totalPagu,
            ]
        ]);
    }

    /**
     * Posting Explorer: Ambil Daftar Sub Kegiatan Belanja dalam Sesi Posting
     */
    public function getPostingSubKegiatan($postingId, Request $request)
    {
        $session = PostingSession::findOrFail($postingId);

        $query = DB::table('posting_sub_keg_bl')
            ->where('posting_id', $postingId);

        if ($request->filled('skpd') && $request->input('skpd') !== 'all') {
            $skpd = $request->input('skpd');
            $query->where(function($q) use ($skpd) {
                $q->where('nama_skpd', $skpd)
                  ->orWhere('kode_skpd', $skpd)
                  ->orWhere('id_skpd', $skpd);
            });
        }

        if ($request->filled('sub_skpd') && $request->input('sub_skpd') !== 'all') {
            $subSkpd = $request->input('sub_skpd');
            $query->where(function($q) use ($subSkpd) {
                $q->where('nama_sub_skpd', $subSkpd)
                  ->orWhere('kode_sub_skpd', $subSkpd);
            });
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('kode_sub_giat', 'like', "%{$search}%")
                  ->orWhere('nama_sub_giat', 'like', "%{$search}%")
                  ->orWhere('kode_sbl', 'like', "%{$search}%")
                  ->orWhere('nama_sub_skpd', 'like', "%{$search}%");
            });
        }

        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);
        $data = $query->orderBy('kode_sub_giat')->paginate($perPage);

        $skpdFilterForCount = null;
        if ($request->filled('sub_skpd') && $request->input('sub_skpd') !== 'all') {
            $skpdFilterForCount = $request->input('sub_skpd');
        } elseif ($request->filled('skpd') && $request->input('skpd') !== 'all') {
            $skpdFilterForCount = $request->input('skpd');
        }

        $tabCounts = null;
        if ($skpdFilterForCount) {
            $pendCount = DB::table('posting_pendapatan')
                ->where('posting_id', $postingId)
                ->where(function ($q) use ($skpdFilterForCount) {
                    $q->where('nama_skpd', $skpdFilterForCount)
                      ->orWhere('kode_skpd', $skpdFilterForCount)
                      ->orWhere('id_skpd', $skpdFilterForCount);
                })
                ->count();

            $pembCount = DB::table('posting_pembiayaan')
                ->where('posting_id', $postingId)
                ->where(function ($q) use ($skpdFilterForCount) {
                    $q->where('nama_skpd', $skpdFilterForCount)
                      ->orWhere('kode_skpd', $skpdFilterForCount)
                      ->orWhere('id_skpd', $skpdFilterForCount);
                })
                ->count();

            $tabCounts = [
                'pendapatan' => $pendCount,
                'pembiayaan' => $pembCount,
            ];
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'tab_counts' => $tabCounts,
        ]);
    }

    /**
     * Posting Explorer: Ambil Detail Sub Kegiatan + RKA Belanja dalam Sesi Posting
     */
    public function getPostingSubKegiatanDetail($postingId, $subKegiatanId)
    {
        $sub = DB::table('posting_sub_keg_bl')
            ->where('posting_id', $postingId)
            ->where('id', $subKegiatanId)
            ->first();

        if (!$sub) {
            return response()->json(['status' => 'error', 'message' => 'Sub kegiatan tidak ditemukan.'], 404);
        }

        $rkaItems = DB::table('posting_rka')
            ->where('posting_id', $postingId)
            ->where('kode_sbl', $sub->kode_sbl)
            ->orderBy('kode_akun')
            ->orderBy('id')
            ->get();

        $indikator = DB::table('posting_indikator')
            ->where('posting_id', $postingId)
            ->where('kode_sbl', $sub->kode_sbl)
            ->get();

        $capaian = DB::table('posting_capaian_prog')
            ->where('posting_id', $postingId)
            ->where('kode_sbl', $sub->kode_sbl)
            ->get();

        $subObj = (array) $sub;
        $subObj['rka'] = $rkaItems;
        $subObj['indikator_keluaran'] = $indikator;
        $subObj['capaian'] = $capaian;

        return response()->json([
            'status' => 'success',
            'data' => $subObj,
        ]);
    }

    /**
     * Posting Explorer: Ambil Data Cetak Formulir RKA untuk Sesi Posting
     */
    public function getPostingRkaPrintData($postingId, $subKegiatanId)
    {
        $session = PostingSession::findOrFail($postingId);

        $sub = DB::table('posting_sub_keg_bl')
            ->where('posting_id', $postingId)
            ->where('id', $subKegiatanId)
            ->first();

        if (!$sub) {
            return response()->json(['status' => 'error', 'message' => 'Data tidak ditemukan.'], 404);
        }

        $rkaItems = DB::table('posting_rka')
            ->where('posting_id', $postingId)
            ->where('kode_sbl', $sub->kode_sbl)
            ->orderBy('kode_akun')
            ->orderBy('id')
            ->get();

        $indikator = DB::table('posting_indikator')
            ->where('posting_id', $postingId)
            ->where('kode_sbl', $sub->kode_sbl)
            ->get();

        $capaian = DB::table('posting_capaian_prog')
            ->where('posting_id', $postingId)
            ->where('kode_sbl', $sub->kode_sbl)
            ->get();

        $subObj = (array) $sub;
        $subObj['indikator_keluaran'] = $indikator;
        $subObj['capaian'] = $capaian;

        $idSkpdInt = isset($sub->id_skpd) && $sub->id_skpd ? (int) $sub->id_skpd : null;
        $kepalaSkpd = $this->findPostingKepalaSkpd($postingId, $idSkpdInt, $sub->kode_skpd ?? null)
            ?? DataUnit::findKepalaSkpd(
                $idSkpdInt,
                $sub->kode_skpd ?? null,
                $session->tahun_anggaran ? (int) $session->tahun_anggaran : null
            );

        return response()->json([
            'status' => 'success',
            'data' => [
                'session' => $session,
                'sub_kegiatan' => $subObj,
                'rka_items' => $rkaItems,
                'kepala_skpd' => $kepalaSkpd,
            ]
        ]);
    }

    /**
     * Posting Explorer: Ambil Data Rincian Pendapatan dalam Sesi Posting
     */
    public function getPostingPendapatan($postingId, Request $request)
    {
        $session = PostingSession::findOrFail($postingId);

        $query = DB::table('posting_pendapatan')
            ->where('posting_id', $postingId);

        if ($request->filled('id_skpd')) {
            $query->where('id_skpd', $request->input('id_skpd'));
        }

        if ($request->filled('skpd') && $request->input('skpd') !== 'all') {
            $skpd = $request->input('skpd');
            $query->where(function ($q) use ($skpd) {
                $q->where('nama_skpd', $skpd)
                  ->orWhere('kode_skpd', $skpd)
                  ->orWhere('id_skpd', $skpd);
            });
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('kode_akun', 'like', "%{$search}%")
                  ->orWhere('nama_akun', 'like', "%{$search}%")
                  ->orWhere('uraian', 'like', "%{$search}%")
                  ->orWhere('nama_skpd', 'like', "%{$search}%");
            });
        }

        $totalNilai = (float) (clone $query)->sum('total');

        $perPage = min(max((int) $request->input('per_page', 50), 1), 500);
        $data = $query->orderBy('kode_skpd')->orderBy('kode_akun')->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'summary' => [
                'total_nilai' => $totalNilai,
            ]
        ]);
    }

    /**
     * Posting Explorer: Ambil Data Rincian Pembiayaan dalam Sesi Posting
     */
    public function getPostingPembiayaan($postingId, Request $request)
    {
        $session = PostingSession::findOrFail($postingId);
        $tipe = strtolower((string) $request->input('tipe', 'penerimaan'));

        $query = DB::table('posting_pembiayaan')
            ->where('posting_id', $postingId)
            ->where('tipe', $tipe);

        if ($request->filled('skpd') && $request->input('skpd') !== 'all') {
            $skpd = $request->input('skpd');
            $query->where(function ($q) use ($skpd) {
                $q->where('nama_skpd', $skpd)
                  ->orWhere('kode_skpd', $skpd)
                  ->orWhere('id_skpd', $skpd);
            });
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('kode_akun', 'like', "%{$search}%")
                  ->orWhere('nama_akun', 'like', "%{$search}%")
                  ->orWhere('uraian', 'like', "%{$search}%");
            });
        }

        $totalNilai = (float) (clone $query)->sum('total');

        $perPage = min(max((int) $request->input('per_page', 50), 1), 500);
        $data = $query->orderBy('kode_akun')->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'summary' => [
                'total_nilai' => $totalNilai,
            ]
        ]);
    }

    /**
     * Simpan urutan kustom daftar sesi posting
     */
    public function reorder(Request $request)
    {
        $validated = $request->validate([
            'ordered_ids' => 'required|array|min:1',
            'ordered_ids.*' => 'integer',
        ]);

        DB::transaction(function () use ($validated) {
            foreach (array_values($validated['ordered_ids']) as $index => $id) {
                PostingSession::where('id', $id)->update(['urutan' => $index + 1]);
            }
        });

        SystemLogService::invalidateDashboardCache();

        return response()->json([
            'status' => 'success',
            'message' => 'Urutan posting berhasil disimpan.',
        ]);
    }

    /**
     * Salin data master (SKPD/Unit, Akun, Sumber Dana) ke tabel snapshot posting.
     */
    protected function copyMasterTablesToPosting(int $postingId, int $tahun): void
    {
        if (Schema::hasTable('posting_unit') && Schema::hasTable('data_unit')) {
            DB::insert("
                INSERT INTO posting_unit (
                    posting_id, id_skpd, id_unit, kode_skpd, nama_skpd,
                    nama_kepala, nip_kepala, pangkat_kepala, status_kepala,
                    is_skpd, is_pendapatan, is_pembiayaan, id_kecamatan, nama_kecamatan,
                    nama_induk, kepala_saja, tahun_anggaran, active, created_at, updated_at
                )
                SELECT
                    ?, id_skpd, id_unit, kode_skpd, nama_skpd,
                    nama_kepala, nip_kepala, pangkat_kepala, status_kepala,
                    is_skpd, is_pendapatan, is_pembiayaan, id_kecamatan, nama_kecamatan,
                    nama_induk, kepala_saja, ?, active, NOW(), NOW()
                FROM data_unit
                WHERE tahun_anggaran = ?
            ", [$postingId, $tahun, $tahun]);
        }

        if (Schema::hasTable('posting_akun') && Schema::hasTable('data_akun')) {
            DB::insert("
                INSERT INTO posting_akun (
                    posting_id, id_akun, kode_akun, nama_akun, ket_akun, level,
                    belanja, pendapatan, pembiayaan, is_bl, is_pendapatan, is_pembiayaan,
                    is_barjas, is_bagi_hasil, is_bankeu_khusus, is_bankeu_umum, is_bos,
                    is_btt, is_bunga, is_gaji_asn, is_hibah_brg, is_hibah_uang, is_locked,
                    is_modal_tanah, is_sosial_brg, is_sosial_uang, is_subsidi,
                    kode_akun_lama, kode_akun_revisi, kunci_tahun, mulai_tahun,
                    set_input, set_kab_kota, set_lokus, set_prov, status,
                    tahun_anggaran, active, created_at, updated_at
                )
                SELECT
                    ?, id_akun, kode_akun, nama_akun, ket_akun, level,
                    belanja, pendapatan, pembiayaan, is_bl, is_pendapatan, is_pembiayaan,
                    is_barjas, is_bagi_hasil, is_bankeu_khusus, is_bankeu_umum, is_bos,
                    is_btt, is_bunga, is_gaji_asn, is_hibah_brg, is_hibah_uang, is_locked,
                    is_modal_tanah, is_sosial_brg, is_sosial_uang, is_subsidi,
                    kode_akun_lama, kode_akun_revisi, kunci_tahun, mulai_tahun,
                    set_input, set_kab_kota, set_lokus, set_prov, status,
                    ?, active, NOW(), NOW()
                FROM data_akun
                WHERE tahun_anggaran = ?
            ", [$postingId, $tahun, $tahun]);
        }

        if (Schema::hasTable('posting_sumber_dana') && Schema::hasTable('data_sumber_dana')) {
            DB::insert("
                INSERT INTO posting_sumber_dana (
                    posting_id, id_dana, id_unik, id_daerah, kode_dana, nama_dana,
                    sumber_dana, is_locked, set_input, tahun_anggaran, active, created_at, updated_at
                )
                SELECT
                    ?, id_dana, id_unik, id_daerah, kode_dana, nama_dana,
                    sumber_dana, is_locked, set_input, ?, active, NOW(), NOW()
                FROM data_sumber_dana
                WHERE tahun_anggaran = ?
            ", [$postingId, $tahun, $tahun]);
        }
    }

    /**
     * Ambil data Kepala SKPD dari snapshot posting_unit terlebih dahulu sebelum fallback ke data_unit aktif.
     */
    protected function findPostingKepalaSkpd(int $postingId, ?int $idSkpd, ?string $kodeSkpd): ?object
    {
        if (!Schema::hasTable('posting_unit') || (!$idSkpd && !$kodeSkpd)) {
            return null;
        }

        $base = DB::table('posting_unit')
            ->where('posting_id', $postingId)
            ->where('active', 1);

        if ($idSkpd) {
            $found = (clone $base)->where('id_skpd', $idSkpd)->first();
            if ($found) {
                return $found;
            }
        }

        if ($kodeSkpd) {
            return (clone $base)->where('kode_skpd', $kodeSkpd)->first();
        }

        return null;
    }
}
