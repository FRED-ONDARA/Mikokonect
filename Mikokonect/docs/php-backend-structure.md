# PHP and MySQL application structure

The only application database client is PHP PDO with the MySQL driver. Browser
JavaScript calls the HTTP API and never connects directly to MySQL. IndexedDB is
limited to the temporary offline submission queue and cached site choices.

```text
server/public/       public dashboard, API entry point, Apache routing
server/src/          PDO connection, authentication, request/response, API logic
server/config/       PHP settings; local development may use ignored server/.env
server/scripts/      explicit schema setup and one-time migration utilities
database/migrations/ ordered MySQL schema migrations
database/schema.sql  complete current MySQL schema
database/seeds/      fixed role and sensor-type reference data
```

`Database::connection()` requires `DB_HOST`, `DB_PORT`, `DB_NAME` and `DB_USER`.
`DB_PASSWORD` may be empty only outside production; production requires a
non-empty password and a readable `DB_SSL_CA` certificate path for verified TLS.
It enables exception mode and native prepared statements and sets the connection
timezone to UTC. The API catches internal database exceptions, logs
details on the server, and returns a generic response rather than SQL or credentials.

Apache's document root should be `server/public`; `.htaccess` routes `/api/*` to
`server/public/api/index.php`. For local PHP's built-in server, use
`server/public/router.php`. Never expose `server/src`, `server/config`, migration
scripts or database credentials through the public document root.

Run `server/scripts/setup_mysql.php` manually after creating the target database.
It uses the same local `.env` loader as the API; production settings should be
provided through the process environment.
The migration ledger records applied migrations. The optional JSON importer is a
one-time insert-only utility for legacy records, not an application storage path.
Demonstration record seeding is explicit and must never be run against production.
