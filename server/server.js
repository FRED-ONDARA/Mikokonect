const express = require('express');
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { Pool } = require('pg');
const { estimate } = require('./carbon');

try { fs.readFileSync(path.join(__dirname, '.env'), 'utf8').split('\n').forEach(l => { const m = l.match(/^\s*([A-Z_]+)\s*=\s*(.*)\s*$/); if (m && !process.env[m[1]]) process.env[m[1]] = m[2]; }); } catch (e) {}
const PORT = process.env.PORT || 3000;
const DEVICE_KEY = process.env.DEVICE_KEY || 'change-me';
const PINS = { volunteer: process.env.VOLUNTEER_PIN || '1111', lead: process.env.LEAD_PIN || '2222', guide: process.env.GUIDE_PIN || process.env.PARTNER_PIN || '3333' };
const RANK = { guide: 1, volunteer: 2, lead: 3 };   // guide = view/download; volunteer = add records; lead = edit/delete

const DB_FILE = process.env.DB_FILE || path.join(__dirname, 'data', 'db.json');
fs.mkdirSync(path.dirname(DB_FILE), { recursive: true });
const emptyDb = { sites: [], readings: [], plantings: [], visits: [], users: [] };
const db = fs.existsSync(DB_FILE) ? JSON.parse(fs.readFileSync(DB_FILE, 'utf8')) : { ...emptyDb };
if (!db.users) db.users = [];
const pool = process.env.DATABASE_URL ? new Pool({ connectionString: process.env.DATABASE_URL }) : null;
let timer = null;
const persist = async () => {
  if (pool) {
    await pool.query(
      'INSERT INTO mikokonect_state (id, state) VALUES (1, $1::jsonb) ON CONFLICT (id) DO UPDATE SET state = EXCLUDED.state',
      [JSON.stringify(db)]
    );
    return;
  }
  fs.writeFileSync(DB_FILE, JSON.stringify(db));
};
const save = () => {
  clearTimeout(timer);
  timer = setTimeout(() => {
    persist().catch(err => console.error('Failed to persist application data:', err));
  }, 300);
};

const tokens = new Map();
const app = express();
app.use(express.json({ limit: '200kb' }));
app.use(express.static(path.join(__dirname, 'public')));

app.post('/api/signup', (req, res) => {
  const name = String(req.body.name || '').trim();
  const email = String(req.body.email || '').trim().toLowerCase();
  const organization = String(req.body.organization || '').trim();
  const plantationName = String(req.body.plantationName || '').trim();
  const plantationLocation = String(req.body.plantationLocation || '').trim();
  const role = ['volunteer', 'lead', 'guide'].includes(req.body.role) ? req.body.role : '';
  if (!name || !organization || !plantationName || !plantationLocation || !role) return res.status(400).json({ error: 'Name, organization, plantation name, plantation location and role are required' });
  const pin = PINS[role];
  const existing = email ? db.users.find(u => u.email === email) : db.users.find(u => u.name === name && u.organization === organization);
  if (existing) {
    existing.name = name; existing.email = email; existing.organization = organization; existing.plantationName = plantationName; existing.plantationLocation = plantationLocation; existing.role = role; existing.updatedAt = new Date().toISOString();
  } else {
    db.users.push({ id: crypto.randomUUID(), name, email, organization, plantationName, plantationLocation, role, createdAt: new Date().toISOString() });
  }
  save();
  res.json({ ok: true, pinSent: true, demoPin: pin, role, name, organization, plantationName, plantationLocation, message: `Registration complete. Your ${role} PIN is ${pin}` });
});

app.post('/api/login', (req, res) => {
  const selectedRole = String(req.body.role || '');
  const pin = String(req.body.pin || '');
  const role = selectedRole && PINS[selectedRole] === pin ? selectedRole : Object.keys(PINS).find(r => PINS[r] === pin);
  if (!role) return res.status(401).json({ error: 'Wrong PIN or role' });
  const token = crypto.randomBytes(16).toString('hex');
  tokens.set(token, role);
  const email = String(req.body.email || '').trim().toLowerCase();
  const member = (email ? db.users.find(u => u.email === email && u.role === role) : null) || db.users.find(u => u.role === role) || null;
  res.json({ token, role, member });
});
const need = min => (req, res, next) => {
  const role = tokens.get((req.headers.authorization || '').replace('Bearer ', ''));
  if (!role || RANK[role] < RANK[min]) return res.status(403).json({ error: 'Not allowed for your role' });
  req.role = role; next();
};
const deviceOnly = (req, res, next) => req.headers['x-device-key'] === DEVICE_KEY ? next() : res.status(401).json({ error: 'Bad device key' });
const deviceOrVolunteer = (req, res, next) => req.headers['x-device-key'] === DEVICE_KEY ? next() : need('volunteer')(req, res, next);

