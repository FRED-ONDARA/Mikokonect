# Importing MIKOKONECT in XAMPP phpMyAdmin

The SQL files do not connect to MySQL or execute automatically.

## 1. Start MySQL

Start MySQL through the XAMPP Control Panel. Apache is required later for browser
and PHP API access, but it is not required for importing the SQL.

## 2. Create the database

1. Open `http://localhost/phpmyadmin`.
2. Select **New**.
3. Enter database name `mikokonect`.
4. Choose `utf8mb4_unicode_ci`.
5. Select **Create**.

## 3. Import the schema

1. Open the `mikokonect` database.
2. Select **Import**.
3. Choose `database/schema.sql`.
4. Leave format as SQL.
5. Select **Import**.

The schema creates the normalized tables and foreign-key relationships.

## 4. Import demonstration data

1. Select **Import**.
2. Choose `database/seed.sql`.
3. Select **Import**.

The seed is marked with demonstration sites and demonstration readings.
It does not represent scientific field measurements or verified carbon values.

## 5. Configure PHP locally

Copy `server/config/env.example.php` to `server/.env.php`.

Update only the local database values:

- `DB_HOST`
- `DB_PORT`
- `DB_NAME`
- `DB_USER`
- `DB_PASS`

Do not commit `server/.env.php`.

The PDO file at `server/config/database.php` is lazy:
including it does not open a database connection. The connection opens only when
`mikokonect_pdo()` is called.
