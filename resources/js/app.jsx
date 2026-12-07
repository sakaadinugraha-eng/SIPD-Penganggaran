import React, { useState, useEffect, useCallback, lazy, Suspense } from 'react';
import { createRoot } from 'react-dom/client';

// Global fetch interceptor to automatically support subfolder deployments (e.g. http://10.50.2.10/sipd-local/public/)
(function() {
  const originalFetch = window.fetch;
  function getBaseUrl() {
    if (window.__APP_BASE__) {
      try {
        const parsed = new URL(window.__APP_BASE__, window.location.origin);
        return parsed.pathname.replace(/\/+$/, '');
      } catch {}
    }
    const path = window.location.pathname;
    const publicIdx = path.indexOf('/public');
    if (publicIdx !== -1) {
      return path.substring(0, publicIdx + 7); // returns e.g. "/sipd-local/public"
    }
    return '';
  }

  function getCookie(name) {
    const match = document.cookie.match(new RegExp('(?:^|; )' + name.replace(/([$?*|{}()[\]\\/+^])/g, '\\$1') + '=([^;]*)'));
    return match ? decodeURIComponent(match[1]) : '';
  }

  window.fetch = async function(input, init) {
    const base = getBaseUrl();
    if (base) {
      if (typeof input === 'string' && input.startsWith('/api')) {
        input = base + input;
      }
    }

    const method = (init?.method || 'GET').toUpperCase();
    if (!['GET', 'HEAD', 'OPTIONS'].includes(method)) {
      const headers = new Headers(init?.headers || {});
      if (!headers.has('X-XSRF-TOKEN') && !headers.has('X-CSRF-TOKEN')) {
        const xsrf = getCookie('XSRF-TOKEN');
        if (xsrf) {
          headers.set('X-XSRF-TOKEN', xsrf);
        } else {
          const metaToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
          if (metaToken) {
            headers.set('X-CSRF-TOKEN', metaToken);
          }
        }
      }
      init = { ...init, headers };
    }

    const res = await originalFetch.call(this, input, init);
    if (res.status === 401) {
      try {
        const data = await res.clone().json();
        if (data?.session_expired) {
          window.dispatchEvent(new CustomEvent('sipd:session-expired'));
        }
      } catch {}
    }
    return res;
  };
})();

import Login from './pages/Login';
import Sidebar from './components/Sidebar';
import Navbar from './components/Navbar';
import Footer from './components/Footer';
import SessionTimeoutModal from './components/SessionTimeoutModal';
import ChangePasswordModal from './components/ChangePasswordModal';
import useIdleSession from './hooks/useIdleSession';
import { Toaster, toast } from 'react-hot-toast';

const Dashboard = lazy(() => import('./pages/Dashboard'));
const SubKegiatan = lazy(() => import('./pages/SubKegiatan'));
const SkpdList = lazy(() => import('./pages/SkpdList'));
const KosongkanData = lazy(() => import('./pages/KosongkanData'));
const UserManagement = lazy(() => import('./pages/UserManagement'));
const RkaPrintView = lazy(() => import('./pages/RkaPrintView'));
const MasterAkun = lazy(() => import('./pages/MasterAkun'));
const MasterSumberDana = lazy(() => import('./pages/MasterSumberDana'));
const MasterSkpd = lazy(() => import('./pages/MasterSkpd'));
const Pendapatan = lazy(() => import('./pages/Pendapatan'));
const Pembiayaan = lazy(() => import('./pages/Pembiayaan'));
const PostingData = lazy(() => import('./pages/PostingData'));
const LaporanKelengkapanPerbup = lazy(() => import('./pages/LaporanKelengkapanPerbup'));
const LaporanPerbup = lazy(() => import('./pages/LaporanPerbup'));
const KomparasiStruktur = lazy(() => import('./pages/KomparasiStruktur'));
const ImportDatabase = lazy(() => import('./pages/ImportDatabase'));
const ActivityLogs = lazy(() => import('./pages/ActivityLogs'));

const VALID_TABS = new Set([
  'dashboard',
  'skpd',
  'subkegiatan',
  'pendapatan',
  'pembiayaan',
  'posting',
  'laporan-kelengkapan-perbup',
  'laporan-perbup',
  'komparasi-struktur',
  'master-skpd',
  'master-akun',
  'sumber-dana',
  'users',
  'activity-logs',
  'kosongkan',
  'import-db',
]);

