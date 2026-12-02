import React, { useState, useEffect, useMemo, useRef } from 'react';
import { toast } from 'react-hot-toast';
import {
  FileText,
  Eye,
  Printer,
  Download,
  FileSpreadsheet,
  FileCode2,
  ArrowLeft,
  Search,
  X,
  RefreshCw,
  AlertCircle,
  ChevronDown,
  Loader2,
  FolderOpen,
} from 'lucide-react';

const LAMPIRAN_LIST = [
  {
    id: 'lampiran-1',
    kode: 'Lampiran I',
    uraian:
      'RINGKASAN PENJABARAN APBD YANG DIKLASIFIKASI MENURUT KELOMPOK, JENIS, OBJEK, RINCIAN OBJEK PENDAPATAN, BELANJA, DAN PEMBIAYAAN',
    available: true,
  },
  {
    id: 'lampiran-2',
    kode: 'Lampiran II',
    uraian:
      'RINCIAN APBD MENURUT URUSAN PEMERINTAHAN DAERAH, ORGANISASI, PROGRAM, KEGIATAN, SUB KEGIATAN, KELOMPOK, JENIS PENDAPATAN, BELANJA, DAN PEMBIAYAAN',
    available: true,
  },
  {
    id: 'lampiran-3a',
    kode: 'Lampiran IIIa',
    uraian:
      'DAFTAR NAMA PENERIMA, ALAMAT DAN BESARAN ALOKASI HIBAH BERUPA UANG YANG DITERIMA SERTA SKPD PEMBERI HIBAH',
    available: true,
  },
  {
    id: 'lampiran-3b',
    kode: 'Lampiran IIIb',
    uraian:
      'DAFTAR NAMA PENERIMA, ALAMAT DAN BESARAN ALOKASI HIBAH BERUPA BARANG YANG DITERIMA SERTA SKPD PEMBERI HIBAH',
    available: false,
  },
  {
    id: 'lampiran-4a',
    kode: 'Lampiran IVa',
    uraian:
      'DAFTAR NAMA PENERIMA, ALAMAT DAN BESARAN ALOKASI BANTUAN SOSIAL BERUPA UANG YANG DITERIMA SERTA SKPD PEMBERI BANTUAN SOSIAL',
    available: false,
  },
  {
    id: 'lampiran-4b',
    kode: 'Lampiran IVb',
    uraian:
      'DAFTAR NAMA PENERIMA, ALAMAT DAN BESARAN ALOKASI BANTUAN SOSIAL BERUPA BARANG YANG DITERIMA SERTA SKPD PEMBERI BANTUAN SOSIAL',
    available: false,
  },
  {
    id: 'lampiran-5a',
    kode: 'Lampiran Va',
    uraian:
      'DAFTAR NAMA PENERIMA, ALAMAT DAN BESARAN BANTUAN KEUANGAN BERSIFAT UMUM YANG DITERIMA SERTA SKPD PEMBERI BANTUAN KEUANGAN',
    available: false,
  },
  {
    id: 'lampiran-5b',
    kode: 'Lampiran Vb',
    uraian:
      'DAFTAR NAMA PENERIMA, ALAMAT DAN BESARAN BANTUAN KEUANGAN BERSIFAT KHUSUS YANG DITERIMA SERTA SKPD PEMBERI BANTUAN KEUANGAN',
    available: false,
  },
  {
    id: 'lampiran-6a',
    kode: 'Lampiran VIa',
    uraian:
      'DAFTAR NAMA PENERIMA, ALAMAT DAN BESARAN BELANJA BAGI HASIL PAJAK DAERAH KEPADA PEMERINTAH KABUPATEN',
    available: false,
  },
  {
    id: 'lampiran-6b',
    kode: 'Lampiran VIb',
    uraian:
      'DAFTAR NAMA PENERIMA, ALAMAT DAN BESARAN BELANJA BAGI HASIL PAJAK DAERAH KEPADA PEMERINTAH KOTA',
    available: false,
  },
  {
    id: 'lampiran-6c',
    kode: 'Lampiran VIc',
    uraian:
      'DAFTAR NAMA PENERIMA, ALAMAT DAN BESARAN BELANJA BAGI HASIL PAJAK DAERAH KEPADA PEMERINTAH DESA',
    available: false,
  },
  {
    id: 'lampiran-7',
    kode: 'Lampiran VII',
    uraian:
      'RINCIAN DANA OTONOMI KHUSUS MENURUT URUSAN PEMERINTAHAN DAERAH, ORGANISASI, PROGRAM, KEGIATAN, SUB KEGIATAN, KELOMPOK, JENIS, OBJEK, RINCIAN OBJEK, DAN SUB RINCIAN OBJEK PENDAPATAN, BELANJA DAN PEMBIAYAAN',
    available: false,
  },
  {
    id: 'lampiran-9',
    kode: 'Lampiran IX',
    uraian:
      'RINCIAN DANA TAMBAHAN INFRASTRUKTUR MENURUT URUSAN PEMERINTAHAN DAERAH, ORGANISASI, PROGRAM, KEGIATAN, SUB KEGIATAN, KELOMPOK, JENIS, OBJEK, RINCIAN OBJEK, DAN SUB RINCIAN OBJEK PENDAPATAN, BELANJA DAN PEMBIAYAAN',
    available: false,
  },
];

const DEPTH_OPTIONS = [
  { value: 6, label: 'Semua Level (Sub Rincian Objek)' },
  { value: 5, label: 's.d. Rincian Objek (5)' },
  { value: 4, label: 's.d. Objek (4)' },
  { value: 3, label: 's.d. Jenis (3)' },
  { value: 2, label: 's.d. Kelompok (2)' },
];

function escapeHtml(str) {
  return String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function formatRupiahAccounting(val) {
  if (val === null || val === undefined || val === '') return '';
  const num = Number(val);
  if (Number.isNaN(num)) return '';
  const absFormatted = new Intl.NumberFormat('id-ID', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  }).format(Math.abs(num));
  return num < 0 ? `(${absFormatted})` : absFormatted;
}

function isBoldRow(row) {
  return (
    row.row_type === 'section' ||
    row.row_type === 'subtotal' ||
    row.row_type === 'surplus_defisit' ||
    row.row_type === 'netto' ||
    row.row_type === 'silpa' ||
    (row.level && row.level <= 4)
  );
}

function isSummaryHighlightRow(row) {
  return (
    row.row_type === 'subtotal' ||
    row.row_type === 'surplus_defisit' ||
    row.row_type === 'netto' ||
    row.row_type === 'silpa'
  );
}

function buildExcelHtml(payload) {
  const meta = payload.meta || {};
  const rows = payload.rows || [];
  const tahun = meta.tahun_anggaran || '';
  const pemda = meta.pemda || 'KABUPATEN KEDIRI';
  const judul =
    meta.judul ||
    'RINGKASAN PENJABARAN APBD YANG DIKLASIFIKASI MENURUT KELOMPOK, JENIS, OBJEK, RINCIAN OBJEK PENDAPATAN, BELANJA, DAN PEMBIAYAAN';

  const bodyRows = rows
    .map((r) => {
      const bold = isBoldRow(r);
      const summary = isSummaryHighlightRow(r);
      const bg = summary ? '#f1f5f9' : r.row_type === 'section' ? '#e2e8f0' : '#ffffff';
      const fw = bold ? 'bold' : 'normal';
      const jumlahCell =
        r.jumlah === null || r.jumlah === undefined
          ? '<td class="num"></td>'
          : `<td class="num">${Number(r.jumlah).toFixed(2)}</td>`;
      return `<tr style="background:${bg};font-weight:${fw};">
        <td class="txt">${escapeHtml(r.kode || '')}</td>
        <td class="txt">${escapeHtml(r.uraian || '')}</td>
        ${jumlahCell}
      </tr>`;
    })
    .join('');

  return `
    <html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">
    <head>
      <meta charset="utf-8" />
      <style>
        table { border-collapse: collapse; font-family: Arial, Calibri, sans-serif; font-size: 10pt; }
        .no-border td { border: none; padding: 2px 4px; }
        .title-cell { border: none; text-align: center; font-weight: bold; font-size: 10.5pt; padding: 3px 4px; }
        th, td.txt, td.num { border: 1px solid #000000; padding: 4px 6px; vertical-align: top; }
        th { background: #e2e8f0; color: #000000; font-weight: bold; text-align: center; vertical-align: middle; }
        .txt { text-align: left; mso-number-format:"\\@"; white-space: normal; }
        .num { text-align: right; mso-number-format:"\\#\\,\\#\\#0\\.00;\\(\\#\\,\\#\\#0\\.00\\)"; white-space: nowrap; }
      </style>
    </head>
    <body>
      <table>
        <colgroup>
          <col width="160" />
          <col width="460" />
          <col width="175" />
        </colgroup>
        <tr class="no-border">
          <td></td>
          <td style="text-align:right;font-weight:bold;">Lampiran I :</td>
          <td>Rancangan Peraturan Kepala Daerah</td>
        </tr>
        <tr class="no-border">
          <td></td>
          <td></td>
          <td>Nomor : ..............................</td>
        </tr>
        <tr class="no-border">
          <td></td>
          <td></td>
          <td>Tanggal : ..............................</td>
        </tr>
        <tr class="no-border"><td colspan="3"></td></tr>
        <tr><td colspan="3" class="title-cell">${escapeHtml(pemda)}</td></tr>
        <tr><td colspan="3" class="title-cell">${escapeHtml(judul)}</td></tr>
        <tr><td colspan="3" class="title-cell">TAHUN ANGGARAN ${escapeHtml(tahun)}</td></tr>
        <thead>
          <tr>
            <th>Kode</th>
            <th>Uraian</th>
            <th>Jumlah (Rp)</th>
          </tr>
          <tr>
            <th>1</th>
            <th>2</th>
            <th>3</th>
          </tr>
        </thead>
        <tbody>
          ${bodyRows}
        </tbody>
        <tr class="no-border"><td colspan="3"></td></tr>
        <tr class="no-border">
          <td></td>
          <td colspan="2" style="text-align:center;">${escapeHtml(meta.kabupaten_kota || 'Kabupaten Kediri')}, ..............................</td>
        </tr>
        <tr class="no-border">
          <td></td>
          <td colspan="2" style="text-align:center;">${escapeHtml(meta.jabatan_kepala_daerah || 'Bupati')}</td>
        </tr>
        <tr class="no-border"><td colspan="3" style="height:36px;"></td></tr>
        <tr class="no-border"><td colspan="3"></td></tr>
        <tr class="no-border">
          <td></td>
          <td colspan="2" style="text-align:center;font-weight:bold;text-decoration:underline;">${escapeHtml(meta.nama_kepala_daerah || 'H. HANINDHITO HIMAWAN PRAMANA, S.H.')}</td>
        </tr>
      </table>
    </body>
    </html>
  `;
}

