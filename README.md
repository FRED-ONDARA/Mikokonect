# Mikokonect

**A low-cost solar device and website to help protect and restore mangroves.**
Built for the TUM BlueHack Innovation Challenge, 6th to 8th November 2026, Technical University of Mombasa.
Main track: **Track 5, Additional Blue Economy Sectors**. Also supports Tracks 1, 2 and 4.

Mikokonect is a hardware and software system that lets people monitor mangrove restoration cheaply, from anywhere, using data anyone can understand.

## The problem
Monitoring planted mangroves is costly, sites are remote with poor internet, records are scattered on paper, nobody knows why seedlings die, and local planters are often left out of the data. Track 5 asks: *How might we reduce restoration monitoring costs while retaining scientific credibility and participation?*

## How it works
```
Device at site --(WiFi | GSM | SMS)--> Server + database --> Website dashboard
      |                                         ^
   SD card (keeps everything if no signal)      |
                       Phone forms (work offline, upload later)
```

### Device (ESP32), see `firmware/`
Water level (tide and hours flooded), saltiness-change index, water temperature, RTC timestamps, SD logging, GSM, LCD, volunteer buttons, green/red LEDs, solar + battery with deep sleep.

### Website, see `server/`
Site map, live charts, planting log, condition check log, automatic survival rate, alerts, CSV report (PDF via print), device health, offline-capable forms, role-based login.
The workspace also supports light, dark and system appearance preferences, saved locally in the browser.

## Quick start (website, 2 minutes)
Requires Node.js 18+.
```bash
cd server
npm install
cp .env.example .env     # change the PINs and DEVICE_KEY
npm run seed             # optional: demo data for 4 sites
npm start                # http://localhost:3000
```
Demo PINs (from `.env.example`): volunteer `1111`, project lead `2222`, partner `3333`.

## Free hosted demo (Render + Neon)
1. Create a free PostgreSQL project on [Neon](https://neon.tech/) and copy its pooled connection string. It should include `sslmode=require`.
2. Push this repository to GitHub. In Render, choose **New → Blueprint**, connect the repository, and let Render read `render.yaml`.
3. When prompted, provide `DATABASE_URL` from Neon. Set `DEVICE_KEY`, `VOLUNTEER_PIN`, `LEAD_PIN`, and `GUIDE_PIN` to private values. The device's `DEVICE_KEY` must match Render's value.
4. After deployment, open the `onrender.com` address and create a monitoring site as a lead.

Render's free service may sleep when idle and take about a minute to wake. Neon suspends its free database when idle. This setup keeps application data in Neon; Render's own free Postgres expires after 30 days. Firmware sends data to Render over verified HTTPS on WiFi. The SIM800L is used for SMS only; GSM data uploads are disabled because the current TinyGSM SIM800 support does not validate server certificates.

To add the four demo sites to Neon, run `npm run seed` once from the `server/` directory in a shell where `DATABASE_URL` is set to the Neon connection string. The script preserves existing records and skips demo site IDs already in use. Restart the web service afterward so it reloads the seeded state. Do not add the seed command to the build command; it is a one-time operation.

| Role | Can do |
|---|---|
| volunteer | add planting and condition records |
| lead | everything volunteers do, plus add sites, delete records, see exact locations |
| partner | view and download only |

Create a site (needed before a device can send data), as a lead:
```bash
TOKEN=$(curl -s localhost:3000/api/login -H 'Content-Type: application/json' -d '{"pin":"2222"}' | sed 's/.*"token":"\([^"]*\)".*/\1/')
curl -X POST localhost:3000/api/sites -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"id":"SITE-001","name":"My site","lat":-4.42,"lon":39.51}'
```

## Quick start (firmware)
1. Install the Arduino IDE with the **ESP32** board package.
2. Install libraries: OneWire, DallasTemperature, RTClib, LiquidCrystal_I2C, TinyGSM, ArduinoJson.
3. Edit `firmware/mikokonect/config.h` (site ID, server host, calibration) and `secrets.h` (WiFi, `DEVICE_KEY`, which must match the server).
4. Wire it up using `docs/wiring.md`, then upload `mikokonect.ino`.
5. Calibrate in a bucket: record raw readings in fresh water, sea water, dry and fully wet, and put them in `config.h`.

For Render, set `SERVER_HOST` to the service hostname without a scheme or trailing slash and use port `443`; WiFi requests use HTTPS and validate against the ESP32 core's built-in CA bundle. The firmware no longer sends readings over GSM. If WiFi is unavailable, readings remain queued on the SD card and GSM can still send SMS alerts. The current HTTPS-only firmware cannot connect to a local server over plain HTTP.

## API
| Method and path | Who | Purpose |
|---|---|---|
| POST `/api/login` | anyone | `{pin}` returns a token and role |
| POST `/api/readings` | device (`x-device-key`) | sensor reading |
| POST `/api/visits` | device or volunteer | condition check |
| POST `/api/plantings` | volunteer+ | planting record |
| POST `/api/sites` | lead | create or update a site |
| DELETE `/api/records/:kind/:id` | lead | delete a planting or visit |
| GET `/api/sites`, `/api/sites/:id/readings`, `/api/sites/:id/records`, `/api/alerts`, `/api/devices`, `/api/report.csv` | any role | read data |

## Honest about the carbon part
The dashboard shows **Estimated carbon potential** as a low, medium and high range with the note *"Estimate only. Not verified. Not a tradable credit."* It is not a blue carbon credit. Real credits need proper measurement and independent verification, and much mangrove carbon is in the soil. **The values in `server/carbon.js` are placeholders.** Replace them with published, species-specific equations and cite them before showing numbers to partners.

The salinity value is an **index that shows sudden change** (for example after heavy rain). It is not a lab-quality measurement.

## Responsible innovation
- Public views round site coordinates; only project leads see exact ones.
- Ask for consent before using any photos or personal information.
- Respect community knowledge and benefit sharing.
- Role-based login: volunteers add, leads edit, partners view and download.

## Repo layout
```
firmware/mikokonect/   ESP32 code (config.h, secrets.h.example, mikokonect.ino)
server/                Node + Express API, JSON file storage, seed script
server/public/         Dashboard (single HTML file, no build step)
docs/wiring.md         Parts list, pin map, calibration, bucket test
```

## Known limits and next steps
- Storage is a JSON file, fine for a demo and a few sites; move to a real database to scale.
- Tokens are held in memory (restart signs everyone out). Use HTTPS in production.
- Native PDF export is not built in; use the Print button (Save as PDF).
- Next: test at a real site with community consent, fit a proper waterproof salinity probe, validate carbon estimates with experts, and offer reports and support as a small subscription.

## Licence
MIT, see `LICENSE`.

## PHP/MySQL implementation

The PHP migration is under `server/src`, `server/public/api`, and `database/`.

1. Start Apache and MySQL from XAMPP.
2. Copy `server/.env.php.example` to `server/.env.php` and set local database and credential values.
3. Run `C:\xampp\php\php.exe server\scripts\setup_mysql.php`.
4. Run `C:\xampp\php\php.exe server\scripts\migrate_json_to_mysql.php`.
5. Serve `server/public` with Apache or PHP:
   ```bash
   C:\xampp\php\php.exe -S localhost:3000 -t server/public server/public/router.php
   ```

The PHP API preserves the existing endpoints under `/api/*`. Demo data is explicitly
identified by the migration and site seed names.