function getInitialActiveTab() {
  try {
    const hashTab = window.location.hash.replace(/^#\/?/, '').trim();
    if (VALID_TABS.has(hashTab)) return hashTab;
    const savedTab = localStorage.getItem('sipd_active_tab');
    if (savedTab && VALID_TABS.has(savedTab)) return savedTab;
  } catch {}
  return 'dashboard';
}

function App() {
  const [user, setUser] = useState(null);
  const [checkingAuth, setCheckingAuth] = useState(true);
  const [sessionLifetimeSeconds, setSessionLifetimeSeconds] = useState(3600);
  const [sessionNotice, setSessionNotice] = useState('');
  const [changePasswordOpen, setChangePasswordOpen] = useState(false);
  const [activeTab, setActiveTab] = useState(getInitialActiveTab);
  const [stats, setStats] = useState(null);
  const [statsLoading, setStatsLoading] = useState(true);
  const [statsError, setStatsError] = useState(null);
  const [skpdList, setSkpdList] = useState([]);
  const [refreshing, setRefreshing] = useState(false);
  const [selectedSkpdFilter, setSelectedSkpdFilter] = useState(() => {
    try {
      return sessionStorage.getItem('sipd_selected_skpd') || 'all';
    } catch {
      return 'all';
    }
  });
  const [selectedSubUnitFilter, setSelectedSubUnitFilter] = useState(() => {
    try {
      return sessionStorage.getItem('sipd_selected_subunit') || 'all';
    } catch {
      return 'all';
    }
  });
  const [printViewSubKegiatanId, setPrintViewSubKegiatanId] = useState(null);
  const [printViewMode, setPrintViewMode] = useState('rincian'); // 'rincian' | 'paket'
  const [collapsed, setCollapsed] = useState(() => {
    try {
      return localStorage.getItem('sipd_sidebar_collapsed') === 'true';
    } catch {
      return false;
    }
  });
  const [mobileMenuOpen, setMobileMenuOpen] = useState(false);
  const [tahunAnggaran, setTahunAnggaran] = useState(() => {
    try {
      return localStorage.getItem('sipd_tahun_anggaran') || '2026';
    } catch {
      return '2026';
    }
  });
  const [availableYears, setAvailableYears] = useState([2027, 2026, 2025]);

  // 1. Cek sesi login saat aplikasi dibuka
  const checkAuth = async () => {
    try {
      const res = await fetch('/api/me');
      const data = await res.json();
      if (data.authenticated && data.user) {
        setUser(data.user);
        if (data.session_lifetime_seconds) {
          setSessionLifetimeSeconds(Number(data.session_lifetime_seconds));
        }
      } else {
        setUser(null);
      }
    } catch (err) {
      setUser(null);
    } finally {
      setCheckingAuth(false);
    }
  };

  // 2. Ambil daftar tahun anggaran yang tersedia
  const fetchAvailableYears = async () => {
    try {
      const res = await fetch('/api/data/tahun-anggaran');
      const json = await res.json();
      if (json.status === 'success' && Array.isArray(json.data) && json.data.length > 0) {
        setAvailableYears(json.data);
        const saved = localStorage.getItem('sipd_tahun_anggaran');
        if (!saved && json.default_year) {
          setTahunAnggaran(String(json.default_year));
        }
      }
    } catch (err) {
      console.error('Error fetching available years:', err);
    }
  };

  // 3. Ambil data statistik dan daftar SKPD sesuai tahun anggaran
  const fetchGlobalData = async (forceRefresh = false) => {
    setRefreshing(true);
    setStatsError(null);
    if (!stats) setStatsLoading(true);
    try {
      const params = new URLSearchParams({ tahun_anggaran: String(tahunAnggaran) });
      if (forceRefresh) {
        params.set('refresh', '1');
      }
      const [resStats, resSkpd] = await Promise.all([
        fetch(`/api/data/stats?${params.toString()}`),
        fetch(`/api/data/skpd-list?tahun_anggaran=${encodeURIComponent(String(tahunAnggaran))}`),
      ]);

      if (!resStats.ok) {
        throw new Error(`API statistik merespons HTTP ${resStats.status}`);
      }

      const dataStats = await resStats.json();
      const dataSkpd = resSkpd.ok ? await resSkpd.json() : { status: 'error' };

      if (dataStats.status === 'success') {
        setStats(dataStats.data);
      } else {
        throw new Error(dataStats.message || 'Gagal memuat statistik dashboard.');
      }

      if (dataSkpd.status === 'success') {
        setSkpdList(dataSkpd.data || []);
      }
    } catch (err) {
      console.error('Error fetching global data:', err);
      setStatsError(err.message || 'Gagal terhubung ke API server lokal.');
    } finally {
      setRefreshing(false);
      setStatsLoading(false);
    }
  };

  useEffect(() => {
    checkAuth();
  }, []);

  // Sinkronkan activeTab dengan URL hash & localStorage agar tahan F5 dan tombol Back/Forward browser
  useEffect(() => {
    try {
      localStorage.setItem('sipd_active_tab', activeTab);
    } catch {}
    const targetHash = `#${activeTab}`;
    if (window.location.hash !== targetHash) {
      window.location.hash = targetHash;
    }
  }, [activeTab]);

  useEffect(() => {
    const handleHashChange = () => {
      const hashTab = window.location.hash.replace(/^#\/?/, '').trim();
      if (VALID_TABS.has(hashTab)) {
        setPrintViewSubKegiatanId(null);
        setActiveTab(hashTab);
      }
    };
    window.addEventListener('hashchange', handleHashChange);
    return () => window.removeEventListener('hashchange', handleHashChange);
  }, []);

  useEffect(() => {
    try {
      localStorage.setItem('sipd_sidebar_collapsed', String(collapsed));
    } catch {}
  }, [collapsed]);

  useEffect(() => {
    try {
      sessionStorage.setItem('sipd_selected_skpd', selectedSkpdFilter);
      sessionStorage.setItem('sipd_selected_subunit', selectedSubUnitFilter);
    } catch {}
  }, [selectedSkpdFilter, selectedSubUnitFilter]);

  useEffect(() => {
    if (user && (user.role || 'admin') !== 'admin' && ['users', 'activity-logs', 'kosongkan', 'import-db'].includes(activeTab)) {
      setActiveTab('dashboard');
    }
  }, [user, activeTab]);

  useEffect(() => {
    if (user) {
      fetchAvailableYears();
    }
  }, [user]);

  useEffect(() => {
    try {
      localStorage.setItem('sipd_tahun_anggaran', String(tahunAnggaran));
    } catch {}
    if (user) {
      fetchGlobalData();
    }
  }, [user, tahunAnggaran]);

  const handleRefreshAll = async () => {
    await Promise.all([fetchAvailableYears(), fetchGlobalData(true)]);
  };

  const clearClientSessionState = useCallback(() => {
    try {
      localStorage.removeItem('sipd_active_tab');
      sessionStorage.removeItem('sipd_selected_skpd');
      sessionStorage.removeItem('sipd_selected_subunit');
      window.history.replaceState(null, '', window.location.pathname + window.location.search);
    } catch {}
    setActiveTab('dashboard');
    setUser(null);
  }, []);

  const performLogout = useCallback(async (reason = 'manual', skipServer = false) => {
    if (!skipServer) {
      try {
        await fetch('/api/logout', { method: 'POST' });
      } catch (e) {}
    }
    if (reason === 'expired') {
      setSessionNotice('Sesi Anda telah berakhir karena tidak ada aktivitas. Silakan masuk kembali.');
    } else {
      setSessionNotice('');
    }
    clearClientSessionState();
  }, [clearClientSessionState]);

  const handleIdleTimeout = useCallback(() => {
    performLogout('expired');
  }, [performLogout]);

  const handleRemoteLogout = useCallback((reason) => {
    performLogout(reason, true);
  }, [performLogout]);

  const {
    warningOpen,
    remainingSeconds,
    extending,
    extendSession,
    broadcastLogout,
  } = useIdleSession({
    enabled: Boolean(user),
    timeoutSeconds: sessionLifetimeSeconds,
    onTimeout: handleIdleTimeout,
    onRemoteLogout: handleRemoteLogout,
  });

  useEffect(() => {
    const onServerExpired = () => {
      if (!user) return;
      broadcastLogout('expired');
      performLogout('expired', true);
    };
    window.addEventListener('sipd:session-expired', onServerExpired);
    return () => window.removeEventListener('sipd:session-expired', onServerExpired);
  }, [user, broadcastLogout, performLogout]);

  const handleLogout = async () => {
    if (!window.confirm('Yakin ingin keluar dari dashboard?')) return;
    broadcastLogout('manual');
    await performLogout('manual');
  };

  const handleSelectSkpdFromList = (skpdSelection) => {
    if (typeof skpdSelection === 'string') {
      setSelectedSkpdFilter(skpdSelection);
      setSelectedSubUnitFilter('all');
    } else if (skpdSelection && typeof skpdSelection === 'object') {
      setSelectedSkpdFilter(skpdSelection.namaSkpd || 'all');
      setSelectedSubUnitFilter(skpdSelection.subSkpd || 'all');
    }
    setActiveTab('subkegiatan');
  };

  const handleOpenPrint = (subId, mode = 'rincian') => {
    setPrintViewSubKegiatanId(subId);
    setPrintViewMode(mode);
  };

  // Layar loading awal yang cerah
  if (checkingAuth) {
    return (
      <div className="min-h-screen bg-slate-50 flex items-center justify-center text-slate-700 text-xs">
        <div className="flex flex-col items-center gap-3">
          <div className="w-8 h-8 border-3 border-indigo-600 border-t-transparent rounded-full animate-spin"></div>
          <span className="font-semibold text-slate-600">Memuat sesi SADA SIPD...</span>
        </div>
      </div>
    );
  }

  // Jika belum login, tampilkan layar login cerah
  if (!user) {
    return (
      <>
        <Toaster 
          position="top-right" 
          reverseOrder={false}
          toastOptions={{
            duration: 4000,
            style: {
              background: '#ffffff',
              color: '#1e293b',
              boxShadow: '0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05)',
              borderRadius: '12px',
              border: '1px solid #e2e8f0',
              fontSize: '13px',
              fontWeight: '500',
              padding: '12px 16px',
            },
          }}
        />
        <Login
          notice={sessionNotice}
          onLoginSuccess={(u, lifetimeSeconds) => {
            setSessionNotice('');
            if (lifetimeSeconds) {
              setSessionLifetimeSeconds(Number(lifetimeSeconds));
            }
            setUser(u);
          }}
        />
      </>
    );
  }

  // Jika sudah login, tampilkan dashboard lengkap dengan Sidebar & Navbar (Persis SIPD Resmi)
  return (
    <div className="flex h-screen w-screen overflow-hidden bg-slate-50/70 text-slate-800 font-sans">
      <Toaster 
        position="top-right" 
        reverseOrder={false}
        toastOptions={{
          duration: 4000,
          style: {
            background: '#ffffff',
            color: '#1e293b',
            boxShadow: '0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05)',
            borderRadius: '12px',
            border: '1px solid #e2e8f0',
            fontSize: '13px',
            fontWeight: '500',
            padding: '12px 16px',
          },
        }}
      />
      {/* Sidebar Kiri (Fixed Height - Tidak Memanjang Saat Konten Scroll) */}
      <Sidebar
        activeTab={printViewSubKegiatanId ? 'subkegiatan' : activeTab}
        setActiveTab={(tab) => {
          setPrintViewSubKegiatanId(null);
          setActiveTab(tab);
        }}
        user={user}
        onLogout={handleLogout}
        onOpenChangePassword={() => setChangePasswordOpen(true)}
        collapsed={collapsed}
        setCollapsed={setCollapsed}
        mobileOpen={mobileMenuOpen}
        setMobileOpen={setMobileMenuOpen}
        tahunAnggaran={tahunAnggaran}
        dbInfo={stats?.monitoring?.database}
      />

      {/* Konten Kanan (Fixed Height dengan Scroll Area Sendiri) */}
      <div className="flex-1 flex flex-col min-w-0 h-screen overflow-hidden">
        <Navbar
          activeTab={printViewSubKegiatanId ? 'rka-print' : activeTab}
          onRefresh={handleRefreshAll}
          refreshing={refreshing}
          collapsed={collapsed}
          setCollapsed={setCollapsed}
          mobileOpen={mobileMenuOpen}
          setMobileOpen={setMobileMenuOpen}
          tahunAnggaran={tahunAnggaran}
          setTahunAnggaran={(val) => {
            setSelectedSkpdFilter('all');
            setSelectedSubUnitFilter('all');
            setPrintViewSubKegiatanId(null);
            setTahunAnggaran(String(val));
          }}
          availableYears={availableYears}
          dbInfo={stats?.monitoring?.database}
        />

        {/* Hanya Konten di Bawah Ini Yang Bergeser / Scroll */}
        <main className="flex-1 p-4 sm:p-6 overflow-y-auto overflow-x-hidden">
          <Suspense
            fallback={
              <div className="flex items-center justify-center py-20 text-xs text-slate-500 gap-2.5">
                <div className="w-5 h-5 border-2 border-indigo-600 border-t-transparent rounded-full animate-spin" />
                <span>Memuat halaman...</span>
              </div>
            }
          >
            {printViewSubKegiatanId ? (
            <RkaPrintView
              subKegiatanId={printViewSubKegiatanId}
              initialMode={printViewMode}
              onBack={() => setPrintViewSubKegiatanId(null)}
            />
          ) : (
            <>
              {activeTab === 'dashboard' && (
                <Dashboard
                  stats={stats}
                  loading={statsLoading}
                  error={statsError}
                  refreshing={refreshing}
                  onRetry={() => fetchGlobalData(true)}
                  onNavigate={(tab) => setActiveTab(tab)}
                  onSelectSkpd={handleSelectSkpdFromList}
                  tahunAnggaran={tahunAnggaran}
                />
              )}

              {activeTab === 'skpd' && (
                <SkpdList
                  skpdList={skpdList}
                  onSelectSkpd={handleSelectSkpdFromList}
                  tahunAnggaran={tahunAnggaran}
                />
              )}

              {activeTab === 'subkegiatan' && (
                <SubKegiatan
                  skpdList={skpdList}
                  initialSkpd={selectedSkpdFilter}
                  initialSubSkpd={selectedSubUnitFilter}
                  onOpenPrint={handleOpenPrint}
                  onBackToSkpd={() => setActiveTab('skpd')}
                  tahunAnggaran={tahunAnggaran}
                />
              )}

              {activeTab === 'pendapatan' && (
                <Pendapatan tahunAnggaran={tahunAnggaran} />
              )}

              {activeTab === 'pembiayaan' && (
                <Pembiayaan tahunAnggaran={tahunAnggaran} />
              )}

              {activeTab === 'posting' && (
                <PostingData tahunAnggaran={tahunAnggaran} currentUser={user} />
              )}

              {activeTab === 'laporan-kelengkapan-perbup' && (
                <LaporanKelengkapanPerbup tahunAnggaran={tahunAnggaran} />
              )}

              {activeTab === 'laporan-perbup' && (
                <LaporanPerbup tahunAnggaran={tahunAnggaran} />
              )}

              {activeTab === 'komparasi-struktur' && (
                <KomparasiStruktur tahunAnggaran={tahunAnggaran} />
              )}

              {activeTab === 'master-skpd' && (
                <MasterSkpd tahunAnggaran={tahunAnggaran} currentUser={user} />
              )}

              {activeTab === 'master-akun' && (
                <MasterAkun tahunAnggaran={tahunAnggaran} />
              )}

              {activeTab === 'sumber-dana' && (
                <MasterSumberDana tahunAnggaran={tahunAnggaran} />
              )}

              {activeTab === 'users' && (
                <UserManagement currentUser={user} />
              )}

              {activeTab === 'activity-logs' && (
                <ActivityLogs />
              )}

              {activeTab === 'kosongkan' && (
                <KosongkanData
                  skpdList={skpdList}
                  onDataReset={handleRefreshAll}
                  tahunAnggaran={tahunAnggaran}
                />
              )}

              {activeTab === 'import-db' && (
                <ImportDatabase
                  onDataImported={handleRefreshAll}
                  tahunAnggaran={tahunAnggaran}
                  availableYears={availableYears}
                />
              )}
            </>
          )}
          </Suspense>
        </main>

        <Footer />
      </div>

      <SessionTimeoutModal
        open={warningOpen}
        remainingSeconds={remainingSeconds}
        extending={extending}
        onExtend={extendSession}
        onLogoutNow={() => {
          broadcastLogout('manual');
          performLogout('manual');
        }}
      />

      <ChangePasswordModal
        open={changePasswordOpen}
        onClose={() => setChangePasswordOpen(false)}
      />
    </div>
  );
}

const rootEl = document.getElementById('root');
if (rootEl) {
  if (!rootEl._reactRoot) {
    rootEl._reactRoot = createRoot(rootEl);
  }
  rootEl._reactRoot.render(<App />);
}
