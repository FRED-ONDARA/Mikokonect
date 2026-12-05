// Demo data for 4 sites. Run: npm run seed
const fs = require('fs'), path = require('path'), crypto = require('crypto');
const { Pool } = require('pg');
const sites = [
  { id: 'SITE-001', name: 'Gazi Bay (demo)', lat: -4.4219, lon: 39.5106 },
  { id: 'SITE-002', name: 'Mida Creek (demo)', lat: -3.35, lon: 39.97 },
  { id: 'SITE-003', name: 'Tudor Creek (demo)', lat: -4.02, lon: 39.67 },
  { id: 'SITE-004', name: 'Lamu Channel (demo)', lat: -2.27, lon: 40.9 }
];
const P = { 'SITE-001': { sal: 55, heat: 30, planted: 1200, alive: 1020 }, 'SITE-002': { sal: 60, heat: 31, planted: 800, alive: 610 },
  'SITE-003': { sal: 80, heat: 36, planted: 1000, alive: 380 }, 'SITE-004': { sal: 50, heat: 29, planted: 600, alive: 540 } };
const db = { sites, readings: [], plantings: [], visits: [], users: [] }, now = Date.now();
sites.forEach((s, si) => {
  const p = P[s.id];
  for (let i = 144; i >= 0; i--) {                        // 3 days, every 30 min; SITE-004 goes silent ~8 h
    if (s.id === 'SITE-004' && i < 16) continue;
    const t = now - i * 30 * 60000, tide = Math.sin((t / 36e5) * (2 * Math.PI / 12.42) + si);
    const rain = (i > 50 && i < 62 && si === 0) ? -25 : 0;
    db.readings.push({ site: s.id, ts: new Date(t).toISOString(), level_cm: +Math.max(0, 30 + tide * 28 + Math.random() * 2).toFixed(1),
      salinity_index: +(p.sal + rain + tide * 4 + Math.random() * 2).toFixed(1), temp_c: +(p.heat + 2 * Math.sin(t / 36e5 * 0.26) + Math.random()).toFixed(1),
      flood_min_today: Math.round(480 + tide * 60), batt_pct: Math.max(12, 95 - si * 20 - Math.round(i / 20)), batt_v: 3.9 });
  }
  db.plantings.push({ id: crypto.randomUUID(), site: s.id, date: new Date(now - 400 * 864e5).toISOString().slice(0, 10), species: 'Rhizophora mucronata', number: p.planted, method: 'Propagules by hand' });
  db.visits.push({ id: crypto.randomUUID(), site: s.id, ts: new Date(now - 5 * 864e5).toISOString(), checked: p.planted, alive: p.alive, dead: p.planted - p.alive, height_cm: 60,
    notes: s.id === 'SITE-003' ? 'Heat stress, crab damage, silt build-up' : 'Healthy', source: 'phone' });
});

function mergeDemoData(current) {
  const source = current && typeof current === 'object' ? current : {};
  const state = {
    ...source,
    sites: Array.isArray(source.sites) ? [...source.sites] : [],
    readings: Array.isArray(source.readings) ? [...source.readings] : [],
    plantings: Array.isArray(source.plantings) ? [...source.plantings] : [],
    visits: Array.isArray(source.visits) ? [...source.visits] : [],
    users: Array.isArray(source.users) ? [...source.users] : []
  };
  if (state.demoSeeded) {
    return { state, addedSites: [], addedReadings: [], addedPlantings: [], addedVisits: [], skippedSiteIds: [] };
  }

  const existingSiteIds = new Set(state.sites.map(site => site.id));
  const addedSites = sites.filter(site => !existingSiteIds.has(site.id));
  const skippedSiteIds = sites.filter(site => existingSiteIds.has(site.id)).map(site => site.id);
  const addedSiteIds = new Set(addedSites.map(site => site.id));
  const addedReadings = db.readings.filter(reading => addedSiteIds.has(reading.site));
  const addedPlantings = db.plantings.filter(planting => addedSiteIds.has(planting.site));
  const addedVisits = db.visits.filter(visit => addedSiteIds.has(visit.site));

  state.sites.push(...addedSites);
  state.readings.push(...addedReadings);
  state.plantings.push(...addedPlantings);
  state.visits.push(...addedVisits);
  if (addedSites.length) state.demoSeeded = true;

  return { state, addedSites, addedReadings, addedPlantings, addedVisits, skippedSiteIds };
}

async function seedPostgres() {
  const pool = new Pool({ connectionString: process.env.DATABASE_URL });
  let client;
  let inTransaction = false;
  try {
    client = await pool.connect();
    await client.query('CREATE TABLE IF NOT EXISTS mikokonect_state (id integer PRIMARY KEY CHECK (id = 1), state jsonb NOT NULL)');
    await client.query('BEGIN');
    inTransaction = true;
    await client.query(
      'INSERT INTO mikokonect_state (id, state) VALUES (1, $1::jsonb) ON CONFLICT (id) DO NOTHING',
      [JSON.stringify({ sites: [], readings: [], plantings: [], visits: [], users: [] })]
    );
    const result = await client.query('SELECT state FROM mikokonect_state WHERE id = 1 FOR UPDATE');
    const merged = mergeDemoData(result.rows[0].state);
    if (!merged.addedSites.length) {
      await client.query('COMMIT');
      inTransaction = false;
      console.log('No demo sites added; the demo seed was already applied or all sample site IDs are in use.');
      return;
    }
    await client.query('UPDATE mikokonect_state SET state = $1::jsonb WHERE id = 1', [JSON.stringify(merged.state)]);
    await client.query('COMMIT');
    inTransaction = false;
    console.log('Added', merged.addedSites.length, 'demo sites,', merged.addedReadings.length, 'readings in PostgreSQL.');
    if (merged.skippedSiteIds.length) console.log('Existing site IDs left unchanged:', merged.skippedSiteIds.join(', '));
  } catch (error) {
    if (client && inTransaction) {
      try {
        await client.query('ROLLBACK');
      } catch (rollbackError) {
        console.error('Failed to roll back seed transaction:', rollbackError);
      }
    }
    throw error;
  } finally {
    if (client) client.release();
    await pool.end();
  }
}

async function main() {
  if (process.env.DATABASE_URL) {
    await seedPostgres();
    return;
  }
  const dbFile = process.env.DB_FILE || path.join(__dirname, 'data', 'db.json');
  fs.mkdirSync(path.dirname(dbFile), { recursive: true });
  fs.writeFileSync(dbFile, JSON.stringify(db));
  console.log('Seeded', sites.length, 'sites,', db.readings.length, 'readings.');
}

if (require.main === module) {
  main().catch(error => {
    console.error('Failed to seed application data:', error);
    process.exitCode = 1;
  });
}

module.exports = { mergeDemoData };
