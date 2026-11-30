<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\SyncLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class SystemLogService
{
    public const CACHE_VERSION_KEY = 'dashboard_stats_cache_version';

    public static function getCacheVersion(): int
    {
        try {
            return (int) Cache::get(self::CACHE_VERSION_KEY, 1);
        } catch (\Throwable $e) {
            return 1;
        }
    }

    public static function invalidateDashboardCache(): void
    {
        try {
            $next = self::getCacheVersion() + 1;
            Cache::put(self::CACHE_VERSION_KEY, $next, now()->addDays(7));
        } catch (\Throwable $e) {
            // Abaikan jika cache store tidak tersedia
        }
    }

    public static function logSync(array $data): void
    {
        try {
            if (!Schema::hasTable('sync_logs')) {
                return;
            }

            $action = $data['action'] ?? 'unknown';
            $tahun = isset($data['tahun_anggaran']) ? (int) $data['tahun_anggaran'] : null;
            $status = $data['status'] ?? 'success';
            $source = $data['source'] ?? 'extension';
            $processedCount = (int) ($data['processed_count'] ?? 0);
            $failedCount = (int) ($data['failed_count'] ?? 0);
            $durationMs = isset($data['duration_ms']) ? (int) $data['duration_ms'] : null;
            $coalesceSeconds = (int) ($data['coalesce_seconds'] ?? 0);

            if ($coalesceSeconds > 0) {
                $existing = SyncLog::where('action', $action)
                    ->where('tahun_anggaran', $tahun)
                    ->where('status', $status)
                    ->where('source', $source)
                    ->where('updated_at', '>=', now()->subSeconds($coalesceSeconds))
                    ->orderByDesc('id')
                    ->first();

                if ($existing) {
                    $existing->processed_count += $processedCount;
                    $existing->failed_count += $failedCount;
                    $existing->duration_ms = ($existing->duration_ms ?? 0) + ($durationMs ?? 0);
                    $existing->message = $data['message'] ?? $existing->message;
                    $existing->error_detail = $data['error_detail'] ?? $existing->error_detail;
                    $existing->created_at = now();
                    $existing->save();
                    self::invalidateDashboardCache();
                    return;
                }
            }

            SyncLog::create([
                'action' => $action,
                'data_type' => $data['data_type'] ?? null,
                'tahun_anggaran' => $tahun,
                'status' => $status,
                'processed_count' => $processedCount,
                'failed_count' => $failedCount,
                'message' => $data['message'] ?? null,
                'error_detail' => $data['error_detail'] ?? null,
                'source' => $source,
                'ip_address' => $data['ip_address'] ?? null,
                'duration_ms' => $durationMs,
            ]);
            self::invalidateDashboardCache();
        } catch (\Throwable $e) {
            // Jangan gagalkan proses utama jika pencatatan log bermasalah
        }
    }

    public static function logActivity(array $data): void
    {
        try {
            if (!Schema::hasTable('activity_logs')) {
                return;
            }

            $category = $data['category'] ?? 'system';
            $title = $data['title'] ?? 'Aktivitas Sistem';
            $status = $data['status'] ?? 'info';
            $tahun = isset($data['tahun_anggaran']) ? (int) $data['tahun_anggaran'] : null;
            $actor = $data['actor'] ?? null;
            $coalesceSeconds = (int) ($data['coalesce_seconds'] ?? 0);

            if ($coalesceSeconds > 0) {
                $existing = ActivityLog::where('category', $category)
                    ->where('title', $title)
                    ->where('status', $status)
                    ->where('tahun_anggaran', $tahun)
                    ->where('actor', $actor)
                    ->where('updated_at', '>=', now()->subSeconds($coalesceSeconds))
                    ->orderByDesc('id')
                    ->first();

                if ($existing) {
                    $existing->description = $data['description'] ?? $existing->description;
                    $existing->created_at = now();
                    $existing->save();
                    self::invalidateDashboardCache();
                    return;
                }
            }

            ActivityLog::create([
                'category' => $category,
                'title' => $title,
                'description' => $data['description'] ?? null,
                'status' => $status,
                'tahun_anggaran' => $tahun,
                'actor' => $actor,
            ]);
            self::invalidateDashboardCache();
        } catch (\Throwable $e) {
            // Jangan gagalkan proses utama jika pencatatan log bermasalah
        }
    }
}
