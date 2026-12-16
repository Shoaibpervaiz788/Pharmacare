// Creates the database tables (and the first Admin) automatically, so nobody has to
// import SQL files by hand. Every step can be repeated safely.
import bcrypt from 'bcryptjs';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const MARKER = 'bootstrap_v1';
const LOCK_NAME = 'pharmacare_bootstrap';

// MySQL / TiDB error numbers that only mean "this change was already applied".
const ALREADY_APPLIED = new Set([1050, 1060, 1061, 1826, 1022, 1091]);

export function splitSql(text) {
    const statements = [];
    let current = '';
    let quote = null;
    const source = text.replace(/\r/g, '');
    for (let index = 0; index < source.length; index += 1) {
        const char = source[index];
        if (quote) {
            current += char;
            if (char === '\\') { current += source[index += 1] ?? ''; continue; }
            if (char === quote) quote = null;
            continue;
        }
        if (char === '-' && source[index + 1] === '-') {
            while (index < source.length && source[index] !== '\n') index += 1;
            current += '\n';
            continue;
        }
        if (char === "'" || char === '"' || char === '`') { quote = char; current += char; continue; }
        if (char === ';') {
            if (current.trim()) statements.push(current.trim());
            current = '';
            continue;
        }
        current += char;
    }
    if (current.trim()) statements.push(current.trim());
    return statements;
}

function isAlreadyApplied(error) {
    if (ALREADY_APPLIED.has(error?.errno)) return true;
    // MariaDB reports a duplicate foreign-key name as errno 1005 / 121.
    return error?.errno === 1005 && /errno:? ?121|duplicate/i.test(error.message || '');
}

async function runStatements(connection, statements) {
    for (const statement of statements) {
        try {
            await connection.query(statement);
        } catch (error) {
            if (!isAlreadyApplied(error)) throw error;
        }
    }
}

async function ensureColumn(connection, table, column, definition) {
    const [rows] = await connection.query(
        `SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?`,
        [table, column]
    );
    if (rows.length === 0) {
        await connection.query(`ALTER TABLE ${table} ADD COLUMN ${column} ${definition}`);
    }
}

async function hasMarker(connection) {
    try {
        const [rows] = await connection.query('SELECT 1 FROM schema_migrations WHERE name = ?', [MARKER]);
        return rows.length > 0;
    } catch (error) {
        if (error?.errno === 1146) return false;
        throw error;
    }
}

async function applySchema(connection, log) {
    const read = async (name) => (await readFile(path.join(root, 'database', name), 'utf8'));

    const base = (await read('schema.sql'))
        .replace(/^\s*CREATE DATABASE[^;]*;/im, '')
        .replace(/^\s*USE\s+[^;]*;/im, '');
    await runStatements(connection, splitSql(base));
    await runStatements(connection, splitSql(await read('migration_20261214_professional_features.sql')));

    // Equivalent of migration_20261214_advanced_operations.sql, without a stored procedure.
    await ensureColumn(connection, 'medicines', 'generic_name', 'VARCHAR(150) NULL AFTER name');
    await ensureColumn(connection, 'medicines', 'brand_name', 'VARCHAR(150) NULL AFTER generic_name');
    await ensureColumn(connection, 'medicines', 'description', 'TEXT NULL AFTER brand_name');
    await ensureColumn(connection, 'medicines', 'image_path', 'VARCHAR(255) NULL AFTER description');
    await ensureColumn(connection, 'sales', 'tax_rate', 'DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER discount');
    await ensureColumn(connection, 'sales', 'tax_amount', 'DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER tax_rate');
    await connection.query("INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES ('tax_rate', '0')");

    await runStatements(connection, splitSql(await read('migration_node_backend.sql')));
    await runStatements(connection, splitSql(await read('migration_google_oauth.sql')));
    log.log('[setup-db] Tables are ready.');
}

async function createFirstAdmin(connection, env, log) {
    const email = String(env.ADMIN_EMAIL || '').trim().toLowerCase();
    const password = String(env.ADMIN_PASSWORD || '');
    if (!email && !password) return false;

    const [[{ total }]] = await connection.query('SELECT COUNT(*) AS total FROM users');
    if (Number(total) > 0) return false;

    const name = String(env.ADMIN_NAME || 'Administrator').trim().slice(0, 120) || 'Administrator';
    const validEmail = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
    const bytes = Buffer.byteLength(password, 'utf8');
    if (!validEmail || bytes < 8 || bytes > 72) {
        log.warn('[setup-db] ADMIN_EMAIL must be a valid email and ADMIN_PASSWORD 8 to 72 characters; no admin was created.');
        return false;
    }
    const passwordHash = await bcrypt.hash(password, 12);
    await connection.query(
        'INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, ?)',
        [name, email, passwordHash, 'Admin']
    );
    log.log(`[setup-db] First administrator created for ${email}.`);
    return true;
}

export async function ensureDatabase(pool, env = process.env, log = console) {
    if (String(env.AUTO_SETUP_DB || '').toLowerCase() === 'false') return { skipped: true };

    const connection = await pool.getConnection();
    let locked = false;
    try {
        if (!(await hasMarker(connection))) {
            try {
                const [[result]] = await connection.query('SELECT GET_LOCK(?, 60) AS got', [LOCK_NAME]);
                locked = Number(result?.got) === 1;
            } catch {
                locked = false; // Locks are optional: every step below is safe to repeat.
            }
            if (!(await hasMarker(connection))) {
                await applySchema(connection, log);
                await connection.query(
                    `CREATE TABLE IF NOT EXISTS schema_migrations (
                        name VARCHAR(100) NOT NULL PRIMARY KEY,
                        applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                    )`
                );
                await connection.query('INSERT IGNORE INTO schema_migrations (name) VALUES (?)', [MARKER]);
            }
        }
        const adminCreated = await createFirstAdmin(connection, env, log);
        return { skipped: false, adminCreated };
    } finally {
        if (locked) {
            await connection.query('SELECT RELEASE_LOCK(?)', [LOCK_NAME]).catch(() => {});
        }
        connection.release();
    }
}
