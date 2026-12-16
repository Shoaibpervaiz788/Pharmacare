// Works out how to reach MySQL from whatever environment variables are present.
// Supported, in priority order:
//   1. DB_HOST / DB_PORT / DB_NAME / DB_USER / DB_PASS          (manual setup)
//   2. TIDB_HOST / TIDB_PORT / TIDB_USER / TIDB_PASSWORD / TIDB_DATABASE
//      (added automatically by the TiDB Cloud integration in Vercel)
//   3. DATABASE_URL, MYSQL_URL or MYSQL_PUBLIC_URL (mysql://user:pass@host:port/db)

const clean = (value) => String(value ?? '').trim();
const MANAGED_HOSTS = /(\.tidbcloud\.com|\.aivencloud\.com|\.psdb\.cloud|\.rds\.amazonaws\.com)$/i;

export function resolveDbConfig(env = process.env) {
    let source = 'DB_*';
    let host = clean(env.DB_HOST);
    let port = clean(env.DB_PORT);
    let database = clean(env.DB_NAME);
    let user = clean(env.DB_USER);
    let password = env.DB_PASS ?? '';

    if (!host && clean(env.TIDB_HOST)) {
        source = 'TIDB_*';
        host = clean(env.TIDB_HOST);
        port = clean(env.TIDB_PORT) || '4000';
        database = clean(env.TIDB_DATABASE);
        user = clean(env.TIDB_USER);
        password = env.TIDB_PASSWORD ?? '';
    }

    if (!host) {
        const raw = clean(env.DATABASE_URL || env.MYSQL_URL || env.MYSQL_PUBLIC_URL);
        if (raw) {
            try {
                const url = new URL(raw);
                if (url.protocol === 'mysql:') {
                    source = 'DATABASE_URL';
                    host = url.hostname;
                    port = url.port;
                    database = decodeURIComponent(url.pathname.replace(/^\//, ''));
                    user = decodeURIComponent(url.username);
                    password = decodeURIComponent(url.password);
                }
            } catch {
                // An unparsable URL is treated as "not configured".
            }
        }
    }

    const sslSetting = clean(env.DB_SSL).toLowerCase();
    const ssl = sslSetting === 'true' ||
        (sslSetting !== 'false' && Boolean(host) && (source !== 'DB_*' || MANAGED_HOSTS.test(host)));

    return {
        configured: Boolean(host),
        source,
        host: host || '127.0.0.1',
        port: Number(port) || (source === 'TIDB_*' ? 4000 : 3306),
        database: database || 'pharmacare',
        user: user || 'root',
        password,
        ssl,
        sslCa: clean(env.DB_SSL_CA).replace(/\\n/g, '\n')
    };
}

export function mysqlConnectionOptions(config) {
    return {
        host: config.host,
        port: config.port,
        database: config.database,
        user: config.user,
        password: config.password,
        ...(config.ssl
            ? {
                ssl: {
                    minVersion: 'TLSv1.2',
                    rejectUnauthorized: true,
                    ...(config.sslCa ? { ca: config.sslCa } : {})
                }
            }
            : {})
    };
}
