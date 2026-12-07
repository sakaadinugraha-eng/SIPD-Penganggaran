<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SipdSyncController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DataManagementController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\PostingController;
use App\Http\Controllers\LaporanController;

// Endpoint Sinkronisasi Extension (Tanpa CSRF / Auth agar extension bisa langsung POST / GET status)
Route::match(['get', 'post'], '/api/sync-rka', [SipdSyncController::class, 'handle'])->name('api.sync_rka');
Route::match(['get', 'post'], '/sync-rka', [SipdSyncController::class, 'handle']);
Route::match(['get', 'post'], '/wp-admin/admin-ajax.php', [SipdSyncController::class, 'handle']);

// Endpoint Auth API
Route::prefix('api')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/session/ping', [AuthController::class, 'ping']);

    Route::middleware('auth')->group(function () {
        Route::post('/change-password', [AuthController::class, 'changePassword']);
        // Data Management API (Read-only untuk semua role yang login)
        Route::get('/data/tahun-anggaran', [DataManagementController::class, 'getAvailableYears']);
        Route::get('/data/stats', [DataManagementController::class, 'getStats']);
        Route::get('/data/skpd-list', [DataManagementController::class, 'getSkpdList']);
        Route::get('/data/skpd-hierarchy', [DataManagementController::class, 'getSkpdHierarchy']);
        Route::get('/data/sub-kegiatan', [DataManagementController::class, 'getSubKegiatan']);
        Route::get('/data/sub-kegiatan/{id}', [DataManagementController::class, 'getDetail']);
        Route::get('/data/rka-print/{id}', [DataManagementController::class, 'getRkaPrintData']);
        Route::get('/data/master-akun', [DataManagementController::class, 'getMasterAkun']);
        Route::get('/data/sumber-dana', [DataManagementController::class, 'getSumberDana']);
        Route::get('/data/master-skpd', [DataManagementController::class, 'getMasterSkpd']);
        Route::get('/data/pendapatan', [DataManagementController::class, 'getPendapatan']);
        Route::get('/data/pendapatan/skpd', [DataManagementController::class, 'getPendapatanSkpdList']);
        Route::get('/data/pembiayaan', [DataManagementController::class, 'getPembiayaan']);
        Route::get('/data/pembiayaan/skpd', [DataManagementController::class, 'getPembiayaanSkpdList']);

        // Posting & Laporan Read API
        Route::get('/posting', [PostingController::class, 'index']);
        Route::get('/posting/tahapan', [PostingController::class, 'getTahapan']);
        Route::get('/posting/{id}', [PostingController::class, 'show']);
        Route::get('/posting/{id}/skpd-list', [PostingController::class, 'getPostingSkpdList']);
        Route::get('/posting/{id}/sub-kegiatan', [PostingController::class, 'getPostingSubKegiatan']);
        Route::get('/posting/{id}/sub-kegiatan/{subId}', [PostingController::class, 'getPostingSubKegiatanDetail']);
        Route::get('/posting/{id}/rka-print/{subId}', [PostingController::class, 'getPostingRkaPrintData']);
        Route::get('/posting/{id}/pendapatan', [PostingController::class, 'getPostingPendapatan']);
        Route::get('/posting/{id}/pembiayaan', [PostingController::class, 'getPostingPembiayaan']);

        Route::get('/laporan/perbup/options', [LaporanController::class, 'getPerbupOptions']);
        Route::get('/laporan/perbup/summary', [LaporanController::class, 'getPerbupSummary']);
        Route::get('/laporan/perbup/tree', [LaporanController::class, 'getPerbupTree']);
        Route::get('/laporan/kelengkapan-perbup/lampiran-1', [LaporanController::class, 'getKelengkapanPerbupLampiran1']);
        Route::get('/laporan/kelengkapan-perbup/lampiran-2', [LaporanController::class, 'getKelengkapanPerbupLampiran2']);
        Route::get('/laporan/kelengkapan-perbup/lampiran-2/export', [LaporanController::class, 'exportKelengkapanPerbupLampiran2']);
        Route::get('/laporan/kelengkapan-perbup/lampiran-3a', [LaporanController::class, 'getKelengkapanPerbupLampiran3a']);
        Route::get('/laporan/kelengkapan-perbup/lampiran-3a/export', [LaporanController::class, 'exportKelengkapanPerbupLampiran3a']);
        Route::get('/laporan/komparasi-struktur', [LaporanController::class, 'getKomparasiStruktur']);

        // Operator & Admin (Perubahan data operasional & posting)
        Route::middleware('role:admin,operator')->group(function () {
            Route::put('/data/master-skpd/{id}', [DataManagementController::class, 'updateMasterSkpd']);
            Route::post('/posting', [PostingController::class, 'store']);
            Route::post('/posting/reorder', [PostingController::class, 'reorder']);
            Route::post('/posting/tahapan', [PostingController::class, 'storeTahapan']);
            Route::delete('/posting/tahapan/{id}', [PostingController::class, 'deleteTahapan']);
            Route::post('/posting/{id}/overwrite', [PostingController::class, 'overwrite']);
            Route::post('/posting/{id}/unposting', [PostingController::class, 'unposting']);
            Route::delete('/posting/{id}', [PostingController::class, 'destroy']);
        });

        // Khusus Admin (User Management, Pembersihan Data, Import/Export SQL)
        Route::middleware('role:admin')->group(function () {
            Route::post('/data/reset-all', [DataManagementController::class, 'resetAll']);
            Route::post('/data/reset-module', [DataManagementController::class, 'resetModule']);
            Route::post('/data/reset-skpd', [DataManagementController::class, 'resetSkpd']);
            Route::get('/data/sql-files', [DataManagementController::class, 'listSqlFiles']);
            Route::get('/data/sql-files/download', [DataManagementController::class, 'downloadSqlFile']);
            Route::delete('/data/sql-files', [DataManagementController::class, 'deleteSqlFile']);
            Route::post('/data/import-sql', [DataManagementController::class, 'importSql']);
            Route::get('/data/export-sql/summary', [DataManagementController::class, 'exportSqlSummary']);
            Route::get('/data/export-sql', [DataManagementController::class, 'exportSql']);
            Route::get('/data/activity-logs', [DataManagementController::class, 'getActivityLogs']);

            Route::get('/users', [UserController::class, 'index']);
            Route::post('/users', [UserController::class, 'store']);
            Route::put('/users/{id}', [UserController::class, 'update']);
            Route::delete('/users/{id}', [UserController::class, 'destroy']);
        });
    });
});

// Single Page Application (SPA) - Menyajikan React App untuk seluruh route frontend
Route::get('/{any?}', function () {
    return view('app');
})->where('any', '^(?!api).*$');
