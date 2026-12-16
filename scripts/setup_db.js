import 'dotenv/config';
import mysql from 'mysql2/promise';
import { ensureDatabase } from '../api/bootstrap.js';
import { mysqlConnectionOptions, resolveDbConfig } from '../api/db-config.js';

// Runs during the Vercel build. It never fails the build: if the database is not reachable
// yet, the app finishes the same setup on its first request instead.
const config = resolveDbConfig();
if (!config.configured) {
    console.log('[setup-db] No database variables found; skipping. The app will set up the database on first start.');
    process.exit(0);
}

const pool = mysql.createPool({ ...mysqlConnectionOptions(config), connectTimeout: 20000, connectionLimit: 1 });
try {
    const result = await ensureDatabase(pool);
    console.log(`[setup-db] Database ready (${config.source}).`, result.adminCreated ? 'Admin created.' : '');
} catch (error) {
    console.warn(`[setup-db] Skipped (${error.code || error.message}). The app will retry on first start.`);
} finally {
    await pool.end().catch(() => {});
}