const hoursAgo = ts => (Date.now() - new Date(ts).getTime()) / 36e5;
const latest = id => { for (let i = db.readings.length - 1; i >= 0; i--) if (db.readings[i].site === id) return db.readings[i]; };
function survival(id) {
  const planted = db.plantings.filter(p => p.site === id).reduce((a, p) => a + p.number, 0);
  const v = db.visits.filter(x => x.site === id).sort((a, b) => a.ts < b.ts ? 1 : -1)[0];
  if (!v || !planted) return { planted, rate: null };
  const total = v.checked || (v.alive + (v.dead || 0));
  return { planted, rate: total ? Math.round((v.alive / total) * 100) : null, alive: v.alive, checked: total, lastVisit: v.ts };
}
function ageYears(id) {
  const ds = db.plantings.filter(p => p.site === id).map(p => new Date(p.date).getTime());
  return ds.length ? Math.max(0, (Date.now() - Math.min(...ds)) / 3.15576e10) : 0;
}
function alertsFor(s) {
  const out = [], r = latest(s.id), sv = survival(s.id);
  if (sv.rate !== null && sv.rate < 50) out.push({ level: 'red', text: `Survival is ${sv.rate}% at last check` });
  if (!r) out.push({ level: 'amber', text: 'No sensor data yet' });
  else {
    if (hoursAgo(r.ts) > 6) out.push({ level: 'amber', text: `Device silent for ${Math.round(hoursAgo(r.ts))} h` });
    if (r.temp_c > 35) out.push({ level: 'red', text: `Water is hot (${r.temp_c} °C)` });
    if (r.batt_pct < 20) out.push({ level: 'amber', text: `Battery low (${r.batt_pct}%)` });
    const rc = db.readings.filter(x => x.site === s.id).slice(-6);
    if (rc.length > 1 && Math.max(...rc.map(x => x.salinity_index)) - Math.min(...rc.map(x => x.salinity_index)) > 25)
      out.push({ level: 'red', text: 'Saltiness changed suddenly (shows change only, not a lab value)' });
    if (r.flood_min_today > 20 * 60) out.push({ level: 'amber', text: 'Flooded more than 20 h today' });
  }
  return out;
}
function publicSite(s, role) {
  const sv = survival(s.id), al = alertsFor(s), exact = role === 'lead';
  return { id: s.id, name: s.name, dataMode: s.name.toLowerCase().includes('(demo)') ? 'demonstration' : 'field',
    lat: exact ? s.lat : +s.lat.toFixed(2), lon: exact ? s.lon : +s.lon.toFixed(2),
    locationNote: exact ? 'exact' : 'rounded for protection',
    status: al.some(a => a.level === 'red') ? 'red' : al.length ? 'amber' : 'green', alerts: al, survival: sv, latest: latest(s.id) || null,
    carbon: sv.alive != null ? estimate(Math.round(sv.alive / Math.max(sv.checked, 1) * sv.planted), ageYears(s.id)) : null };
}

// device endpoints
app.post('/api/readings', deviceOnly, (req, res) => {
  const b = req.body; if (!b.site || !b.ts) return res.status(400).json({ error: 'site and ts required' });
  if (!db.sites.find(s => s.id === b.site)) return res.status(404).json({ error: 'Unknown site. Create it first.' });
  db.readings.push({ site: b.site, ts: b.ts, level_cm: b.level_cm, salinity_index: b.salinity_index, temp_c: b.temp_c, flood_min_today: b.flood_min_today, batt_pct: b.batt_pct, batt_v: b.batt_v });
  if (db.readings.length > 200000) db.readings.splice(0, 10000);
  save(); res.json({ ok: true });
});
app.post('/api/visits', deviceOrVolunteer, (req, res) => {
  const b = req.body; if (!b.site || b.alive == null) return res.status(400).json({ error: 'site and alive required' });
  if (!db.sites.find(s => s.id === b.site)) return res.status(404).json({ error: 'Unknown site. Create it first.' });
  if (Number(b.checked) < 0 || Number(b.alive) < 0) return res.status(400).json({ error: 'Counts cannot be negative' });
  if (Number(b.alive) > Number(b.checked)) return res.status(400).json({ error: 'Alive count cannot exceed checked count' });
  db.visits.push({ id: crypto.randomUUID(), site: b.site, ts: b.ts || new Date().toISOString(), checked: +b.checked || 0, alive: +b.alive, dead: +b.dead || 0,
    height_cm: b.height_cm ?? null, notes: b.notes || '', source: req.headers['x-device-key'] ? 'device' : 'phone' });
  save(); res.json({ ok: true });
});

