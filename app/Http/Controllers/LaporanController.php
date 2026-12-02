<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Models\PostingSession;
use App\Models\SyncLog;
use App\Models\ActivityLog;
use App\Services\SystemLogService;

class LaporanController extends Controller
{
    /**
     * Ambil daftar opsi sumber data (Live & Posting), SKPD, dan Sumber Dana
     * untuk filter dinamis Laporan Kelengkapan Perubahan Perbup.
     */
    public function getPerbupOptions(Request $request)
    {
        $tahun = (int) $request->query('tahun_anggaran', date('Y'));
        $ver = SystemLogService::getCacheVersion();
        $cacheKey = "laporan_perbup_options_v3:v{$ver}:{$tahun}";

        $payload = $this->rememberReportCache($cacheKey, now()->addMinutes(30), function () use ($tahun) {
            return $this->buildPerbupOptionsPayload($tahun);
        });

        return response()->json([
            'status' => 'success',
            'data' => $payload,
        ], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    protected function buildPerbupOptionsPayload(int $tahun): array
    {

        $sessions = PostingSession::where('tahun_anggaran', $tahun)
            ->orderBy('urutan', 'asc')
            ->orderBy('id', 'asc')
            ->get(['id', 'nama_posting', 'tahap', 'urutan', 'tahun_anggaran', 'total_belanja', 'created_at']);

        $liveCount = DB::table('data_sub_keg_bl')
            ->where('tahun_anggaran', $tahun)
            ->where('active', 1)
            ->count();

        $liveTotal = (float) DB::table('data_rka')
            ->where('tahun_anggaran', $tahun)
            ->where('active', 1)
            ->sum('total_harga');

        $sources = [];
        foreach ($sessions as $s) {
            $sources[] = [
                'id' => 'posting:' . $s->id,
                'label' => "{$s->nama_posting} ({$s->tahap})",
                'type' => 'posting',
                'tahap' => $s->tahap,
                'total_belanja' => (float) $s->total_belanja,
                'created_at' => $s->created_at?->toIso8601String(),
            ];
        }

        $sources[] = [
            'id' => 'live',
            'label' => "Data Aktif Saat Ini (Live - {$liveCount} Sub Keg)",
            'type' => 'live',
            'tahap' => 'Live',
            'total_belanja' => $liveTotal,
            'created_at' => null,
        ];

        // Daftar SKPD unik dari data aktif & posting (Dinas Kesehatan gabung Puskesmas, RSUD dipisah sendiri)
        $skpdMap = [];
        $liveSkpds = DB::table('data_sub_keg_bl')
            ->where('tahun_anggaran', $tahun)
            ->where('active', 1)
            ->select('id_skpd', 'kode_skpd', 'nama_skpd', 'kode_sub_skpd', 'nama_sub_skpd')
            ->distinct()
            ->get();

        foreach ($liveSkpds as $row) {
            $unit = $this->resolveReportUnit($row);
            if ($unit === null) {
                continue;
            }
            $skpdMap[$unit['key']] = [
                'kode_skpd' => $unit['kode'],
                'nama_skpd' => $unit['nama'],
            ];
        }

        if ($sessions->isNotEmpty()) {
            $postingSkpds = DB::table('posting_sub_keg_bl')
                ->whereIn('posting_id', $sessions->pluck('id'))
                ->select('kode_skpd', 'nama_skpd', 'kode_sub_skpd', 'nama_sub_skpd')
                ->distinct()
                ->get();

            foreach ($postingSkpds as $row) {
                $unit = $this->resolveReportUnit($row);
                if ($unit === null) {
                    continue;
                }
                if (!isset($skpdMap[$unit['key']])) {
                    $skpdMap[$unit['key']] = [
                        'kode_skpd' => $unit['kode'],
                        'nama_skpd' => $unit['nama'],
                    ];
                }
            }
        }

        $skpdList = array_values($skpdMap);
        usort($skpdList, fn ($a, $b) => strnatcasecmp($a['kode_skpd'], $b['kode_skpd']));

        // Daftar Sumber Dana unik dari data_rka dan data_sub_keg_bl
        $danaRka = DB::table('data_rka')
            ->where('tahun_anggaran', $tahun)
            ->where('active', 1)
            ->whereNotNull('nama_dana')
            ->where('nama_dana', '!=', '')
            ->distinct()
            ->pluck('nama_dana')
            ->all();

        $danaSub = DB::table('data_sub_keg_bl')
            ->where('tahun_anggaran', $tahun)
            ->where('active', 1)
            ->whereNotNull('nama_dana')
            ->where('nama_dana', '!=', '')
            ->distinct()
            ->pluck('nama_dana')
            ->all();

        $sumberDanas = collect(array_merge($danaRka, $danaSub))
            ->map(fn ($v) => trim((string) $v))
            ->filter(fn ($v) => $v !== '')
            ->unique()
            ->sort()
            ->values()
            ->all();

        // Daftar Kode Rekening (Akun Belanja) unik dari data_rka & posting_rka
        $rekeningMap = [];
        $liveRekenings = DB::table('data_rka')
            ->where('tahun_anggaran', $tahun)
            ->where('active', 1)
            ->whereNotNull('kode_akun')
            ->where('kode_akun', '!=', '')
            ->select('kode_akun', DB::raw('MAX(nama_akun) as nama_akun'))
            ->groupBy('kode_akun')
            ->get();

        foreach ($liveRekenings as $rk) {
            $kode = trim((string) ($rk->kode_akun ?? ''));
            if ($kode === '') {
                continue;
            }
            $rekeningMap[$kode] = [
                'kode_akun' => $kode,
                'nama_akun' => $this->cleanAkunName((string) ($rk->nama_akun ?? ''), $kode),
            ];
        }

        if ($sessions->isNotEmpty()) {
            $postingRekenings = DB::table('posting_rka')
                ->whereIn('posting_id', $sessions->pluck('id'))
                ->whereNotNull('kode_akun')
                ->where('kode_akun', '!=', '')
                ->select('kode_akun', DB::raw('MAX(nama_akun) as nama_akun'))
                ->groupBy('kode_akun')
                ->get();

            foreach ($postingRekenings as $rk) {
                $kode = trim((string) ($rk->kode_akun ?? ''));
                if ($kode === '' || isset($rekeningMap[$kode])) {
                    continue;
                }
                $rekeningMap[$kode] = [
                    'kode_akun' => $kode,
                    'nama_akun' => $this->cleanAkunName((string) ($rk->nama_akun ?? ''), $kode),
                ];
            }
        }

        $kodeRekenings = array_values($rekeningMap);
        usort($kodeRekenings, fn ($a, $b) => strnatcasecmp($a['kode_akun'], $b['kode_akun']));

        // Riwayat Sinkronisasi & Posting terbaru
        $syncHistory = [];
        if (Schema::hasTable('sync_logs')) {
            $logs = SyncLog::where(function ($q) use ($tahun) {
                $q->where('tahun_anggaran', $tahun)->orWhereNull('tahun_anggaran');
            })
                ->orderByDesc('id')
                ->limit(15)
                ->get(['id', 'action', 'data_type', 'tahun_anggaran', 'status', 'processed_count', 'failed_count', 'message', 'source', 'created_at']);

            foreach ($logs as $l) {
                $syncHistory[] = [
                    'id' => 'sync-' . $l->id,
                    'waktu' => $l->created_at?->toIso8601String(),
                    'pengguna' => $l->source ?: 'Extension SIPD',
                    'aktivitas' => $l->data_type ?: $l->action,
                    'status' => $l->status,
                    'hasil' => $l->message ?: "{$l->processed_count} data diproses",
                    'processed_count' => (int) $l->processed_count,
                ];
            }
        }
        if (Schema::hasTable('activity_logs')) {
            $actLogs = ActivityLog::where(function ($q) use ($tahun) {
                $q->where('tahun_anggaran', $tahun)->orWhereNull('tahun_anggaran');
            })
                ->orderByDesc('id')
                ->limit(10)
                ->get(['id', 'category', 'title', 'description', 'status', 'actor', 'created_at']);

            foreach ($actLogs as $a) {
                $syncHistory[] = [
                    'id' => 'act-' . $a->id,
                    'waktu' => $a->created_at?->toIso8601String(),
                    'pengguna' => $a->actor ?: 'System',
                    'aktivitas' => $a->title,
                    'status' => $a->status ?: 'info',
                    'hasil' => $a->description ?: '-',
                    'processed_count' => null,
                ];
            }
        }
        usort($syncHistory, fn ($a, $b) => strcmp((string) ($b['waktu'] ?? ''), (string) ($a['waktu'] ?? '')));
        $syncHistory = array_slice($syncHistory, 0, 20);

        return [
            'sources' => $sources,
            'skpds' => $skpdList,
            'sumber_danas' => $sumberDanas,
            'kode_rekenings' => $kodeRekenings,
            'sync_history' => $syncHistory,
            'skpd_last_updates' => $this->buildSkpdLastUpdates($tahun),
        ];
    }

    /**
     * Ambil ringkasan perbandingan tingkat SKPD untuk Source A (Sebelum) vs Source B (Sesudah).
     */
    public function getPerbupSummary(Request $request)
    {
        $tahun = (int) $request->query('tahun_anggaran', date('Y'));
        $sourceA = (string) $request->query('source_a', 'live');
        $sourceB = (string) $request->query('source_b', 'live');
        $sumberDana = trim((string) $request->query('sumber_dana', 'all'));
        $kodeAkun = trim((string) $request->query('kode_akun', 'all'));

        $ver = ($sourceA === 'live' || $sourceB === 'live') ? SystemLogService::getCacheVersion() : 'static';
        $cacheKey = 'laporan_perbup_summary_v2:' . md5("{$ver}|{$tahun}|{$sourceA}|{$sourceB}|{$sumberDana}|{$kodeAkun}");
        $ttl = ($ver === 'static') ? now()->addHours(12) : now()->addMinutes(30);

        $payload = $this->rememberReportCache($cacheKey, $ttl, function () use ($tahun, $sourceA, $sourceB, $sumberDana, $kodeAkun) {
            $rowsA = $this->fetchSkpdSummaryForSource($sourceA, $tahun, $sumberDana, $kodeAkun);
            $rowsB = $this->fetchSkpdSummaryForSource($sourceB, $tahun, $sumberDana, $kodeAkun);

            $allKeys = array_unique(array_merge(array_keys($rowsA), array_keys($rowsB)));
            sort($allKeys);

            $skpds = [];
            $grandA = 0.0;
            $grandB = 0.0;

            foreach ($allKeys as $key) {
                $a = $rowsA[$key] ?? null;
                $b = $rowsB[$key] ?? null;

                $totalA = (float) ($a['total'] ?? 0);
                $totalB = (float) ($b['total'] ?? 0);
                $selisih = $totalB - $totalA;

                $grandA += $totalA;
                $grandB += $totalB;

                $skpds[] = [
                    'kode_skpd' => $b['kode_skpd'] ?? $a['kode_skpd'] ?? $key,
                    'nama_skpd' => $b['nama_skpd'] ?? $a['nama_skpd'] ?? 'SKPD Tanpa Nama',
                    'total_a' => $totalA,
                    'total_b' => $totalB,
                    'selisih' => $selisih,
                    'persen' => $this->calcPercent($totalA, $totalB),
                    'sub_keg_a' => (int) ($a['sub_keg_count'] ?? 0),
                    'sub_keg_b' => (int) ($b['sub_keg_count'] ?? 0),
                    'rka_a' => (int) ($a['rka_count'] ?? 0),
                    'rka_b' => (int) ($b['rka_count'] ?? 0),
                    'status' => $this->resolveDiffStatus($totalA, $totalB, $a !== null, $b !== null),
                ];
            }

            usort($skpds, fn ($a, $b) => strnatcasecmp($a['kode_skpd'], $b['kode_skpd']));

            $anomalies = $this->detectAnomaliesForSource($sourceB, $tahun);

            return [
                'summary' => [
                    'total_a' => $grandA,
                    'total_b' => $grandB,
                    'selisih' => $grandB - $grandA,
                    'persen' => $this->calcPercent($grandA, $grandB),
                    'jumlah_skpd' => count($skpds),
                ],
                'skpds' => $skpds,
                'anomalies' => $anomalies,
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => $payload,
        ], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Ambil pohon perbandingan hierarki 8 level:
     * SKPD -> Program -> Kegiatan -> Sub Kegiatan -> Belanja -> # -> - -> Keterangan (Spesifikasi)
     */
    public function getPerbupTree(Request $request)
    {
        $tahun = (int) $request->query('tahun_anggaran', date('Y'));
        $sourceA = (string) $request->query('source_a', 'live');
        $sourceB = (string) $request->query('source_b', 'live');
        $kodeSkpd = trim((string) $request->query('kode_skpd', 'all'));
        $namaSkpd = trim((string) $request->query('nama_skpd', ''));
        $sumberDana = trim((string) $request->query('sumber_dana', 'all'));
        $kodeAkun = trim((string) $request->query('kode_akun', 'all'));

        $ver = ($sourceA === 'live' || $sourceB === 'live') ? SystemLogService::getCacheVersion() : 'static';
        $cacheKey = 'laporan_perbup_tree_v13:' . md5("{$ver}|{$tahun}|{$sourceA}|{$sourceB}|{$kodeSkpd}|{$namaSkpd}|{$sumberDana}|{$kodeAkun}");
        $ttl = ($ver === 'static') ? now()->addHours(12) : now()->addMinutes(30);

        try {
            $tree = $this->rememberReportCache($cacheKey, $ttl, function () use ($sourceA, $sourceB, $tahun, $kodeSkpd, $namaSkpd, $sumberDana, $kodeAkun) {
                $dataA = $this->fetchHierarchicalRows($sourceA, $tahun, $kodeSkpd, $namaSkpd, $sumberDana, $kodeAkun);
                $dataB = $this->fetchHierarchicalRows($sourceB, $tahun, $kodeSkpd, $namaSkpd, $sumberDana, $kodeAkun);
                return $this->buildComparisonTree($dataA, $dataB);
            });

            return response()->json([
                'status' => 'success',
                'data' => $tree,
            ], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')',
            ], 500, [], JSON_INVALID_UTF8_SUBSTITUTE);
        }
    }

    protected function fetchSkpdSummaryForSource(string $source, int $tahun, string $sumberDana, string $kodeAkun = 'all'): array
    {
        $isPosting = str_starts_with($source, 'posting:');
        $postingId = $isPosting ? (int) substr($source, 8) : null;

        if ($isPosting && $postingId > 0) {
            $subQuery = DB::table('posting_sub_keg_bl')->where('posting_id', $postingId);
            $rkaQuery = DB::table('posting_rka')->where('posting_id', $postingId);
        } else {
            $subQuery = DB::table('data_sub_keg_bl')->where('tahun_anggaran', $tahun)->where('active', 1);
            $rkaQuery = DB::table('data_rka')->where('tahun_anggaran', $tahun)->where('active', 1);
        }

        if ($kodeAkun !== '' && $kodeAkun !== 'all') {
            $rkaQuery->where('kode_akun', $kodeAkun);
        }

        $subRows = $subQuery
            ->select('id_skpd', 'kode_skpd', 'nama_skpd', 'kode_sub_skpd', 'nama_sub_skpd', 'kode_sbl', 'nama_dana')
            ->get();

        $subDanaMap = [];
        $skpdInfo = [];
        $subCountPerSkpd = [];

        foreach ($subRows as $sub) {
            $unit = $this->resolveReportUnit($sub);
            if ($unit === null) {
                continue;
            }
            $key = $unit['key'];
            $skpdInfo[$key] = [
                'kode_skpd' => $unit['kode'],
                'nama_skpd' => $unit['nama'],
            ];
            $subCountPerSkpd[$key] = ($subCountPerSkpd[$key] ?? 0) + 1;
            if (!empty($sub->kode_sbl)) {
                $subDanaMap[$sub->kode_sbl] = [
                    'skpd_key' => $key,
                    'nama_dana' => trim((string) ($sub->nama_dana ?? '')),
                ];
            }
        }

        // Agregasi di SQL agar tidak memuat ribuan baris RKA ke memori PHP
        $rkaRows = $rkaQuery
            ->selectRaw("kode_sbl, COALESCE(NULLIF(TRIM(nama_dana), ''), '') as rka_dana, COALESCE(SUM(total_harga), 0) as total_harga, COUNT(*) as jml")
            ->groupBy('kode_sbl', 'rka_dana')
            ->get();

        $totals = [];
        $rkaCounts = [];

        foreach ($rkaRows as $r) {
            $meta = $subDanaMap[$r->kode_sbl] ?? null;
            if (!$meta) {
                continue;
            }
            $dana = trim((string) ($r->rka_dana ?? '')) ?: $meta['nama_dana'];
            if ($sumberDana !== '' && $sumberDana !== 'all') {
                if (strcasecmp($dana, $sumberDana) !== 0) {
                    continue;
                }
            }
            $key = $meta['skpd_key'];
            $totals[$key] = ($totals[$key] ?? 0.0) + (float) ($r->total_harga ?? 0);
            $rkaCounts[$key] = ($rkaCounts[$key] ?? 0) + (int) ($r->jml ?? 0);
        }

        $result = [];
        $hasSpecificFilter = ($sumberDana !== '' && $sumberDana !== 'all') || ($kodeAkun !== '' && $kodeAkun !== 'all');
        foreach ($skpdInfo as $key => $info) {
            $totalVal = (float) ($totals[$key] ?? 0.0);
            $rkaCountVal = (int) ($rkaCounts[$key] ?? 0);
            if ($hasSpecificFilter && $rkaCountVal === 0) {
                continue;
            }
            $result[$key] = [
                'kode_skpd' => $info['kode_skpd'],
                'nama_skpd' => $info['nama_skpd'],
                'total' => $totalVal,
                'sub_keg_count' => $subCountPerSkpd[$key] ?? 0,
                'rka_count' => $rkaCountVal,
            ];
        }

        return $result;
    }

    protected function fetchHierarchicalRows(string $source, int $tahun, string $kodeSkpd, string $namaSkpd, string $sumberDana, string $kodeAkun = 'all'): array
    {
        $isPosting = str_starts_with($source, 'posting:');
        $postingId = $isPosting ? (int) substr($source, 8) : null;

        if ($isPosting && $postingId > 0) {
            $subQuery = DB::table('posting_sub_keg_bl')->where('posting_id', $postingId);
            $rkaQuery = DB::table('posting_rka')->where('posting_id', $postingId);
        } else {
            $subQuery = DB::table('data_sub_keg_bl')->where('tahun_anggaran', $tahun)->where('active', 1);
            $rkaQuery = DB::table('data_rka')->where('tahun_anggaran', $tahun)->where('active', 1);
        }

        if ($kodeAkun !== '' && $kodeAkun !== 'all') {
            $rkaQuery->where('kode_akun', $kodeAkun);
        }

        if ($namaSkpd !== '' && $namaSkpd !== 'all') {
            $lowerNama = mb_strtolower($namaSkpd);
            if ($this->isRsudName($namaSkpd)) {
                $subQuery->where(function ($q) use ($lowerNama) {
                    $q->whereRaw('LOWER(TRIM(nama_sub_skpd)) = ?', [$lowerNama])
                        ->orWhereRaw('LOWER(TRIM(nama_skpd)) = ?', [$lowerNama]);
                });
            } elseif ($lowerNama === 'dinas kesehatan') {
                $subQuery->where(function ($q) {
                    $q->whereRaw("LOWER(TRIM(nama_skpd)) = 'dinas kesehatan'")
                        ->orWhereRaw("LOWER(COALESCE(nama_skpd, '')) LIKE '%puskesmas%'")
                        ->orWhereRaw("LOWER(COALESCE(nama_sub_skpd, '')) LIKE '%puskesmas%'");
                })
                    ->whereRaw("LOWER(COALESCE(nama_sub_skpd, '')) NOT LIKE '%rsud%'")
                    ->whereRaw("LOWER(COALESCE(nama_sub_skpd, '')) NOT LIKE '%rumah sakit%'")
                    ->whereRaw("LOWER(COALESCE(nama_skpd, '')) NOT LIKE '%rsud%'")
                    ->whereRaw("LOWER(COALESCE(nama_skpd, '')) NOT LIKE '%rumah sakit%'");
            } else {
                $subQuery->whereRaw('LOWER(TRIM(nama_skpd)) = ?', [$lowerNama])
                    ->whereRaw("LOWER(COALESCE(nama_sub_skpd, '')) NOT LIKE '%rsud%'")
                    ->whereRaw("LOWER(COALESCE(nama_sub_skpd, '')) NOT LIKE '%rumah sakit%'");
            }
        } elseif ($kodeSkpd !== '' && $kodeSkpd !== 'all') {
            $subQuery->where(function ($q) use ($kodeSkpd) {
                $q->where('kode_skpd', $kodeSkpd)
                    ->orWhere('kode_sub_skpd', $kodeSkpd);
            });
        }

        $subs = $subQuery->get([
            'id_skpd', 'kode_skpd', 'nama_skpd',
            'kode_sub_skpd', 'nama_sub_skpd',
            'kode_program', 'nama_program',
            'kode_giat', 'nama_giat',
            'kode_sub_giat', 'nama_sub_giat',
            'kode_sbl', 'pagu', 'nama_dana',
        ]);

        if ($subs->isEmpty()) {
            return [];
        }

        $sblList = $subs->pluck('kode_sbl')->filter()->unique()->values()->all();
        $subBySbl = [];
        foreach ($subs as $s) {
            if (!empty($s->kode_sbl)) {
                $subBySbl[$s->kode_sbl] = $s;
            }
        }

        $rkaColumns = [
            'id_rinci_sub_bl', 'id_unik', 'kode_sbl',
            'kode_akun', 'nama_akun',
            'kode_standar_harga', 'nama_standar_harga',
            'nama_komponen', 'spek_komponen',
            'koefisien', 'volume', 'satuan',
            'harga_satuan', 'total_harga', 'rincian',
            'id_dana', 'nama_dana',
            'subs_bl_teks', 'ket_bl_teks',
        ];
        if (!$isPosting) {
            $rkaColumns = array_merge($rkaColumns, [
                'created_user', 'createddate', 'createdtime',
                'updated_user', 'updateddate', 'updatedtime',
            ]);
        }

        $rkaRows = collect();
        if (!empty($sblList)) {
            foreach (array_chunk($sblList, 500) as $chunk) {
                $chunkRows = (clone $rkaQuery)
                    ->whereIn('kode_sbl', $chunk)
                    ->orderByDesc('total_harga')
                    ->orderBy('koefisien')
                    ->orderBy('satuan')
                    ->orderBy('id')
                    ->get($rkaColumns);
                $rkaRows = $rkaRows->concat($chunkRows);
            }
        }

        $rows = [];
        $sblWithRka = [];
        $itemOccurrence = [];

        foreach ($rkaRows as $r) {
            $sub = $subBySbl[$r->kode_sbl] ?? null;
            if (!$sub) {
                continue;
            }
            $dana = trim((string) ($r->nama_dana ?? '')) ?: trim((string) ($sub->nama_dana ?? '')) ?: 'Belum Ditentukan';
            if ($sumberDana !== '' && $sumberDana !== 'all' && strcasecmp($dana, $sumberDana) !== 0) {
                continue;
            }

            $sblWithRka[$r->kode_sbl] = true;
            $komponen = trim((string) ($r->nama_komponen ?? '')) ?: trim((string) ($r->nama_standar_harga ?? '')) ?: 'Komponen Belanja';
            $spek = trim((string) ($r->spek_komponen ?? ''));
            $koef = trim((string) ($r->koefisien ?? ''));
            if ($koef === '' && !empty($r->volume)) {
                $koef = trim((string) $r->volume . ' ' . (string) ($r->satuan ?? ''));
            }

            $paketRaw = trim((string) ($r->subs_bl_teks ?? '')) ?: 'Tanpa Paket / Umum';
            $ketRaw = trim((string) ($r->ket_bl_teks ?? '')) ?: 'Tanpa Keterangan';
            $subNorm = $this->normalizeHierarchyKey((string) ($sub->kode_sub_giat ?? ''), (string) ($sub->nama_sub_giat ?? ''));
            $idRinci = trim((string) ($r->id_rinci_sub_bl ?? ''));
            $identityPart = ($idRinci !== '' && $idRinci !== '0')
                ? ('id:' . $idRinci)
                : mb_strtolower($komponen . '|' . $spek);
            $occBucket = $subNorm . '|' . ($r->kode_akun ?? '') . '|' . $this->normalizeLabelKey($paketRaw) . '|' . $this->normalizeLabelKey($ketRaw) . '|' . $identityPart;
            $itemOccurrence[$occBucket] = ($itemOccurrence[$occBucket] ?? 0) + 1;
            $itemKey = 'item:' . md5($occBucket . '#' . $itemOccurrence[$occBucket]);

            $unit = $this->resolveReportUnit($sub);
            $rows[] = [
                'kode_skpd' => $unit ? $unit['kode'] : trim((string) ($sub->kode_skpd ?? '')),
                'nama_skpd' => $unit ? $unit['nama'] : trim((string) ($sub->nama_skpd ?? '')),
                'kode_sub_skpd' => trim((string) ($sub->kode_sub_skpd ?? '')),
                'nama_sub_skpd' => trim((string) ($sub->nama_sub_skpd ?? '')),
                'kode_program' => trim((string) ($sub->kode_program ?? '')),
                'nama_program' => trim((string) ($sub->nama_program ?? '')),
                'kode_giat' => trim((string) ($sub->kode_giat ?? '')),
                'nama_giat' => trim((string) ($sub->nama_giat ?? '')),
                'kode_sub_giat' => trim((string) ($sub->kode_sub_giat ?? '')),
                'nama_sub_giat' => trim((string) ($sub->nama_sub_giat ?? '')),
                'kode_akun' => trim((string) ($r->kode_akun ?? '')) ?: '0.0.00.00.000.00000',
                'nama_akun' => $this->cleanAkunName((string) ($r->nama_akun ?? ''), (string) ($r->kode_akun ?? '')),
                'paket' => trim((string) ($r->subs_bl_teks ?? '')) ?: 'Tanpa Paket / Umum',
                'keterangan_group' => trim((string) ($r->ket_bl_teks ?? '')) ?: 'Tanpa Keterangan',
                'item_key' => $itemKey,
                'nama_komponen' => $komponen,
                'spek_komponen' => $spek,
                'koefisien' => $koef ?: '-',
                'satuan' => trim((string) ($r->satuan ?? '')) ?: '-',
                'harga_satuan' => (float) ($r->harga_satuan ?? 0),
                'total_harga' => (float) ($r->total_harga ?? ($r->rincian ?? 0)),
                'sumber_dana' => $dana,
                'created_user' => trim((string) ($r->created_user ?? '')),
                'createddate' => trim((string) ($r->createddate ?? '')),
                'createdtime' => trim((string) ($r->createdtime ?? '')),
                'updated_user' => trim((string) ($r->updated_user ?? '')),
                'updateddate' => trim((string) ($r->updateddate ?? '')),
                'updatedtime' => trim((string) ($r->updatedtime ?? '')),
            ];
        }

        // Sertakan sub kegiatan yang belum punya rincian RKA (jika tidak sedang memfilter sumber dana atau kode rekening spesifik)
        if (($sumberDana === '' || $sumberDana === 'all') && ($kodeAkun === '' || $kodeAkun === 'all')) {
            foreach ($subs as $sub) {
                if (isset($sblWithRka[$sub->kode_sbl])) {
                    continue;
                }
                if ((float) ($sub->pagu ?? 0) <= 0) {
                    continue;
                }
                $dana = trim((string) ($sub->nama_dana ?? '')) ?: 'Belum Ditentukan';
                $unit = $this->resolveReportUnit($sub);
                $rows[] = [
                    'kode_skpd' => $unit ? $unit['kode'] : trim((string) ($sub->kode_skpd ?? '')),
                    'nama_skpd' => $unit ? $unit['nama'] : trim((string) ($sub->nama_skpd ?? '')),
                    'kode_sub_skpd' => trim((string) ($sub->kode_sub_skpd ?? '')),
                    'nama_sub_skpd' => trim((string) ($sub->nama_sub_skpd ?? '')),
                    'kode_program' => trim((string) ($sub->kode_program ?? '')),
                    'nama_program' => trim((string) ($sub->nama_program ?? '')),
                    'kode_giat' => trim((string) ($sub->kode_giat ?? '')),
                    'nama_giat' => trim((string) ($sub->nama_giat ?? '')),
                    'kode_sub_giat' => trim((string) ($sub->kode_sub_giat ?? '')),
                    'nama_sub_giat' => trim((string) ($sub->nama_sub_giat ?? '')),
                    'kode_akun' => '-',
                    'nama_akun' => 'Belum Ada Rincian Belanja (Pagu Sub Kegiatan)',
                    'paket' => 'Pagu Sub Kegiatan',
                    'keterangan_group' => 'Belum dirinci',
                    'item_key' => 'subpagu:' . $sub->kode_sbl,
                    'nama_komponen' => 'Pagu Indikatif Sub Kegiatan',
                    'spek_komponen' => '',
                    'koefisien' => '-',
                    'satuan' => '-',
                    'harga_satuan' => (float) ($sub->pagu ?? 0),
                    'total_harga' => (float) ($sub->pagu ?? 0),
                    'sumber_dana' => $dana,
                ];
            }
        }

        return $rows;
    }

    protected function buildComparisonTree(array $rowsA, array $rowsB): array
    {
        $tree = [];

        $ingest = function (array $rows, string $side) use (&$tree) {
            foreach ($rows as $r) {
                $skpdKey = $r['nama_skpd'] ? mb_strtolower($r['nama_skpd']) : $r['kode_skpd'];
                $progKey = $this->normalizeHierarchyKey($r['kode_program'], $r['nama_program']);
                $giatKey = $this->normalizeHierarchyKey($r['kode_giat'], $r['nama_giat']);
                $subUnitPrefix = ($skpdKey === 'dinas kesehatan' && $r['nama_sub_skpd']) ? mb_strtolower($r['nama_sub_skpd']) . '|' : '';
                $subKey = $subUnitPrefix . $this->normalizeHierarchyKey($r['kode_sub_giat'], $r['nama_sub_giat']);
                $akunKey = $r['kode_akun'];
                $paketKey = $this->normalizeLabelKey($r['paket']);
                $ketKey = $this->normalizeLabelKey($r['keterangan_group']);
                $itemKey = $r['item_key'];

                if (!isset($tree[$skpdKey])) {
                    $tree[$skpdKey] = [
                        'level' => 'skpd',
                        'kode' => $r['kode_skpd'],
                        'nama' => $r['nama_skpd'] ?: 'SKPD Tanpa Nama',
                        'total_a' => 0.0,
                        'total_b' => 0.0,
                        'children' => [],
                    ];
                }
                if ($side === 'b' && !empty($r['kode_skpd'])) {
                    $tree[$skpdKey]['kode'] = $r['kode_skpd'];
                }
                $tree[$skpdKey]["total_{$side}"] += $r['total_harga'];

                $progNode = &$tree[$skpdKey]['children'];
                if (!isset($progNode[$progKey])) {
                    $progNode[$progKey] = [
                        'level' => 'program',
                        'kode' => $r['kode_program'],
                        'nama' => $r['nama_program'] ?: 'Program Tanpa Nama',
                        'total_a' => 0.0,
                        'total_b' => 0.0,
                        'children' => [],
                    ];
                }
                $progNode[$progKey]["total_{$side}"] += $r['total_harga'];

                $giatNode = &$progNode[$progKey]['children'];
                if (!isset($giatNode[$giatKey])) {
                    $giatNode[$giatKey] = [
                        'level' => 'kegiatan',
                        'kode' => $r['kode_giat'],
                        'nama' => $r['nama_giat'] ?: 'Kegiatan Tanpa Nama',
                        'total_a' => 0.0,
                        'total_b' => 0.0,
                        'children' => [],
                    ];
                }
                $giatNode[$giatKey]["total_{$side}"] += $r['total_harga'];

                $subNode = &$giatNode[$giatKey]['children'];
                if (!isset($subNode[$subKey])) {
                    $subLabel = $r['nama_sub_giat'] ?: 'Sub Kegiatan Tanpa Nama';
                    if ($r['nama_sub_skpd'] && $r['nama_sub_skpd'] !== $r['nama_skpd']) {
                        $subLabel .= " ({$r['nama_sub_skpd']})";
                    }
                    $subNode[$subKey] = [
                        'level' => 'sub_kegiatan',
                        'kode' => $r['kode_sub_giat'],
                        'nama' => $subLabel,
                        'total_a' => 0.0,
                        'total_b' => 0.0,
                        'children' => [],
                    ];
                }
                $subNode[$subKey]["total_{$side}"] += $r['total_harga'];

                $akunNode = &$subNode[$subKey]['children'];
                if (!isset($akunNode[$akunKey])) {
                    $akunNode[$akunKey] = [
                        'level' => 'belanja',
                        'kode' => $r['kode_akun'],
                        'nama' => $r['nama_akun'],
                        'total_a' => 0.0,
                        'total_b' => 0.0,
                        'children' => [],
                    ];
                }
                $akunNode[$akunKey]["total_{$side}"] += $r['total_harga'];

                $paketNode = &$akunNode[$akunKey]['children'];
                if (!isset($paketNode[$paketKey])) {
                    $paketNode[$paketKey] = [
                        'level' => 'paket',
                        'kode' => '#',
                        'nama' => $r['paket'],
                        'sumber_dana_set' => [],
                        'total_a' => 0.0,
                        'total_b' => 0.0,
                        'children' => [],
                    ];
                }
                $paketNode[$paketKey]["total_{$side}"] += $r['total_harga'];
                $paketNode[$paketKey]['sumber_dana_set'][$r['sumber_dana']] = true;

                $ketNode = &$paketNode[$paketKey]['children'];
                if (!isset($ketNode[$ketKey])) {
                    $ketNode[$ketKey] = [
                        'level' => 'keterangan_group',
                        'kode' => '-',
                        'nama' => $r['keterangan_group'],
                        'total_a' => 0.0,
                        'total_b' => 0.0,
                        'children' => [],
                    ];
                }
                $ketNode[$ketKey]["total_{$side}"] += $r['total_harga'];

                $itemNode = &$ketNode[$ketKey]['children'];
                if (!isset($itemNode[$itemKey])) {
                    $itemNode[$itemKey] = [
                        'level' => 'keterangan',
                        'key' => $itemKey,
                        'nama' => $r['nama_komponen'],
                        'spesifikasi' => $r['spek_komponen'],
                        'koefisien_a' => null,
                        'koefisien_b' => null,
                        'satuan_a' => null,
                        'satuan_b' => null,
                        'harga_satuan_a' => 0.0,
                        'harga_satuan_b' => 0.0,
                        'sumber_dana_a' => null,
                        'sumber_dana_b' => null,
                        'created_user' => '',
                        'createddate' => '',
                        'createdtime' => '',
                        'updated_user' => '',
                        'updateddate' => '',
                        'updatedtime' => '',
                        'total_a' => 0.0,
                        'total_b' => 0.0,
                    ];
                }

                $itemNode[$itemKey]["total_{$side}"] += $r['total_harga'];
                $itemNode[$itemKey]["koefisien_{$side}"] = $r['koefisien'];
                $itemNode[$itemKey]["satuan_{$side}"] = $r['satuan'];
                $itemNode[$itemKey]["harga_satuan_{$side}"] = $r['harga_satuan'];
                $itemNode[$itemKey]["sumber_dana_{$side}"] = $r['sumber_dana'];
                if ($side === 'b' || ($itemNode[$itemKey]['updateddate'] === '' && $itemNode[$itemKey]['createddate'] === '')) {
                    if (!empty($r['created_user'])) $itemNode[$itemKey]['created_user'] = $r['created_user'];
                    if (!empty($r['createddate'])) $itemNode[$itemKey]['createddate'] = $r['createddate'];
                    if (!empty($r['createdtime'])) $itemNode[$itemKey]['createdtime'] = $r['createdtime'];
                    if (!empty($r['updated_user'])) $itemNode[$itemKey]['updated_user'] = $r['updated_user'];
                    if (!empty($r['updateddate'])) $itemNode[$itemKey]['updateddate'] = $r['updateddate'];
                    if (!empty($r['updatedtime'])) $itemNode[$itemKey]['updatedtime'] = $r['updatedtime'];
                }
            }
        };

        $ingest($rowsA, 'a');
        $ingest($rowsB, 'b');

        return $this->finalizeTree($tree);
    }

    protected function finalizeTree(array $nodes): array
    {
        ksort($nodes);
        $list = [];
        foreach ($nodes as $node) {
            $a = (float) $node['total_a'];
            $b = (float) $node['total_b'];
            $node['selisih'] = $b - $a;
            $node['persen'] = $this->calcPercent($a, $b);
            $node['status'] = $this->resolveDiffStatus($a, $b, $a > 0 || isset($node['koefisien_a']), $b > 0 || isset($node['koefisien_b']));

            // Deteksi perubahan koefisien, satuan, atau harga satuan meski total pagu sama (kecuali sumber dana, pagu 0/0, atau field kosong '-')
            if ($node['status'] === 'tetap' && ($node['level'] ?? '') === 'keterangan' && ($a > 0.01 || $b > 0.01)) {
                $normAttr = fn ($v) => mb_strtolower(trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', (string) ($v ?? '-'))));
                $koefA = $normAttr($node['koefisien_a'] ?? '-');
                $koefB = $normAttr($node['koefisien_b'] ?? '-');
                $satA = $normAttr($node['satuan_a'] ?? '-');
                $satB = $normAttr($node['satuan_b'] ?? '-');
                $hargaA = (float) ($node['harga_satuan_a'] ?? 0);
                $hargaB = (float) ($node['harga_satuan_b'] ?? 0);

                $reasons = [];
                if ($koefA !== '-' && $koefB !== '-' && $koefA !== $koefB) {
                    $reasons[] = "Koefisien: {$node['koefisien_a']} -> {$node['koefisien_b']}";
                }
                if ($satA !== '-' && $satB !== '-' && $satA !== $satB) {
                    $isCombinedUnitMatch = str_starts_with($satA, $satB . ' x ') || str_starts_with($satB, $satA . ' x ');
                    if (!$isCombinedUnitMatch) {
                        $reasons[] = "Satuan: {$node['satuan_a']} -> {$node['satuan_b']}";
                    }
                }
                if ($hargaA > 0.01 && $hargaB > 0.01 && abs($hargaA - $hargaB) > 0.01) {
                    $reasons[] = "Harga Satuan: " . number_format($hargaA, 0, ',', '.') . " -> " . number_format($hargaB, 0, ',', '.');
                }

                if (!empty($reasons)) {
                    $node['status'] = 'berubah_rincian';
                    $node['change_reasons'] = $reasons;
                }
            }

            if (isset($node['sumber_dana_set'])) {
                $node['sumber_dana'] = implode(', ', array_keys($node['sumber_dana_set']));
                unset($node['sumber_dana_set']);
            }

            if (isset($node['children'])) {
                $node['children'] = $this->finalizeTree($node['children']);
                // Update status jika ada perubahan di dalam child walaupun total sama
                if ($node['status'] === 'tetap') {
                    foreach ($node['children'] as $child) {
                        if ($child['status'] !== 'tetap') {
                            $node['status'] = 'berubah_rincian';
                            break;
                        }
                    }
                }
            }

            $list[] = $node;
        }

        usort($list, function ($a, $b) {
            $kodeA = (string) ($a['kode'] ?? '');
            $kodeB = (string) ($b['kode'] ?? '');
            if ($kodeA !== '' && $kodeA !== '#' && $kodeA !== '-' && $kodeB !== '' && $kodeB !== '#' && $kodeB !== '-') {
                $cmp = strnatcasecmp($kodeA, $kodeB);
                if ($cmp !== 0) {
                    return $cmp;
                }
            }
            return strnatcasecmp((string) ($a['nama'] ?? ''), (string) ($b['nama'] ?? ''));
        });

        return $list;
    }

    protected function cleanAkunName(string $namaAkun, string $kodeAkun): string
    {
        $clean = trim(str_replace($kodeAkun, '', $namaAkun));
        return $clean !== '' ? $clean : ($namaAkun ?: 'Belanja');
    }

    /**
     * Normalisasi key Program/Kegiatan/Sub Kegiatan agar kode berawalan X.XX.*
     * tetap cocok dengan kode urusan (misal 1.02.*) antar tahapan SIPD.
     */
    protected function normalizeHierarchyKey(string $kode, string $nama): string
    {
        $kodeSuffix = preg_replace('/^[A-Za-z0-9]+\.[A-Za-z0-9]+\./', '', trim($kode));
        $cleanNama = preg_replace('/^[A-Za-z0-9]+\.[A-Za-z0-9]+(?:\.[A-Za-z0-9]+)+\s+/', '', trim($nama));
        $normKode = mb_strtolower(trim((string) $kodeSuffix));
        $normNama = mb_strtolower(trim((string) $cleanNama));

        if ($normKode !== '' && $normNama !== '') {
            return $normKode . '|' . $normNama;
        }
        return $normKode !== '' ? $normKode : $normNama;
    }

    /**
     * Normalisasi label Paket [#] dan Keterangan [-] agar perbedaan spasi atau awalan [#]/[-]
     * tidak memecah kelompok yang sama menjadi 2 baris.
     */
    protected function normalizeLabelKey(string $text): string
    {
        $stripped = preg_replace('/^\[\s*[#-]\s*\]\s*/', '', trim($text));
        $collapsed = preg_replace('/\s+/', ' ', (string) $stripped);
        return mb_strtolower(trim((string) $collapsed));
    }

    protected function calcPercent(float $a, float $b): ?float
    {
        if (abs($a) < 0.0001) {
            return abs($b) > 0.0001 ? 100.0 : 0.0;
        }
        return round((($b - $a) / $a) * 100, 2);
    }

    protected function resolveDiffStatus(float $a, float $b, bool $existsA, bool $existsB): string
    {
        if (!$existsA && $existsB) {
            return 'baru';
        }
        if ($existsA && !$existsB) {
            return 'dihapus';
        }
        $diff = $b - $a;
        if ($diff > 0.01) {
            return 'bertambah';
        }
        if ($diff < -0.01) {
            return 'berkurang';
        }
        return 'tetap';
    }

    /**
     * Tentukan unit SKPD untuk laporan:
     * Dinas Kesehatan + Puskesmas digabung menjadi satu (Dinas Kesehatan),
     * sedangkan RSUD dipisah sebagai unit SKPD tersendiri.
     */
    protected function resolveReportUnit(object $row): ?array
    {
        $kodeSkpd = trim((string) ($row->kode_skpd ?? ''));
        $namaSkpd = trim((string) ($row->nama_skpd ?? ''));
        $kodeSub = trim((string) ($row->kode_sub_skpd ?? ''));
        $namaSub = trim((string) ($row->nama_sub_skpd ?? ''));

        if ($namaSub !== '' && $this->isRsudName($namaSub)) {
            return [
                'key' => mb_strtolower($namaSub),
                'kode' => $kodeSub !== '' ? $kodeSub : $kodeSkpd,
                'nama' => $namaSub,
            ];
        }

        if ($namaSkpd !== '' && $this->isRsudName($namaSkpd)) {
            return [
                'key' => mb_strtolower($namaSkpd),
                'kode' => $kodeSkpd !== '' ? $kodeSkpd : $kodeSub,
                'nama' => $namaSkpd,
            ];
        }

        if (
            ($namaSkpd !== '' && stripos($namaSkpd, 'puskesmas') !== false) ||
            ($namaSub !== '' && stripos($namaSub, 'puskesmas') !== false)
        ) {
            return [
                'key' => 'dinas kesehatan',
                'kode' => $kodeSkpd !== '' ? $kodeSkpd : '1.02.0.00.0.00.02.0000',
                'nama' => 'Dinas Kesehatan',
            ];
        }

        if ($kodeSkpd === '' && $namaSkpd === '') {
            return null;
        }

        return [
            'key' => $namaSkpd !== '' ? mb_strtolower($namaSkpd) : $kodeSkpd,
            'kode' => $kodeSkpd !== '' ? $kodeSkpd : $namaSkpd,
            'nama' => $namaSkpd !== '' ? $namaSkpd : $kodeSkpd,
        ];
    }

    protected function isRsudName(string $name): bool
    {
        return stripos($name, 'rsud') !== false || stripos($name, 'rumah sakit') !== false;
    }

    /**
     * Gunakan file cache agar payload SKPD besar tidak terbentur max_allowed_packet MySQL,
     * dan tetap fallback ke eksekusi langsung jika cache gagal ditulis.
     */
    protected function rememberReportCache(string $key, \DateTimeInterface $ttl, \Closure $callback)
    {
        try {
            return Cache::store('file')->remember($key, $ttl, $callback);
        } catch (\Throwable $e) {
            return $callback();
        }
    }

    /**
     * Deteksi Anomali: ketidaksesuaian antara pagu level sub kegiatan dengan akumulasi rincian RKA.
     */
    protected function detectAnomaliesForSource(string $source, int $tahun): array
    {
        $isPosting = str_starts_with($source, 'posting:');
        $postingId = $isPosting ? (int) substr($source, 8) : null;

        if ($isPosting && $postingId > 0) {
            $subs = DB::table('posting_sub_keg_bl')
                ->where('posting_id', $postingId)
                ->get(['kode_sbl', 'kode_skpd', 'nama_skpd', 'kode_sub_skpd', 'nama_sub_skpd', 'kode_sub_giat', 'nama_sub_giat', 'pagu']);

            $rkaSums = DB::table('posting_rka')
                ->where('posting_id', $postingId)
                ->selectRaw('kode_sbl, COALESCE(SUM(total_harga), 0) as total_rka, COUNT(*) as jml_rka')
                ->groupBy('kode_sbl')
                ->get()
                ->keyBy('kode_sbl');
        } else {
            $subs = DB::table('data_sub_keg_bl')
                ->where('tahun_anggaran', $tahun)
                ->where('active', 1)
                ->get(['kode_sbl', 'kode_skpd', 'nama_skpd', 'kode_sub_skpd', 'nama_sub_skpd', 'kode_sub_giat', 'nama_sub_giat', 'pagu']);

            $rkaSums = DB::table('data_rka')
                ->where('tahun_anggaran', $tahun)
                ->where('active', 1)
                ->selectRaw('kode_sbl, COALESCE(SUM(total_harga), 0) as total_rka, COUNT(*) as jml_rka')
                ->groupBy('kode_sbl')
                ->get()
                ->keyBy('kode_sbl');
        }

        $anomalies = [];
        foreach ($subs as $sub) {
            $pagu = (float) ($sub->pagu ?? 0);
            $rkaRow = $rkaSums[$sub->kode_sbl] ?? null;
            $totalRka = (float) ($rkaRow->total_rka ?? 0);
            $diff = $pagu - $totalRka;

            if (abs($diff) > 1) {
                $unit = $this->resolveReportUnit($sub);
                $anomalies[] = [
                    'kode_skpd' => $unit ? $unit['kode'] : ($sub->kode_skpd ?? ''),
                    'nama_skpd' => $unit ? $unit['nama'] : ($sub->nama_skpd ?? ''),
                    'kode_sub_giat' => $sub->kode_sub_giat ?? '',
                    'nama_sub_giat' => $sub->nama_sub_giat ?? '',
                    'pagu_induk' => $pagu,
                    'akumulasi_rka' => $totalRka,
                    'selisih' => $diff,
                    'jml_rka' => (int) ($rkaRow->jml_rka ?? 0),
                    'jenis' => $totalRka <= 0 && $pagu > 0 ? 'Rincian RKA Kosong' : 'Selisih Pagu vs Akumulasi RKA',
                ];
            }
        }

        usort($anomalies, fn ($a, $b) => abs($b['selisih']) <=> abs($a['selisih']));
        return array_slice($anomalies, 0, 100);
    }

    /**
     * Ambil daftar SKPD beserta waktu & pengguna perubahan rincian SIPD paling baru (terdepan)
     * pada data aktif tahun anggaran berjalan.
     */
    protected function buildSkpdLastUpdates(int $tahun): array
    {
        $subs = DB::table('data_sub_keg_bl')
            ->where('tahun_anggaran', $tahun)
            ->where('active', 1)
            ->get(['kode_sbl', 'kode_skpd', 'nama_skpd', 'kode_sub_skpd', 'nama_sub_skpd']);

        $sblToUnit = [];
        $skpdMap = [];

        foreach ($subs as $sub) {
            $unit = $this->resolveReportUnit($sub);
            if ($unit === null) {
                continue;
            }
            $sblToUnit[$sub->kode_sbl] = $unit;
            if (!isset($skpdMap[$unit['key']])) {
                $skpdMap[$unit['key']] = [
                    'kode_skpd' => $unit['kode'],
                    'nama_skpd' => $unit['nama'],
                    'diubah_pada' => '',
                    'diubah_oleh' => '',
                    'sort_key' => '',
                ];
            }
        }

        if (!empty($sblToUnit)) {
            $rkaCursor = DB::table('data_rka')
                ->where('tahun_anggaran', $tahun)
                ->where('active', 1)
                ->select([
                    'kode_sbl',
                    'updateddate',
                    'updatedtime',
                    'updated_user',
                    'createddate',
                    'createdtime',
                    'created_user',
                ])
                ->cursor();

            foreach ($rkaCursor as $r) {
                $unit = $sblToUnit[$r->kode_sbl] ?? null;
                if ($unit === null) {
                    continue;
                }

                $rawDate = trim((string) ($r->updateddate ?? ''));
                $rawTime = trim((string) ($r->updatedtime ?? ''));
                $rawUser = trim((string) ($r->updated_user ?? ''));

                if ($rawDate === '') {
                    $rawDate = trim((string) ($r->createddate ?? ''));
                    $rawTime = trim((string) ($r->createdtime ?? ''));
                    $rawUser = trim((string) ($r->created_user ?? ''));
                }

                $parsed = $this->parseSipdTimestamp($rawDate, $rawTime);
                if ($parsed === null) {
                    continue;
                }

                $key = $unit['key'];
                $currentSort = $skpdMap[$key]['sort_key'];
                if (
                    $currentSort === '' ||
                    $parsed['sort_key'] > $currentSort ||
                    ($parsed['sort_key'] === $currentSort && $skpdMap[$key]['diubah_oleh'] === '' && $rawUser !== '')
                ) {
                    $skpdMap[$key]['sort_key'] = $parsed['sort_key'];
                    $skpdMap[$key]['diubah_pada'] = $parsed['display'];
                    $skpdMap[$key]['diubah_oleh'] = $rawUser;
                }
            }
        }

        $result = array_values($skpdMap);
        usort($result, function ($a, $b) {
            $aHas = $a['sort_key'] !== '';
            $bHas = $b['sort_key'] !== '';
            if ($aHas !== $bHas) {
                return $aHas ? -1 : 1;
            }
            if ($aHas && $a['sort_key'] !== $b['sort_key']) {
                return strcmp($b['sort_key'], $a['sort_key']);
            }
            return strnatcasecmp($a['kode_skpd'], $b['kode_skpd']);
        });

        return $result;
    }

    protected function parseSipdTimestamp(string $dateStr, string $timeStr): ?array
    {
        $dateStr = trim($dateStr);
        $timeStr = trim($timeStr);
        if ($dateStr === '') {
            return null;
        }

        $isoDate = null;
        $displayDate = $dateStr;

        if (preg_match('/^(\d{2})-(\d{2})-(\d{4})$/', $dateStr, $m)) {
            $isoDate = "{$m[3]}-{$m[2]}-{$m[1]}";
            $displayDate = "{$m[1]}-{$m[2]}-{$m[3]}";
        } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $dateStr, $m)) {
            $isoDate = "{$m[1]}-{$m[2]}-{$m[3]}";
            $displayDate = "{$m[3]}-{$m[2]}-{$m[1]}";
        }

        if ($isoDate === null) {
            return null;
        }

        $isoTime = '00:00:00';
        $displayTime = '';
        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?/', $timeStr, $tm)) {
            $hh = str_pad($tm[1], 2, '0', STR_PAD_LEFT);
            $mm = $tm[2];
            $ss = $tm[3] ?? '00';
            $isoTime = "{$hh}:{$mm}:{$ss}";
            $displayTime = isset($tm[3]) ? "{$hh}:{$mm}:{$ss}" : "{$hh}:{$mm}";
        }

        return [
            'sort_key' => "{$isoDate} {$isoTime}",
            'display' => $displayTime !== '' ? "{$displayDate} {$displayTime}" : $displayDate,
        ];
    }

    /**
     * Komparasi Struktur: hitung jumlah & pagu Program, Kegiatan, dan Sub Kegiatan
     * berbasis nama unik antar tahapan anggaran (1 Acuan vs 1..4 Pembanding) + detail bertambah/berkurang.
     */
    public function getKomparasiStruktur(Request $request)
    {
        $tahun = (int) $request->query('tahun_anggaran', date('Y'));
        $acuan = trim((string) $request->query('acuan', ''));
        $kodeSkpd = trim((string) $request->query('kode_skpd', 'all'));

        $rawPembanding = $request->query('pembanding', []);
        if (is_string($rawPembanding)) {
            $rawPembanding = array_filter(array_map('trim', explode(',', $rawPembanding)));
        }
        $pembandings = [];
        if (is_array($rawPembanding)) {
            foreach ($rawPembanding as $p) {
                $p = trim((string) $p);
                if ($p !== '' && !in_array($p, $pembandings, true)) {
                    $pembandings[] = $p;
                }
            }
        }
        $pembandings = array_slice($pembandings, 0, 4);

        if ($acuan === '' || empty($pembandings)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Pilih minimal 1 Tahapan Acuan dan 1 Tahapan Pembanding.',
            ], 422);
        }

        $allIds = array_values(array_unique(array_merge([$acuan], $pembandings)));
        $hasLive = in_array('live', $allIds, true);
        $ver = $hasLive ? SystemLogService::getCacheVersion() : 'static';
        $cacheKey = 'laporan_komparasi_struktur_v1:' . md5("{$ver}|{$tahun}|{$acuan}|" . implode(',', $pembandings) . "|{$kodeSkpd}");
        $ttl = ($ver === 'static') ? now()->addHours(12) : now()->addMinutes(30);

        $payload = $this->rememberReportCache($cacheKey, $ttl, function () use ($tahun, $acuan, $pembandings, $kodeSkpd) {
            $labelMap = $this->resolveSourceLabels($tahun);
            $acuanData = $this->extractStructureForSource($acuan, $tahun, $kodeSkpd);

            $stages = [[
                'id' => $acuan,
                'label' => $labelMap[$acuan] ?? $acuan,
                'is_acuan' => true,
                'program_count' => count($acuanData['program']),
                'program_pagu' => $acuanData['total_pagu'],
                'kegiatan_count' => count($acuanData['kegiatan']),
                'kegiatan_pagu' => $acuanData['total_pagu'],
                'sub_kegiatan_count' => count($acuanData['sub_kegiatan']),
                'sub_kegiatan_pagu' => $acuanData['total_pagu'],
            ]];

            $comparisons = [];
            foreach ($pembandings as $pId) {
                $pData = $this->extractStructureForSource($pId, $tahun, $kodeSkpd);
                $pLabel = $labelMap[$pId] ?? $pId;

                $stages[] = [
                    'id' => $pId,
                    'label' => $pLabel,
                    'is_acuan' => false,
                    'program_count' => count($pData['program']),
                    'program_pagu' => $pData['total_pagu'],
                    'kegiatan_count' => count($pData['kegiatan']),
                    'kegiatan_pagu' => $pData['total_pagu'],
                    'sub_kegiatan_count' => count($pData['sub_kegiatan']),
                    'sub_kegiatan_pagu' => $pData['total_pagu'],
                ];

                $comparisons[] = [
                    'pembanding_id' => $pId,
                    'pembanding_label' => $pLabel,
                    'program' => $this->diffStructureLevel($acuanData['program'], $pData['program']),
                    'kegiatan' => $this->diffStructureLevel($acuanData['kegiatan'], $pData['kegiatan']),
                    'sub_kegiatan' => $this->diffStructureLevel($acuanData['sub_kegiatan'], $pData['sub_kegiatan']),
                ];
            }

            return [
                'stages' => $stages,
                'comparisons' => $comparisons,
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => $payload,
        ], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    protected function resolveSourceLabels(int $tahun): array
    {
        $labels = ['live' => 'Data Aktif Saat Ini (Live)'];
        $sessions = PostingSession::where('tahun_anggaran', $tahun)->get(['id', 'nama_posting', 'tahap']);
        foreach ($sessions as $s) {
            $labels['posting:' . $s->id] = "{$s->nama_posting} ({$s->tahap})";
        }
        return $labels;
    }

    protected function extractStructureForSource(string $source, int $tahun, string $kodeSkpd): array
    {
        $isPosting = str_starts_with($source, 'posting:');
        $postingId = $isPosting ? (int) substr($source, 8) : 0;

        if ($isPosting && $postingId > 0) {
            $subs = DB::table('posting_sub_keg_bl')
                ->where('posting_id', $postingId)
                ->get(['kode_sbl', 'kode_skpd', 'nama_skpd', 'kode_sub_skpd', 'nama_sub_skpd', 'kode_program', 'nama_program', 'kode_giat', 'nama_giat', 'kode_sub_giat', 'nama_sub_giat', 'pagu']);

            $rkaSums = DB::table('posting_rka')
                ->where('posting_id', $postingId)
                ->selectRaw('kode_sbl, COALESCE(SUM(total_harga), 0) as total_rka')
                ->groupBy('kode_sbl')
                ->pluck('total_rka', 'kode_sbl');
        } else {
            $subs = DB::table('data_sub_keg_bl')
                ->where('tahun_anggaran', $tahun)
                ->where('active', 1)
                ->get(['kode_sbl', 'kode_skpd', 'nama_skpd', 'kode_sub_skpd', 'nama_sub_skpd', 'kode_program', 'nama_program', 'kode_giat', 'nama_giat', 'kode_sub_giat', 'nama_sub_giat', 'pagu']);

            $rkaSums = DB::table('data_rka')
                ->where('tahun_anggaran', $tahun)
                ->where('active', 1)
                ->selectRaw('kode_sbl, COALESCE(SUM(total_harga), 0) as total_rka')
                ->groupBy('kode_sbl')
                ->pluck('total_rka', 'kode_sbl');
        }

        $programs = [];
        $kegiatans = [];
        $subKegiatans = [];
        $totalPagu = 0.0;

        foreach ($subs as $sub) {
            $unit = $this->resolveReportUnit($sub);
            if ($unit === null) {
                continue;
            }
            if ($kodeSkpd !== '' && $kodeSkpd !== 'all' && strcasecmp($unit['kode'], $kodeSkpd) !== 0) {
                continue;
            }

            $pagu = isset($rkaSums[$sub->kode_sbl]) ? (float) $rkaSums[$sub->kode_sbl] : (float) ($sub->pagu ?? 0);
            $totalPagu += $pagu;

            $this->accumulateStructureEntry($programs, (string) ($sub->kode_program ?? ''), (string) ($sub->nama_program ?? ''), $pagu, $unit);
            $this->accumulateStructureEntry($kegiatans, (string) ($sub->kode_giat ?? ''), (string) ($sub->nama_giat ?? ''), $pagu, $unit);
            $this->accumulateStructureEntry($subKegiatans, (string) ($sub->kode_sub_giat ?? ''), (string) ($sub->nama_sub_giat ?? ''), $pagu, $unit);
        }

        return [
            'program' => $programs,
            'kegiatan' => $kegiatans,
            'sub_kegiatan' => $subKegiatans,
            'total_pagu' => $totalPagu,
        ];
    }

    protected function accumulateStructureEntry(array &$bucket, string $kode, string $nama, float $pagu, array $unit): void
    {
        $cleanNama = trim((string) preg_replace('/^[A-Za-z0-9]+\.[A-Za-z0-9]+(?:\.[A-Za-z0-9]+)+\s+/', '', trim($nama)));
        $cleanNama = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $cleanNama));
        if ($cleanNama === '') {
            return;
        }
        $key = mb_strtolower($cleanNama);

        if (!isset($bucket[$key])) {
            $bucket[$key] = [
                'key' => $key,
                'kode' => trim($kode),
                'nama' => $cleanNama,
                'pagu' => 0.0,
                'skpds' => [],
            ];
        }

        $bucket[$key]['pagu'] += $pagu;
        $skpdKey = $unit['key'];
        if (!isset($bucket[$key]['skpds'][$skpdKey])) {
            $bucket[$key]['skpds'][$skpdKey] = [
                'kode_skpd' => $unit['kode'],
                'nama_skpd' => $unit['nama'],
                'pagu' => 0.0,
            ];
        }
        $bucket[$key]['skpds'][$skpdKey]['pagu'] += $pagu;
    }

    protected function diffStructureLevel(array $acuanMap, array $pembandingMap): array
    {
        $added = [];
        $removed = [];

        foreach ($pembandingMap as $key => $item) {
            if (!isset($acuanMap[$key])) {
                $skpds = array_values($item['skpds']);
                usort($skpds, fn ($a, $b) => strnatcasecmp($a['kode_skpd'], $b['kode_skpd']));
                $added[] = [
                    'kode' => $item['kode'],
                    'nama' => $item['nama'],
                    'pagu_acuan' => 0.0,
                    'pagu_pembanding' => $item['pagu'],
                    'selisih' => $item['pagu'],
                    'skpds' => $skpds,
                ];
            }
        }

        foreach ($acuanMap as $key => $item) {
            if (!isset($pembandingMap[$key])) {
                $skpds = array_values($item['skpds']);
                usort($skpds, fn ($a, $b) => strnatcasecmp($a['kode_skpd'], $b['kode_skpd']));
                $removed[] = [
                    'kode' => $item['kode'],
                    'nama' => $item['nama'],
                    'pagu_acuan' => $item['pagu'],
                    'pagu_pembanding' => 0.0,
                    'selisih' => -$item['pagu'],
                    'skpds' => $skpds,
                ];
            }
        }

        usort($added, fn ($a, $b) => strnatcasecmp($a['kode'], $b['kode']));
        usort($removed, fn ($a, $b) => strnatcasecmp($a['kode'], $b['kode']));

        return [
            'added' => $added,
            'removed' => $removed,
            'added_count' => count($added),
            'removed_count' => count($removed),
        ];
    }

    /**
     * Ambil data Lampiran I Kelengkapan Perbup (Ringkasan Penjabaran APBD).
     */
    public function getKelengkapanPerbupLampiran1(Request $request)
    {
        $tahun = (int) $request->query('tahun_anggaran', date('Y'));
        $source = trim((string) $request->query('source', 'live'));

        $postingSession = null;
        if (str_starts_with($source, 'posting:')) {
            $postingId = (int) substr($source, 8);
            $postingSession = PostingSession::find($postingId);
            if (!$postingSession) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Data posting tidak ditemukan.',
                ], 404);
            }
        }

        $ver = ($source === 'live') ? SystemLogService::getCacheVersion() : 'static';
        $cacheKey = 'laporan_kelengkapan_perbup_l1_v1:' . md5("{$ver}|{$tahun}|{$source}");
        $ttl = ($ver === 'static') ? now()->addHours(12) : now()->addMinutes(30);

        $payload = $this->rememberReportCache($cacheKey, $ttl, function () use ($tahun, $source, $postingSession) {
            return $this->buildLampiran1Payload($tahun, $source, $postingSession);
        });

        return response()->json([
            'status' => 'success',
            'data' => $payload,
        ], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    protected function buildLampiran1Payload(int $tahun, string $source, ?PostingSession $postingSession): array
    {
        if ($postingSession) {
            $postingId = $postingSession->id;
            $pendapatanRows = DB::table('posting_pendapatan')
                ->where('posting_id', $postingId)
                ->whereNotNull('kode_akun')
                ->where('kode_akun', '!=', '')
                ->select('kode_akun', DB::raw('MAX(nama_akun) as nama_akun'), DB::raw('SUM(total) as total'))
                ->groupBy('kode_akun')
                ->get();

            $belanjaRows = DB::table('posting_rka')
                ->where('posting_id', $postingId)
                ->whereNotNull('kode_akun')
                ->where('kode_akun', '!=', '')
                ->select('kode_akun', DB::raw('MAX(nama_akun) as nama_akun'), DB::raw('SUM(total_harga) as total'))
                ->groupBy('kode_akun')
                ->get();

            $pembiayaanRows = DB::table('posting_pembiayaan')
                ->where('posting_id', $postingId)
                ->whereNotNull('kode_akun')
                ->where('kode_akun', '!=', '')
                ->select('tipe', 'kode_akun', DB::raw('MAX(nama_akun) as nama_akun'), DB::raw('SUM(total) as total'))
                ->groupBy('tipe', 'kode_akun')
                ->get();
        } else {
            $pendapatanRows = DB::table('data_pendapatan')
                ->where('tahun_anggaran', $tahun)
                ->where('active', 1)
                ->whereNotNull('kode_akun')
                ->where('kode_akun', '!=', '')
                ->select('kode_akun', DB::raw('MAX(nama_akun) as nama_akun'), DB::raw('SUM(total) as total'))
                ->groupBy('kode_akun')
                ->get();

            $belanjaRows = DB::table('data_rka')
                ->where('tahun_anggaran', $tahun)
                ->where('active', 1)
                ->whereNotNull('kode_akun')
                ->where('kode_akun', '!=', '')
                ->select('kode_akun', DB::raw('MAX(nama_akun) as nama_akun'), DB::raw('SUM(total_harga) as total'))
                ->groupBy('kode_akun')
                ->get();

            $pembiayaanRows = DB::table('data_pembiayaan')
                ->where('tahun_anggaran', $tahun)
                ->where('active', 1)
                ->whereNotNull('kode_akun')
                ->where('kode_akun', '!=', '')
                ->select('tipe', 'kode_akun', DB::raw('MAX(nama_akun) as nama_akun'), DB::raw('SUM(total) as total'))
                ->groupBy('tipe', 'kode_akun')
                ->get();
        }

        // Kumpulkan semua prefix kode akun untuk lookup nama akun induk dari data_akun
        $neededCodes = ['4', '4.1', '4.2', '4.3', '5', '5.1', '5.2', '5.3', '5.4', '6', '6.1', '6.2', '6.3'];
        $collectPrefixes = function ($rows) use (&$neededCodes) {
            foreach ($rows as $row) {
                $kode = trim((string) ($row->kode_akun ?? ''));
                if ($kode === '') {
                    continue;
                }
                $parts = explode('.', $kode);
                $acc = '';
                foreach ($parts as $idx => $part) {
                    $acc = $idx === 0 ? $part : ($acc . '.' . $part);
                    $neededCodes[] = $acc;
                }
            }
        };
        $collectPrefixes($pendapatanRows);
        $collectPrefixes($belanjaRows);
        $collectPrefixes($pembiayaanRows);
        $neededCodes = array_values(array_unique($neededCodes));

        $akunNameMap = [
            '4' => 'PENDAPATAN DAERAH',
            '4.1' => 'PENDAPATAN ASLI DAERAH (PAD)',
            '4.2' => 'PENDAPATAN TRANSFER',
            '4.3' => 'LAIN-LAIN PENDAPATAN DAERAH YANG SAH',
            '5' => 'BELANJA DAERAH',
            '5.1' => 'BELANJA OPERASI',
            '5.2' => 'BELANJA MODAL',
            '5.3' => 'BELANJA TIDAK TERDUGA',
            '5.4' => 'BELANJA TRANSFER',
            '6' => 'PEMBIAYAAN DAERAH',
            '6.1' => 'PENERIMAAN PEMBIAYAAN',
            '6.2' => 'PENGELUARAN PEMBIAYAAN',
            '6.3' => 'Sisa Lebih Pembiayaan Anggaran Daerah Tahun Berkenaan (SILPA)',
        ];

        // Ambil nama akun dari data_akun (utamakan tahun_anggaran sama, fallback ke tahun lain jika belum ada)
        if (!empty($neededCodes)) {
            $fallbackAkuns = DB::table('data_akun')
                ->where('active', 1)
                ->whereIn('kode_akun', $neededCodes)
                ->select('kode_akun', 'nama_akun', 'tahun_anggaran')
                ->orderByRaw('CASE WHEN tahun_anggaran = ? THEN 1 ELSE 0 END ASC', [$tahun])
                ->get();

            foreach ($fallbackAkuns as $ak) {
                $k = trim((string) $ak->kode_akun);
                $n = trim((string) $ak->nama_akun);
                if ($k !== '' && $n !== '') {
                    $akunNameMap[$k] = $this->cleanAkunName($n, $k);
                }
            }
        }

        $buildHierarchy = function ($leafRows, string $rootCode) use (&$akunNameMap) {
            $nodes = [];
            $totalSection = 0.0;

            foreach ($leafRows as $row) {
                $kode = trim((string) ($row->kode_akun ?? ''));
                $amount = (float) ($row->total ?? 0);
                if ($kode === '' || abs($amount) < 0.0001) {
                    continue;
                }

                $parts = explode('.', $kode);
                $leafName = $this->cleanAkunName((string) ($row->nama_akun ?? ''), $kode);
                $totalSection += $amount;

                $acc = '';
                $count = count($parts);
                foreach ($parts as $idx => $part) {
                    $acc = $idx === 0 ? $part : ($acc . '.' . $part);
                    $level = $idx + 1;
                    if (!isset($nodes[$acc])) {
                        $resolvedName = $akunNameMap[$acc] ?? ($idx === $count - 1 && $leafName !== '' ? $leafName : $acc);
                        $nodes[$acc] = [
                            'kode' => $acc,
                            'uraian' => $resolvedName,
                            'level' => $level,
                            'jumlah' => 0.0,
                        ];
                    }
                    $nodes[$acc]['jumlah'] += $amount;
                }
            }

            if (empty($nodes)) {
                return ['rows' => [], 'total' => 0.0];
            }

            uksort($nodes, fn ($a, $b) => strnatcasecmp($a, $b));

            $result = [];
            foreach ($nodes as $node) {
                // Baris level 1 (4, 5, 6) pada Lampiran I tidak menampilkan angka di kolom Jumlah
                if ($node['level'] === 1) {
                    $result[] = [
                        'kode' => $node['kode'],
                        'uraian' => $node['uraian'],
                        'level' => 1,
                        'row_type' => 'section',
                        'jumlah' => null,
                    ];
                } else {
                    $result[] = [
                        'kode' => $node['kode'],
                        'uraian' => $node['uraian'],
                        'level' => $node['level'],
                        'row_type' => 'account',
                        'jumlah' => round($node['jumlah'], 2),
                    ];
                }
            }

            return ['rows' => $result, 'total' => round($totalSection, 2)];
        };

        $pendapatanData = $buildHierarchy($pendapatanRows, '4');
        $belanjaData = $buildHierarchy($belanjaRows, '5');

        $penerimaanLeaf = collect($pembiayaanRows)->filter(function ($r) {
            return strtolower((string) ($r->tipe ?? '')) === 'penerimaan' || str_starts_with((string) ($r->kode_akun ?? ''), '6.1');
        })->all();
        $pengeluaranLeaf = collect($pembiayaanRows)->filter(function ($r) {
            return strtolower((string) ($r->tipe ?? '')) === 'pengeluaran' || str_starts_with((string) ($r->kode_akun ?? ''), '6.2');
        })->all();

        $penerimaanData = $buildHierarchy($penerimaanLeaf, '6.1');
        $pengeluaranData = $buildHierarchy($pengeluaranLeaf, '6.2');

        $totalPendapatan = $pendapatanData['total'];
        $totalBelanja = $belanjaData['total'];
        $surplusDefisit = round($totalPendapatan - $totalBelanja, 2);
        $totalPenerimaan = $penerimaanData['total'];
        $totalPengeluaran = $pengeluaranData['total'];
        $pembiayaanNetto = round($totalPenerimaan - $totalPengeluaran, 2);
        $silpa = round($surplusDefisit + $pembiayaanNetto, 2);

        $rows = [];

        // Bagian 4: Pendapatan Daerah
        if (!empty($pendapatanData['rows'])) {
            foreach ($pendapatanData['rows'] as $r) {
                $rows[] = $r;
            }
            $rows[] = [
                'kode' => '',
                'uraian' => 'Jumlah Pendapatan',
                'level' => 2,
                'row_type' => 'subtotal',
                'jumlah' => $totalPendapatan,
            ];
        }

        // Bagian 5: Belanja Daerah
        if (!empty($belanjaData['rows'])) {
            foreach ($belanjaData['rows'] as $r) {
                $rows[] = $r;
            }
            $rows[] = [
                'kode' => '',
                'uraian' => 'Jumlah Belanja',
                'level' => 2,
                'row_type' => 'subtotal',
                'jumlah' => $totalBelanja,
            ];
            $rows[] = [
                'kode' => '',
                'uraian' => 'Total Surplus/(Defisit)',
                'level' => 2,
                'row_type' => 'surplus_defisit',
                'jumlah' => $surplusDefisit,
            ];
        }

        // Bagian 6: Pembiayaan Daerah
        $penerimaanRowsOut = array_values(array_filter($penerimaanData['rows'], fn ($r) => $r['level'] > 1));
        $pengeluaranRowsOut = array_values(array_filter($pengeluaranData['rows'], fn ($r) => $r['level'] > 1));

        if (!empty($penerimaanRowsOut) || !empty($pengeluaranRowsOut)) {
            $rows[] = [
                'kode' => '6',
                'uraian' => $akunNameMap['6'] ?? 'PEMBIAYAAN DAERAH',
                'level' => 1,
                'row_type' => 'section',
                'jumlah' => null,
            ];

            if (!empty($penerimaanRowsOut)) {
                foreach ($penerimaanRowsOut as $r) {
                    $rows[] = $r;
                }
                $rows[] = [
                    'kode' => '',
                    'uraian' => 'Jumlah Penerimaan Pembiayaan',
                    'level' => 2,
                    'row_type' => 'subtotal',
                    'jumlah' => $totalPenerimaan,
                ];
            }

            if (!empty($pengeluaranRowsOut)) {
                foreach ($pengeluaranRowsOut as $r) {
                    $rows[] = $r;
                }
                $rows[] = [
                    'kode' => '',
                    'uraian' => 'Jumlah Pengeluaran Pembiayaan',
                    'level' => 2,
                    'row_type' => 'subtotal',
                    'jumlah' => $totalPengeluaran,
                ];
            }

            $rows[] = [
                'kode' => '',
                'uraian' => 'Pembiayaan Netto',
                'level' => 2,
                'row_type' => 'netto',
                'jumlah' => $pembiayaanNetto,
            ];
            $rows[] = [
                'kode' => '6.3',
                'uraian' => $akunNameMap['6.3'] ?? 'Sisa Lebih Pembiayaan Anggaran Daerah Tahun Berkenaan (SILPA)',
                'level' => 2,
                'row_type' => 'silpa',
                'jumlah' => $silpa,
            ];
        }

        $sourceLabel = $postingSession
            ? "{$postingSession->nama_posting} ({$postingSession->tahap})"
            : 'Data Aktif Saat Ini (Live)';

        return [
            'meta' => [
                'tahun_anggaran' => $tahun,
                'source' => $source,
                'source_label' => $sourceLabel,
                'pemda' => 'KABUPATEN KEDIRI',
                'kabupaten_kota' => 'Kabupaten Kediri',
                'jabatan_kepala_daerah' => 'Bupati',
                'nama_kepala_daerah' => 'H. HANINDHITO HIMAWAN PRAMANA, S.H.',
                'lampiran' => 'Lampiran I',
                'judul' => 'RINGKASAN PENJABARAN APBD YANG DIKLASIFIKASI MENURUT KELOMPOK, JENIS, OBJEK, RINCIAN OBJEK PENDAPATAN, BELANJA, DAN PEMBIAYAAN',
            ],
            'summary' => [
                'total_pendapatan' => $totalPendapatan,
                'total_belanja' => $totalBelanja,
                'surplus_defisit' => $surplusDefisit,
                'total_penerimaan_pembiayaan' => $totalPenerimaan,
                'total_pengeluaran_pembiayaan' => $totalPengeluaran,
                'pembiayaan_netto' => $pembiayaanNetto,
                'silpa' => $silpa,
            ],
            'rows' => $rows,
        ];
    }

    /**
     * Ambil data Lampiran II Kelengkapan Perbup dengan filter SKPD dan paginasi agar cepat di browser.
     */
    public function getKelengkapanPerbupLampiran2(Request $request)
    {
        $tahun = (int) $request->query('tahun_anggaran', date('Y'));
        $source = trim((string) $request->query('source', 'live'));
        $kodeSkpd = trim((string) $request->query('kode_skpd', 'all'));
        $search = mb_strtolower(trim((string) $request->query('search', '')));
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(1000, max(50, (int) $request->query('per_page', 300)));

        $postingSession = null;
        if (str_starts_with($source, 'posting:')) {
            $postingId = (int) substr($source, 8);
            $postingSession = PostingSession::find($postingId);
            if (!$postingSession) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Data posting tidak ditemukan.',
                ], 404);
            }
        }

        $payload = $this->getCachedLampiran2Payload($tahun, $source, $postingSession);
        $rows = $payload['rows'];

        if ($kodeSkpd !== '' && $kodeSkpd !== 'all') {
            $rows = array_values(array_filter($rows, function ($r) use ($kodeSkpd) {
                return ($r['skpd_kode'] ?? '') === $kodeSkpd;
            }));
        }

        if ($search !== '') {
            $rows = array_values(array_filter($rows, function ($r) use ($search) {
                return str_contains(mb_strtolower((string) ($r['col_a'] ?? '')), $search)
                    || str_contains(mb_strtolower((string) ($r['col_b'] ?? '')), $search);
            }));
        }

        $totalRows = count($rows);
        $lastPage = max(1, (int) ceil($totalRows / $perPage));
        $page = min($page, $lastPage);
        $offset = ($page - 1) * $perPage;
        $pagedRows = array_slice($rows, $offset, $perPage);

        return response()->json([
            'status' => 'success',
            'data' => [
                'meta' => $payload['meta'],
                'skpd_options' => $payload['skpd_options'],
                'pagination' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total_rows' => $totalRows,
                    'last_page' => $lastPage,
                ],
                'rows' => $pagedRows,
            ],
        ], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Streaming export Lampiran II langsung dari server (Excel, Word, CSV, Print/PDF) agar cepat tanpa membebani browser.
     */
    public function exportKelengkapanPerbupLampiran2(Request $request)
    {
        $tahun = (int) $request->query('tahun_anggaran', date('Y'));
        $source = trim((string) $request->query('source', 'live'));
        $format = strtolower(trim((string) $request->query('format', 'excel')));
        $kodeSkpd = trim((string) $request->query('kode_skpd', 'all'));

        $postingSession = null;
        if (str_starts_with($source, 'posting:')) {
            $postingId = (int) substr($source, 8);
            $postingSession = PostingSession::find($postingId);
            if (!$postingSession) {
                abort(404, 'Data posting tidak ditemukan.');
            }
        }

        $payload = $this->getCachedLampiran2Payload($tahun, $source, $postingSession);
        $meta = $payload['meta'];
        $rows = $payload['rows'];

        if ($kodeSkpd !== '' && $kodeSkpd !== 'all') {
            $rows = array_values(array_filter($rows, function ($r) use ($kodeSkpd) {
                return ($r['skpd_kode'] ?? '') === $kodeSkpd;
            }));
        }

        $baseName = "Lampiran II APBD Penjabaran {$tahun}";
        $esc = fn ($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        if ($format === 'csv') {
            return response()->streamDownload(function () use ($rows) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, ['Kode Rekening', 'Uraian', 'Jumlah (Rp)', 'Dasar Hukum']);
                foreach ($rows as $r) {
                    fputcsv($out, [
                        $r['col_a'] ?? '',
                        $r['col_b'] ?? '',
                        $r['col_c'] !== null ? number_format((float) $r['col_c'], 2, '.', '') : '',
                        $r['col_d'] ?? '',
                    ]);
                }
                fclose($out);
            }, "{$baseName}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        if ($format === 'excel') {
            return response()->streamDownload(function () use ($rows, $meta, $esc) {
                echo "\xEF\xBB\xBF";
                echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">';
                echo '<head><meta charset="utf-8" /><style>';
                echo 'table { border-collapse: collapse; font-family: Arial, Calibri, sans-serif; font-size: 10pt; }';
                echo '.no-border td { border: none; padding: 2px 4px; }';
                echo '.title-cell { border: none; text-align: center; font-weight: bold; font-size: 10.5pt; padding: 3px 4px; }';
                echo 'th, td.txt, td.num { border: 1px solid #000000; padding: 4px 6px; vertical-align: top; }';
                echo 'th { background: #e2e8f0; color: #000000; font-weight: bold; text-align: center; vertical-align: middle; }';
                echo '.txt { text-align: left; mso-number-format:"\@"; white-space: normal; }';
                echo '.num { text-align: right; mso-number-format:"\#\,\#\#0\.00;\(\#\,\#\#0\.00\)"; white-space: nowrap; }';
                echo '</style></head><body>';
                echo '<table><colgroup><col width="165" /><col width="460" /><col width="170" /><col width="110" /></colgroup>';
                echo '<tr class="no-border"><td></td><td></td><td style="text-align:right;font-weight:bold;">Lampiran II :</td><td>Rancangan Peraturan Kepala Daerah</td></tr>';
                echo '<tr class="no-border"><td></td><td></td><td></td><td>Nomor : ..............................</td></tr>';
                echo '<tr class="no-border"><td></td><td></td><td></td><td>Tanggal : ..............................</td></tr>';
                echo '<tr class="no-border"><td colspan="4"></td></tr>';
                echo '<tr><td colspan="4" class="title-cell">' . $esc($meta['pemda']) . '</td></tr>';
                echo '<tr><td colspan="4" class="title-cell">RINCIAN APBD MENURUT URUSAN PEMERINTAHAN DAERAH, ORGANISASI, PROGRAM, KEGIATAN,</td></tr>';
                echo '<tr><td colspan="4" class="title-cell">SUB KEGIATAN, KELOMPOK, JENIS PENDAPATAN, BELANJA, DAN PEMBIAYAAN</td></tr>';
                echo '<tr><td colspan="4" class="title-cell">TAHUN ANGGARAN ' . $esc($meta['tahun_anggaran']) . '</td></tr>';
                echo '<thead><tr><th>Kode Rekening</th><th>Uraian</th><th>Jumlah (Rp)</th><th>Dasar Hukum</th></tr>';
                echo '<tr><th>1</th><th>2</th><th>3</th><th>4</th></tr></thead><tbody>';

                foreach ($rows as $r) {
                    $bold = !empty($r['bold']);
                    $fw = $bold ? 'bold' : 'normal';
                    $bg = ($r['row_type'] ?? '') === 'major_section' ? '#e2e8f0' : '#ffffff';
                    $colC = $r['col_c'] !== null
                        ? '<td class="num">' . number_format((float) $r['col_c'], 2, '.', '') . '</td>'
                        : '<td class="num"></td>';
                    echo '<tr style="background:' . $bg . ';font-weight:' . $fw . ';">';
                    if (($r['row_type'] ?? '') === 'major_section') {
                        echo '<td class="txt" colspan="4">' . $esc($r['col_a']) . '</td>';
                    } else {
                        echo '<td class="txt">' . $esc($r['col_a']) . '</td>';
                        echo '<td class="txt">' . $esc($r['col_b']) . '</td>';
                        echo $colC;
                        echo '<td class="txt">' . $esc($r['col_d']) . '</td>';
                    }
                    echo '</tr>';
                }

                echo '<tr class="no-border"><td colspan="4"></td></tr>';
                echo '<tr class="no-border"><td></td><td></td><td colspan="2" style="text-align:center;">' . $esc($meta['kabupaten_kota']) . ', ..............................</td></tr>';
                echo '<tr class="no-border"><td></td><td></td><td colspan="2" style="text-align:center;">' . $esc($meta['jabatan_kepala_daerah']) . '</td></tr>';
                echo '<tr class="no-border"><td colspan="4" style="height:36px;"></td></tr>';
                echo '<tr class="no-border"><td></td><td></td><td colspan="2" style="text-align:center;font-weight:bold;text-decoration:underline;">' . $esc($meta['nama_kepala_daerah']) . '</td></tr>';
                echo '</tbody></table></body></html>';
            }, "{$baseName}.xls", ['Content-Type' => 'application/vnd.ms-excel; charset=UTF-8']);
        }

        // Word (.doc) atau Print/PDF (HTML siap cetak)
        $isWord = $format === 'word';
        $renderHtml = function () use ($rows, $meta, $esc, $isWord) {
            $wordAttrs = $isWord
                ? 'xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40"'
                : '';
            $wordXml = $isWord
                ? '<!--[if gte mso 9]><xml><w:WordDocument><w:View>Print</w:View><w:Zoom>100</w:Zoom><w:DoNotOptimizeForBrowser/></w:WordDocument></xml><![endif]-->'
                : '';

            echo '<!DOCTYPE html><html ' . $wordAttrs . '><head><meta charset="utf-8" />';
            echo '<title>Lampiran II APBD Penjabaran ' . $esc($meta['tahun_anggaran']) . '</title>' . $wordXml;
            echo '<style>@page { size: A4 portrait; margin: 10mm; } body { font-family: Arial, Calibri, sans-serif; font-size: 8pt; color: #0f172a; margin: 0; padding: 6px; }';
            echo '.meta-top { width: 100%; border-collapse: collapse; margin-bottom: 8px; font-size: 8pt; } .meta-top td { border: none; padding: 1.5px 3px; }';
            echo '.doc-header { text-align: center; font-weight: bold; margin-bottom: 8px; line-height: 1.3; font-size: 9pt; }';
            echo 'table.main { width: 100%; border-collapse: collapse; font-size: 7.5pt; } table.main thead { display: table-header-group; }';
            echo 'table.main th, table.main td { border: 1px solid #334155; padding: 3px 4px; vertical-align: top; }';
            echo 'table.main th { background: #e2e8f0; color: #0f172a; font-weight: bold; text-align: center; }';
            echo '.ttd-wrap { width: 100%; margin-top: 20px; border-collapse: collapse; font-size: 8pt; page-break-inside: avoid; } .ttd-wrap td { border: none; text-align: center; padding: 2px 4px; }</style>';
            echo '</head><body>';
            echo '<table class="meta-top"><tr><td style="width:52%;"></td><td style="width:14%;font-weight:bold;text-align:right;">Lampiran II :</td><td style="width:34%;">Rancangan Peraturan Kepala Daerah</td></tr>';
            echo '<tr><td></td><td></td><td>Nomor : ..............................</td></tr><tr><td></td><td></td><td>Tanggal : ..............................</td></tr></table>';
            echo '<div class="doc-header"><div>' . $esc($meta['pemda']) . '</div><div>RINCIAN APBD MENURUT URUSAN PEMERINTAHAN DAERAH, ORGANISASI, PROGRAM, KEGIATAN,</div><div>SUB KEGIATAN, KELOMPOK, JENIS PENDAPATAN, BELANJA, DAN PEMBIAYAAN</div><div>TAHUN ANGGARAN ' . $esc($meta['tahun_anggaran']) . '</div></div>';
            echo '<table class="main"><colgroup><col style="width:18%;" /><col style="width:50%;" /><col style="width:20%;" /><col style="width:12%;" /></colgroup>';
            echo '<thead><tr><th>Kode Rekening</th><th>Uraian</th><th>Jumlah (Rp)</th><th>Dasar Hukum</th></tr><tr><th>1</th><th>2</th><th>3</th><th>4</th></tr></thead><tbody>';

            foreach ($rows as $r) {
                $fw = !empty($r['bold']) ? 'bold' : 'normal';
                $bg = ($r['row_type'] ?? '') === 'major_section' ? '#e2e8f0' : '#ffffff';
                echo '<tr style="background:' . $bg . ';font-weight:' . $fw . ';">';
                if (($r['row_type'] ?? '') === 'major_section') {
                    echo '<td colspan="4">' . $esc($r['col_a']) . '</td>';
                } else {
                    $numFormatted = '';
                    if ($r['col_c'] !== null) {
                        $val = (float) $r['col_c'];
                        $abs = number_format(abs($val), 2, ',', '.');
                        $numFormatted = $val < 0 ? "({$abs})" : $abs;
                    }
                    echo '<td style="white-space:nowrap;">' . $esc($r['col_a']) . '</td>';
                    echo '<td>' . $esc($r['col_b']) . '</td>';
                    echo '<td style="text-align:right;white-space:nowrap;">' . $esc($numFormatted) . '</td>';
                    echo '<td>' . $esc($r['col_d']) . '</td>';
                }
                echo '</tr>';
            }

            echo '</tbody></table>';
            echo '<table class="ttd-wrap"><tr><td style="width:52%;"></td><td style="width:48%;">' . $esc($meta['kabupaten_kota']) . ', ..............................</td></tr>';
            echo '<tr><td></td><td>' . $esc($meta['jabatan_kepala_daerah']) . '</td></tr><tr><td colspan="2" style="height:44px;"></td></tr>';
            echo '<tr><td></td><td style="font-weight:bold;text-decoration:underline;">' . $esc($meta['nama_kepala_daerah']) . '</td></tr></table>';
            if (!$isWord) {
                echo '<script>window.addEventListener("load", function(){ setTimeout(function(){ window.print(); }, 300); });</script>';
            }
            echo '</body></html>';
        };

        if ($isWord) {
            return response()->streamDownload($renderHtml, "{$baseName}.doc", [
                'Content-Type' => 'application/msword; charset=UTF-8',
            ]);
        }

        return response()->stream($renderHtml, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
        ]);
    }

    protected function getCachedLampiran2Payload(int $tahun, string $source, ?PostingSession $postingSession): array
    {
        $ver = ($source === 'live') ? SystemLogService::getCacheVersion() : 'static';
        $cacheKey = 'laporan_kelengkapan_perbup_l2_v1:' . md5("{$ver}|{$tahun}|{$source}");
        $ttl = ($ver === 'static') ? now()->addHours(12) : now()->addMinutes(30);

        return $this->rememberReportCache($cacheKey, $ttl, function () use ($tahun, $source, $postingSession) {
            return $this->buildLampiran2Payload($tahun, $source, $postingSession);
        });
    }

    protected function buildLampiran2Payload(int $tahun, string $source, ?PostingSession $postingSession): array
    {
        if ($postingSession) {
            $postingId = $postingSession->id;
            $pendapatanRows = DB::table('posting_pendapatan')
                ->where('posting_id', $postingId)
                ->whereNotNull('kode_akun')
                ->where('kode_akun', '!=', '')
                ->select('kode_akun', DB::raw('MAX(nama_akun) as nama_akun'), DB::raw('SUM(total) as total'))
                ->groupBy('kode_akun')
                ->get();

            $subKegRows = DB::table('posting_sub_keg_bl')
                ->where('posting_id', $postingId)
                ->select(
                    'kode_sbl',
                    'kode_skpd',
                    'nama_skpd',
                    'kode_sub_skpd',
                    'nama_sub_skpd',
                    'kode_bidang_urusan',
                    'nama_bidang_urusan',
                    'kode_program',
                    'nama_program',
                    'kode_giat',
                    'nama_giat',
                    'kode_sub_giat',
                    'nama_sub_giat',
                    'indikator'
                )
                ->get();

            $rkaRows = DB::table('posting_rka')
                ->where('posting_id', $postingId)
                ->whereNotNull('kode_akun')
                ->where('kode_akun', '!=', '')
                ->select('kode_sbl', 'kode_akun', DB::raw('MAX(nama_akun) as nama_akun'), DB::raw('SUM(total_harga) as total'))
                ->groupBy('kode_sbl', 'kode_akun')
                ->get();

            $capaianRows = DB::table('posting_capaian_prog')
                ->where('posting_id', $postingId)
                ->select('kode_sbl', 'capaianteks')
                ->get();

            $indikatorRows = DB::table('posting_indikator')
                ->where('posting_id', $postingId)
                ->select('kode_sbl', 'tipe', 'outputteks', 'tolok_ukur_sub')
                ->get();

            $pembiayaanRows = DB::table('posting_pembiayaan')
                ->where('posting_id', $postingId)
                ->whereNotNull('kode_akun')
                ->where('kode_akun', '!=', '')
                ->select('tipe', 'kode_akun', DB::raw('MAX(nama_akun) as nama_akun'), DB::raw('SUM(total) as total'))
                ->groupBy('tipe', 'kode_akun')
                ->get();
        } else {
            $pendapatanRows = DB::table('data_pendapatan')
                ->where('tahun_anggaran', $tahun)
                ->where('active', 1)
                ->whereNotNull('kode_akun')
                ->where('kode_akun', '!=', '')
                ->select('kode_akun', DB::raw('MAX(nama_akun) as nama_akun'), DB::raw('SUM(total) as total'))
                ->groupBy('kode_akun')
                ->get();

            $subKegRows = DB::table('data_sub_keg_bl')
                ->where('tahun_anggaran', $tahun)
                ->where('active', 1)
                ->select(
                    'kode_sbl',
                    'kode_skpd',
                    'nama_skpd',
                    'kode_sub_skpd',
                    'nama_sub_skpd',
                    'kode_bidang_urusan',
                    'nama_bidang_urusan',
                    'kode_program',
                    'nama_program',
                    'kode_giat',
                    'nama_giat',
                    'kode_sub_giat',
                    'nama_sub_giat',
                    'indikator'
                )
                ->get();

            $rkaRows = DB::table('data_rka')
                ->where('tahun_anggaran', $tahun)
                ->where('active', 1)
                ->whereNotNull('kode_akun')
                ->where('kode_akun', '!=', '')
                ->select('kode_sbl', 'kode_akun', DB::raw('MAX(nama_akun) as nama_akun'), DB::raw('SUM(total_harga) as total'))
                ->groupBy('kode_sbl', 'kode_akun')
                ->get();

            $capaianRows = DB::table('data_capaian_prog_sub_keg')
                ->where('tahun_anggaran', $tahun)
                ->where('active', 1)
                ->select('kode_sbl', 'capaianteks')
                ->get();

            $indikatorRows = DB::table('data_sub_keg_indikator')
                ->where('tahun_anggaran', $tahun)
                ->where('active', 1)
                ->select('kode_sbl', 'tipe', 'outputteks', 'tolok_ukur_sub')
                ->get();

            $pembiayaanRows = DB::table('data_pembiayaan')
                ->where('tahun_anggaran', $tahun)
                ->where('active', 1)
                ->whereNotNull('kode_akun')
                ->where('kode_akun', '!=', '')
                ->select('tipe', 'kode_akun', DB::raw('MAX(nama_akun) as nama_akun'), DB::raw('SUM(total) as total'))
                ->groupBy('tipe', 'kode_akun')
                ->get();
        }

        // Lookup nama akun induk dari data_akun
        $neededCodes = ['4', '4.1', '4.2', '4.3', '5', '5.1', '5.2', '5.3', '5.4', '6', '6.1', '6.2'];
        $collectPrefixes = function ($list) use (&$neededCodes) {
            foreach ($list as $item) {
                $kode = trim((string) ($item->kode_akun ?? ''));
                if ($kode === '') {
                    continue;
                }
                $acc = '';
                foreach (explode('.', $kode) as $idx => $part) {
                    $acc = $idx === 0 ? $part : ($acc . '.' . $part);
                    $neededCodes[] = $acc;
                }
            }
        };
        $collectPrefixes($pendapatanRows);
        $collectPrefixes($rkaRows);
        $collectPrefixes($pembiayaanRows);
        $neededCodes = array_values(array_unique($neededCodes));

        $akunNameMap = [
            '4' => 'PENDAPATAN DAERAH',
            '4.1' => 'PENDAPATAN ASLI DAERAH (PAD)',
            '4.2' => 'PENDAPATAN TRANSFER',
            '4.3' => 'LAIN-LAIN PENDAPATAN DAERAH YANG SAH',
            '5' => 'BELANJA DAERAH',
            '5.1' => 'BELANJA OPERASI',
            '5.2' => 'BELANJA MODAL',
            '5.3' => 'BELANJA TIDAK TERDUGA',
            '5.4' => 'BELANJA TRANSFER',
            '6' => 'PEMBIAYAAN DAERAH',
            '6.1' => 'PENERIMAAN PEMBIAYAAN',
            '6.2' => 'PENGELUARAN PEMBIAYAAN',
        ];

        if (!empty($neededCodes)) {
            foreach (array_chunk($neededCodes, 1000) as $chunk) {
                $akuns = DB::table('data_akun')
                    ->where('active', 1)
                    ->whereIn('kode_akun', $chunk)
                    ->select('kode_akun', 'nama_akun', 'tahun_anggaran')
                    ->orderByRaw('CASE WHEN tahun_anggaran = ? THEN 1 ELSE 0 END ASC', [$tahun])
                    ->get();
                foreach ($akuns as $ak) {
                    $k = trim((string) $ak->kode_akun);
                    $n = trim((string) $ak->nama_akun);
                    if ($k !== '' && $n !== '') {
                        $akunNameMap[$k] = $this->cleanAkunName($n, $k);
                    }
                }
            }
        }

        // Helper bangun hierarki akun Pendapatan / Pembiayaan (dengan angka di semua level)
        $buildFlatAccountRows = function ($leafRows) use (&$akunNameMap) {
            $nodes = [];
            foreach ($leafRows as $row) {
                $kode = trim((string) ($row->kode_akun ?? ''));
                $amount = (float) ($row->total ?? 0);
                if ($kode === '' || abs($amount) < 0.0001) {
                    continue;
                }
                $parts = explode('.', $kode);
                $leafName = $this->cleanAkunName((string) ($row->nama_akun ?? ''), $kode);
                $acc = '';
                $cnt = count($parts);
                foreach ($parts as $idx => $part) {
                    $acc = $idx === 0 ? $part : ($acc . '.' . $part);
                    $level = $idx + 1;
                    if (!isset($nodes[$acc])) {
                        $nodes[$acc] = [
                            'kode' => $acc,
                            'uraian' => $akunNameMap[$acc] ?? ($idx === $cnt - 1 && $leafName !== '' ? $leafName : $acc),
                            'level' => $level,
                            'jumlah' => 0.0,
                        ];
                    }
                    $nodes[$acc]['jumlah'] += $amount;
                }
            }
            uksort($nodes, fn ($a, $b) => strnatcasecmp($a, $b));
            return array_values($nodes);
        };

        $rows = [];

        // 1. BAGIAN PENDAPATAN DAERAH
        $pendNodes = $buildFlatAccountRows($pendapatanRows);
        if (!empty($pendNodes)) {
            $rows[] = [
                'col_a' => 'PENDAPATAN DAERAH',
                'col_b' => '',
                'col_c' => null,
                'col_d' => '',
                'row_type' => 'major_section',
                'bold' => true,
                'skpd_kode' => '',
            ];
            foreach ($pendNodes as $n) {
                $rows[] = [
                    'col_a' => $n['kode'],
                    'col_b' => $n['uraian'],
                    'col_c' => round($n['jumlah'], 2),
                    'col_d' => '',
                    'row_type' => 'account',
                    'bold' => $n['level'] <= 4,
                    'skpd_kode' => '',
                ];
            }
        }

        // 2. BAGIAN BELANJA DAERAH
        $urusanLabels = [
            '1' => 'URUSAN PEMERINTAHAN WAJIB YANG BERKAITAN DENGAN PELAYANAN DASAR',
            '2' => 'URUSAN PEMERINTAHAN WAJIB YANG TIDAK BERKAITAN DENGAN PELAYANAN DASAR',
            '3' => 'URUSAN PEMERINTAHAN PILIHAN',
            '4' => 'UNSUR PENDUKUNG URUSAN PEMERINTAHAN',
            '5' => 'UNSUR PENUNJANG URUSAN PEMERINTAHAN',
            '6' => 'UNSUR PENGAWASAN URUSAN PEMERINTAHAN',
            '7' => 'UNSUR KEWILAYAHAN',
            '8' => 'UNSUR PEMERINTAHAN UMUM',
        ];

        $capaianBySbl = [];
        foreach ($capaianRows as $c) {
            $sbl = (string) ($c->kode_sbl ?? '');
            $txt = trim((string) ($c->capaianteks ?? ''));
            if ($sbl !== '' && $txt !== '') {
                $capaianBySbl[$sbl][] = $txt;
            }
        }

        $kegIndikatorBySbl = [];
        $subIndikatorBySbl = [];
        foreach ($indikatorRows as $ind) {
            $sbl = (string) ($ind->kode_sbl ?? '');
            if ($sbl === '') {
                continue;
            }
            $txt = trim((string) ($ind->outputteks ?: $ind->tolok_ukur_sub ?: ''));
            if ($txt === '') {
                continue;
            }
            if (strtolower((string) ($ind->tipe ?? '')) === 'kegiatan') {
                $kegIndikatorBySbl[$sbl][] = $txt;
            } else {
                $subIndikatorBySbl[$sbl][] = $txt;
            }
        }

        $rkaBySbl = [];
        foreach ($rkaRows as $rka) {
            $sbl = (string) ($rka->kode_sbl ?? '');
            if ($sbl === '') {
                continue;
            }
            $rkaBySbl[$sbl][] = $rka;
        }

        // Susun pohon Belanja: Urusan -> Bidang Urusan -> SKPD -> Sub SKPD -> Program -> Kegiatan -> Sub Kegiatan -> RKA
        $tree = [];
        $skpdOptionsMap = [];

        foreach ($subKegRows as $sk) {
            $sbl = (string) ($sk->kode_sbl ?? '');
            $rkaList = $rkaBySbl[$sbl] ?? [];
            if (empty($rkaList)) {
                continue;
            }

            $kodeSkpd = trim((string) ($sk->kode_skpd ?? ''));
            $namaSkpd = trim((string) ($sk->nama_skpd ?? ''));
            $kodeSubSkpd = trim((string) ($sk->kode_sub_skpd ?: $kodeSkpd));
            $namaSubSkpd = trim((string) ($sk->nama_sub_skpd ?: $namaSkpd));

            if ($kodeSkpd !== '') {
                $skpdOptionsMap[$kodeSkpd] = [
                    'kode_skpd' => $kodeSkpd,
                    'nama_skpd' => $namaSkpd,
                ];
            }

            // Ekstrak Bidang Urusan dari nama_bidang_urusan (misal "1.01 URUSAN PEMERINTAHAN BIDANG PENDIDIKAN") atau kode_skpd
            $rawBidang = trim((string) ($sk->nama_bidang_urusan ?? ''));
            $kodeBidang = trim((string) ($sk->kode_bidang_urusan ?? ''));
            if ($kodeBidang === '' && preg_match('/^(\d+\.\d{2})\s+(.+)$/', $rawBidang, $m)) {
                $kodeBidang = $m[1];
            }
            if ($kodeBidang === '' && preg_match('/^(\d+\.\d{2})\./', $kodeSkpd, $m)) {
                $kodeBidang = $m[1];
            }
            if ($kodeBidang === '') {
                $kodeBidang = '0.00';
            }
            $bidangLabel = $rawBidang !== '' ? $rawBidang : $kodeBidang;

            $urusanKode = explode('.', $kodeBidang)[0] ?: '0';
            $urusanText = $urusanKode . ' ' . ($urusanLabels[$urusanKode] ?? 'URUSAN PEMERINTAHAN');

            // Normalisasi kode Program / Kegiatan / Sub Kegiatan (ganti X.XX dengan kodeBidang)
            $normCode = function (string $code) use ($kodeBidang) {
                $c = trim($code);
                if (str_starts_with(strtoupper($c), 'X.XX')) {
                    return $kodeBidang . substr($c, 4);
                }
                return $c;
            };
            $stripPrefix = function (string $name, string $rawCode, string $normedCode) {
                $t = trim($name);
                foreach ([$normedCode, $rawCode] as $p) {
                    if ($p !== '' && str_starts_with($t, $p . ' ')) {
                        return trim(substr($t, strlen($p)));
                    }
                }
                return $t;
            };

            $kodeProg = $normCode((string) ($sk->kode_program ?? ''));
            $namaProg = $stripPrefix((string) ($sk->nama_program ?? ''), (string) ($sk->kode_program ?? ''), $kodeProg);

            $kodeGiat = $normCode((string) ($sk->kode_giat ?? ''));
            $namaGiat = $stripPrefix((string) ($sk->nama_giat ?? ''), (string) ($sk->kode_giat ?? ''), $kodeGiat);

            $kodeSubGiat = $normCode((string) ($sk->kode_sub_giat ?? ''));
            $namaSubGiat = $stripPrefix((string) ($sk->nama_sub_giat ?? ''), (string) ($sk->kode_sub_giat ?? ''), $kodeSubGiat);

            if (!isset($tree[$urusanKode])) {
                $tree[$urusanKode] = ['label' => $urusanText, 'bidangs' => []];
            }
            if (!isset($tree[$urusanKode]['bidangs'][$kodeBidang])) {
                $tree[$urusanKode]['bidangs'][$kodeBidang] = ['label' => $bidangLabel, 'skpds' => []];
            }
            if (!isset($tree[$urusanKode]['bidangs'][$kodeBidang]['skpds'][$kodeSkpd])) {
                $tree[$urusanKode]['bidangs'][$kodeBidang]['skpds'][$kodeSkpd] = [
                    'kode' => $kodeSkpd,
                    'label' => trim($kodeSkpd . ' ' . $namaSkpd),
                    'units' => [],
                ];
            }
            if (!isset($tree[$urusanKode]['bidangs'][$kodeBidang]['skpds'][$kodeSkpd]['units'][$kodeSubSkpd])) {
                $tree[$urusanKode]['bidangs'][$kodeBidang]['skpds'][$kodeSkpd]['units'][$kodeSubSkpd] = [
                    'label' => trim($kodeSubSkpd . ' ' . $namaSubSkpd),
                    'programs' => [],
                ];
            }

            $unitRef = &$tree[$urusanKode]['bidangs'][$kodeBidang]['skpds'][$kodeSkpd]['units'][$kodeSubSkpd];
            if (!isset($unitRef['programs'][$kodeProg])) {
                $unitRef['programs'][$kodeProg] = [
                    'label' => trim($kodeProg . ' ' . $namaProg),
                    'indikators' => [],
                    'kegiatans' => [],
                ];
            }
            foreach (($capaianBySbl[$sbl] ?? []) as $capTxt) {
                $unitRef['programs'][$kodeProg]['indikators'][$capTxt] = true;
            }

            $progRef = &$unitRef['programs'][$kodeProg];
            if (!isset($progRef['kegiatans'][$kodeGiat])) {
                $progRef['kegiatans'][$kodeGiat] = [
                    'label' => trim($kodeGiat . ' ' . $namaGiat),
                    'indikators' => [],
                    'sub_kegiatans' => [],
                ];
            }
            foreach (($kegIndikatorBySbl[$sbl] ?? []) as $kegInd) {
                $progRef['kegiatans'][$kodeGiat]['indikators'][$kegInd] = true;
            }

            $subInds = $subIndikatorBySbl[$sbl] ?? [];
            if (empty($subInds) && trim((string) ($sk->indikator ?? '')) !== '') {
                $subInds = [trim((string) $sk->indikator)];
            }

            $progRef['kegiatans'][$kodeGiat]['sub_kegiatans'][$kodeSubGiat . '|' . $sbl] = [
                'kode' => $kodeSubGiat,
                'label' => trim($kodeSubGiat . ' ' . $namaSubGiat),
                'indikators' => array_values(array_unique($subInds)),
                'rka' => $rkaList,
            ];
            unset($unitRef, $progRef);
        }

        if (!empty($tree)) {
            $rows[] = [
                'col_a' => 'BELANJA DAERAH',
                'col_b' => '',
                'col_c' => null,
                'col_d' => '',
                'row_type' => 'major_section',
                'bold' => true,
                'skpd_kode' => '',
            ];

            uksort($tree, fn ($a, $b) => strnatcasecmp($a, $b));
            foreach ($tree as $urusan) {
                $bidangs = $urusan['bidangs'];
                uksort($bidangs, fn ($a, $b) => strnatcasecmp($a, $b));
                $urusanEmitted = false;

                foreach ($bidangs as $bidang) {
                    $skpds = $bidang['skpds'];
                    uksort($skpds, fn ($a, $b) => strnatcasecmp($a, $b));
                    $bidangEmitted = false;

                    foreach ($skpds as $skpdNode) {
                        $sKode = $skpdNode['kode'];
                        if (!$urusanEmitted) {
                            $rows[] = ['col_a' => 'Urusan Pemerintahan', 'col_b' => $urusan['label'], 'col_c' => null, 'col_d' => '', 'row_type' => 'meta', 'bold' => true, 'skpd_kode' => $sKode];
                            $urusanEmitted = true;
                        }
                        if (!$bidangEmitted) {
                            $rows[] = ['col_a' => 'Bidang Urusan', 'col_b' => $bidang['label'], 'col_c' => null, 'col_d' => '', 'row_type' => 'meta', 'bold' => true, 'skpd_kode' => $sKode];
                            $bidangEmitted = true;
                        }
                        $rows[] = ['col_a' => 'Organisasi', 'col_b' => $skpdNode['label'], 'col_c' => null, 'col_d' => '', 'row_type' => 'meta', 'bold' => true, 'skpd_kode' => $sKode];

                        $units = $skpdNode['units'];
                        uksort($units, fn ($a, $b) => strnatcasecmp($a, $b));
                        foreach ($units as $unitNode) {
                            $rows[] = ['col_a' => 'Unit Organisasi', 'col_b' => $unitNode['label'], 'col_c' => null, 'col_d' => '', 'row_type' => 'meta', 'bold' => true, 'skpd_kode' => $sKode];

                            $progs = $unitNode['programs'];
                            uksort($progs, fn ($a, $b) => strnatcasecmp($a, $b));
                            foreach ($progs as $progNode) {
                                $rows[] = ['col_a' => 'Program', 'col_b' => $progNode['label'], 'col_c' => null, 'col_d' => '', 'row_type' => 'meta', 'bold' => true, 'skpd_kode' => $sKode];
                                foreach (array_keys($progNode['indikators']) as $capTxt) {
                                    $rows[] = ['col_a' => 'Indikator Hasil', 'col_b' => $capTxt, 'col_c' => null, 'col_d' => '', 'row_type' => 'indikator', 'bold' => false, 'skpd_kode' => $sKode];
                                }

                                $kegs = $progNode['kegiatans'];
                                uksort($kegs, fn ($a, $b) => strnatcasecmp($a, $b));
                                foreach ($kegs as $kegNode) {
                                    $rows[] = ['col_a' => 'Kegiatan', 'col_b' => $kegNode['label'], 'col_c' => null, 'col_d' => '', 'row_type' => 'meta', 'bold' => true, 'skpd_kode' => $sKode];
                                    foreach (array_keys($kegNode['indikators']) as $kegInd) {
                                        $rows[] = ['col_a' => 'Indikator Keluaran', 'col_b' => $kegInd, 'col_c' => null, 'col_d' => '', 'row_type' => 'indikator', 'bold' => false, 'skpd_kode' => $sKode];
                                    }

                                    $subs = $kegNode['sub_kegiatans'];
                                    uksort($subs, fn ($a, $b) => strnatcasecmp($a, $b));
                                    foreach ($subs as $subNode) {
                                        $rows[] = ['col_a' => 'Sub Kegiatan', 'col_b' => $subNode['label'], 'col_c' => null, 'col_d' => '', 'row_type' => 'meta', 'bold' => true, 'skpd_kode' => $sKode];
                                        foreach ($subNode['indikators'] as $subInd) {
                                            $rows[] = ['col_a' => 'Indikator Keluaran', 'col_b' => $subInd, 'col_c' => null, 'col_d' => '', 'row_type' => 'indikator', 'bold' => false, 'skpd_kode' => $sKode];
                                        }

                                        // Bangun hierarki akun belanja (5 -> 5.1 -> ... -> 5.x.xx.xx.xxx.xxxxx)
                                        $akunNodes = [];
                                        foreach ($subNode['rka'] as $rka) {
                                            $kodeAkun = trim((string) ($rka->kode_akun ?? ''));
                                            $amt = (float) ($rka->total ?? 0);
                                            if ($kodeAkun === '' || abs($amt) < 0.0001) {
                                                continue;
                                            }
                                            $parts = explode('.', $kodeAkun);
                                            $leafName = $this->cleanAkunName((string) ($rka->nama_akun ?? ''), $kodeAkun);
                                            $acc = '';
                                            $cnt = count($parts);
                                            foreach ($parts as $idx => $part) {
                                                $acc = $idx === 0 ? $part : ($acc . '.' . $part);
                                                $lvl = $idx + 1;
                                                if (!isset($akunNodes[$acc])) {
                                                    $akunNodes[$acc] = [
                                                        'kode' => $acc,
                                                        'uraian' => $akunNameMap[$acc] ?? ($idx === $cnt - 1 && $leafName !== '' ? $leafName : $acc),
                                                        'level' => $lvl,
                                                        'jumlah' => $lvl === $cnt ? $amt : null,
                                                    ];
                                                } elseif ($lvl === $cnt) {
                                                    $akunNodes[$acc]['jumlah'] = ($akunNodes[$acc]['jumlah'] ?? 0) + $amt;
                                                }
                                            }
                                        }
                                        uksort($akunNodes, fn ($a, $b) => strnatcasecmp($a, $b));
                                        foreach ($akunNodes as $an) {
                                            $rows[] = [
                                                'col_a' => $an['kode'],
                                                'col_b' => $an['uraian'],
                                                'col_c' => $an['jumlah'] !== null ? round($an['jumlah'], 2) : null,
                                                'col_d' => '',
                                                'row_type' => 'account',
                                                'bold' => $an['level'] <= 5,
                                                'skpd_kode' => $sKode,
                                            ];
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        // 3. BAGIAN PEMBIAYAAN DAERAH
        $pembNodes = $buildFlatAccountRows($pembiayaanRows);
        if (!empty($pembNodes)) {
            $rows[] = [
                'col_a' => 'PEMBIAYAAN DAERAH',
                'col_b' => '',
                'col_c' => null,
                'col_d' => '',
                'row_type' => 'major_section',
                'bold' => true,
                'skpd_kode' => '',
            ];
            foreach ($pembNodes as $n) {
                $rows[] = [
                    'col_a' => $n['kode'],
                    'col_b' => $n['uraian'],
                    'col_c' => $n['level'] === 1 ? null : round($n['jumlah'], 2),
                    'col_d' => '',
                    'row_type' => 'account',
                    'bold' => $n['level'] <= 4,
                    'skpd_kode' => '',
                ];
            }
        }

        $skpdOptions = array_values($skpdOptionsMap);
        usort($skpdOptions, fn ($a, $b) => strnatcasecmp($a['kode_skpd'], $b['kode_skpd']));

        $sourceLabel = $postingSession
            ? "{$postingSession->nama_posting} ({$postingSession->tahap})"
            : 'Data Aktif Saat Ini (Live)';

        return [
            'meta' => [
                'tahun_anggaran' => $tahun,
                'source' => $source,
                'source_label' => $sourceLabel,
                'pemda' => 'KABUPATEN KEDIRI',
                'kabupaten_kota' => 'Kabupaten Kediri',
                'jabatan_kepala_daerah' => 'Bupati',
                'nama_kepala_daerah' => 'H. HANINDHITO HIMAWAN PRAMANA, S.H.',
            ],
            'skpd_options' => $skpdOptions,
            'rows' => $rows,
        ];
    }

    /**
     * Ambil data Lampiran IIIa Kelengkapan Perbup (Hibah Berupa Uang).
     */
    public function getKelengkapanPerbupLampiran3a(Request $request)
    {
        $tahun = (int) $request->query('tahun_anggaran', date('Y'));
        $source = trim((string) $request->query('source', 'live'));

        $postingSession = null;
        if (str_starts_with($source, 'posting:')) {
            $postingId = (int) substr($source, 8);
            $postingSession = PostingSession::find($postingId);
            if (!$postingSession) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Data posting tidak ditemukan.',
                ], 404);
            }
        }

        $ver = ($source === 'live') ? SystemLogService::getCacheVersion() : 'static';
        $cacheKey = 'laporan_kelengkapan_perbup_l3a_v1:' . md5("{$ver}|{$tahun}|{$source}");
        $ttl = ($ver === 'static') ? now()->addHours(12) : now()->addMinutes(30);

        $payload = $this->rememberReportCache($cacheKey, $ttl, function () use ($tahun, $source, $postingSession) {
            return $this->buildLampiran3aPayload($tahun, $source, $postingSession);
        });

        return response()->json([
            'status' => 'success',
            'data' => $payload,
        ], 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Streaming export Lampiran IIIa (Excel, Word, CSV, Print/PDF).
     */
    public function exportKelengkapanPerbupLampiran3a(Request $request)
    {
        $tahun = (int) $request->query('tahun_anggaran', date('Y'));
        $source = trim((string) $request->query('source', 'live'));
        $format = strtolower(trim((string) $request->query('format', 'excel')));

        $postingSession = null;
        if (str_starts_with($source, 'posting:')) {
            $postingId = (int) substr($source, 8);
            $postingSession = PostingSession::find($postingId);
            if (!$postingSession) {
                abort(404, 'Data posting tidak ditemukan.');
            }
        }

        $ver = ($source === 'live') ? SystemLogService::getCacheVersion() : 'static';
        $cacheKey = 'laporan_kelengkapan_perbup_l3a_v1:' . md5("{$ver}|{$tahun}|{$source}");
        $ttl = ($ver === 'static') ? now()->addHours(12) : now()->addMinutes(30);

        $payload = $this->rememberReportCache($cacheKey, $ttl, function () use ($tahun, $source, $postingSession) {
            return $this->buildLampiran3aPayload($tahun, $source, $postingSession);
        });

        $meta = $payload['meta'];
        $rows = $payload['rows'];
        $baseName = "Lampiran IIIa APBD Penjabaran {$tahun}";
        $esc = fn ($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        if ($format === 'csv') {
            return response()->streamDownload(function () use ($rows) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, ['No', 'Nama Penerima', 'Alamat Penerima', 'Jumlah (Rp)']);
                foreach ($rows as $r) {
                    $type = $r['row_type'] ?? 'item';
                    if ($type === 'skpd' || $type === 'sub_kegiatan') {
                        fputcsv($out, ['', $r['uraian'] ?? '', '', '']);
                    } elseif ($type === 'subtotal_sub' || $type === 'subtotal_skpd') {
                        fputcsv($out, [$r['label'] ?? '', '', '', number_format((float) ($r['jumlah'] ?? 0), 2, '.', '')]);
                    } else {
                        fputcsv($out, [
                            $r['no'] ?? '',
                            $r['nama_penerima'] ?? '',
                            $r['alamat'] ?? '',
                            number_format((float) ($r['jumlah'] ?? 0), 2, '.', ''),
                        ]);
                    }
                }
                fclose($out);
            }, "{$baseName}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        if ($format === 'excel') {
            return response()->streamDownload(function () use ($rows, $meta, $esc) {
                echo "\xEF\xBB\xBF";
                echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">';
                echo '<head><meta charset="utf-8" /><style>';
                echo 'table { border-collapse: collapse; font-family: Arial, Calibri, sans-serif; font-size: 10pt; }';
                echo '.no-border td { border: none; padding: 2px 4px; }';
                echo '.title-cell { border: none; text-align: center; font-weight: bold; font-size: 10.5pt; padding: 3px 4px; }';
                echo 'th, td.txt, td.num, td.ctr { border: 1px solid #000000; padding: 4px 6px; vertical-align: top; }';
                echo 'th { background: #e2e8f0; color: #000000; font-weight: bold; text-align: center; vertical-align: middle; }';
                echo '.txt { text-align: left; mso-number-format:"\@"; white-space: normal; }';
                echo '.ctr { text-align: center; mso-number-format:"\@"; }';
                echo '.num { text-align: right; mso-number-format:"\#\,\#\#0\.00;\(\#\,\#\#0\.00\)"; white-space: nowrap; }';
                echo '</style></head><body>';
                echo '<table><colgroup><col width="65" /><col width="320" /><col width="280" /><col width="160" /></colgroup>';
                echo '<tr class="no-border"><td></td><td></td><td style="text-align:right;font-weight:bold;">Lampiran IIIa :</td><td>Rancangan Peraturan Kepala Daerah</td></tr>';
                echo '<tr class="no-border"><td></td><td></td><td></td><td>Nomor : ..............................</td></tr>';
                echo '<tr class="no-border"><td></td><td></td><td></td><td>Tanggal : ..............................</td></tr>';
                echo '<tr class="no-border"><td colspan="4"></td></tr>';
                echo '<tr><td colspan="4" class="title-cell">' . $esc($meta['pemda']) . '</td></tr>';
                echo '<tr><td colspan="4" class="title-cell">DAFTAR NAMA PENERIMA, ALAMAT DAN BESARAN</td></tr>';
                echo '<tr><td colspan="4" class="title-cell">ALOKASI HIBAH BERUPA UANG YANG DITERIMA SERTA SKPD PEMBERI HIBAH</td></tr>';
                echo '<tr><td colspan="4" class="title-cell">TAHUN ANGGARAN ' . $esc($meta['tahun_anggaran']) . '</td></tr>';
                echo '<tr class="no-border"><td colspan="4" style="font-weight:bold;padding-top:6px;">Hibah Berupa Uang</td></tr>';
                echo '<thead><tr><th>No</th><th>Nama Penerima</th><th>Alamat Penerima</th><th>Jumlah (Rp)</th></tr></thead><tbody>';

                foreach ($rows as $r) {
                    $type = $r['row_type'] ?? 'item';
                    if ($type === 'skpd') {
                        echo '<tr style="background:#e2e8f0;font-weight:bold;"><td class="txt"></td><td class="txt" colspan="2">' . $esc($r['uraian']) . '</td><td class="num"></td></tr>';
                    } elseif ($type === 'sub_kegiatan') {
                        echo '<tr style="background:#f8fafc;font-weight:bold;"><td class="txt"></td><td class="txt" colspan="2">' . $esc($r['uraian']) . '</td><td class="num"></td></tr>';
                    } elseif ($type === 'subtotal_sub' || $type === 'subtotal_skpd') {
                        $bg = $type === 'subtotal_skpd' ? '#e2e8f0' : '#f1f5f9';
                        echo '<tr style="background:' . $bg . ';font-weight:bold;"><td class="txt" colspan="3">' . $esc($r['label']) . '</td><td class="num">' . number_format((float) $r['jumlah'], 2, '.', '') . '</td></tr>';
                    } else {
                        echo '<tr><td class="ctr">' . $esc($r['no']) . '</td><td class="txt">' . $esc($r['nama_penerima']) . '</td><td class="txt">' . $esc($r['alamat']) . '</td><td class="num">' . number_format((float) $r['jumlah'], 2, '.', '') . '</td></tr>';
                    }
                }

                echo '<tr class="no-border"><td colspan="4"></td></tr>';
                echo '<tr class="no-border"><td></td><td></td><td colspan="2" style="text-align:center;">' . $esc($meta['kabupaten_kota']) . ', ..............................</td></tr>';
                echo '<tr class="no-border"><td></td><td></td><td colspan="2" style="text-align:center;">' . $esc($meta['jabatan_kepala_daerah']) . '</td></tr>';
                echo '<tr class="no-border"><td colspan="4" style="height:36px;"></td></tr>';
                echo '<tr class="no-border"><td></td><td></td><td colspan="2" style="text-align:center;font-weight:bold;text-decoration:underline;">' . $esc($meta['nama_kepala_daerah']) . '</td></tr>';
                echo '</tbody></table></body></html>';
            }, "{$baseName}.xls", ['Content-Type' => 'application/vnd.ms-excel; charset=UTF-8']);
        }

        $isWord = $format === 'word';
        $renderHtml = function () use ($rows, $meta, $esc, $isWord) {
            $wordAttrs = $isWord
                ? 'xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40"'
                : '';
            $wordXml = $isWord
                ? '<!--[if gte mso 9]><xml><w:WordDocument><w:View>Print</w:View><w:Zoom>100</w:Zoom><w:DoNotOptimizeForBrowser/></w:WordDocument></xml><![endif]-->'
                : '';

            echo '<!DOCTYPE html><html ' . $wordAttrs . '><head><meta charset="utf-8" />';
            echo '<title>Lampiran IIIa APBD Penjabaran ' . $esc($meta['tahun_anggaran']) . '</title>' . $wordXml;
            echo '<style>@page { size: A4 portrait; margin: 12mm; } body { font-family: Arial, Calibri, sans-serif; font-size: 8.5pt; color: #0f172a; margin: 0; padding: 6px; }';
            echo '.meta-top { width: 100%; border-collapse: collapse; margin-bottom: 8px; font-size: 8.5pt; } .meta-top td { border: none; padding: 1.5px 3px; }';
            echo '.doc-header { text-align: center; font-weight: bold; margin-bottom: 10px; line-height: 1.35; font-size: 9.5pt; }';
            echo 'table.main { width: 100%; border-collapse: collapse; font-size: 8pt; } table.main thead { display: table-header-group; }';
            echo 'table.main th, table.main td { border: 1px solid #334155; padding: 3.5px 5px; vertical-align: top; }';
            echo 'table.main th { background: #e2e8f0; color: #0f172a; font-weight: bold; text-align: center; }';
            echo '.ttd-wrap { width: 100%; margin-top: 20px; border-collapse: collapse; font-size: 8.5pt; page-break-inside: avoid; } .ttd-wrap td { border: none; text-align: center; padding: 2px 4px; }</style>';
            echo '</head><body>';
            echo '<table class="meta-top"><tr><td style="width:52%;"></td><td style="width:15%;font-weight:bold;text-align:right;">Lampiran IIIa :</td><td style="width:33%;">Rancangan Peraturan Kepala Daerah</td></tr>';
            echo '<tr><td></td><td></td><td>Nomor : ..............................</td></tr><tr><td></td><td></td><td>Tanggal : ..............................</td></tr></table>';
            echo '<div class="doc-header"><div>' . $esc($meta['pemda']) . '</div><div>DAFTAR NAMA PENERIMA, ALAMAT DAN BESARAN</div><div>ALOKASI HIBAH BERUPA UANG YANG DITERIMA SERTA SKPD PEMBERI HIBAH</div><div>TAHUN ANGGARAN ' . $esc($meta['tahun_anggaran']) . '</div></div>';
            echo '<div style="font-weight:bold;margin-bottom:4px;font-size:8.5pt;">Hibah Berupa Uang</div>';
            echo '<table class="main"><colgroup><col style="width:7%;" /><col style="width:41%;" /><col style="width:33%;" /><col style="width:19%;" /></colgroup>';
            echo '<thead><tr><th>No</th><th>Nama Penerima</th><th>Alamat Penerima</th><th>Jumlah (Rp)</th></tr></thead><tbody>';

            $fmt = fn ($v) => number_format((float) $v, 2, ',', '.');
            foreach ($rows as $r) {
                $type = $r['row_type'] ?? 'item';
                if ($type === 'skpd') {
                    echo '<tr style="background:#e2e8f0;font-weight:bold;"><td></td><td colspan="2">' . $esc($r['uraian']) . '</td><td></td></tr>';
                } elseif ($type === 'sub_kegiatan') {
                    echo '<tr style="background:#f8fafc;font-weight:bold;"><td></td><td colspan="2">' . $esc($r['uraian']) . '</td><td></td></tr>';
                } elseif ($type === 'subtotal_sub' || $type === 'subtotal_skpd') {
                    $bg = $type === 'subtotal_skpd' ? '#e2e8f0' : '#f1f5f9';
                    echo '<tr style="background:' . $bg . ';font-weight:bold;"><td colspan="3">' . $esc($r['label']) . '</td><td style="text-align:right;white-space:nowrap;">' . $esc($fmt($r['jumlah'])) . '</td></tr>';
                } else {
                    echo '<tr><td style="text-align:center;">' . $esc($r['no']) . '</td><td>' . $esc($r['nama_penerima']) . '</td><td>' . $esc($r['alamat']) . '</td><td style="text-align:right;white-space:nowrap;">' . $esc($fmt($r['jumlah'])) . '</td></tr>';
                }
            }

            echo '</tbody></table>';
            echo '<table class="ttd-wrap"><tr><td style="width:52%;"></td><td style="width:48%;">' . $esc($meta['kabupaten_kota']) . ', ..............................</td></tr>';
            echo '<tr><td></td><td>' . $esc($meta['jabatan_kepala_daerah']) . '</td></tr><tr><td colspan="2" style="height:44px;"></td></tr>';
            echo '<tr><td></td><td style="font-weight:bold;text-decoration:underline;">' . $esc($meta['nama_kepala_daerah']) . '</td></tr></table>';
            if (!$isWord) {
                echo '<script>window.addEventListener("load", function(){ setTimeout(function(){ window.print(); }, 300); });</script>';
            }
            echo '</body></html>';
        };

        if ($isWord) {
            return response()->streamDownload($renderHtml, "{$baseName}.doc", [
                'Content-Type' => 'application/msword; charset=UTF-8',
            ]);
        }

        return response()->stream($renderHtml, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
        ]);
    }

    protected function buildLampiran3aPayload(int $tahun, string $source, ?PostingSession $postingSession): array
    {
        if ($postingSession) {
            $postingId = $postingSession->id;
            $subKegRows = DB::table('posting_sub_keg_bl')
                ->where('posting_id', $postingId)
                ->select('kode_sbl', 'kode_skpd', 'nama_skpd', 'kode_sub_giat', 'nama_sub_giat')
                ->get();

            $rkaRows = DB::table('posting_rka')
                ->where('posting_id', $postingId)
                ->where('kode_akun', 'like', '5.1.05%')
                ->where('kode_akun', '!=', '5.1.05.05.003.00002')
                ->whereRaw("LOWER(COALESCE(nama_akun, '')) NOT LIKE '%hibah barang%'")
                ->select('id', 'kode_sbl', 'kode_akun', 'nama_akun', 'nama_komponen', 'spek_komponen', 'total_harga')
                ->orderBy('id')
                ->get();
        } else {
            $subKegRows = DB::table('data_sub_keg_bl')
                ->where('tahun_anggaran', $tahun)
                ->where('active', 1)
                ->select('kode_sbl', 'kode_skpd', 'nama_skpd', 'kode_sub_giat', 'nama_sub_giat')
                ->get();

            $rkaRows = DB::table('data_rka')
                ->where('tahun_anggaran', $tahun)
                ->where('active', 1)
                ->where('kode_akun', 'like', '5.1.05%')
                ->where('kode_akun', '!=', '5.1.05.05.003.00002')
                ->whereRaw("LOWER(COALESCE(nama_akun, '')) NOT LIKE '%hibah barang%'")
                ->select('id', 'kode_sbl', 'kode_akun', 'nama_akun', 'nama_komponen', 'spek_komponen', 'total_harga')
                ->orderBy('id')
                ->get();
        }

        // Indeks sub kegiatan unik berdasarkan kode_sbl untuk mencegah duplikasi join
        $subBySbl = [];
        foreach ($subKegRows as $sk) {
            $sbl = (string) ($sk->kode_sbl ?? '');
            if ($sbl !== '' && !isset($subBySbl[$sbl])) {
                $subBySbl[$sbl] = $sk;
            }
        }

        $grouped = [];
        $grandTotal = 0.0;

        foreach ($rkaRows as $rka) {
            $amt = (float) ($rka->total_harga ?? 0);
            if (abs($amt) < 0.0001) {
                continue;
            }
            $sbl = (string) ($rka->kode_sbl ?? '');
            $sk = $subBySbl[$sbl] ?? null;

            $namaSkpd = trim((string) ($sk->nama_skpd ?? 'SKPD Tidak Diketahui'));
            $namaSkpdClean = preg_replace('/\x{00A0}/u', ' ', $namaSkpd);
            $namaSkpdClean = trim(preg_replace('/\s+/', ' ', (string) $namaSkpdClean));

            $rawSubGiat = trim((string) ($sk->nama_sub_giat ?? $sbl));
            $kodeSubGiat = trim((string) ($sk->kode_sub_giat ?? ''));
            if ($kodeSubGiat !== '' && str_starts_with($rawSubGiat, $kodeSubGiat . ' ')) {
                $rawSubGiat = trim(substr($rawSubGiat, strlen($kodeSubGiat)));
            } else {
                $rawSubGiat = preg_replace('/^[X0-9]+\.[X0-9]+\.\d{2}\.\d+\.\d{2}\.\d{4}\s+/i', '', $rawSubGiat);
            }

            $penerima = trim((string) ($rka->nama_komponen ?? ''));
            $penerima = trim((string) preg_replace('/\s*\[HIBAH\]\s*$/i', '', $penerima));
            if ($penerima === '') {
                $penerima = $this->cleanAkunName((string) ($rka->nama_akun ?? ''), (string) ($rka->kode_akun ?? ''));
            }

            $alamat = trim((string) ($rka->spek_komponen ?? ''));

            if (!isset($grouped[$namaSkpdClean])) {
                $grouped[$namaSkpdClean] = [
                    'nama_skpd' => $namaSkpdClean,
                    'total' => 0.0,
                    'sub_kegiatans' => [],
                ];
            }
            $grouped[$namaSkpdClean]['total'] += $amt;

            $subKey = $sbl !== '' ? $sbl : $rawSubGiat;
            if (!isset($grouped[$namaSkpdClean]['sub_kegiatans'][$subKey])) {
                $grouped[$namaSkpdClean]['sub_kegiatans'][$subKey] = [
                    'nama_sub_giat' => $rawSubGiat,
                    'total' => 0.0,
                    'items' => [],
                ];
            }
            $grouped[$namaSkpdClean]['sub_kegiatans'][$subKey]['total'] += $amt;
            $grouped[$namaSkpdClean]['sub_kegiatans'][$subKey]['items'][] = [
                'nama_penerima' => $penerima,
                'alamat' => $alamat,
                'jumlah' => round($amt, 2),
            ];
            $grandTotal += $amt;
        }

        uksort($grouped, fn ($a, $b) => strnatcasecmp($a, $b));

        $rows = [];
        $no = 1;
        foreach ($grouped as $skpdGroup) {
            $rows[] = [
                'row_type' => 'skpd',
                'uraian' => $skpdGroup['nama_skpd'],
            ];

            foreach ($skpdGroup['sub_kegiatans'] as $subGroup) {
                $rows[] = [
                    'row_type' => 'sub_kegiatan',
                    'uraian' => $subGroup['nama_sub_giat'],
                ];

                foreach ($subGroup['items'] as $item) {
                    $rows[] = [
                        'row_type' => 'item',
                        'no' => $no++,
                        'nama_penerima' => $item['nama_penerima'],
                        'alamat' => $item['alamat'],
                        'jumlah' => $item['jumlah'],
                    ];
                }

                $rows[] = [
                    'row_type' => 'subtotal_sub',
                    'label' => 'JUMLAH HIBAH PADA SUB KEGIATAN',
                    'jumlah' => round($subGroup['total'], 2),
                ];
            }

            $rows[] = [
                'row_type' => 'subtotal_skpd',
                'label' => 'JUMLAH HIBAH PADA SKPD ' . $skpdGroup['nama_skpd'],
                'jumlah' => round($skpdGroup['total'], 2),
            ];
        }

        $sourceLabel = $postingSession
            ? "{$postingSession->nama_posting} ({$postingSession->tahap})"
            : 'Data Aktif Saat Ini (Live)';

        return [
            'meta' => [
                'tahun_anggaran' => $tahun,
                'source' => $source,
                'source_label' => $sourceLabel,
                'pemda' => 'KABUPATEN KEDIRI',
                'kabupaten_kota' => 'Kabupaten Kediri',
                'jabatan_kepala_daerah' => 'Bupati',
                'nama_kepala_daerah' => 'H. HANINDHITO HIMAWAN PRAMANA, S.H.',
                'total_hibah' => round($grandTotal, 2),
            ],
            'rows' => $rows,
        ];
    }
}
