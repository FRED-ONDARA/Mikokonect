# MySQL setup with XAMPP and phpMyAdmin

The recommended setup path is the repeatable PHP migration script. phpMyAdmin can
also be used to create the database and inspect/import the complete schema.

## Create the database

1. Start MySQL in the XAMPP Control Panel.
2. Open `http://localhost/phpmyadmin`.
3. Create a database named `Mikokonect` with collation `utf8mb4_unicode_ci`.
4. Create an application user and grant it access to this database. The application
   user needs DML permissions plus `CREATE`, `ALTER`, `INDEX` and `REFERENCES` for
   running migrations.

## Configure and migrate

For local development, configure the ignored `server/.env` file. The PHP bootstrap
loads it, and process environment variables override file values. Production should
use the hosting provider's secret environment:

- `DB_HOST`
- `DB_PORT`
- `DB_NAME`
- `DB_USER`
- `DB_PASSWORD`
- `APP_ENV`
- `DEVICE_KEY`, `VOLUNTEER_PIN`, `LEAD_PIN`, `GUIDE_PIN`

Run the migrations from the repository root:

```powershell
& 'C:\xampp\php\php.exe' server\scripts\setup_mysql.php
```

The script applies numbered files under `database/migrations/` and records each
applied version. It does not insert demonstration restoration records.
`database/schema.sql` is the complete current schema for review/manual import; do not
run it over an existing production database as an ad-hoc migration.

An optional demo seed exists at `server/scripts/seed_mysql_demo.php`. Use it only
with a disposable, non-production database.
