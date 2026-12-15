import { useEffect, useState } from 'react';
import './App.css';

const API_BASE = import.meta.env.VITE_API_URL || 'http://localhost:8000';

export default function App() {
  const [stats, setStats] = useState(null);
  const [enrolments, setEnrolments] = useState([]);
  const [pagination, setPagination] = useState({ page: 1, total_pages: 1, total: 0 });

  // Filter & Pagination
  const [page, setPage] = useState(1);
  const [search, setSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [roleFilter, setRoleFilter] = useState('');
  const [loadingTable, setLoadingTable] = useState(false);

  // Upload & Sync
  const [file, setFile] = useState(null);
  const [dryRun, setDryRun] = useState(true);
  const [syncing, setSyncing] = useState(false);
  const [syncResult, setSyncResult] = useState(null);
  const [errorMsg, setErrorMsg] = useState('');

  const fetchStats = async () => {
    try {
      const res = await fetch(`${API_BASE}/api/stats`);
      const data = await res.json();
      setStats(data);
    } catch {
      setErrorMsg('Gagal terhubung ke API backend (http://localhost:8080).');
    }
  };

  const fetchEnrolments = async (targetPage = page) => {
    setLoadingTable(true);
    try {
      const params = new URLSearchParams({
        page: String(targetPage),
        limit: '15',
      });
      if (search.trim()) params.set('search', search.trim());
      if (statusFilter) params.set('status', statusFilter);
      if (roleFilter) params.set('role', roleFilter);

      const res = await fetch(`${API_BASE}/api/enrolments?${params.toString()}`);
      const json = await res.json();
      setEnrolments(json.data || []);
      setPagination(json.pagination || { page: 1, total_pages: 1, total: 0 });
    } catch {
      setErrorMsg('Gagal memuat data enrolments.');
    } finally {
      setLoadingTable(false);
    }
  };

  useEffect(() => {
    fetchStats();
  }, []);

  useEffect(() => {
    fetchEnrolments(page);
  }, [page, statusFilter, roleFilter]);

  const handleSearchSubmit = (e) => {
    e.preventDefault();
    setPage(1);
    fetchEnrolments(1);
  };

  const handleSyncSubmit = async (e) => {
    e.preventDefault();
    if (!file) {
      setErrorMsg('Pilih file CSV terlebih dahulu.');
      return;
    }

    setSyncing(true);
    setErrorMsg('');
    setSyncResult(null);

    try {
      const formData = new FormData();
      formData.append('file', file);
      formData.append('dry_run', dryRun ? '1' : '0');

      const res = await fetch(`${API_BASE}/api/sync`, {
        method: 'POST',
        body: formData,
      });
      const json = await res.json();

      if (!res.ok) {
        setErrorMsg(json.error || 'Terjadi kesalahan saat proses sync.');
      } else {
        setSyncResult(json);
        await fetchStats();
        await fetchEnrolments(1);
        setPage(1);
      }
    } catch {
      setErrorMsg('Gagal mengirim file ke server.');
    } finally {
      setSyncing(false);
    }
  };

  return (
    <div className="container">
      <header className="header">
        <h1>Enrolment Sync Dashboard</h1>
        <p>Import, validasi, dan sinkronisasi data enrolment CSV ke PostgreSQL</p>
      </header>

      {errorMsg && <div className="alert error">{errorMsg}</div>}

      {/* Kartu Ringkasan Statistik */}
      {stats && (
        <section className="stats-grid">
          <div className="stat-card">
            <span className="stat-label">Total Users</span>
            <strong className="stat-value">{stats.total_users.toLocaleString()}</strong>
          </div>
          <div className="stat-card">
            <span className="stat-label">Total Courses</span>
            <strong className="stat-value">{stats.total_courses.toLocaleString()}</strong>
          </div>
          <div className="stat-card">
            <span className="stat-label">Total Enrolments</span>
            <strong className="stat-value">{stats.total_enrolments.toLocaleString()}</strong>
          </div>
          <div className="stat-card">
            <span className="stat-label">Active Enrolments</span>
            <strong className="stat-value">{stats.active_enrolments.toLocaleString()}</strong>
          </div>
        </section>
      )}

      {/* Panel Upload & Sync CSV */}
      <section className="card">
        <h2>Import / Sync CSV</h2>
        <form onSubmit={handleSyncSubmit} className="sync-form">
          <input
            type="file"
            accept=".csv,text/csv"
            onChange={(e) => setFile(e.target.files?.[0] || null)}
          />
          <label className="checkbox-label">
            <input
              type="checkbox"
              checked={dryRun}
              onChange={(e) => setDryRun(e.target.checked)}
            />
            Dry Run (simulasi tanpa simpan ke database)
          </label>
          <button type="submit" disabled={syncing} className="btn primary">
            {syncing ? 'Memproses...' : dryRun ? 'Run Dry-Run' : 'Run Import'}
          </button>
          {stats?.has_rejects_file && (
            <a href={`${API_BASE}/api/rejects`} className="btn secondary">
              Download rejects.csv
            </a>
          )}
        </form>

        {syncResult && (
          <div className={`sync-report ${syncResult.dry_run ? 'dry' : 'applied'}`}>
            <h3>
              {syncResult.dry_run
                ? 'Hasil Simulasi (DRY-RUN — Database Tidak Berubah)'
                : 'Hasil Import (APPLIED)'}
            </h3>
            <div className="report-grid">
              <div>Total Rows: <strong>{syncResult.total_rows}</strong></div>
              <div>Inserted: <strong>{syncResult.inserted}</strong></div>
              <div>Updated: <strong>{syncResult.updated}</strong></div>
              <div>Unchanged: <strong>{syncResult.unchanged}</strong></div>
              <div>Stale Skipped: <strong>{syncResult.stale_skipped}</strong></div>
              <div>Rejected: <strong>{syncResult.rejected}</strong></div>
              <div>Duration: <strong>{syncResult.duration_ms} ms</strong></div>
              <div>Peak Memory: <strong>{syncResult.peak_memory_mb} MB</strong></div>
            </div>
          </div>
        )}
      </section>

      {/* Tabel Data Enrolments */}
      <section className="card">
        <div className="table-header">
          <h2>Daftar Enrolments ({pagination.total.toLocaleString()})</h2>
          <form onSubmit={handleSearchSubmit} className="filters">
            <input
              type="text"
              placeholder="Cari email, nama, atau course..."
              value={search}
              onChange={(e) => setSearch(e.target.value)}
            />
            <select value={statusFilter} onChange={(e) => { setStatusFilter(e.target.value); setPage(1); }}>
              <option value="">Semua Status</option>
              <option value="active">active</option>
              <option value="suspended">suspended</option>
              <option value="completed">completed</option>
            </select>
            <select value={roleFilter} onChange={(e) => { setRoleFilter(e.target.value); setPage(1); }}>
              <option value="">Semua Role</option>
              <option value="student">student</option>
              <option value="teacher">teacher</option>
              <option value="tutor">tutor</option>
            </select>
            <button type="submit" className="btn secondary">Cari</button>
          </form>
        </div>

        <div className="table-wrapper">
          <table>
            <thead>
              <tr>
                <th>Email</th>
                <th>Nama</th>
                <th>Course</th>
                <th>Role</th>
                <th>Status</th>
                <th>Starts At (UTC)</th>
                <th>Ends At (UTC)</th>
              </tr>
            </thead>
            <tbody>
              {loadingTable ? (
                <tr><td colSpan={7} className="center">Memuat data...</td></tr>
              ) : enrolments.length === 0 ? (
                <tr><td colSpan={7} className="center">Tidak ada data ditemukan.</td></tr>
              ) : (
                enrolments.map((row) => (
                  <tr key={row.id}>
                    <td>{row.email}</td>
                    <td>{`${row.first_name} ${row.last_name}`.trim()}</td>
                    <td><strong>{row.course_code}</strong></td>
                    <td>{row.role}</td>
                    <td><span className={`badge ${row.status}`}>{row.status}</span></td>
                    <td>{row.starts_at}</td>
                    <td>{row.ends_at || '-'}</td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>

        <div className="pagination">
          <button
            className="btn secondary"
            disabled={page <= 1}
            onClick={() => setPage((p) => Math.max(1, p - 1))}
          >
            &laquo; Prev
          </button>
          <span>Halaman {pagination.page} dari {Math.max(1, pagination.total_pages)}</span>
          <button
            className="btn secondary"
            disabled={page >= pagination.total_pages}
            onClick={() => setPage((p) => p + 1)}
          >
            Next &raquo;
          </button>
        </div>
      </section>
    </div>
  );
}