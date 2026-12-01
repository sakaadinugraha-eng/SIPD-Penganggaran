import React, { useState, useEffect, useMemo, useCallback } from 'react';
import {
  GitBranch,
  RefreshCw,
  Download,
  Play,
  Plus,
  X,
  Search,
  Loader2,
  AlertCircle,
  ArrowUpRight,
  ArrowDownRight,
  Building2,
  Layers,
  CheckCircle2,
  SlidersHorizontal,
} from 'lucide-react';
import { toast } from 'react-hot-toast';

const LEVEL_TABS = [
  { id: 'sub_kegiatan', label: 'Sub Kegiatan' },
  { id: 'kegiatan', label: 'Kegiatan' },
  { id: 'program', label: 'Program' },
];

const formatRupiah = (val) =>
  'Rp ' +
  Number(val || 0).toLocaleString('id-ID', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  });

const formatNumber = (val) => Number(val || 0).toLocaleString('id-ID');

export default function KomparasiStruktur({ tahunAnggaran = '2026' }) {
  const [optionsLoading, setOptionsLoading] = useState(true);
  const [sources, setSources] = useState([]);
  const [skpds, setSkpds] = useState([]);

  const [acuan, setAcuan] = useState('');
  const [pembandings, setPembandings] = useState(['']);
  const [selectedSkpd, setSelectedSkpd] = useState('all');
  const [paramsModalOpen, setParamsModalOpen] = useState(false);

  const [loading, setLoading] = useState(false);
  const [errorMsg, setErrorMsg] = useState(null);
  const [result, setResult] = useState(null);

  // Detail inspection state
  const [activeMainTab, setActiveMainTab] = useState('summary'); // 'summary' | 'detail'
  const [activeCompIdx, setActiveCompIdx] = useState(0);
  const [activeLevel, setActiveLevel] = useState('sub_kegiatan');
  const [diffFilter, setDiffFilter] = useState('all'); // 'all' | 'added' | 'removed'
  const [searchQuery, setSearchQuery] = useState('');

  // Load sources & SKPDs
  const fetchOptions = useCallback(async () => {
    setOptionsLoading(true);
    setErrorMsg(null);
    try {
      const res = await fetch(`/api/laporan/perbup/options?tahun_anggaran=${encodeURIComponent(tahunAnggaran)}`);
      const json = await res.json();
      if (json.status !== 'success') {
        throw new Error(json.message || 'Gagal memuat daftar tahapan.');
      }
      const srcs = json.data?.sources || [];
      setSources(srcs);
      setSkpds(json.data?.skpds || []);

      if (srcs.length >= 2) {
        setAcuan(srcs[0].id);
        setPembandings([srcs[1].id]);
      } else if (srcs.length === 1) {
        setAcuan(srcs[0].id);
        setPembandings([srcs[0].id]);
      } else {
        setAcuan('');
        setPembandings(['']);
      }
    } catch (err) {
      setErrorMsg(err.message || 'Gagal memuat konfigurasi komparasi.');
    } finally {
      setOptionsLoading(false);
    }
  }, [tahunAnggaran]);

  useEffect(() => {
    setSelectedSkpd('all');
    setResult(null);
    fetchOptions();
  }, [fetchOptions]);

  const runComparison = useCallback(
    async (customAcuan, customPembandings, customSkpd) => {
      const targetAcuan = customAcuan ?? acuan;
      const targetPembandings = (customPembandings ?? pembandings).filter(Boolean);
      const targetSkpd = customSkpd ?? selectedSkpd;

      if (!targetAcuan || targetPembandings.length === 0) {
        toast.error('Pilih Tahapan Acuan dan minimal 1 Tahapan Pembanding.');
        return;
      }

      setLoading(true);
      setErrorMsg(null);
      try {
        const params = new URLSearchParams({
          tahun_anggaran: String(tahunAnggaran),
          acuan: targetAcuan,
          kode_skpd: targetSkpd,
        });
        targetPembandings.forEach((p) => params.append('pembanding[]', p));

        const res = await fetch(`/api/laporan/komparasi-struktur?${params.toString()}`);
        const json = await res.json();
        if (json.status !== 'success') {
          throw new Error(json.message || 'Gagal memproses komparasi struktur.');
        }
        setResult(json.data);
        setActiveCompIdx(0);
      } catch (err) {
        setErrorMsg(err.message || 'Terjadi kesalahan saat membandingkan struktur.');
      } finally {
        setLoading(false);
      }
    },
    [tahunAnggaran, acuan, pembandings, selectedSkpd]
  );

  // Auto-run once options are loaded and >=2 sources exist
  useEffect(() => {
    if (!optionsLoading && acuan && pembandings[0] && result === null && !loading) {
      runComparison(acuan, pembandings, selectedSkpd);
    }
  }, [optionsLoading, acuan, pembandings, selectedSkpd, result, loading, runComparison]);

  const handleAddPembanding = () => {
    if (pembandings.length >= 4) return;
    const unused = sources.find((s) => s.id !== acuan && !pembandings.includes(s.id));
    setPembandings((prev) => [...prev, unused ? unused.id : '']);
  };

  const handleRemovePembanding = (idx) => {
    if (pembandings.length <= 1) return;
    setPembandings((prev) => prev.filter((_, i) => i !== idx));
  };

  const handleChangePembanding = (idx, value) => {
    setPembandings((prev) => prev.map((v, i) => (i === idx ? value : v)));
  };

  const handleResetParams = () => {
    if (sources.length >= 2) {
      setAcuan(sources[0].id);
      setPembandings([sources[1].id]);
    } else if (sources.length === 1) {
      setAcuan(sources[0].id);
      setPembandings([sources[0].id]);
    } else {
      setAcuan('');
      setPembandings(['']);
    }
    setSelectedSkpd('all');
  };

  const activeComparison = result?.comparisons?.[activeCompIdx] || null;
  const activeLevelData = activeComparison?.[activeLevel] || {
    added: [],
    removed: [],
    added_count: 0,
    removed_count: 0,
  };

  const detailRows = useMemo(() => {
    const added = (activeLevelData.added || []).map((item) => ({ ...item, type: 'added' }));
    const removed = (activeLevelData.removed || []).map((item) => ({ ...item, type: 'removed' }));
    let combined =
      diffFilter === 'added'
        ? added
        : diffFilter === 'removed'
        ? removed
        : [...added, ...removed];

    const q = searchQuery.trim().toLowerCase();
    if (q) {
      combined = combined.filter((item) => {
        const matchSelf =
          String(item.kode || '').toLowerCase().includes(q) ||
          String(item.nama || '').toLowerCase().includes(q);
        const matchSkpd = (item.skpds || []).some(
          (s) =>
            String(s.nama_skpd || '').toLowerCase().includes(q) ||
            String(s.kode_skpd || '').toLowerCase().includes(q)
        );
        return matchSelf || matchSkpd;
      });
    }
    return combined;
  }, [activeLevelData, diffFilter, searchQuery]);

  const handleExportExcel = () => {
    if (!result || !result.stages?.length) {
      toast.error('Tidak ada data komparasi untuk diekspor.');
      return;
    }

    const esc = (str) =>
      String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');

    const stages = result.stages;
    const summaryRows = [
      { no: 1, label: 'PROGRAM', key: 'program' },
      { no: 2, label: 'KEGIATAN', key: 'kegiatan' },
      { no: 3, label: 'SUB KEGIATAN', key: 'sub_kegiatan' },
    ];

    const summaryHead1 = stages
      .map((st) => `<th colspan="2">${esc(st.label)}${st.is_acuan ? ' (Acuan)' : ''}</th>`)
      .join('');
    const summaryHead2 = stages.map(() => `<th>Jumlah</th><th>Pagu (Rp)</th>`).join('');
    const summaryBody = summaryRows
      .map(
        (r) => `<tr>
          <td style="text-align:center;">${r.no}</td>
          <td class="txt"><b>${r.label}</b></td>
          ${stages
            .map((st) => {
              const cnt = st[`${r.key}_count`] ?? 0;
              const pagu = Math.round(Number(st[`${r.key}_pagu`] || 0));
              return `<td class="num">${cnt}</td><td class="num">${pagu}</td>`;
            })
            .join('')}
        </tr>`
      )
      .join('');

    const detailBody = detailRows
      .map((item, idx) => {
        const statusLabel = item.type === 'added' ? 'Bertambah (+)' : 'Berkurang (-)';
        const skpdText = (item.skpds || []).map((s) => `${s.kode_skpd} ${s.nama_skpd}`).join('; ');
        return `<tr>
          <td style="text-align:center;">${idx + 1}</td>
          <td class="txt">${statusLabel}</td>
          <td class="txt">${esc(item.kode || '-')}</td>
          <td class="txt">${esc(item.nama || '-')}</td>
          <td class="txt">${esc(skpdText || '-')}</td>
          <td class="num">${Math.round(Number(item.pagu_acuan || 0))}</td>
          <td class="num">${Math.round(Number(item.pagu_pembanding || 0))}</td>
          <td class="num">${Math.round(Number(item.selisih || 0))}</td>
        </tr>`;
      })
      .join('');

    const levelLabel = LEVEL_TABS.find((t) => t.id === activeLevel)?.label || activeLevel;
    const compLabel = activeComparison?.pembanding_label || '';

    const html = `
      <html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">
      <head>
        <meta charset="utf-8" />
        <style>
          table { border-collapse: collapse; font-family: Calibri, Arial, sans-serif; font-size: 10pt; margin-bottom: 18px; }
          th, td { border: 1px solid #cbd5e1; padding: 5px 8px; vertical-align: top; }
          th { background: #312e81; color: #ffffff; font-weight: bold; text-align: center; }
          .txt { text-align: left; mso-number-format:"\\@"; white-space: normal; }
          .num { text-align: right; mso-number-format:"\\#\\,\\#\\#0"; white-space: nowrap; }
        </style>
      </head>
      <body>
        <h3 style="font-family:Calibri,Arial,sans-serif;">Komparasi Struktur Anggaran - TA ${esc(tahunAnggaran)}</h3>
        <table>
          <thead>
            <tr><th rowspan="2">No</th><th rowspan="2">Uraian</th>${summaryHead1}</tr>
            <tr>${summaryHead2}</tr>
          </thead>
          <tbody>${summaryBody}</tbody>
        </table>
        <h4 style="font-family:Calibri,Arial,sans-serif;">Detail Perubahan ${esc(levelLabel)} (${esc(stages[0]?.label)} vs ${esc(compLabel)})</h4>
        <table>
          <thead>
            <tr>
              <th>No</th>
              <th>Status</th>
              <th>Kode</th>
              <th>Uraian ${esc(levelLabel)}</th>
              <th>SKPD Terkait</th>
              <th>Pagu Acuan</th>
              <th>Pagu Pembanding</th>
              <th>Selisih</th>
            </tr>
          </thead>
          <tbody>${detailBody || '<tr><td colspan="8" style="text-align:center;">Tidak ada perbedaan struktur.</td></tr>'}</tbody>
        </table>
      </body>
      </html>`;

    const blob = new Blob(['\uFEFF' + html], { type: 'application/vnd.ms-excel;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = `komparasi-struktur-TA${tahunAnggaran}.xls`;
    link.click();
    URL.revokeObjectURL(url);
    toast.success('Export Excel Komparasi Struktur berhasil');
  };

  const stages = result?.stages || [];
  const acuanStage = stages[0] || null;

  return (
    <div className="space-y-5">
      {/* Header */}
      <div className="bg-white rounded-2xl border border-slate-200 p-5 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
        <div>
          <div className="flex items-center gap-2 text-xs font-semibold text-indigo-700 uppercase tracking-wider">
            <GitBranch className="w-4 h-4" />
            <span>Olah Data &rsaquo; Komparasi Struktur</span>
          </div>
          <h2 className="text-xl font-bold text-slate-900 mt-1">
            Komparasi Struktur (TA {tahunAnggaran})
          </h2>
          <p className="text-xs text-slate-600 mt-0.5">
            Lacak jumlah, pagu, serta daftar Program, Kegiatan, dan Sub Kegiatan yang bertambah atau berkurang antar tahapan anggaran (berbasis nama unik).
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-2">
          <button
            type="button"
            onClick={() => setParamsModalOpen(true)}
            className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-xs font-semibold text-white transition cursor-pointer"
          >
            <SlidersHorizontal className="w-3.5 h-3.5" />
            <span>Atur Parameter</span>
          </button>

          <button
            type="button"
            onClick={() => runComparison()}
            disabled={loading || optionsLoading}
            className="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-xs font-semibold text-slate-700 transition cursor-pointer disabled:opacity-50"
          >
            <RefreshCw className={`w-3.5 h-3.5 ${loading ? 'animate-spin' : ''}`} />
            <span>Muat Ulang</span>
          </button>

          <button
            type="button"
            onClick={handleExportExcel}
            disabled={!result || loading}
            className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-xs font-semibold text-white transition cursor-pointer disabled:opacity-50"
          >
            <Download className="w-3.5 h-3.5" />
            <span>Export Excel</span>
          </button>
        </div>
      </div>

      {/* Ringkasan Parameter Aktif */}
      <div className="bg-white rounded-2xl border border-slate-200 px-4 py-3 flex flex-wrap items-center justify-between gap-2 text-xs">
        <div className="flex flex-wrap items-center gap-2">
          <span className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Parameter:</span>
          <span className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-indigo-50 border border-indigo-200 text-indigo-800 font-semibold">
            <span className="text-[10px] uppercase text-indigo-500">Acuan</span>
            <span>{sources.find((s) => s.id === acuan)?.label || '-'}</span>
          </span>
          {pembandings.filter(Boolean).map((pId, idx) => (
            <span
              key={`${pId}-${idx}`}
              className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-slate-100 border border-slate-200 text-slate-800 font-semibold"
            >
              <span className="text-[10px] uppercase text-slate-500">Pembanding {idx + 1}</span>
              <span>{sources.find((s) => s.id === pId)?.label || pId}</span>
            </span>
          ))}
          <span className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-slate-50 border border-slate-200 text-slate-700 font-medium">
            <Building2 className="w-3 h-3 text-slate-400" />
            <span>
              {selectedSkpd === 'all'
                ? 'Seluruh SKPD'
                : skpds.find((sk) => sk.kode_skpd === selectedSkpd)?.nama_skpd || selectedSkpd}
            </span>
          </span>
        </div>
        <button
          type="button"
          onClick={() => setParamsModalOpen(true)}
          className="text-xs font-semibold text-indigo-600 hover:text-indigo-800 hover:underline cursor-pointer"
        >
          Ubah Parameter &rarr;
        </button>
      </div>

      {/* Modal Parameter Komparasi Struktur */}
      {paramsModalOpen && (
        <div className="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4">
          <div className="bg-white rounded-2xl border border-slate-200 max-w-2xl w-full shadow-xl overflow-hidden">
            <div className="px-5 py-4 border-b border-slate-200 flex items-center justify-between bg-slate-50">
              <div className="flex items-center gap-2">
                <SlidersHorizontal className="w-4 h-4 text-indigo-600" />
                <h3 className="text-sm font-bold text-slate-900">Parameter Komparasi Struktur</h3>
              </div>
              <button
                type="button"
                onClick={() => setParamsModalOpen(false)}
                aria-label="Tutup"
                className="p-1.5 rounded-lg text-slate-500 hover:bg-slate-200 cursor-pointer"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <div className="p-5 space-y-4 max-h-[75vh] overflow-y-auto">
              {/* 1. Tahapan Acuan */}
              <div className="rounded-xl border border-indigo-200/80 bg-indigo-50/40 p-4 space-y-2">
                <label className="block text-xs font-bold text-indigo-800">
                  1. Tahapan Acuan (Awal / Wajib)
                </label>
                <select
                  value={acuan}
                  onChange={(e) => setAcuan(e.target.value)}
                  disabled={optionsLoading}
                  className="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs font-semibold text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                >
                  <option value="">-- Pilih Tahapan Acuan --</option>
                  {sources.map((s) => (
                    <option key={s.id} value={s.id}>
                      {s.label}
                    </option>
                  ))}
                </select>
              </div>

              {/* 2. Tahapan Pembanding */}
              <div className="rounded-xl border border-slate-200 bg-slate-50/60 p-4 space-y-3">
                <div className="flex items-center justify-between gap-2">
                  <label className="text-xs font-bold text-slate-800">
                    2. Tahapan Pembanding (1 s/d 4 Tahapan)
                  </label>
                  {pembandings.length < 4 ? (
                    <button
                      type="button"
                      onClick={handleAddPembanding}
                      className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-white border border-slate-200 hover:border-indigo-300 text-[11px] font-semibold text-indigo-700 cursor-pointer transition"
                    >
                      <Plus className="w-3 h-3" />
                      <span>Tambah Pembanding</span>
                    </button>
                  ) : (
                    <span className="px-2 py-0.5 rounded-md bg-slate-200 text-slate-600 text-[10px] font-bold">
                      Maksimal 4 Pembanding
                    </span>
                  )}
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  {pembandings.map((val, idx) => (
                    <div key={idx} className="space-y-1">
                      <div className="flex items-center justify-between">
                        <span className="text-[11px] font-semibold text-slate-600">
                          Pembanding {idx + 1} {idx === 0 ? '(Wajib)' : '(Opsional)'}
                        </span>
                        {pembandings.length > 1 && (
                          <button
                            type="button"
                            onClick={() => handleRemovePembanding(idx)}
                            className="text-[10.5px] font-semibold text-rose-600 hover:underline cursor-pointer"
                          >
                            Hapus
                          </button>
                        )}
                      </div>
                      <select
                        value={val}
                        onChange={(e) => handleChangePembanding(idx, e.target.value)}
                        disabled={optionsLoading}
                        className="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs font-medium text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                      >
                        <option value="">-- Pilih Pembanding {idx + 1} --</option>
                        {sources.map((s) => (
                          <option key={s.id} value={s.id}>
                            {s.label}
                          </option>
                        ))}
                      </select>
                    </div>
                  ))}
                </div>
              </div>

              {/* 3. Batasi ke SKPD */}
              <div className="space-y-1.5">
                <label className="block text-xs font-bold text-slate-700">
                  Batasi ke SKPD (Opsional)
                </label>
                <select
                  value={selectedSkpd}
                  onChange={(e) => setSelectedSkpd(e.target.value)}
                  disabled={optionsLoading}
                  className="w-full px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs font-medium text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                >
                  <option value="all">Seluruh SKPD ({skpds.length})</option>
                  {skpds.map((sk) => (
                    <option key={sk.kode_skpd} value={sk.kode_skpd}>
                      {sk.kode_skpd} — {sk.nama_skpd}
                    </option>
                  ))}
                </select>
              </div>
            </div>

            <div className="px-5 py-3.5 border-t border-slate-200 bg-slate-50 flex flex-wrap items-center justify-between gap-2">
              <button
                type="button"
                onClick={handleResetParams}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold text-slate-600 hover:bg-slate-200/70 cursor-pointer transition"
              >
                <RefreshCw className="w-3.5 h-3.5" />
                <span>Reset Parameter</span>
              </button>

              <div className="flex items-center gap-2">
                <button
                  type="button"
                  onClick={() => setParamsModalOpen(false)}
                  className="px-3.5 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-100 text-xs font-semibold text-slate-700 cursor-pointer transition"
                >
                  Batal
                </button>
                <button
                  type="button"
                  onClick={() => {
                    setParamsModalOpen(false);
                    runComparison();
                  }}
                  disabled={loading || optionsLoading || !acuan || !pembandings.some(Boolean)}
                  className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-xs font-bold text-white transition cursor-pointer disabled:opacity-50"
                >
                  <Play className="w-3.5 h-3.5" />
                  <span>Terapkan &amp; Jalankan</span>
                </button>
              </div>
            </div>
          </div>
        </div>
      )}

      {/* Error Notice */}
      {errorMsg && (
        <div className="rounded-2xl border border-rose-200 bg-rose-50 px-4 py-3 flex items-center gap-2.5 text-xs text-rose-800">
          <AlertCircle className="w-4 h-4 text-rose-600 shrink-0" />
          <span>{errorMsg}</span>
        </div>
      )}

      {/* Loading State */}
      {loading && !result && (
        <div className="bg-white rounded-2xl border border-slate-200 p-12 text-center text-xs text-slate-500">
          <Loader2 className="w-6 h-6 animate-spin text-indigo-600 mx-auto mb-2" />
          Menghitung perbandingan struktur antar tahapan...
        </div>
      )}

      {/* Ringkasan & Detail dalam Tab */}
      {result && stages.length > 0 && (
        <div className="space-y-4">
          <div className="flex flex-wrap items-center gap-2 border-b border-slate-200 pb-2">
            <button
              type="button"
              onClick={() => setActiveMainTab('summary')}
              className={`inline-flex items-center gap-2 px-4 py-2 rounded-xl text-xs font-bold transition cursor-pointer ${
                activeMainTab === 'summary'
                  ? 'bg-indigo-600 text-white shadow-xs'
                  : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-50'
              }`}
            >
              <Layers className="w-3.5 h-3.5" />
              <span>Ringkasan Jumlah &amp; Pagu per Tahapan</span>
            </button>

            <button
              type="button"
              onClick={() => setActiveMainTab('detail')}
              className={`inline-flex items-center gap-2 px-4 py-2 rounded-xl text-xs font-bold transition cursor-pointer ${
                activeMainTab === 'detail'
                  ? 'bg-indigo-600 text-white shadow-xs'
                  : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-50'
              }`}
            >
              <GitBranch className="w-3.5 h-3.5" />
              <span>Detail Perubahan Struktur (Bertambah &amp; Berkurang)</span>
              {activeComparison && (
                <span
                  className={`px-1.5 py-0.5 rounded-md text-[10px] font-bold ${
                    activeMainTab === 'detail'
                      ? 'bg-white/20 text-white'
                      : 'bg-slate-100 text-slate-700'
                  }`}
                >
                  +{(activeComparison.sub_kegiatan?.added_count || 0) + (activeComparison.kegiatan?.added_count || 0) + (activeComparison.program?.added_count || 0)} / -
                  {(activeComparison.sub_kegiatan?.removed_count || 0) + (activeComparison.kegiatan?.removed_count || 0) + (activeComparison.program?.removed_count || 0)}
                </span>
              )}
            </button>
          </div>

          {activeMainTab === 'summary' && (
          <div className="bg-white rounded-2xl border border-slate-200 overflow-hidden">
            <div className="px-5 py-3.5 border-b border-slate-200 flex flex-wrap items-center justify-between gap-2 bg-slate-50/70">
              <div className="flex items-center gap-2">
                <Layers className="w-4 h-4 text-indigo-600" />
                <h3 className="text-xs font-bold uppercase tracking-wider text-slate-700">
                  Ringkasan Jumlah &amp; Pagu per Tahapan
                </h3>
              </div>
              <span className="text-[11px] font-medium text-slate-500">
                {stages.length} tahapan &bull; Berbasis nama unik
              </span>
            </div>

            <div className="overflow-x-auto">
              <table className="w-full text-left border-collapse text-xs">
                <thead>
                  <tr className="bg-slate-50 border-b border-slate-200 text-[11px] font-bold text-slate-600 uppercase">
                    <th rowSpan={2} className="py-2.5 px-4 w-12 text-center border-r border-slate-200">
                      No
                    </th>
                    <th rowSpan={2} className="py-2.5 px-4 min-w-[160px] border-r border-slate-200">
                      Uraian
                    </th>
                    {stages.map((st, idx) => (
                      <th
                        key={`${st.id}-${idx}`}
                        colSpan={2}
                        className={`py-2.5 px-4 text-center border-r border-slate-200 last:border-r-0 ${
                          st.is_acuan ? 'bg-indigo-50/60 text-indigo-900' : ''
                        }`}
                      >
                        <div className="flex items-center justify-center gap-1.5">
                          <span>{st.label}</span>
                          {st.is_acuan && (
                            <span className="px-1.5 py-0.5 rounded bg-indigo-100 text-indigo-700 text-[9px] font-extrabold">
                              ACUAN
                            </span>
                          )}
                        </div>
                      </th>
                    ))}
                  </tr>
                  <tr className="bg-slate-50/60 border-b border-slate-200 text-[10.5px] font-bold text-slate-500 uppercase">
                    {stages.map((st, idx) => (
                      <React.Fragment key={`sub-${st.id}-${idx}`}>
                        <th className="py-2 px-3 text-right">Jumlah</th>
                        <th className="py-2 px-4 text-right border-r border-slate-200 last:border-r-0">
                          Pagu (Rp)
                        </th>
                      </React.Fragment>
                    ))}
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {[
                    { no: 1, label: 'PROGRAM', key: 'program' },
                    { no: 2, label: 'KEGIATAN', key: 'kegiatan' },
                    { no: 3, label: 'SUB KEGIATAN', key: 'sub_kegiatan' },
                  ].map((row) => (
                    <tr
                      key={row.key}
                      onClick={() => {
                        setActiveLevel(row.key);
                        setActiveMainTab('detail');
                      }}
                      title="Klik untuk melihat detail bertambah/berkurang"
                      className={`transition cursor-pointer ${
                        activeLevel === row.key ? 'bg-indigo-50/35' : 'hover:bg-slate-50'
                      }`}
                    >
                      <td className="py-3 px-4 text-center font-semibold text-slate-500 border-r border-slate-100">
                        {row.no}
                      </td>
                      <td className="py-3 px-4 font-bold text-slate-800 border-r border-slate-100">
                        {row.label}
                      </td>
                      {stages.map((st, idx) => {
                        const count = st[`${row.key}_count`] ?? 0;
                        const pagu = st[`${row.key}_pagu`] ?? 0;
                        const acuanCount = acuanStage?.[`${row.key}_count`] ?? count;
                        const delta = st.is_acuan ? 0 : count - acuanCount;
                        return (
                          <React.Fragment key={`${row.key}-${st.id}-${idx}`}>
                            <td className="py-3 px-3 text-right tabular-nums whitespace-nowrap">
                              <span className="font-extrabold text-slate-900 text-sm">
                                {formatNumber(count)}
                              </span>
                              {!st.is_acuan && delta !== 0 && (
                                <span
                                  className={`ml-1.5 inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-bold ${
                                    delta > 0
                                      ? 'bg-emerald-100 text-emerald-800'
                                      : 'bg-rose-100 text-rose-800'
                                  }`}
                                >
                                  {delta > 0 ? `+${delta}` : delta}
                                </span>
                              )}
                            </td>
                            <td className="py-3 px-4 text-right font-medium text-slate-700 tabular-nums whitespace-nowrap border-r border-slate-100 last:border-r-0">
                              {formatRupiah(pagu)}
                            </td>
                          </React.Fragment>
                        );
                      })}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>
          )}

          {/* Detail Perubahan Struktur (Bertambah / Berkurang) */}
          {activeMainTab === 'detail' && result.comparisons?.length > 0 && (
            <div className="bg-white rounded-2xl border border-slate-200 overflow-hidden">
              <div className="px-5 py-4 border-b border-slate-200 bg-slate-50/70 space-y-3">
                <div className="flex flex-wrap items-center justify-between gap-3">
                  <div>
                    <h3 className="text-sm font-bold text-slate-900">
                      Detail Perubahan Struktur (Bertambah &amp; Berkurang)
                    </h3>
                    <p className="text-[11px] text-slate-500 mt-0.5">
                      Acuan: <strong className="text-slate-700">{acuanStage?.label}</strong> vs Pembanding:{' '}
                      <strong className="text-slate-700">{activeComparison?.pembanding_label}</strong>
                    </p>
                  </div>

                  {/* Pembanding Switcher if >1 */}
                  {result.comparisons.length > 1 && (
                    <div className="flex flex-wrap items-center gap-1.5">
                      {result.comparisons.map((comp, idx) => (
                        <button
                          key={comp.pembanding_id}
                          type="button"
                          onClick={() => setActiveCompIdx(idx)}
                          className={`px-3 py-1.5 rounded-xl text-xs font-semibold transition cursor-pointer ${
                            activeCompIdx === idx
                              ? 'bg-indigo-600 text-white'
                              : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'
                          }`}
                        >
                          vs {comp.pembanding_label}
                        </button>
                      ))}
                    </div>
                  )}
                </div>

                {/* Level Tabs + Status Filter + Search */}
                <div className="flex flex-wrap items-center justify-between gap-3 pt-1">
                  <div className="flex flex-wrap items-center gap-1.5">
                    {LEVEL_TABS.map((tab) => {
                      const lvlStats = activeComparison?.[tab.id] || { added_count: 0, removed_count: 0 };
                      const isActive = activeLevel === tab.id;
                      return (
                        <button
                          key={tab.id}
                          type="button"
                          onClick={() => setActiveLevel(tab.id)}
                          className={`inline-flex items-center gap-2 px-3 py-1.5 rounded-xl text-xs font-semibold transition cursor-pointer ${
                            isActive
                              ? 'bg-indigo-600 text-white'
                              : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'
                          }`}
                        >
                          <span>{tab.label}</span>
                          <span
                            className={`px-1.5 py-0.5 rounded-md text-[10px] font-bold ${
                              isActive
                                ? 'bg-white/20 text-white'
                                : 'bg-slate-100 text-slate-700'
                            }`}
                          >
                            +{lvlStats.added_count} / -{lvlStats.removed_count}
                          </span>
                        </button>
                      );
                    })}
                  </div>

                  <div className="flex flex-wrap items-center gap-2">
                    <div className="inline-flex rounded-xl border border-slate-200 bg-white p-0.5 text-[11px] font-semibold">
                      <button
                        type="button"
                        onClick={() => setDiffFilter('all')}
                        className={`px-2.5 py-1 rounded-lg cursor-pointer transition ${
                          diffFilter === 'all' ? 'bg-slate-900 text-white' : 'text-slate-600 hover:text-slate-900'
                        }`}
                      >
                        Semua ({activeLevelData.added_count + activeLevelData.removed_count})
                      </button>
                      <button
                        type="button"
                        onClick={() => setDiffFilter('added')}
                        className={`px-2.5 py-1 rounded-lg cursor-pointer transition ${
                          diffFilter === 'added' ? 'bg-emerald-600 text-white' : 'text-emerald-700 hover:bg-emerald-50'
                        }`}
                      >
                        Bertambah (+{activeLevelData.added_count})
                      </button>
                      <button
                        type="button"
                        onClick={() => setDiffFilter('removed')}
                        className={`px-2.5 py-1 rounded-lg cursor-pointer transition ${
                          diffFilter === 'removed' ? 'bg-rose-600 text-white' : 'text-rose-700 hover:bg-rose-50'
                        }`}
                      >
                        Berkurang (-{activeLevelData.removed_count})
                      </button>
                    </div>

                    <div className="relative">
                      <Search className="w-3.5 h-3.5 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                      <input
                        type="text"
                        value={searchQuery}
                        onChange={(e) => setSearchQuery(e.target.value)}
                        placeholder="Cari kode, uraian, atau SKPD..."
                        className="pl-8 pr-3 py-1.5 rounded-xl border border-slate-200 bg-white text-xs text-slate-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 w-56"
                      />
                    </div>
                  </div>
                </div>
              </div>

              <div className="overflow-x-auto">
                {detailRows.length === 0 ? (
                  <div className="p-10 text-center text-xs text-slate-500">
                    <CheckCircle2 className="w-6 h-6 text-emerald-500 mx-auto mb-2" />
                    Tidak ada perubahan (bertambah/berkurang) pada level{' '}
                    <strong>{LEVEL_TABS.find((t) => t.id === activeLevel)?.label}</strong> untuk filter ini.
                  </div>
                ) : (
                  <table className="w-full text-left border-collapse text-xs">
                    <thead>
                      <tr className="bg-slate-50 border-b border-slate-200 text-[11px] font-bold text-slate-600 uppercase">
                        <th className="py-2.5 px-3 w-12 text-center">No</th>
                        <th className="py-2.5 px-3 whitespace-nowrap">Status</th>
                        <th className="py-2.5 px-3 whitespace-nowrap">Kode</th>
                        <th className="py-2.5 px-3 min-w-[260px]">
                          Uraian {LEVEL_TABS.find((t) => t.id === activeLevel)?.label}
                        </th>
                        <th className="py-2.5 px-3 min-w-[220px]">SKPD Terkait</th>
                        <th className="py-2.5 px-3 text-right whitespace-nowrap">Pagu Acuan</th>
                        <th className="py-2.5 px-3 text-right whitespace-nowrap">Pagu Pembanding</th>
                        <th className="py-2.5 px-3 text-right whitespace-nowrap">Selisih</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                      {detailRows.map((item, idx) => {
                        const isAdded = item.type === 'added';
                        const skpdList = item.skpds || [];
                        return (
                          <tr key={`${item.type}-${item.kode}-${idx}`} className="hover:bg-slate-50/80">
                            <td className="py-2.5 px-3 text-center text-slate-500">{idx + 1}</td>
                            <td className="py-2.5 px-3 whitespace-nowrap">
                              {isAdded ? (
                                <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-emerald-100 text-emerald-800 text-[10.5px] font-bold">
                                  <ArrowUpRight className="w-3 h-3" />
                                  <span>Bertambah</span>
                                </span>
                              ) : (
                                <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-rose-100 text-rose-800 text-[10.5px] font-bold">
                                  <ArrowDownRight className="w-3 h-3" />
                                  <span>Berkurang</span>
                                </span>
                              )}
                            </td>
                            <td className="py-2.5 px-3 font-mono text-[11px] text-slate-600 whitespace-nowrap">
                              {item.kode || '-'}
                            </td>
                            <td className="py-2.5 px-3 font-semibold text-slate-900">
                              {item.nama || '-'}
                            </td>
                            <td className="py-2.5 px-3">
                              {skpdList.length === 0 ? (
                                <span className="text-slate-400">-</span>
                              ) : (
                                <div className="space-y-0.5">
                                  {skpdList.slice(0, 3).map((sk) => (
                                    <div key={sk.kode_skpd} className="flex items-center gap-1 text-[11px] text-slate-700">
                                      <Building2 className="w-3 h-3 text-slate-400 shrink-0" />
                                      <span className="truncate max-w-[260px]" title={`${sk.kode_skpd} - ${sk.nama_skpd}`}>
                                        {sk.nama_skpd}
                                      </span>
                                    </div>
                                  ))}
                                  {skpdList.length > 3 && (
                                    <div className="text-[10.5px] font-semibold text-indigo-600">
                                      +{skpdList.length - 3} SKPD lainnya
                                    </div>
                                  )}
                                </div>
                              )}
                            </td>
                            <td className="py-2.5 px-3 text-right tabular-nums text-slate-700 whitespace-nowrap">
                              {formatRupiah(item.pagu_acuan)}
                            </td>
                            <td className="py-2.5 px-3 text-right tabular-nums text-slate-700 whitespace-nowrap">
                              {formatRupiah(item.pagu_pembanding)}
                            </td>
                            <td
                              className={`py-2.5 px-3 text-right tabular-nums font-bold whitespace-nowrap ${
                                isAdded ? 'text-emerald-700' : 'text-rose-700'
                              }`}
                            >
                              {isAdded ? '+' : ''}
                              {formatRupiah(item.selisih)}
                            </td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                )}
              </div>
            </div>
          )}
        </div>
      )}
    </div>
  );
}