function buildPrintableHtml(payload, isWord = false) {
  const meta = payload.meta || {};
  const rows = payload.rows || [];
  const tahun = meta.tahun_anggaran || '';
  const pemda = meta.pemda || 'KABUPATEN KEDIRI';
  const judul =
    meta.judul ||
    'RINGKASAN PENJABARAN APBD YANG DIKLASIFIKASI MENURUT KELOMPOK, JENIS, OBJEK, RINCIAN OBJEK PENDAPATAN, BELANJA, DAN PEMBIAYAAN';

  const bodyRows = rows
    .map((r) => {
      const bold = isBoldRow(r);
      const summary = isSummaryHighlightRow(r);
      const bg = summary ? '#f8fafc' : r.row_type === 'section' ? '#f1f5f9' : '#ffffff';
      const fw = bold ? 'bold' : 'normal';
      const alignRight = summary && !r.kode ? 'text-align:right;padding-right:10px;' : '';
      const jumlahText =
        r.jumlah === null || r.jumlah === undefined ? '' : formatRupiahAccounting(r.jumlah);

      return `<tr style="background:${bg};font-weight:${fw};">
        <td style="white-space:nowrap;">${escapeHtml(r.kode || '')}</td>
        <td style="${alignRight}">${escapeHtml(r.uraian || '')}</td>
        <td style="text-align:right;white-space:nowrap;">${escapeHtml(jumlahText)}</td>
      </tr>`;
    })
    .join('');

  const wordAttrs = isWord
    ? 'xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40"'
    : '';
  const wordXml = isWord
    ? `<!--[if gte mso 9]><xml>
        <w:WordDocument>
          <w:View>Print</w:View>
          <w:Zoom>100</w:Zoom>
          <w:DoNotOptimizeForBrowser/>
        </w:WordDocument>
      </xml><![endif]-->`
    : '';

  return `<!DOCTYPE html>
    <html ${wordAttrs}>
    <head>
      <meta charset="utf-8" />
      <title>Lampiran I APBD Penjabaran ${escapeHtml(tahun)}</title>
      ${wordXml}
      <style>
        @page { size: A4 portrait; margin: 12mm 12mm 14mm 12mm; }
        @page WordSection1 {
          size: 21.0cm 29.7cm;
          mso-page-orientation: portrait;
          margin: 1.2cm 1.2cm 1.4cm 1.2cm;
        }
        div.WordSection1 { page: WordSection1; }
        body { font-family: Arial, Calibri, sans-serif; font-size: 8.5pt; color: #0f172a; margin: 0; padding: 8px; }
        .meta-top { width: 100%; border-collapse: collapse; margin-bottom: 10px; font-size: 8.5pt; }
        .meta-top td { border: none; padding: 1.5px 3px; vertical-align: top; }
        .doc-header { text-align: center; font-weight: bold; margin-bottom: 10px; line-height: 1.35; font-size: 9.5pt; }
        table.main { width: 100%; border-collapse: collapse; font-size: 8pt; }
        table.main thead { display: table-header-group; }
        table.main th, table.main td { border: 1px solid #334155; padding: 3.5px 5px; vertical-align: top; }
        table.main th { background: #e2e8f0; color: #0f172a; font-weight: bold; text-align: center; vertical-align: middle; }
        table.main tr { page-break-inside: avoid; }
        .ttd-wrap { width: 100%; margin-top: 22px; border-collapse: collapse; font-size: 8.5pt; page-break-inside: avoid; }
        .ttd-wrap td { border: none; text-align: center; padding: 2px 4px; }
      </style>
    </head>
    <body>
      <div class="WordSection1">
        <table class="meta-top">
          <tr>
            <td style="width:52%;"></td>
            <td style="width:14%;font-weight:bold;text-align:right;">Lampiran I :</td>
            <td style="width:34%;">Rancangan Peraturan Kepala Daerah</td>
          </tr>
          <tr>
            <td></td>
            <td></td>
            <td>Nomor : ..............................</td>
          </tr>
          <tr>
            <td></td>
            <td></td>
            <td>Tanggal : ..............................</td>
          </tr>
        </table>

        <div class="doc-header">
          <div>${escapeHtml(pemda)}</div>
          <div>${escapeHtml(judul)}</div>
          <div>TAHUN ANGGARAN ${escapeHtml(tahun)}</div>
        </div>

        <table class="main">
          <colgroup>
            <col style="width:18%;" />
            <col style="width:60%;" />
            <col style="width:22%;" />
          </colgroup>
          <thead>
            <tr>
              <th>Kode</th>
              <th>Uraian</th>
              <th>Jumlah (Rp)</th>
            </tr>
            <tr>
              <th>1</th>
              <th>2</th>
              <th>3</th>
            </tr>
          </thead>
          <tbody>
            ${bodyRows}
          </tbody>
        </table>

        <table class="ttd-wrap">
          <tr>
            <td style="width:52%;"></td>
            <td style="width:48%;">${escapeHtml(meta.kabupaten_kota || 'Kabupaten Kediri')}, ..............................</td>
          </tr>
          <tr>
            <td></td>
            <td>${escapeHtml(meta.jabatan_kepala_daerah || 'Bupati')}</td>
          </tr>
          <tr>
            <td colspan="2" style="height:48px;"></td>
          </tr>
          <tr>
            <td></td>
            <td style="font-weight:bold;text-decoration:underline;">${escapeHtml(meta.nama_kepala_daerah || 'H. HANINDHITO HIMAWAN PRAMANA, S.H.')}</td>
          </tr>
        </table>
      </div>
    </body>
    </html>`;
}

function triggerDownload(blob, filename) {
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
  URL.revokeObjectURL(url);
}