// people endpoints
app.post('/api/plantings', need('volunteer'), (req, res) => {
  const b = req.body; if (!b.site || !b.number) return res.status(400).json({ error: 'site and number required' });
  db.plantings.push({ id: crypto.randomUUID(), site: b.site, date: b.date || new Date().toISOString().slice(0, 10), species: b.species || 'unknown', number: +b.number, method: b.method || '' });
  save(); res.json({ ok: true });
});
app.post('/api/sites', need('lead'), (req, res) => {
  const b = req.body; if (!b.id || !b.name) return res.status(400).json({ error: 'id and name required' });
  db.sites = db.sites.filter(s => s.id !== b.id); db.sites.push({ id: b.id, name: b.name, lat: +b.lat, lon: +b.lon }); save(); res.json({ ok: true });
});
app.delete('/api/records/:kind/:id', need('lead'), (req, res) => {
  const k = req.params.kind; if (!['plantings', 'visits'].includes(k)) return res.status(400).json({ error: 'bad kind' });
  db[k] = db[k].filter(x => x.id !== req.params.id); save(); res.json({ ok: true });
});

// read endpoints
app.get('/api/sites', need('guide'), (req, res) => res.json(db.sites.map(s => publicSite(s, req.role))));
app.get('/api/sites/:id/readings', need('guide'), (req, res) => {
  const since = Date.now() - (+req.query.days || 3) * 864e5;
  res.json(db.readings.filter(r => r.site === req.params.id && new Date(r.ts).getTime() >= since));
});
app.get('/api/sites/:id/records', need('guide'), (req, res) => res.json({ plantings: db.plantings.filter(p => p.site === req.params.id), visits: db.visits.filter(v => v.site === req.params.id) }));
app.get('/api/alerts', need('guide'), (req, res) => res.json(db.sites.flatMap(s => alertsFor(s).map(a => ({ site: s.id, name: s.name, ...a })))));
app.get('/api/devices', need('guide'), (req, res) => res.json(db.sites.map(s => { const r = latest(s.id); return { site: s.id, name: s.name, lastSeen: r ? r.ts : null, hoursAgo: r ? +hoursAgo(r.ts).toFixed(1) : null, batt_pct: r ? r.batt_pct : null }; })));
app.get('/api/report.csv', need('guide'), (req, res) => {
  const rows = [['site', 'name', 'planted', 'alive_at_last_check', 'checked', 'survival_pct', 'last_visit', 'carbon_low_kgCO2e', 'carbon_mid', 'carbon_high', 'note']];
  db.sites.forEach(s => { const p = publicSite(s, req.role); rows.push([s.id, s.name, p.survival.planted, p.survival.alive ?? '', p.survival.checked ?? '', p.survival.rate ?? '', p.survival.lastVisit ?? '', p.carbon?.low ?? '', p.carbon?.medium ?? '', p.carbon?.high ?? '', 'Estimate only. Not verified. Not a tradable credit.']); });
  res.type('text/csv').attachment('mikokonect-report.csv').send(rows.map(r => r.map(c => `"${String(c).replace(/"/g, '""')}"`).join(',')).join('\n'));
});

async function initialize() {
  if (pool) {
    await pool.query('CREATE TABLE IF NOT EXISTS mikokonect_state (id integer PRIMARY KEY CHECK (id = 1), state jsonb NOT NULL)');
    const result = await pool.query('SELECT state FROM mikokonect_state WHERE id = 1');
    if (result.rows.length) {
      Object.assign(db, result.rows[0].state);
      if (!db.users) db.users = [];
    } else {
      await persist();
    }
  }
}

async function start() {
  await initialize();
  app.listen(PORT, () => console.log(`Mikokonect running on port ${PORT}`));
}

if (require.main === module) {
  start().catch(err => {
    console.error('Failed to initialize Mikokonect storage:', err);
    process.exitCode = 1;
  });
} else {
  initialize().catch(err => console.error('Failed to initialize Mikokonect storage:', err));
}

module.exports = app;
