import http from 'k6/http';
import { check, sleep, group } from 'k6';
import { Rate, Trend } from 'k6/metrics';

// PREPARED / NOT TESTED. Staging only. No hardcoded secrets.
const BASE_URL = __ENV.BASE_URL;
const SISWA_USER = __ENV.SISWA_USER;
const SISWA_PASS = __ENV.SISWA_PASS;

const errRate = new Rate('errors');
const dashboard = new Trend('dashboard_ms', true);

export const options = {
  scenarios: {
    // Run one stage profile at a time by setting K6_SCENARIO or editing.
    read_50: { executor: 'ramping-vus', startVUs: 0, stages: [
      { duration: '1m', target: 50 }, { duration: '3m', target: 50 }, { duration: '1m', target: 0 }
    ], exec: 'siswaReadFlow', tags: { profile: '50' } },
  },
  thresholds: {
    http_req_failed: ['rate<0.01'],
    errors: ['rate<0.01'],
    'http_req_duration{endpoint:dashboard}': ['p(95)<700'],
    'http_req_duration{endpoint:simple_read}': ['p(95)<300'],
  },
};

function jsonHeaders(token) {
  const h = { 'Content-Type': 'application/json', Accept: 'application/json' };
  if (token) h.Authorization = `Bearer ${token}`;
  return { headers: h };
}

function login() {
  if (!BASE_URL || !SISWA_USER || !SISWA_PASS) throw new Error('Set BASE_URL, SISWA_USER, SISWA_PASS');
  const res = http.post(`${BASE_URL}/auth/login`, JSON.stringify({ username: SISWA_USER, password: SISWA_PASS, device_name: 'k6-staging' }), jsonHeaders());
  const ok = check(res, { 'login 200': (r) => r.status === 200 });
  errRate.add(!ok);
  if (!ok) return null;
  try { return res.json('data.token'); } catch (_) { return null; }
}

export function siswaReadFlow() {
  const token = login();
  if (!token) { sleep(1); return; }
  const h = jsonHeaders(token);

  group('dashboard', () => {
    const r = http.get(`${BASE_URL}/siswa/beranda`, { ...h, tags: { endpoint: 'dashboard' } });
    dashboard.add(r.timings.duration);
    errRate.add(!check(r, { 'beranda 200': (x) => x.status === 200 }));
  });
  group('jadwal', () => {
    const r = http.get(`${BASE_URL}/siswa/jadwal/hari-ini`, { ...h, tags: { endpoint: 'simple_read' } });
    errRate.add(!check(r, { 'jadwal 200': (x) => x.status === 200 }));
  });
  group('absensi', () => {
    const r = http.get(`${BASE_URL}/siswa/absensi/harian?page=1&per_page=15`, { ...h, tags: { endpoint: 'simple_read' } });
    errRate.add(!check(r, { 'absensi 200': (x) => x.status === 200 }));
  });
  group('nilai_rapor', () => {
    const r1 = http.get(`${BASE_URL}/siswa/nilai`, { ...h, tags: { endpoint: 'simple_read' } });
    const r2 = http.get(`${BASE_URL}/siswa/rapor`, { ...h, tags: { endpoint: 'simple_read' } });
    errRate.add(!check(r1, { 'nilai 200': (x) => x.status === 200 }));
    errRate.add(!check(r2, { 'rapor 200': (x) => x.status === 200 }));
  });
  group('notifikasi', () => {
    const r = http.get(`${BASE_URL}/siswa/notifikasi?page=1&per_page=15`, { ...h, tags: { endpoint: 'simple_read' } });
    errRate.add(!check(r, { 'notif 200': (x) => x.status === 200 }));
  });
  group('keuangan', () => {
    const r1 = http.get(`${BASE_URL}/keuangan/ringkasan`, { ...h, tags: { endpoint: 'dashboard' } });
    const r2 = http.get(`${BASE_URL}/keuangan/tagihan?page=1&per_page=15`, { ...h, tags: { endpoint: 'simple_read' } });
    errRate.add(!check(r1, { 'ringkasan 200': (x) => x.status === 200 }));
    errRate.add(!check(r2, { 'tagihan 200': (x) => x.status === 200 }));
  });

  sleep(1);
}
