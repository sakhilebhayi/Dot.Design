// Usage (see docs/programme/EA4_SQLITE_PERF.md): a multi-worker PHP server on BASE, a seeded database (PerfSeeder; its
// password in PERF_PASSWORD) and USERS=[{email,project,page,rev}, ...]. Logs every user in, then all users save SAVES times and six read the
// designs list READS times, all at once. Prints latency percentiles and every error by status.
// EA-4 M-01: concurrent writers and readers against `php artisan serve` with several workers, on the seeded SQLite file.
const base = process.env.BASE || 'http://127.0.0.1:8491';
const users = JSON.parse(process.env.USERS);
const SAVES = Number(process.env.SAVES || 6), READS = Number(process.env.READS || 10);

function jar() {
  const c = new Map();
  return {
    set(res) { for (const h of res.headers.getSetCookie()) { const [kv] = h.split(';'); const i = kv.indexOf('='); c.set(kv.slice(0, i), kv.slice(i + 1)); } },
    header() { return [...c].map(([k, v]) => `${k}=${v}`).join('; '); },
    get(k) { return c.get(k); },
  };
}
async function session(email) {
  const j = jar();
  let r = await fetch(base + '/login', { redirect: 'manual' }); j.set(r);
  const html = await r.text(); const token = html.match(/name="_token" value="([^"]+)"/)?.[1];
  r = await fetch(base + '/login', { method: 'POST', redirect: 'manual', headers: { cookie: j.header(), 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ _token: token, email, password: process.env.PERF_PASSWORD }) }); j.set(r);
  if (r.status !== 302) { note('login ' + r.status); return null; }
  return j;
}
const els = (n, tag) => Array.from({ length: n }, (_, i) => ({ id: `t${i}`, type: 'text', x: 10 + i, y: 20, width: 300, height: 40, text: `${tag} ${i}`, fontSize: 16, color: '#111111' }));
const lat = { save: [], read: [] }, errs = {};
const note = (k) => { errs[k] = (errs[k] || 0) + 1; };

async function writer(u, j) {
  if (!j) return; let rev = u.rev;
  for (let i = 0; i < SAVES; i++) {
    const t = performance.now();
    const r = await fetch(`${base}/design/projects/${u.project}/pages/${u.page}`, { method: 'PUT', headers: { cookie: j.header(), accept: 'application/json', 'content-type': 'application/json', 'x-xsrf-token': decodeURIComponent(j.get('XSRF-TOKEN') || '') }, body: JSON.stringify({ revision: rev, elements: els(80, u.email + i) }) });
    lat.save.push(performance.now() - t); j.set(r);
    const body = await r.text();
    if (r.status === 200) { try { rev = JSON.parse(body).page?.revision ?? JSON.parse(body).revision ?? rev + 1; } catch { rev++; } }
    else note(`save ${r.status}${/locked/i.test(body) ? ' (database is locked)' : ''}`);
  }
}
async function reader(u, j) {
  if (!j) return;
  for (let i = 0; i < READS; i++) {
    const t = performance.now();
    const r = await fetch(`${base}/design/projects`, { headers: { cookie: j.header() } });
    lat.read.push(performance.now() - t); await r.arrayBuffer();
    if (r.status !== 200) note(`read ${r.status}`);
  }
}
const pct = (a, p) => { const s = [...a].sort((x, y) => x - y); return s.length ? Math.round(s[Math.min(s.length - 1, Math.floor(p * s.length))]) : 0; };
const t0 = performance.now();
const sessions = await Promise.all(users.map((u) => session(u.email)));
const t1 = performance.now();
await Promise.all([...users.map((u, i) => writer(u, sessions[i])), ...users.slice(0, 6).map((u, i) => reader(u, sessions[i]))]);
console.error('saves+reads phase ms', Math.round(performance.now() - t1));
console.log(JSON.stringify({ mode: process.env.MODE, writers: users.length, saves: lat.save.length, reads: lat.read.length, wall_ms: Math.round(performance.now() - t0),
  save_p50: pct(lat.save, .5), save_p95: pct(lat.save, .95), save_max: pct(lat.save, 1), save_top: [...lat.save].sort((a,b)=>b-a).slice(0,8).map(Math.round), save_order_slow: lat.save.map((v,i)=>[i,Math.round(v)]).filter(x=>x[1]>1000).slice(0,10), read_p50: pct(lat.read, .5), read_p95: pct(lat.read, .95), errors: errs }));