export default function LaporanKelengkapanPerbup({ tahunAnggaran = '2026' }) {
  const [sources, setSources] = useState([]);
  const [loadingSources, setLoadingSources] = useState(true);

  // Mode tampilan: 'list' (daftar lampiran) atau 'view' (Lihat Data Lampiran I / II)
  const [viewMode, setViewMode] = useState('list');
  const [activeLampiranId, setActiveLampiranId] = useState('lampiran-1');
  const [selectedSource, setSelectedSource] = useState('live');

  // Data Lampiran I / II / IIIa untuk tampilan Lihat Data
  const [lampiranData, setLampiranData] = useState(null);
  const [l2Data, setL2Data] = useState(null);
  const [l3aData, setL3aData] = useState(null);
  const [loadingData, setLoadingData] = useState(false);
  const [errorData, setErrorData] = useState('');
  const [reloadCounter, setReloadCounter] = useState(0);

  // Filter pada tampilan Lihat Data
  const [searchQuery, setSearchQuery] = useState('');
  const [debouncedSearch, setDebouncedSearch] = useState('');
  const [maxDepth, setMaxDepth] = useState(6);
  const [selectedSkpd, setSelectedSkpd] = useState('all');
  const [l2Page, setL2Page] = useState(1);
  const [l2PerPage, setL2PerPage] = useState(300);
  const [exportMenuOpen, setExportMenuOpen] = useState(false);
  const exportMenuRef = useRef(null);

  // Modal Cetak (SS 2)
  const [printModalLampiran, setPrintModalLampiran] = useState(null);
  const [busyActionKey, setBusyActionKey] = useState('');
  const [modalMoreRowId, setModalMoreRowId] = useState(null);

  // Muat daftar sumber data (Live & Posting) sesuai Tahun Anggaran
  useEffect(() => {
    let active = true;
    const fetchSources = async () => {
      setLoadingSources(true);
      try {
        const res = await fetch(
          `/api/laporan/perbup/options?tahun_anggaran=${encodeURIComponent(tahunAnggaran)}`
        );
        const json = await res.json();
        if (!res.ok) {
          throw new Error(json?.message || 'Gagal memuat daftar tahapan.');
        }
        if (!active) return;
        const list = json?.data?.sources || [];
        setSources(list);
        if (list.length > 0 && !list.some((s) => s.id === selectedSource)) {
          setSelectedSource('live');
        }
      } catch {
        if (active) {
          toast.error('Gagal memuat daftar tahapan/sumber data.');
        }
      } finally {
        if (active) setLoadingSources(false);
      }
    };
    fetchSources();
    return () => {
      active = false;
    };
  }, [tahunAnggaran]);

  // Tutup modal dengan Escape
  useEffect(() => {
    const handleKeyDown = (e) => {
      if (e.key === 'Escape') {
        if (modalMoreRowId) setModalMoreRowId(null);
        else if (printModalLampiran) setPrintModalLampiran(null);
        if (exportMenuOpen) setExportMenuOpen(false);
      }
    };
    document.addEventListener('keydown', handleKeyDown);
    return () => document.removeEventListener('keydown', handleKeyDown);
  }, [printModalLampiran, exportMenuOpen, modalMoreRowId]);

  // Tutup dropdown export ketika klik di luar
  useEffect(() => {
    const handleOutside = (e) => {
      if (exportMenuRef.current && !exportMenuRef.current.contains(e.target)) {
        setExportMenuOpen(false);
      }
    };
    document.addEventListener('mousedown', handleOutside);
    return () => document.removeEventListener('mousedown', handleOutside);
  }, []);

  const fetchLampiran1Data = async (sourceId) => {
    const params = new URLSearchParams({
      tahun_anggaran: String(tahunAnggaran),
      source: String(sourceId),
    });
    const res = await fetch(`/api/laporan/kelengkapan-perbup/lampiran-1?${params.toString()}`);
    const json = await res.json();
    if (!res.ok || json?.status === 'error') {
      throw new Error(json?.message || 'Gagal memuat data Lampiran I dari server.');
    }
    return json?.data;
  };

  // Debounce pencarian untuk Lampiran II agar server query ringan
  useEffect(() => {
    const timer = setTimeout(() => {
      setDebouncedSearch(searchQuery.trim());
      setL2Page(1);
    }, 300);
    return () => clearTimeout(timer);
  }, [searchQuery]);

  // Muat ulang data saat berada di viewMode === 'view' dan parameter berubah
  useEffect(() => {
    if (viewMode !== 'view') return;
    let active = true;
    const load = async () => {
      setLoadingData(true);
      setErrorData('');
      try {
        if (activeLampiranId === 'lampiran-2') {
          const params = new URLSearchParams({
            tahun_anggaran: String(tahunAnggaran),
            source: String(selectedSource),
            kode_skpd: String(selectedSkpd),
            search: debouncedSearch,
            page: String(l2Page),
            per_page: String(l2PerPage),
          });
          const res = await fetch(`/api/laporan/kelengkapan-perbup/lampiran-2?${params.toString()}`);
          const json = await res.json();
          if (!res.ok || json?.status === 'error') {
            throw new Error(json?.message || 'Gagal memuat data Lampiran II dari server.');
          }
          if (!active) return;
          setL2Data(json?.data || null);
        } else if (activeLampiranId === 'lampiran-3a') {
          const params = new URLSearchParams({
            tahun_anggaran: String(tahunAnggaran),
            source: String(selectedSource),
          });
          const res = await fetch(`/api/laporan/kelengkapan-perbup/lampiran-3a?${params.toString()}`);
          const json = await res.json();
          if (!res.ok || json?.status === 'error') {
            throw new Error(json?.message || 'Gagal memuat data Lampiran IIIa dari server.');
          }
          if (!active) return;
          setL3aData(json?.data || null);
        } else {
          const data = await fetchLampiran1Data(selectedSource);
          if (!active) return;
          setLampiranData(data);
        }
      } catch (err) {
        if (!active) return;
        setErrorData(err?.message || 'Gagal memuat data lampiran dari server.');
      } finally {
        if (active) setLoadingData(false);
      }
    };
    load();
    return () => {
      active = false;
    };
  }, [
    viewMode,
    activeLampiranId,
    selectedSource,
    tahunAnggaran,
    selectedSkpd,
    debouncedSearch,
    l2Page,
    l2PerPage,
    reloadCounter,
  ]);

  const executeOutputAction = async (payload, format) => {
    const tahun = payload?.meta?.tahun_anggaran || tahunAnggaran;
    const baseName = `Lampiran I APBD Penjabaran ${tahun}`;

    if (!payload?.rows || payload.rows.length === 0) {
      toast.error('Tidak ada data Lampiran I untuk sumber data ini.');
      return;
    }

    if (format === 'excel') {
      const html = buildExcelHtml(payload);
      const blob = new Blob(['\uFEFF' + html], {
        type: 'application/vnd.ms-excel;charset=utf-8;',
      });
      triggerDownload(blob, `${baseName}.xls`);
      toast.success(`Berhasil mengunduh ${baseName}.xls`);
      return;
    }

    if (format === 'word') {
      const html = buildPrintableHtml(payload, true);
      const blob = new Blob(['\uFEFF' + html], {
        type: 'application/msword;charset=utf-8;',
      });
      triggerDownload(blob, `${baseName}.doc`);
      toast.success(`Berhasil mengunduh ${baseName}.doc`);
      return;
    }

    if (format === 'csv') {
      const csvEscape = (v) => `"${String(v ?? '').replace(/"/g, '""')}"`;
      const lines = [
        ['Kode', 'Uraian', 'Jumlah (Rp)'].map(csvEscape).join(','),
        ...payload.rows.map((r) =>
          [
            r.kode || '',
            r.uraian || '',
            r.jumlah === null || r.jumlah === undefined ? '' : Number(r.jumlah).toFixed(2),
          ]
            .map(csvEscape)
            .join(',')
        ),
      ];
      const blob = new Blob(['\uFEFF' + lines.join('\r\n')], {
        type: 'text/csv;charset=utf-8;',
      });
      triggerDownload(blob, `${baseName}.csv`);
      toast.success(`Berhasil mengunduh ${baseName}.csv`);
      return;
    }

    if (format === 'print' || format === 'pdf') {
      const html = buildPrintableHtml(payload, false);
      const win = window.open('', '_blank', 'width=1050,height=800');
      if (!win) {
        toast.error('Pop-up diblokir browser. Izinkan pop-up untuk mencetak atau menyimpan PDF.');
        return;
      }
      win.document.open();
      win.document.write(html);
      win.document.close();
      win.focus();
      setTimeout(() => {
        win.print();
      }, 350);
    }
  };

  const triggerLampiran2Export = (sourceId, format, skpdFilter = 'all') => {
    const params = new URLSearchParams({
      tahun_anggaran: String(tahunAnggaran),
      source: String(sourceId),
      format: String(format),
      kode_skpd: String(skpdFilter || 'all'),
    });
    const url = `/api/laporan/kelengkapan-perbup/lampiran-2/export?${params.toString()}`;
    if (format === 'print' || format === 'pdf') {
      const win = window.open(url, '_blank');
      if (!win) {
        toast.error('Pop-up diblokir browser. Izinkan pop-up untuk mencetak atau menyimpan PDF.');
      }
      return;
    }
    const link = document.createElement('a');
    link.href = url;
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    toast.success(`Mengunduh Lampiran II (${format.toUpperCase()})...`);
  };

  const triggerLampiran3aExport = (sourceId, format) => {
    const params = new URLSearchParams({
      tahun_anggaran: String(tahunAnggaran),
      source: String(sourceId),
      format: String(format),
    });
    const url = `/api/laporan/kelengkapan-perbup/lampiran-3a/export?${params.toString()}`;
    if (format === 'print' || format === 'pdf') {
      const win = window.open(url, '_blank');
      if (!win) {
        toast.error('Pop-up diblokir browser. Izinkan pop-up untuk mencetak atau menyimpan PDF.');
      }
      return;
    }
    const link = document.createElement('a');
    link.href = url;
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    toast.success(`Mengunduh Lampiran IIIa (${format.toUpperCase()})...`);
  };

  const handleModalAction = async (sourceObj, format) => {
    const key = `${sourceObj.id}:${format}`;
    setBusyActionKey(key);
    try {
      if (printModalLampiran?.id === 'lampiran-2') {
        triggerLampiran2Export(sourceObj.id, format, 'all');
      } else if (printModalLampiran?.id === 'lampiran-3a') {
        triggerLampiran3aExport(sourceObj.id, format);
      } else {
        const data = await fetchLampiran1Data(sourceObj.id);
        await executeOutputAction(data, format);
      }
    } catch (err) {
      toast.error(err?.message || 'Gagal menyiapkan dokumen lampiran.');
    } finally {
      setBusyActionKey('');
    }
  };

  const handleOpenView = (lampiran) => {
    if (!lampiran.available) return;
    setActiveLampiranId(lampiran.id);
    setSearchQuery('');
    setDebouncedSearch('');
    setSelectedSkpd('all');
    setL2Page(1);
    setViewMode('view');
  };

  const filteredRows = useMemo(() => {
    const rows = lampiranData?.rows || [];
    const q = searchQuery.trim().toLowerCase();

    return rows.filter((r) => {
      if (r.row_type === 'account' && r.level > maxDepth) {
        return false;
      }
      if (!q) return true;
      return (
        String(r.kode || '').toLowerCase().includes(q) ||
        String(r.uraian || '').toLowerCase().includes(q)
      );
    });
  }, [lampiranData, searchQuery, maxDepth]);

  const filteredL3aRows = useMemo(() => {
    const rows = l3aData?.rows || [];
    const q = searchQuery.trim().toLowerCase();
    if (!q) return rows;
    return rows.filter((r) => {
      if (r.row_type === 'skpd' || r.row_type === 'sub_kegiatan') {
        return String(r.uraian || '').toLowerCase().includes(q);
      }
      if (r.row_type === 'subtotal_sub' || r.row_type === 'subtotal_skpd') {
        return String(r.label || '').toLowerCase().includes(q);
      }
      return (
        String(r.nama_penerima || '').toLowerCase().includes(q) ||
        String(r.alamat || '').toLowerCase().includes(q)
      );
    });
  }, [l3aData, searchQuery]);

  const modalRows = useMemo(() => {
    return sources.map((s) => ({
      id: s.id,
      tahapan: s.tahap || (s.type === 'live' ? 'Live' : '-'),
      jadwal:
        s.type === 'live'
          ? s.label
          : s.label.replace(/\s*\([^)]*\)\s*$/, '') || s.label,
      type: s.type,
    }));
  }, [sources]);

  // ==========================
  // VIEW MODE: LIHAT DATA LAMPIRAN II (PAGINATED & FILTERED)
  // ==========================
  if (viewMode === 'view' && activeLampiranId === 'lampiran-2') {
    const meta = l2Data?.meta || {};
    const skpdOptions = l2Data?.skpd_options || [];
    const pagination = l2Data?.pagination || {
      page: 1,
      per_page: l2PerPage,
      total_rows: 0,
      last_page: 1,
    };
    const l2Rows = l2Data?.rows || [];

    return (
      <div className="space-y-4">
        {/* Top Action Bar */}
        <div className="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3 bg-white rounded-xl border border-slate-200 p-4">
          <div className="flex items-start sm:items-center gap-3">
            <button
              type="button"
              onClick={() => setViewMode('list')}
              className="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg border border-slate-200 bg-slate-50 hover:bg-slate-100 text-slate-700 text-xs font-semibold transition cursor-pointer shrink-0"
            >
              <ArrowLeft className="w-4 h-4" />
              <span>Kembali</span>
            </button>
            <div>
              <h2 className="text-base font-bold text-slate-800">
                Lampiran II : Rincian APBD Penjabaran (TA {tahunAnggaran})
              </h2>
              <p className="text-xs text-slate-500">
                Sumber Data:{' '}
                <span className="font-semibold text-slate-700">
                  {meta.source_label || 'Memuat...'}
                </span>{' '}
                {pagination.total_rows > 0 && (
                  <span className="text-slate-400">
                    ({pagination.total_rows.toLocaleString('id-ID')} baris)
                  </span>
                )}
              </p>
            </div>
          </div>

          <div className="flex flex-wrap items-center gap-2">
            <div className="flex items-center gap-2">
              <label htmlFor="l2-source-select" className="text-xs font-medium text-slate-600">
                Data:
              </label>
              <select
                id="l2-source-select"
                value={selectedSource}
                onChange={(e) => {
                  setSelectedSource(e.target.value);
                  setL2Page(1);
                }}
                disabled={loadingSources || loadingData}
                className="px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs font-medium text-slate-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 cursor-pointer max-w-[260px]"
              >
                {sources.map((s) => (
                  <option key={s.id} value={s.id}>
                    {s.label}
                  </option>
                ))}
              </select>
            </div>

            <button
              type="button"
              onClick={() => triggerLampiran2Export(selectedSource, 'print', selectedSkpd)}
              disabled={loadingData || pagination.total_rows === 0}
              className="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 text-slate-700 text-xs font-semibold transition cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
            >
              <Printer className="w-3.5 h-3.5 text-indigo-600" />
              <span>Cetak</span>
            </button>

            <div ref={exportMenuRef} className="relative">
              <button
                type="button"
                onClick={() => setExportMenuOpen((prev) => !prev)}
                aria-expanded={exportMenuOpen}
                disabled={loadingData || pagination.total_rows === 0}
                className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-semibold transition cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed shadow-xs"
              >
                <Download className="w-3.5 h-3.5" />
                <span>Unduh Format</span>
                <ChevronDown
                  className={`w-3.5 h-3.5 transition-transform ${
                    exportMenuOpen ? 'rotate-180' : ''
                  }`}
                />
              </button>

              {exportMenuOpen && (
                <div className="absolute right-0 mt-1.5 w-48 rounded-xl bg-white border border-slate-200 shadow-lg py-1.5 z-30">
                  <button
                    type="button"
                    onClick={() => {
                      setExportMenuOpen(false);
                      triggerLampiran2Export(selectedSource, 'pdf', selectedSkpd);
                    }}
                    className="w-full px-3.5 py-2 text-left text-xs font-medium text-slate-700 hover:bg-slate-50 flex items-center gap-2.5 cursor-pointer"
                  >
                    <FileText className="w-4 h-4 text-rose-600" />
                    <span>Unduh PDF (Cetak)</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => {
                      setExportMenuOpen(false);
                      triggerLampiran2Export(selectedSource, 'excel', selectedSkpd);
                    }}
                    className="w-full px-3.5 py-2 text-left text-xs font-medium text-slate-700 hover:bg-slate-50 flex items-center gap-2.5 cursor-pointer"
                  >
                    <FileSpreadsheet className="w-4 h-4 text-emerald-600" />
                    <span>Unduh Excel (.xls)</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => {
                      setExportMenuOpen(false);
                      triggerLampiran2Export(selectedSource, 'word', selectedSkpd);
                    }}
                    className="w-full px-3.5 py-2 text-left text-xs font-medium text-slate-700 hover:bg-slate-50 flex items-center gap-2.5 cursor-pointer"
                  >
                    <FileCode2 className="w-4 h-4 text-blue-600" />
                    <span>Unduh Word (.doc)</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => {
                      setExportMenuOpen(false);
                      triggerLampiran2Export(selectedSource, 'csv', selectedSkpd);
                    }}
                    className="w-full px-3.5 py-2 text-left text-xs font-medium text-slate-700 hover:bg-slate-50 flex items-center gap-2.5 cursor-pointer"
                  >
                    <Download className="w-4 h-4 text-slate-600" />
                    <span>Unduh CSV (.csv)</span>
                  </button>
                </div>
              )}
            </div>
          </div>
        </div>

        {/* Filter Bar & Pagination */}
        <div className="bg-white rounded-xl border border-slate-200 p-3.5 flex flex-col xl:flex-row xl:items-center justify-between gap-3">
          <div className="flex flex-col sm:flex-row sm:items-center gap-2.5 flex-1">
            <div className="relative flex-1 max-w-sm">
              <Search className="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
              <input
                type="text"
                value={searchQuery}
                onChange={(e) => setSearchQuery(e.target.value)}
                placeholder="Cari kode rekening atau uraian..."
                className="w-full pl-9 pr-8 py-2 rounded-lg border border-slate-300 text-xs text-slate-800 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500"
              />
              {searchQuery && (
                <button
                  type="button"
                  aria-label="Hapus pencarian"
                  onClick={() => setSearchQuery('')}
                  className="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer"
                >
                  <X className="w-3.5 h-3.5" />
                </button>
              )}
            </div>

            <div className="flex items-center gap-2">
              <label htmlFor="l2-skpd-select" className="text-xs font-medium text-slate-600 shrink-0">
                SKPD:
              </label>
              <select
                id="l2-skpd-select"
                value={selectedSkpd}
                onChange={(e) => {
                  setSelectedSkpd(e.target.value);
                  setL2Page(1);
                }}
                className="px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs font-medium text-slate-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 cursor-pointer max-w-[280px]"
              >
                <option value="all">Semua Bagian (Pendapatan, Belanja, Pembiayaan)</option>
                {skpdOptions.map((sk) => (
                  <option key={sk.kode_skpd} value={sk.kode_skpd}>
                    {sk.kode_skpd} - {sk.nama_skpd}
                  </option>
                ))}
              </select>
            </div>
          </div>

          {/* Pagination Controls */}
          <div className="flex flex-wrap items-center gap-2 text-xs text-slate-600">
            <select
              aria-label="Jumlah baris per halaman"
              value={l2PerPage}
              onChange={(e) => {
                setL2PerPage(Number(e.target.value));
                setL2Page(1);
              }}
              className="px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white text-xs font-medium text-slate-700 cursor-pointer"
            >
              <option value={200}>200 / hal</option>
              <option value={300}>300 / hal</option>
              <option value={500}>500 / hal</option>
              <option value={1000}>1000 / hal</option>
            </select>

            <span className="px-2">
              Hal <b>{pagination.page}</b> / <b>{pagination.last_page}</b>
            </span>

            <button
              type="button"
              disabled={pagination.page <= 1 || loadingData}
              onClick={() => setL2Page((p) => Math.max(1, p - 1))}
              className="px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 font-medium text-slate-700 cursor-pointer disabled:opacity-45 disabled:cursor-not-allowed"
            >
              Sebelumnya
            </button>
            <button
              type="button"
              disabled={pagination.page >= pagination.last_page || loadingData}
              onClick={() => setL2Page((p) => Math.min(pagination.last_page, p + 1))}
              className="px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 font-medium text-slate-700 cursor-pointer disabled:opacity-45 disabled:cursor-not-allowed"
            >
              Berikutnya
            </button>
          </div>
        </div>

        {/* Document Preview Area */}
        <div className="bg-white rounded-xl border border-slate-200 overflow-hidden">
          {loadingData ? (
            <div className="py-16 flex flex-col items-center justify-center gap-3 text-slate-500">
              <Loader2 className="w-7 h-7 animate-spin text-indigo-600" />
              <p className="text-sm font-medium">Memuat data Lampiran II...</p>
            </div>
          ) : errorData ? (
            <div className="py-16 px-6 flex flex-col items-center justify-center gap-3 text-center">
              <AlertCircle className="w-8 h-8 text-rose-500" />
              <p className="text-sm font-semibold text-slate-800">{errorData}</p>
              <button
                type="button"
                onClick={() => setReloadCounter((c) => c + 1)}
                className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg bg-slate-800 text-white text-xs font-semibold hover:bg-slate-900 cursor-pointer"
              >
                <RefreshCw className="w-3.5 h-3.5" />
                <span>Coba Lagi</span>
              </button>
            </div>
          ) : l2Rows.length === 0 ? (
            <div className="py-16 px-6 flex flex-col items-center justify-center gap-2 text-center text-slate-500">
              <FolderOpen className="w-9 h-9 text-slate-300" />
              <p className="text-sm font-semibold text-slate-700">
                Tidak ada data Lampiran II untuk filter ini
              </p>
            </div>
          ) : (
            <div className="p-4 sm:p-6">
              {/* Kop Lampiran II (sama persis format Excel Lampiran II) */}
              <div className="flex justify-end mb-5 text-xs text-slate-800">
                <table className="w-full max-w-sm">
                  <tbody>
                    <tr>
                      <td className="font-bold text-right pr-2 w-28 align-top">Lampiran II :</td>
                      <td>Rancangan Peraturan Kepala Daerah</td>
                    </tr>
                    <tr>
                      <td></td>
                      <td>Nomor : ..............................</td>
                    </tr>
                    <tr>
                      <td></td>
                      <td>Tanggal : ..............................</td>
                    </tr>
                  </tbody>
                </table>
              </div>

              <div className="text-center font-bold text-slate-900 space-y-0.5 mb-5 text-xs sm:text-sm leading-snug max-w-4xl mx-auto">
                <div>{meta.pemda || 'KABUPATEN KEDIRI'}</div>
                <div>RINCIAN APBD MENURUT URUSAN PEMERINTAHAN DAERAH, ORGANISASI, PROGRAM, KEGIATAN,</div>
                <div>SUB KEGIATAN, KELOMPOK, JENIS PENDAPATAN, BELANJA, DAN PEMBIAYAAN</div>
                <div>TAHUN ANGGARAN {meta.tahun_anggaran || tahunAnggaran}</div>
              </div>

              {/* Tabel 4 Kolom */}
              <div className="overflow-x-auto border border-slate-300 rounded-lg">
                <table className="w-full border-collapse text-xs">
                  <thead>
                    <tr className="bg-slate-100 text-slate-800 border-b border-slate-300">
                      <th className="py-2 px-3 text-center font-bold border-r border-slate-300 w-44">
                        Kode Rekening
                      </th>
                      <th className="py-2 px-3 text-center font-bold border-r border-slate-300">
                        Uraian
                      </th>
                      <th className="py-2 px-3 text-center font-bold border-r border-slate-300 w-44">
                        Jumlah (Rp)
                      </th>
                      <th className="py-2 px-3 text-center font-bold w-32">
                        Dasar Hukum
                      </th>
                    </tr>
                    <tr className="bg-slate-50 text-slate-600 border-b border-slate-300 text-[11px]">
                      <th className="py-1 px-3 text-center font-semibold border-r border-slate-300">1</th>
                      <th className="py-1 px-3 text-center font-semibold border-r border-slate-300">2</th>
                      <th className="py-1 px-3 text-center font-semibold border-r border-slate-300">3</th>
                      <th className="py-1 px-3 text-center font-semibold">4</th>
                    </tr>
                  </thead>
                  <tbody>
                    {l2Rows.map((row, idx) => {
                      const isMajor = row.row_type === 'major_section';
                      const isMeta = row.row_type === 'meta';
                      const bg = isMajor
                        ? 'bg-slate-200/80'
                        : isMeta
                        ? 'bg-slate-50/80'
                        : 'bg-white hover:bg-indigo-50/40';

                      if (isMajor) {
                        return (
                          <tr
                            key={`l2-${idx}`}
                            className={`border-b border-slate-300 font-bold text-slate-900 ${bg}`}
                          >
                            <td colSpan={4} className="py-2 px-3">
                              {row.col_a}
                            </td>
                          </tr>
                        );
                      }

                      return (
                        <tr
                          key={`l2-${idx}`}
                          className={`border-b border-slate-200 ${bg} ${
                            row.bold ? 'font-bold text-slate-900' : 'text-slate-700'
                          }`}
                        >
                          <td className="py-1.5 px-3 border-r border-slate-200 font-mono text-[11.5px] whitespace-nowrap align-top">
                            {row.col_a || ''}
                          </td>
                          <td className="py-1.5 px-3 border-r border-slate-200 align-top">
                            {row.col_b || ''}
                          </td>
                          <td className="py-1.5 px-3 border-r border-slate-200 text-right tabular-nums whitespace-nowrap align-top">
                            {row.col_c === null || row.col_c === undefined
                              ? ''
                              : formatRupiahAccounting(row.col_c)}
                          </td>
                          <td className="py-1.5 px-3 align-top">
                            {row.col_d || ''}
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>

              {/* Blok Tanda Tangan */}
              <div className="mt-8 flex justify-end">
                <div className="w-72 text-center text-xs text-slate-800 space-y-1">
                  <div>{meta.kabupaten_kota || 'Kabupaten Kediri'}, ..............................</div>
                  <div>{meta.jabatan_kepala_daerah || 'Bupati'}</div>
                  <div className="h-14" />
                  <div className="font-bold underline">
                    {meta.nama_kepala_daerah || 'H. HANINDHITO HIMAWAN PRAMANA, S.H.'}
                  </div>
                </div>
              </div>
            </div>
          )}
        </div>
      </div>
    );
  }

  // ==========================
  // VIEW MODE: LIHAT DATA LAMPIRAN IIIa
  // ==========================
  if (viewMode === 'view' && activeLampiranId === 'lampiran-3a') {
    const meta = l3aData?.meta || {};
    const l3aRows = l3aData?.rows || [];

    return (
      <div className="space-y-4">
        {/* Top Action Bar */}
        <div className="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3 bg-white rounded-xl border border-slate-200 p-4">
          <div className="flex items-start sm:items-center gap-3">
            <button
              type="button"
              onClick={() => setViewMode('list')}
              className="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg border border-slate-200 bg-slate-50 hover:bg-slate-100 text-slate-700 text-xs font-semibold transition cursor-pointer shrink-0"
            >
              <ArrowLeft className="w-4 h-4" />
              <span>Kembali</span>
            </button>
            <div>
              <h2 className="text-base font-bold text-slate-800">
                Lampiran IIIa : Hibah Berupa Uang (TA {tahunAnggaran})
              </h2>
              <p className="text-xs text-slate-500">
                Sumber Data:{' '}
                <span className="font-semibold text-slate-700">
                  {meta.source_label || 'Memuat...'}
                </span>
              </p>
            </div>
          </div>

          <div className="flex flex-wrap items-center gap-2">
            <div className="flex items-center gap-2">
              <label htmlFor="l3a-source-select" className="text-xs font-medium text-slate-600">
                Data:
              </label>
              <select
                id="l3a-source-select"
                value={selectedSource}
                onChange={(e) => setSelectedSource(e.target.value)}
                disabled={loadingSources || loadingData}
                className="px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs font-medium text-slate-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 cursor-pointer max-w-[260px]"
              >
                {sources.map((s) => (
                  <option key={s.id} value={s.id}>
                    {s.label}
                  </option>
                ))}
              </select>
            </div>

            <button
              type="button"
              onClick={() => triggerLampiran3aExport(selectedSource, 'print')}
              disabled={loadingData || l3aRows.length === 0}
              className="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 text-slate-700 text-xs font-semibold transition cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
            >
              <Printer className="w-3.5 h-3.5 text-indigo-600" />
              <span>Cetak</span>
            </button>

            <div ref={exportMenuRef} className="relative">
              <button
                type="button"
                onClick={() => setExportMenuOpen((prev) => !prev)}
                aria-expanded={exportMenuOpen}
                disabled={loadingData || l3aRows.length === 0}
                className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-semibold transition cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed shadow-xs"
              >
                <Download className="w-3.5 h-3.5" />
                <span>Unduh Format</span>
                <ChevronDown
                  className={`w-3.5 h-3.5 transition-transform ${
                    exportMenuOpen ? 'rotate-180' : ''
                  }`}
                />
              </button>

              {exportMenuOpen && (
                <div className="absolute right-0 mt-1.5 w-48 rounded-xl bg-white border border-slate-200 shadow-lg py-1.5 z-30">
                  <button
                    type="button"
                    onClick={() => {
                      setExportMenuOpen(false);
                      triggerLampiran3aExport(selectedSource, 'pdf');
                    }}
                    className="w-full px-3.5 py-2 text-left text-xs font-medium text-slate-700 hover:bg-slate-50 flex items-center gap-2.5 cursor-pointer"
                  >
                    <FileText className="w-4 h-4 text-rose-600" />
                    <span>Unduh PDF (Cetak)</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => {
                      setExportMenuOpen(false);
                      triggerLampiran3aExport(selectedSource, 'excel');
                    }}
                    className="w-full px-3.5 py-2 text-left text-xs font-medium text-slate-700 hover:bg-slate-50 flex items-center gap-2.5 cursor-pointer"
                  >
                    <FileSpreadsheet className="w-4 h-4 text-emerald-600" />
                    <span>Unduh Excel (.xls)</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => {
                      setExportMenuOpen(false);
                      triggerLampiran3aExport(selectedSource, 'word');
                    }}
                    className="w-full px-3.5 py-2 text-left text-xs font-medium text-slate-700 hover:bg-slate-50 flex items-center gap-2.5 cursor-pointer"
                  >
                    <FileCode2 className="w-4 h-4 text-blue-600" />
                    <span>Unduh Word (.doc)</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => {
                      setExportMenuOpen(false);
                      triggerLampiran3aExport(selectedSource, 'csv');
                    }}
                    className="w-full px-3.5 py-2 text-left text-xs font-medium text-slate-700 hover:bg-slate-50 flex items-center gap-2.5 cursor-pointer"
                  >
                    <Download className="w-4 h-4 text-slate-600" />
                    <span>Unduh CSV (.csv)</span>
                  </button>
                </div>
              )}
            </div>
          </div>
        </div>

        {/* Filter Bar */}
        <div className="bg-white rounded-xl border border-slate-200 p-3.5 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div className="relative flex-1 max-w-md">
            <Search className="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
            <input
              type="text"
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
              placeholder="Cari nama penerima, SKPD, atau sub kegiatan..."
              className="w-full pl-9 pr-8 py-2 rounded-lg border border-slate-300 text-xs text-slate-800 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500"
            />
            {searchQuery && (
              <button
                type="button"
                aria-label="Hapus pencarian"
                onClick={() => setSearchQuery('')}
                className="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer"
              >
                <X className="w-3.5 h-3.5" />
              </button>
            )}
          </div>

          {meta.total_hibah !== undefined && (
            <div className="text-xs font-semibold text-slate-700 tabular-nums">
              Total Hibah Uang:{' '}
              <span className="text-indigo-700">
                Rp {formatRupiahAccounting(meta.total_hibah || 0)}
              </span>
            </div>
          )}
        </div>

        {/* Document Preview Area */}
        <div className="bg-white rounded-xl border border-slate-200 overflow-hidden">
          {loadingData ? (
            <div className="py-16 flex flex-col items-center justify-center gap-3 text-slate-500">
              <Loader2 className="w-7 h-7 animate-spin text-indigo-600" />
              <p className="text-sm font-medium">Menyusun data Lampiran IIIa...</p>
            </div>
          ) : errorData ? (
            <div className="py-16 px-6 flex flex-col items-center justify-center gap-3 text-center">
              <AlertCircle className="w-8 h-8 text-rose-500" />
              <p className="text-sm font-semibold text-slate-800">{errorData}</p>
              <button
                type="button"
                onClick={() => setReloadCounter((c) => c + 1)}
                className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg bg-slate-800 text-white text-xs font-semibold hover:bg-slate-900 cursor-pointer"
              >
                <RefreshCw className="w-3.5 h-3.5" />
                <span>Coba Lagi</span>
              </button>
            </div>
          ) : l3aRows.length === 0 ? (
            <div className="py-16 px-6 flex flex-col items-center justify-center gap-2 text-center text-slate-500">
              <FolderOpen className="w-9 h-9 text-slate-300" />
              <p className="text-sm font-semibold text-slate-700">
                Belum ada data Hibah Berupa Uang pada sumber ini
              </p>
            </div>
          ) : (
            <div className="p-4 sm:p-6">
              {/* Kop Lampiran IIIa */}
              <div className="flex justify-end mb-5 text-xs text-slate-800">
                <table className="w-full max-w-sm">
                  <tbody>
                    <tr>
                      <td className="font-bold text-right pr-2 w-28 align-top">Lampiran IIIa :</td>
                      <td>Rancangan Peraturan Kepala Daerah</td>
                    </tr>
                    <tr>
                      <td></td>
                      <td>Nomor : ..............................</td>
                    </tr>
                    <tr>
                      <td></td>
                      <td>Tanggal : ..............................</td>
                    </tr>
                  </tbody>
                </table>
              </div>

              <div className="text-center font-bold text-slate-900 space-y-0.5 mb-4 text-xs sm:text-sm leading-snug max-w-4xl mx-auto">
                <div>{meta.pemda || 'KABUPATEN KEDIRI'}</div>
                <div>DAFTAR NAMA PENERIMA, ALAMAT DAN BESARAN</div>
                <div>ALOKASI HIBAH BERUPA UANG YANG DITERIMA SERTA SKPD PEMBERI HIBAH</div>
                <div>TAHUN ANGGARAN {meta.tahun_anggaran || tahunAnggaran}</div>
              </div>

              <div className="text-xs font-bold text-slate-800 mb-2">Hibah Berupa Uang</div>

              {/* Tabel 4 Kolom */}
              <div className="overflow-x-auto border border-slate-300 rounded-lg">
                <table className="w-full border-collapse text-xs">
                  <thead>
                    <tr className="bg-slate-100 text-slate-800 border-b border-slate-300">
                      <th className="py-2 px-3 text-center font-bold border-r border-slate-300 w-16">
                        No
                      </th>
                      <th className="py-2 px-3 text-center font-bold border-r border-slate-300">
                        Nama Penerima
                      </th>
                      <th className="py-2 px-3 text-center font-bold border-r border-slate-300 w-72">
                        Alamat Penerima
                      </th>
                      <th className="py-2 px-3 text-center font-bold w-44">
                        Jumlah (Rp)
                      </th>
                    </tr>
                  </thead>
                  <tbody>
                    {filteredL3aRows.length === 0 ? (
                      <tr>
                        <td colSpan={4} className="py-8 text-center text-slate-500">
                          Tidak ada data yang cocok dengan kata kunci pencarian.
                        </td>
                      </tr>
                    ) : (
                      filteredL3aRows.map((row, idx) => {
                        const type = row.row_type || 'item';
                        if (type === 'skpd') {
                          return (
                            <tr
                              key={`l3a-${idx}`}
                              className="border-b border-slate-200 bg-slate-200/70 font-bold text-slate-900"
                            >
                              <td className="py-2 px-3 border-r border-slate-200" />
                              <td colSpan={2} className="py-2 px-3 border-r border-slate-200">
                                {row.uraian}
                              </td>
                              <td className="py-2 px-3" />
                            </tr>
                          );
                        }
                        if (type === 'sub_kegiatan') {
                          return (
                            <tr
                              key={`l3a-${idx}`}
                              className="border-b border-slate-200 bg-slate-50 font-bold text-slate-800"
                            >
                              <td className="py-1.5 px-3 border-r border-slate-200" />
                              <td colSpan={2} className="py-1.5 px-3 border-r border-slate-200">
                                {row.uraian}
                              </td>
                              <td className="py-1.5 px-3" />
                            </tr>
                          );
                        }
                        if (type === 'subtotal_sub' || type === 'subtotal_skpd') {
                          const bg =
                            type === 'subtotal_skpd' ? 'bg-slate-200/70' : 'bg-slate-100';
                          return (
                            <tr
                              key={`l3a-${idx}`}
                              className={`border-b border-slate-300 ${bg} font-bold text-slate-900`}
                            >
                              <td colSpan={3} className="py-1.5 px-3 border-r border-slate-200">
                                {row.label}
                              </td>
                              <td className="py-1.5 px-3 text-right tabular-nums whitespace-nowrap">
                                {formatRupiahAccounting(row.jumlah)}
                              </td>
                            </tr>
                          );
                        }
                        return (
                          <tr
                            key={`l3a-${idx}`}
                            className="border-b border-slate-200 bg-white hover:bg-indigo-50/40 text-slate-700"
                          >
                            <td className="py-1.5 px-3 border-r border-slate-200 text-center align-top">
                              {row.no}
                            </td>
                            <td className="py-1.5 px-3 border-r border-slate-200 align-top">
                              {row.nama_penerima}
                            </td>
                            <td className="py-1.5 px-3 border-r border-slate-200 align-top text-slate-500">
                              {row.alamat || '-'}
                            </td>
                            <td className="py-1.5 px-3 text-right tabular-nums whitespace-nowrap align-top">
                              {formatRupiahAccounting(row.jumlah)}
                            </td>
                          </tr>
                        );
                      })
                    )}
                  </tbody>
                </table>
              </div>

              {/* Blok Tanda Tangan */}
              <div className="mt-8 flex justify-end">
                <div className="w-72 text-center text-xs text-slate-800 space-y-1">
                  <div>{meta.kabupaten_kota || 'Kabupaten Kediri'}, ..............................</div>
                  <div>{meta.jabatan_kepala_daerah || 'Bupati'}</div>
                  <div className="h-14" />
                  <div className="font-bold underline">
                    {meta.nama_kepala_daerah || 'H. HANINDHITO HIMAWAN PRAMANA, S.H.'}
                  </div>
                </div>
              </div>
            </div>
          )}
        </div>
      </div>
    );
  }

  // ==========================
  // VIEW MODE: LIHAT DATA LAMPIRAN I
  // ==========================
  if (viewMode === 'view') {
    const meta = lampiranData?.meta || {};

    return (
      <div className="space-y-4">
        {/* Top Action Bar */}
        <div className="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3 bg-white rounded-xl border border-slate-200 p-4">
          <div className="flex items-start sm:items-center gap-3">
            <button
              type="button"
              onClick={() => setViewMode('list')}
              className="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg border border-slate-200 bg-slate-50 hover:bg-slate-100 text-slate-700 text-xs font-semibold transition cursor-pointer shrink-0"
            >
              <ArrowLeft className="w-4 h-4" />
              <span>Kembali</span>
            </button>
            <div>
              <h2 className="text-base font-bold text-slate-800">
                Lampiran I : Ringkasan Penjabaran APBD (TA {tahunAnggaran})
              </h2>
              <p className="text-xs text-slate-500">
                Sumber Data: <span className="font-semibold text-slate-700">{meta.source_label || 'Memuat...'}</span>
              </p>
            </div>
          </div>

          <div className="flex flex-wrap items-center gap-2">
            {/* Pemilih Sumber Data */}
            <div className="flex items-center gap-2">
              <label htmlFor="view-source-select" className="text-xs font-medium text-slate-600">
                Data:
              </label>
              <select
                id="view-source-select"
                value={selectedSource}
                onChange={(e) => setSelectedSource(e.target.value)}
                disabled={loadingSources || loadingData}
                className="px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs font-medium text-slate-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 cursor-pointer max-w-[260px]"
              >
                {sources.map((s) => (
                  <option key={s.id} value={s.id}>
                    {s.label}
                  </option>
                ))}
              </select>
            </div>

            <button
              type="button"
              onClick={() => executeOutputAction(lampiranData, 'print')}
              disabled={loadingData || !lampiranData?.rows?.length}
              className="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 text-slate-700 text-xs font-semibold transition cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
            >
              <Printer className="w-3.5 h-3.5 text-indigo-600" />
              <span>Cetak</span>
            </button>

            <div ref={exportMenuRef} className="relative">
              <button
                type="button"
                onClick={() => setExportMenuOpen((prev) => !prev)}
                aria-expanded={exportMenuOpen}
                disabled={loadingData || !lampiranData?.rows?.length}
                className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-semibold transition cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed shadow-xs"
              >
                <Download className="w-3.5 h-3.5" />
                <span>Unduh Format</span>
                <ChevronDown className={`w-3.5 h-3.5 transition-transform ${exportMenuOpen ? 'rotate-180' : ''}`} />
              </button>

              {exportMenuOpen && (
                <div className="absolute right-0 mt-1.5 w-48 rounded-xl bg-white border border-slate-200 shadow-lg py-1.5 z-30">
                  <button
                    type="button"
                    onClick={() => {
                      setExportMenuOpen(false);
                      executeOutputAction(lampiranData, 'pdf');
                    }}
                    className="w-full px-3.5 py-2 text-left text-xs font-medium text-slate-700 hover:bg-slate-50 flex items-center gap-2.5 cursor-pointer"
                  >
                    <FileText className="w-4 h-4 text-rose-600" />
                    <span>Unduh PDF (Cetak)</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => {
                      setExportMenuOpen(false);
                      executeOutputAction(lampiranData, 'excel');
                    }}
                    className="w-full px-3.5 py-2 text-left text-xs font-medium text-slate-700 hover:bg-slate-50 flex items-center gap-2.5 cursor-pointer"
                  >
                    <FileSpreadsheet className="w-4 h-4 text-emerald-600" />
                    <span>Unduh Excel (.xls)</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => {
                      setExportMenuOpen(false);
                      executeOutputAction(lampiranData, 'word');
                    }}
                    className="w-full px-3.5 py-2 text-left text-xs font-medium text-slate-700 hover:bg-slate-50 flex items-center gap-2.5 cursor-pointer"
                  >
                    <FileCode2 className="w-4 h-4 text-blue-600" />
                    <span>Unduh Word (.doc)</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => {
                      setExportMenuOpen(false);
                      executeOutputAction(lampiranData, 'csv');
                    }}
                    className="w-full px-3.5 py-2 text-left text-xs font-medium text-slate-700 hover:bg-slate-50 flex items-center gap-2.5 cursor-pointer"
                  >
                    <Download className="w-4 h-4 text-slate-600" />
                    <span>Unduh CSV (.csv)</span>
                  </button>
                </div>
              )}
            </div>
          </div>
        </div>

        {/* Filter Bar */}
        <div className="bg-white rounded-xl border border-slate-200 p-3.5 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div className="relative flex-1 max-w-md">
            <Search className="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
            <input
              type="text"
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
              placeholder="Cari kode rekening atau uraian..."
              className="w-full pl-9 pr-8 py-2 rounded-lg border border-slate-300 text-xs text-slate-800 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500"
            />
            {searchQuery && (
              <button
                type="button"
                aria-label="Hapus pencarian"
                onClick={() => setSearchQuery('')}
                className="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer"
              >
                <X className="w-3.5 h-3.5" />
              </button>
            )}
          </div>

          <div className="flex items-center gap-2">
            <label htmlFor="depth-select" className="text-xs font-medium text-slate-600">
              Tampilan Level:
            </label>
            <select
              id="depth-select"
              value={maxDepth}
              onChange={(e) => setMaxDepth(Number(e.target.value))}
              className="px-3 py-2 rounded-lg border border-slate-300 bg-white text-xs font-medium text-slate-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 cursor-pointer"
            >
              {DEPTH_OPTIONS.map((opt) => (
                <option key={opt.value} value={opt.value}>
                  {opt.label}
                </option>
              ))}
            </select>
          </div>
        </div>

        {/* Document Preview Area */}
        <div className="bg-white rounded-xl border border-slate-200 overflow-hidden">
          {loadingData ? (
            <div className="py-16 flex flex-col items-center justify-center gap-3 text-slate-500">
              <Loader2 className="w-7 h-7 animate-spin text-indigo-600" />
              <p className="text-sm font-medium">Menyusun data Lampiran I...</p>
            </div>
          ) : errorData ? (
            <div className="py-16 px-6 flex flex-col items-center justify-center gap-3 text-center">
              <AlertCircle className="w-8 h-8 text-rose-500" />
              <p className="text-sm font-semibold text-slate-800">{errorData}</p>
              <button
                type="button"
                onClick={() => setReloadCounter((c) => c + 1)}
                className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg bg-slate-800 text-white text-xs font-semibold hover:bg-slate-900 cursor-pointer"
              >
                <RefreshCw className="w-3.5 h-3.5" />
                <span>Coba Lagi</span>
              </button>
            </div>
          ) : !lampiranData?.rows?.length ? (
            <div className="py-16 px-6 flex flex-col items-center justify-center gap-2 text-center text-slate-500">
              <FolderOpen className="w-9 h-9 text-slate-300" />
              <p className="text-sm font-semibold text-slate-700">
                Belum ada data anggaran pada sumber ini
              </p>
              <p className="text-xs text-slate-500 max-w-md">
                Pastikan data Pendapatan, Belanja, atau Pembiayaan untuk Tahun Anggaran {tahunAnggaran} sudah tersedia pada sumber yang dipilih.
              </p>
            </div>
          ) : (
            <div className="p-4 sm:p-6">
              {/* Kop Lampiran I (sama persis format Excel Lampiran I) */}
              <div className="flex justify-end mb-5 text-xs text-slate-800">
                <table className="w-full max-w-sm">
                  <tbody>
                    <tr>
                      <td className="font-bold text-right pr-2 w-24 align-top">Lampiran I :</td>
                      <td>Rancangan Peraturan Kepala Daerah</td>
                    </tr>
                    <tr>
                      <td></td>
                      <td>Nomor : ..............................</td>
                    </tr>
                    <tr>
                      <td></td>
                      <td>Tanggal : ..............................</td>
                    </tr>
                  </tbody>
                </table>
              </div>

              <div className="text-center font-bold text-slate-900 space-y-0.5 mb-5 text-xs sm:text-sm leading-snug max-w-4xl mx-auto">
                <div>{meta.pemda || 'KABUPATEN KEDIRI'}</div>
                <div>{meta.judul}</div>
                <div>TAHUN ANGGARAN {meta.tahun_anggaran || tahunAnggaran}</div>
              </div>

              {/* Tabel Ringkasan */}
              <div className="overflow-x-auto border border-slate-300 rounded-lg">
                <table className="w-full border-collapse text-xs">
                  <thead>
                    <tr className="bg-slate-100 text-slate-800 border-b border-slate-300">
                      <th className="py-2 px-3 text-center font-bold border-r border-slate-300 w-44">
                        Kode
                      </th>
                      <th className="py-2 px-3 text-center font-bold border-r border-slate-300">
                        Uraian
                      </th>
                      <th className="py-2 px-3 text-center font-bold w-48">
                        Jumlah (Rp)
                      </th>
                    </tr>
                    <tr className="bg-slate-50 text-slate-600 border-b border-slate-300 text-[11px]">
                      <th className="py-1 px-3 text-center font-semibold border-r border-slate-300">1</th>
                      <th className="py-1 px-3 text-center font-semibold border-r border-slate-300">2</th>
                      <th className="py-1 px-3 text-center font-semibold">3</th>
                    </tr>
                  </thead>
                  <tbody>
                    {filteredRows.length === 0 ? (
                      <tr>
                        <td colSpan={3} className="py-8 text-center text-slate-500">
                          Tidak ada rekening yang cocok dengan kata kunci pencarian.
                        </td>
                      </tr>
                    ) : (
                      filteredRows.map((row, idx) => {
                        const bold = isBoldRow(row);
                        const summaryRow = isSummaryHighlightRow(row);
                        const sectionRow = row.row_type === 'section';
                        const rowBg = summaryRow
                          ? 'bg-slate-50'
                          : sectionRow
                          ? 'bg-slate-100/80'
                          : 'bg-white hover:bg-indigo-50/40';

                        return (
                          <tr
                            key={`${row.kode || 'sum'}-${idx}`}
                            className={`border-b border-slate-200 ${rowBg} ${
                              bold ? 'font-bold text-slate-900' : 'text-slate-700'
                            }`}
                          >
                            <td className="py-1.5 px-3 border-r border-slate-200 font-mono text-[11.5px] whitespace-nowrap align-top">
                              {row.kode || ''}
                            </td>
                            <td
                              className={`py-1.5 px-3 border-r border-slate-200 align-top ${
                                summaryRow && !row.kode ? 'text-right pr-4' : ''
                              }`}
                            >
                              {row.uraian}
                            </td>
                            <td className="py-1.5 px-3 text-right tabular-nums whitespace-nowrap align-top">
                              {row.jumlah === null || row.jumlah === undefined
                                ? ''
                                : formatRupiahAccounting(row.jumlah)}
                            </td>
                          </tr>
                        );
                      })
                    )}
                  </tbody>
                </table>
              </div>

              {/* Blok Tanda Tangan */}
              <div className="mt-8 flex justify-end">
                <div className="w-72 text-center text-xs text-slate-800 space-y-1">
                  <div>{meta.kabupaten_kota || 'Kabupaten Kediri'}, ..............................</div>
                  <div>{meta.jabatan_kepala_daerah || 'Bupati'}</div>
                  <div className="h-14" />
                  <div className="font-bold underline">
                    {meta.nama_kepala_daerah || 'H. HANINDHITO HIMAWAN PRAMANA, S.H.'}
                  </div>
                </div>
              </div>
            </div>
          )}
        </div>
      </div>
    );
  }

  // ==========================
  // LIST MODE: DAFTAR LAMPIRAN (SS 1)
  // ==========================
  const availableCount = LAMPIRAN_LIST.filter((item) => item.available).length;

  return (
    <div className="space-y-5">
      {/* Page Header selaras dengan halaman Laporan lainnya */}
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
          <div className="flex items-center gap-2 text-xs font-semibold text-indigo-700 uppercase tracking-wider">
            <FileText className="w-4 h-4" />
            <span>Laporan &rsaquo; Kelengkapan Perbup</span>
          </div>
          <h1 className="text-xl font-bold text-slate-900 mt-1">
            Kelengkapan Perbup (TA {tahunAnggaran})
          </h1>
          <p className="text-xs text-slate-600 mt-0.5">
            Pilih lampiran penjabaran APBD untuk melihat pratinjau data atau mencetak ke PDF, Excel, Word, dan CSV.
          </p>
        </div>

        <div className="flex items-center gap-2 self-start sm:self-auto">
          <span className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-700">
            <span>{LAMPIRAN_LIST.length} Lampiran</span>
            <span className="text-slate-300">|</span>
            <span className="text-emerald-700">{availableCount} Aktif</span>
          </span>
        </div>
      </div>

      {/* Card Daftar Lampiran */}
      <div className="bg-white rounded-2xl border border-slate-200 overflow-hidden shadow-xs">
        {/* Header Bar */}
        <div
          className="bg-indigo-900 px-5 py-3.5 flex flex-wrap items-center justify-between gap-3"
          style={{
            background: 'linear-gradient(90deg, #1e1b4b 0%, #312e81 55%, #4338ca 100%)',
          }}
        >
          <div className="flex items-center gap-3">
            <h2 className="text-base sm:text-lg font-bold text-white tracking-tight">
              APBD (Penjabaran)
            </h2>
            <span className="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-md bg-white text-slate-800 text-xs font-semibold">
              <FileText className="w-3.5 h-3.5 text-indigo-700" />
              <span>{LAMPIRAN_LIST.length} lampiran</span>
            </span>
          </div>
          <div className="text-xs font-semibold text-white">
            Tahun Anggaran {tahunAnggaran}
          </div>
        </div>

        {/* Tabel Daftar Lampiran */}
        <div className="overflow-x-auto">
          <table className="w-full border-collapse text-left">
            <thead>
              <tr className="bg-slate-50 border-b border-slate-200 text-[11px] font-bold uppercase tracking-wider text-slate-500">
                <th className="py-3 px-5 w-36">LAMPIRAN</th>
                <th className="py-3 px-4">URAIAN</th>
                <th className="py-3 px-5 w-56 text-right">AKSI</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-200 text-xs">
              {LAMPIRAN_LIST.map((item) => (
                <tr
                  key={item.id}
                  className={
                    item.available
                      ? 'bg-indigo-50/40 hover:bg-indigo-50/70 transition-colors'
                      : 'hover:bg-slate-50/70 transition-colors'
                  }
                >
                  <td className="py-3.5 px-5 font-semibold text-slate-800 whitespace-nowrap align-middle">
                    {item.kode}
                  </td>
                  <td
                    className={`py-3.5 px-4 leading-relaxed align-middle ${
                      item.available ? 'text-slate-900 font-medium' : 'text-slate-500'
                    }`}
                  >
                    {item.uraian}
                  </td>
                  <td className="py-3.5 px-5 text-right whitespace-nowrap align-middle">
                    {item.available ? (
                      <div className="inline-flex items-center justify-end gap-2">
                        <button
                          type="button"
                          onClick={() => handleOpenView(item)}
                          title={`Lihat data ${item.kode}`}
                          className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-semibold transition cursor-pointer shadow-xs"
                        >
                          <Eye className="w-3.5 h-3.5" />
                          <span>Lihat Data</span>
                        </button>

                        <button
                          type="button"
                          onClick={() => setPrintModalLampiran(item)}
                          title={`Cetak atau unduh ${item.kode}`}
                          className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-slate-300 bg-white text-slate-700 hover:bg-slate-50 text-xs font-semibold transition cursor-pointer"
                        >
                          <Printer className="w-3.5 h-3.5 text-indigo-700" />
                          <span>Cetak</span>
                        </button>
                      </div>
                    ) : (
                      <span className="inline-flex items-center px-2.5 py-1 rounded-md bg-slate-100 text-slate-500 text-[11px] font-medium">
                        Segera Hadir
                      </span>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>

      {/* Modal Cetak & Pilih Sumber Data (SS 2) */}
      {printModalLampiran && (
        <div
          className="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4"
          onClick={(e) => {
            if (e.target === e.currentTarget) {
              setModalMoreRowId(null);
              setPrintModalLampiran(null);
            }
          }}
        >
          <div
            role="dialog"
            aria-modal="true"
            aria-labelledby="modal-cetak-title"
            className="bg-white rounded-xl shadow-2xl w-full max-w-5xl overflow-hidden border border-slate-200 flex flex-col max-h-[88vh]"
          >
            {/* Header Modal seperti SS 2 */}
            <div
              className="bg-indigo-900 px-5 py-3.5 flex items-center justify-between"
              style={{
                background: 'linear-gradient(90deg, #1e1b4b 0%, #312e81 55%, #4338ca 100%)',
              }}
            >
              <h2 id="modal-cetak-title" className="text-lg font-bold text-white">
                Cetak {printModalLampiran.kode}
              </h2>
              <button
                type="button"
                aria-label="Tutup modal"
                onClick={() => {
                  setModalMoreRowId(null);
                  setPrintModalLampiran(null);
                }}
                className="w-8 h-8 rounded-md border border-white/40 bg-white/15 hover:bg-white/25 text-white flex items-center justify-center transition cursor-pointer"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            {/* Isi Modal */}
            <div
              className="p-5 overflow-y-auto"
              onClick={() => {
                if (modalMoreRowId) setModalMoreRowId(null);
              }}
            >
              {loadingSources ? (
                <div className="py-12 flex flex-col items-center justify-center gap-2 text-slate-500">
                  <Loader2 className="w-6 h-6 animate-spin text-indigo-600" />
                  <span className="text-xs font-medium">Memuat daftar tahapan & jadwal data...</span>
                </div>
              ) : modalRows.length === 0 ? (
                <div className="py-12 text-center text-xs text-slate-500">
                  Belum ada data tahapan/jadwal yang tersedia untuk Tahun Anggaran {tahunAnggaran}.
                </div>
              ) : (
                <div className="overflow-visible border border-slate-200 rounded-lg">
                  <table className="w-full border-collapse text-left text-xs">
                    <thead>
                      <tr className="bg-slate-50 border-b border-slate-200 text-[11px] font-bold uppercase tracking-wider text-slate-500">
                        <th className="py-3 px-4 w-48">TAHAPAN</th>
                        <th className="py-3 px-4">JADWAL</th>
                        <th className="py-3 px-4 w-[390px] text-right">AKSI</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-200">
                      {modalRows.map((row, idx) => {
                        const isRowBusy = busyActionKey.startsWith(`${row.id}:`);
                        const isMoreOpen = modalMoreRowId === row.id;
                        const openUpward = modalRows.length > 1 && idx >= modalRows.length - 1;
                        return (
                          <tr key={row.id} className="hover:bg-slate-50/70">
                            <td className="py-3.5 px-4 text-slate-600 align-middle">
                              {row.tahapan}
                            </td>
                            <td className="py-3.5 px-4 font-semibold text-slate-800 align-middle">
                              {row.jadwal}
                            </td>
                            <td className="py-3.5 px-4 align-middle text-right whitespace-nowrap">
                              <div className="inline-flex items-center justify-end gap-1.5">
                                <button
                                  type="button"
                                  disabled={isRowBusy}
                                  onClick={() => handleModalAction(row, 'print')}
                                  className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-md border border-slate-300 bg-white hover:bg-slate-50 text-indigo-700 font-medium transition cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
                                >
                                  {busyActionKey === `${row.id}:print` ? (
                                    <Loader2 className="w-3.5 h-3.5 animate-spin" />
                                  ) : (
                                    <Printer className="w-3.5 h-3.5" />
                                  )}
                                  <span>Cetak</span>
                                </button>

                                <button
                                  type="button"
                                  disabled={isRowBusy}
                                  onClick={() => handleModalAction(row, 'pdf')}
                                  className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-md border border-slate-300 bg-white hover:bg-slate-50 text-rose-700 font-medium transition cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
                                >
                                  {busyActionKey === `${row.id}:pdf` ? (
                                    <Loader2 className="w-3.5 h-3.5 animate-spin" />
                                  ) : (
                                    <Download className="w-3.5 h-3.5" />
                                  )}
                                  <span>Unduh PDF</span>
                                </button>

                                <button
                                  type="button"
                                  disabled={isRowBusy}
                                  onClick={() => handleModalAction(row, 'excel')}
                                  className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-md border border-slate-300 bg-white hover:bg-slate-50 text-emerald-700 font-medium transition cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
                                >
                                  {busyActionKey === `${row.id}:excel` ? (
                                    <Loader2 className="w-3.5 h-3.5 animate-spin" />
                                  ) : (
                                    <FileSpreadsheet className="w-3.5 h-3.5" />
                                  )}
                                  <span>Unduh Excel</span>
                                </button>

                                <div
                                  className={`relative inline-block ${isMoreOpen ? 'z-40' : 'z-0'}`}
                                  onClick={(e) => e.stopPropagation()}
                                >
                                  <button
                                    type="button"
                                    disabled={isRowBusy}
                                    aria-expanded={isMoreOpen}
                                    aria-label="Format unduhan lainnya"
                                    onClick={() =>
                                      setModalMoreRowId((prev) =>
                                        prev === row.id ? null : row.id
                                      )
                                    }
                                    className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-md border border-slate-300 bg-white hover:bg-slate-50 text-slate-700 font-medium transition cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
                                  >
                                    <span>Lainnya</span>
                                    <ChevronDown
                                      className={`w-3.5 h-3.5 transition-transform ${
                                        isMoreOpen ? 'rotate-180' : ''
                                      }`}
                                    />
                                  </button>

                                  {isMoreOpen && (
                                    <div
                                      className={`absolute right-0 w-44 rounded-lg bg-white border border-slate-200 shadow-xl py-1 z-50 text-left ${
                                        openUpward ? 'bottom-full mb-1.5' : 'top-full mt-1.5'
                                      }`}
                                    >
                                      <button
                                        type="button"
                                        onClick={() => {
                                          setModalMoreRowId(null);
                                          handleModalAction(row, 'word');
                                        }}
                                        className="w-full px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 flex items-center gap-2 cursor-pointer"
                                      >
                                        <FileCode2 className="w-3.5 h-3.5 text-blue-600" />
                                        <span>Unduh Word (.doc)</span>
                                      </button>
                                      <button
                                        type="button"
                                        onClick={() => {
                                          setModalMoreRowId(null);
                                          handleModalAction(row, 'csv');
                                        }}
                                        className="w-full px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 flex items-center gap-2 cursor-pointer"
                                      >
                                        <FileText className="w-3.5 h-3.5 text-slate-600" />
                                        <span>Unduh CSV (.csv)</span>
                                      </button>
                                    </div>
                                  )}
                                </div>
                              </div>
                            </td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
              )}
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
