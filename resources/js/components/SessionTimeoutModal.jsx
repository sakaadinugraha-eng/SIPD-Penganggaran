import React, { useEffect, useRef } from 'react';
import { Clock, LogOut, RefreshCw } from 'lucide-react';

function formatCountdown(totalSeconds) {
  const safe = Math.max(0, Math.floor(totalSeconds));
  const mins = String(Math.floor(safe / 60)).padStart(2, '0');
  const secs = String(safe % 60).padStart(2, '0');
  return `${mins}:${secs}`;
}

export default function SessionTimeoutModal({
  open,
  remainingSeconds,
  extending,
  onExtend,
  onLogoutNow,
}) {
  const extendBtnRef = useRef(null);

  useEffect(() => {
    if (!open) return;
    extendBtnRef.current?.focus();

    const handleKeyDown = (e) => {
      if (e.key === 'Escape' && !extending) {
        onExtend();
      }
    };
    window.addEventListener('keydown', handleKeyDown);
    return () => window.removeEventListener('keydown', handleKeyDown);
  }, [open, extending, onExtend]);

  if (!open) return null;

  return (
    <div
      className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-900/50"
      role="dialog"
      aria-modal="true"
      aria-labelledby="session-timeout-title"
      aria-describedby="session-timeout-desc"
    >
      <div className="w-full max-w-md bg-white border border-slate-200 rounded-2xl shadow-2xl p-6 text-slate-800">
        <div className="flex items-start gap-3.5">
          <div className="w-10 h-10 rounded-xl bg-amber-50 border border-amber-200 text-amber-700 flex items-center justify-center shrink-0">
            <Clock className="w-5 h-5" aria-hidden="true" />
          </div>
          <div className="min-w-0 flex-1">
            <h2 id="session-timeout-title" className="text-base font-bold text-slate-900">
              Sesi Hampir Berakhir
            </h2>
            <p id="session-timeout-desc" className="text-sm text-slate-600 mt-1 leading-relaxed">
              Tidak ada aktivitas terdeteksi. Demi keamanan, Anda akan otomatis keluar dalam waktu:
            </p>
          </div>
        </div>

        <div className="my-5 py-3 px-4 rounded-xl bg-slate-50 border border-slate-200 flex items-center justify-between">
          <span className="text-xs font-semibold uppercase tracking-wider text-slate-600">
            Sisa waktu sesi
          </span>
          <span
            className="text-2xl font-bold text-slate-900 tabular-nums"
            aria-live="polite"
          >
            {formatCountdown(remainingSeconds)}
          </span>
        </div>

        <div className="flex flex-col-reverse sm:flex-row sm:justify-end gap-2.5">
          <button
            type="button"
            onClick={onLogoutNow}
            disabled={extending}
            className="inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 text-slate-700 text-sm font-semibold transition cursor-pointer disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-slate-500 focus-visible:ring-offset-2"
          >
            <LogOut className="w-4 h-4" aria-hidden="true" />
            <span>Logout Sekarang</span>
          </button>

          <button
            ref={extendBtnRef}
            type="button"
            onClick={onExtend}
            disabled={extending}
            className="inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-semibold shadow-sm transition cursor-pointer disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-indigo-600 focus-visible:ring-offset-2"
          >
            <RefreshCw className={`w-4 h-4 ${extending ? 'animate-spin' : ''}`} aria-hidden="true" />
            <span>{extending ? 'Memperpanjang...' : 'Tetap Masuk'}</span>
          </button>
        </div>
      </div>
    </div>
  );
}
