const test = require('node:test');
const assert = require('node:assert/strict');
const { mergeDemoData } = require('./seed');

const emptyState = () => ({ sites: [], readings: [], plantings: [], visits: [], users: [] });

test('adds demo data to an empty state and keeps it idempotent', () => {
  const first = mergeDemoData(emptyState());
  assert.equal(first.addedSites.length, 4);
  assert.equal(first.addedReadings.length, 564);
  assert.equal(first.state.sites.length, 4);

  const second = mergeDemoData(first.state);
  assert.equal(second.addedSites.length, 0);
  assert.equal(second.state.readings.length, first.state.readings.length);
});

test('preserves existing records and skips demo sites with colliding IDs', () => {
  const existingSite = { id: 'SITE-001', name: 'Existing field site', lat: 1, lon: 2 };
  const existingReading = { site: 'SITE-001', ts: '2026-01-01T00:00:00.000Z' };
  const first = mergeDemoData({
    sites: [existingSite],
    readings: [existingReading],
    plantings: [],
    visits: [],
    users: [{ id: 'user-1' }]
  });

  assert.equal(first.state.sites.find(site => site.id === 'SITE-001').name, 'Existing field site');
  assert.deepEqual(first.state.readings[0], existingReading);
  assert.equal(first.state.users.length, 1);
  assert.deepEqual(first.skippedSiteIds, ['SITE-001']);
  assert.equal(first.addedSites.length, 3);
  assert.ok(first.addedReadings.every(reading => reading.site !== 'SITE-001'));
});
