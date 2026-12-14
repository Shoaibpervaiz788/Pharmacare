# PharmaCare Pharmacy Management System

A PHP 8+ and MySQL pharmacy management application designed for XAMPP or a PHP/MySQL web server.

## Setup

1. Start Apache and MySQL in XAMPP.
2. For a new installation, import `database/schema.sql` in phpMyAdmin (or run it with the MySQL client).
3. Configure database access in `config/database.php`, or set `DB_HOST`, `DB_NAME`, `DB_USER`, and `DB_PASS` in the PHP environment.
4. Create the first administrator with `php scripts/create_admin.php`.
5. Apply `database/migration_20261214_professional_features.sql` once to add batches, customers, settings, inventory history, and activity logging.
6. Apply `database/migration_20261214_advanced_operations.sql` to add medicine profiles and invoice tax snapshots. This migration is safe to rerun.
7. Serve the project through Apache and sign in using the administrator credentials.

With the folder at `C:\xampp\htdocs\medicare pharrmacy project`, open [http://localhost/medicare%20pharrmacy%20project/login.php](http://localhost/medicare%20pharrmacy%20project/login.php).

### Upgrade an existing installation

1. Make and verify a full MySQL backup before changing the schema.
2. Apply `database/migration_20261214_professional_features.sql` once. It is an additive migration; it retains existing records and seeds an opening batch from each medicine's current aggregate stock.
3. Apply `database/migration_20261214_advanced_operations.sql`. It adds optional generic/brand/description/image fields and zero-default tax fields without changing existing records, and it can be rerun safely.
4. Do not apply the professional-features migration a second time: its `ALTER TABLE` statements are intentionally not repeatable.
5. Existing sales remain available, but historical sale lines do not have reliable batch cost snapshots. Estimated-profit reports therefore include only invoices whose sale lines all have recorded costs.

On XAMPP, create a database backup before migrations or routine maintenance:

```powershell
C:\xampp\mysql\bin\mysqldump.exe -u root --single-transaction --result-file="C:\xampp\pharmacare-backup.sql" pharmacare
```

If your MySQL root account has a password, add `-p` and enter it at the prompt. Store the backup outside the public web folder.

## Modules

- **Authentication:** email/password login, session logout, role-based page access.
- **Dashboard:** database-backed stock, revenue, profit, supplier/customer counts, weekly sales and six-month revenue/profit charts, and low-stock/expiry alerts.
- **Medicine and inventory management:** optional medicine photos, generic/brand names and descriptions; auto-generated `MED-000001`-style SKUs; search and category filters; medicine details and batch history; batch-level stock, adjustments, stock movement history, low-stock alerts, and expiry tracking.
- **Billing and sales:** POS search/barcode input, discounts, configurable tax, walk-in or registered customers, multiple payment methods, FEFO batch allocation, expired-stock prevention, transactional stock updates, and printable invoices.
- **Purchases and suppliers:** supplier purchases create batches and stock movements transactionally; supplier contact records are maintained.
- **Customers:** customer records, spend totals, and linked purchase history; registration is optional at checkout.
- **Reports and notifications:** date-filtered daily/weekly/monthly/yearly sales, top-selling medicines, supplier purchases, batch inventory valuation, expiry lists, and estimated profit. CSV exports open in spreadsheet software; browser print supports saving reports as PDF. The notification center summarizes live stock/expiry alerts and recent sales, purchases, and adjustments.
- **Settings:** pharmacy identity, contact details, currency, logo, and receipt layout/footer.
- **Interface theme:** responsive navy-and-teal workspace with an accessible light/dark switch. The selected theme is saved in the current browser and also applies to the sign-in screen.
- **User management and audit:** role-based access, session timeout, CSRF-protected forms, password hashing, self-service password changes, and a recent activity log.

## Notes

Configure HTTPS for deployed systems and back up the MySQL database regularly. Returns are not currently exposed as a staff workflow; historical or unavailable data is not synthesized for dashboard or profit figures.

The interface pharmacy photo is stored locally at `assets/pharmacy-interior.jpg`; the app does not fetch it from an external image service at runtime.

## Vercel deployment

This project deploys as a PHP/Apache container using Vercel's Container runtime. The app requires an external MySQL database; XAMPP's `127.0.0.1` database is not reachable from Vercel.

1. Create a hosted MySQL database that accepts connections from the Vercel deployment. Import `database/schema.sql`, then apply `database/migration_20261214_professional_features.sql` once and `database/migration_20261214_advanced_operations.sql`.
2. In Vercel, import this GitHub repository and use the repository root as the **Root Directory**. `vercel.json` routes all requests to the `Dockerfile` container service.
3. Add these **Project Environment Variables** for every environment you will deploy:
   - `DB_HOST`: hosted database hostname (not `localhost` or `127.0.0.1`)
   - `DB_NAME`: database name
   - `DB_USER`: database username
   - `DB_PASS`: database password
   - `SESSION_DRIVER`: `database`
4. Deploy from the Vercel dashboard, or run `vercel --prod` after linking this repository with the Vercel CLI. Create the first administrator by running `php scripts/create_admin.php` in an environment with the same database variables set.

Do not commit database credentials. Vercel container files are temporary: uploaded pharmacy logos and medicine images are not durable across instance replacement. Use external object storage before relying on uploaded files in production.

Vercel's Container runtime is currently in beta. The container serves PHP on port 80; remove any custom `PORT` environment variable unless the Apache listener is changed to match it. The hosted database must allow connections from Vercel.
