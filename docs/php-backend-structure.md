# Proposed PHP backend structure

The existing frontend will remain in `server/public`.

```text
Mikokonect/
├── database/
│   ├── schema.sql
│   ├── seed.sql
│   ├── migrations/
│   └── seeds/
├── docs/
├── Firmware/
├── server/
│   ├── config/
│   │   ├── database.php
│   │   └── env.example.php
│   ├── public/
│   │   ├── index.html
│   │   ├── app.css
│   │   └── app.js
│   └── src/
│       ├── Auth/
│       ├── Controllers/
│       ├── Middleware/
│       ├── Models/
│       ├── Repositories/
│       ├── Services/
│       └── Validation/
└── tests/
```

Responsibilities:

- `public/` contains web assets and the public API entry point.
- `config/database.php` provides one PDO connection and no public credentials.
- `src/Auth/` handles password login, sessions and logout.
- `src/Middleware/` enforces role and permission checks.
- `src/Controllers/` handles HTTP routing and JSON responses.
- `src/Repositories/` contains prepared-statement database operations.
- `src/Services/` contains survival, alert and reporting business logic.
- `src/Validation/` validates browser and hardware payloads.
- `database/schema.sql` creates the complete baseline database.
- `database/seed.sql` loads explicitly marked demonstration data.
