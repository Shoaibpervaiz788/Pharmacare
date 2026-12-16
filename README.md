# PharmaCare Pharmacy Management System

PharmaCare is a Node.js/Express and MySQL pharmacy management application. The existing stylesheet, browser JavaScript, and design assets are retained; server-rendered pages and business operations run in Node.js.

## Local setup

Requirements: Node.js 20+ and a MySQL 8-compatible server (XAMPP MySQL is supported).

1. Start MySQL in XAMPP. Apache is not required.
2. Import `database/schema.sql` into MySQL.
3. Apply `database/migration_20261214_professional_features.sql` once.
4. Apply `database/migration_20261214_advanced_operations.sql`.
5. Apply `database/migration_node_backend.sql`.
6. Apply `database/migration_google_oauth.sql` to add secure Google account links.
7. Copy `.env.example` to `.env` and set `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, and a random `SESSION_SECRET` of at least 32 characters.
8. Run `npm install`, then `npm run build`.
9. Create the initial administrator with `npm run create-admin`.
10. Run `npm start` and open [http://localhost:3000](http://localhost:3000).

`npm test` runs the focused unit tests. Do not commit `.env` or database credentials.

### Existing installation

Back up MySQL before applying schema changes. Keep existing tables and records; apply the professional-features migration once, then the repeatable advanced-operations migration, followed by the additive Node backend migration. The Node version reads the same users, medicine, sales, supplier, purchase, and settings tables. It adds `node_sessions` for server-side login sessions and `stored_uploads` for durable logos and medicine images. The legacy `php_sessions` table is left in place and can be dropped manually after confirming that no PHP deployment uses it.

Existing password hashes remain usable. New and changed passwords are hashed with bcrypt. Account requests made through Create account are created as inactive Cashier accounts and cannot sign in until an Admin activates them in Team &amp; access. Google sign-in uses Google's OAuth 2.0 authorization-code flow with state, nonce, PKCE, verified ID-token signatures, and server-side sessions. Existing users are linked by verified email, and new Google users follow the same Admin-approval flow.

## Modules

- Authentication, logout, session expiry, CSRF protection, and role-based access.
- Welcome page, password sign-in, approval-based account requests, and optional real Google sign-in.
- Database-backed dashboard, medicine catalog, batch inventory, adjustments, and expiry alerts.
- Sales/POS, discounts, tax, customer selection, payment methods, FEFO stock allocation, and printable invoices.
- Supplier purchases, customer history, user management, settings, notifications, audit log, and filtered/CSV reports.
- Responsive navy-and-teal interface, existing light/dark theme behavior, and original `assets/style.css` and `assets/app.js`.

The pharmacy photo remains local at `assets/pharmacy-interior.jpg`. Uploaded logos and medicine images are stored in MySQL so that Vercel's ephemeral filesystem does not lose them.

## Environment variables

| Variable | Required | Description |
| --- | --- | --- |
| `DB_HOST` | Yes | Reachable MySQL hostname; not localhost on Vercel |
| `DB_PORT` | No | MySQL port; defaults to `3306` |
| `DB_NAME` | Yes | Database name, normally `pharmacare` |
| `DB_USER` | Yes | Database username |
| `DB_PASS` | Yes | Database password |
| `SESSION_SECRET` | Yes | At least 32 random characters for signing persistent session cookies |
| `DB_SSL` | No | Set `true` to enable verified TLS for MySQL |
| `DB_SSL_CA` | No | Optional TLS CA certificate; use `\n` for line breaks |
| `PORT` | No | Local HTTP port; defaults to `3000` |
| `GOOGLE_CLIENT_ID` | Required for Google sign-in | Google OAuth 2.0 Web application client ID |
| `GOOGLE_CLIENT_SECRET` | Required for Google sign-in | OAuth client secret; server-side only, never included in browser code |
| `GOOGLE_REDIRECT_URI` | Required for Google sign-in | Exact callback URL registered in Google Cloud, e.g. `http://localhost:3000/auth/google/callback`; required explicitly on Vercel |

Use the same production variables in the one-off environment used to create the initial admin account.
The login page's **Remember me** option uses a secure, HTTP-only, same-site session cookie for up to 30 days; without it, the session expires after 30 minutes of inactivity. Google OAuth uses a server-side authorization-code flow and does not require browser JavaScript origins, though you may add the site origins in Google Cloud for future browser-based sign-in.

## Easiest Vercel deployment (no manual SQL)

1. Import the repository into Vercel.
2. In the Vercel project open **Storage** (or the Marketplace) and add **TiDB Cloud**, a free MySQL-compatible database. The integration adds `TIDB_HOST`, `TIDB_PORT`, `TIDB_USER`, `TIDB_PASSWORD` and `TIDB_DATABASE` automatically. Do not set the `DB_*` variables as well.
3. Add these environment variables: `SESSION_SECRET` (32+ random characters), `ADMIN_EMAIL` and `ADMIN_PASSWORD` (the first administrator), and, for Google sign-in, `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` and `GOOGLE_REDIRECT_URI`. `ADMIN_NAME` is optional.
4. Deploy. During the build, `scripts/setup_db.js` creates every table and the first administrator. If the database was not reachable during the build, the app finishes the same setup on its first request. Both are safe to repeat.
5. After the first sign-in you may delete `ADMIN_PASSWORD` from Vercel. An administrator is only created while the users table is empty.

Any MySQL-compatible database also works through `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS` or a single `DATABASE_URL=mysql://user:pass@host:port/name`. Set `AUTO_SETUP_DB=false` to turn automatic setup off. `npm run setup-db` runs it by hand.

## Vercel deployment

1. Create a hosted MySQL database that is reachable from Vercel and supports MySQL 8-compatible SQL. Do not use XAMPP's localhost database.
2. Import `database/schema.sql`, then run `database/migration_20261214_professional_features.sql` once, `database/migration_20261214_advanced_operations.sql`, `database/migration_node_backend.sql`, and `database/migration_google_oauth.sql` against that database.
3. Import the repository into Vercel with the repository root as the root directory.
4. Add `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, and a unique `SESSION_SECRET` under **Project Settings → Environment Variables**. For Google sign-in, also set `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, and `GOOGLE_REDIRECT_URI` to the production callback URL (`https://your-domain/auth/google/callback`); register that exact callback in the Google Cloud OAuth client. Do not rely on Vercel preview URLs as callbacks. Configure `DB_SSL=true` and `DB_SSL_CA` if your host requires a custom CA certificate.
5. Deploy. `vercel.json` routes application requests to the Node.js function; the function serves the existing frontend assets and EJS-rendered pages.
6. Create the first Admin by running `npm run create-admin` locally with the production database variables loaded. Restrict access to those credentials and rotate temporary credentials after setup.

Vercel's function filesystem is ephemeral; user-uploaded images are kept in MySQL instead. Use HTTPS in production and configure the database firewall to accept only trusted connections.
