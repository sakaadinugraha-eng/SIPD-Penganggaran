<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SqlExportService
{
    /**
     * Kolom internal Laravel yang tidak perlu di-export agar file .sql ringkas.
     */
    private const EXCLUDED_COLUMNS = ['id', 'created_at', 'updated_at'];

    /**
     * Ambil ringkasan jumlah baris per tabel untuk tahun anggaran dan grup modul tertentu.
     *
     * @param array<int, string> $groups
     * @return array<string, int>
     */
    public function getExportSummary(int $tahunAnggaran, bool $activeOnly = false, array $groups = ['main']): array
    {
        $counts = [];
        foreach (SqlImportService::resolveTablesForGroups($groups) as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            $counts[$table] = (int) $this->buildTableQuery($table, $tahunAnggaran, $activeOnly)->count();
        }

        return $counts;
    }

    /**
     * Stream dump SQL berisi statement INSERT untuk grup tabel terpilih ke output PHP.
     *
     * @param array<int, string> $groups
     */
    public function streamToOutput(int $tahunAnggaran, bool $activeOnly = false, array $groups = ['main']): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        DB::connection()->disableQueryLog();

        $tables = array_values(array_filter(
            SqlImportService::resolveTablesForGroups($groups),
            static fn (string $t): bool => Schema::hasTable($t)
        ));

        $filterLabel = $activeOnly ? 'Data Aktif Saja (active = 1)' : 'Semua Data (Aktif & Non-Aktif)';
        $groupsLabel = implode(', ', $groups);

        echo "-- ============================================================\n";
        echo "-- SIPD-Local Database Export\n";
        echo "-- Tahun Anggaran : {$tahunAnggaran}\n";
        echo "-- Filter Data    : {$filterLabel}\n";
        echo "-- Modul          : {$groupsLabel}\n";
        echo '-- Tanggal Export : ' . now()->format('Y-m-d H:i:s') . "\n";
        echo "-- Tabel          : " . implode(', ', $tables) . "\n";
        echo "-- ============================================================\n\n";
        echo "SET NAMES utf8mb4;\n\n";

        foreach ($tables as $table) {
            $excluded = $table === 'posting_sessions'
                ? ['created_at', 'updated_at']
                : self::EXCLUDED_COLUMNS;

            $columns = array_values(array_diff(
                Schema::getColumnListing($table),
                $excluded
            ));

            if (empty($columns)) {
                continue;
            }

            $total = (int) $this->buildTableQuery($table, $tahunAnggaran, $activeOnly)->count();

            echo "-- ------------------------------------------------------------\n";
            echo "-- Tabel `{$table}` ({$total} baris)\n";
            echo "-- ------------------------------------------------------------\n";

            if ($total === 0) {
                echo "-- (Kosong untuk Tahun Anggaran {$tahunAnggaran})\n\n";
                continue;
            }

            $colListSql = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $columns));
            $selectCols = in_array('id', $columns, true) ? $columns : array_merge(['id'], $columns);

            $this->buildTableQuery($table, $tahunAnggaran, $activeOnly)
                ->select($selectCols)
                ->orderBy('id')
                ->chunkById(250, function ($rows) use ($table, $columns, $colListSql): void {
                    $tuples = [];
                    foreach ($rows as $row) {
                        $values = [];
                        foreach ($columns as $col) {
                            $values[] = $this->formatSqlValue($row->{$col} ?? null);
                        }
                        $tuples[] = '(' . implode(', ', $values) . ')';
                    }

                    if (!empty($tuples)) {
                        echo "INSERT INTO `{$table}` ({$colListSql}) VALUES\n";
                        echo implode(",\n", $tuples) . ";\n\n";
                    }

                    if (ob_get_level() > 0) {
                        @ob_flush();
                    }
                    flush();
                }, 'id');
        }
    }

    /**
     * Format nilai PHP menjadi literal SQL yang aman untuk parser SqlImportService.
     */
    private function formatSqlValue(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            $formatted = rtrim(rtrim(sprintf('%.4F', $value), '0'), '.');
            return $formatted === '-0' ? '0' : $formatted;
        }

        $str = (string) $value;
        $escaped = strtr($str, [
            '\\' => '\\\\',
            "'" => "\\'",
            "\0" => '\\0',
            "\n" => '\\n',
            "\r" => '\\r',
            "\t" => '\\t',
        ]);

        return "'{$escaped}'";
    }

    /**
     * Bangun query dasar untuk tabel export berdasarkan tahun anggaran dan opsi filter aktif.
     */
    private function buildTableQuery(string $table, int $tahunAnggaran, bool $activeOnly)
    {
        $query = DB::table($table)->where('tahun_anggaran', $tahunAnggaran);

        if ($activeOnly && Schema::hasColumn($table, 'active')) {
            $query->where('active', 1);
        }

        return $query;
    }

    /**
     * Simpan dump SQL untuk tahun anggaran tertentu ke file lokal.
     *
     * @param array<int, string> $groups
     */
    public function saveToFile(int $tahunAnggaran, string $filePath, bool $activeOnly = false, array $groups = ['main']): bool
    {
        $dir = dirname($filePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        ob_start();
        try {
            $this->streamToOutput($tahunAnggaran, $activeOnly, $groups);
            $content = ob_get_clean();
        } catch (\Throwable $e) {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }
            throw $e;
        }

        if ($content === false || $content === '') {
            return false;
        }

        return file_put_contents($filePath, $content) !== false;
    }
}
