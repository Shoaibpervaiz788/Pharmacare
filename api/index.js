import 'dotenv/config';
import bcrypt from 'bcryptjs';
import crypto from 'node:crypto';
import ejs from 'ejs';
import express from 'express';
import { rateLimit } from 'express-rate-limit';
import helmet from 'helmet';
import { OAuth2Client } from 'google-auth-library';
import multer from 'multer';
import mysql from 'mysql2/promise';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import session from 'express-session';
import {
    DEFAULT_SESSION_MAX_AGE,
    getSessionMaxAge,
    isValidGoogleRedirectUri,
    resolveGoogleRedirectUri
} from './auth-config.js';
import { imageDimensions, imageType, money, taxAmount, validDate } from './helpers.js';
import { mysqlConnectionOptions, resolveDbConfig } from './db-config.js';
import { ensureDatabase } from './bootstrap.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const isProduction = process.env.NODE_ENV === 'production' || process.env.VERCEL === '1';
const sessionSecret = process.env.SESSION_SECRET;
const googleClientId = process.env.GOOGLE_CLIENT_ID?.trim() || '';
const googleClientSecret = process.env.GOOGLE_CLIENT_SECRET?.trim() || '';
const googleRedirectUri = resolveGoogleRedirectUri(
    process.env.GOOGLE_REDIRECT_URI,
    isProduction,
    process.env.PORT || 3000
);
const googleRedirectUriValid = isValidGoogleRedirectUri(googleRedirectUri, isProduction);
const googleOAuthClient = googleClientId && googleClientSecret && googleRedirectUriValid
    ? new OAuth2Client(googleClientId, googleClientSecret, googleRedirectUri)
    : null;

if (!googleOAuthClient) {
    const missingGoogleSettings = [];
    if (!googleClientId) missingGoogleSettings.push('GOOGLE_CLIENT_ID');
    if (!googleClientSecret) missingGoogleSettings.push('GOOGLE_CLIENT_SECRET');
    if (!googleRedirectUri) missingGoogleSettings.push('GOOGLE_REDIRECT_URI');
    else if (!googleRedirectUriValid) missingGoogleSettings.push('a valid GOOGLE_REDIRECT_URI');
    console.warn(`Google sign-in is disabled; configure ${missingGoogleSettings.join(', ')}.`);
}

const dbConfig = resolveDbConfig();
const configProblems = [];
if (process.env.NODE_ENV !== 'test') {
    if (!sessionSecret || Buffer.byteLength(sessionSecret) < 32) {
        configProblems.push('SESSION_SECRET (must contain at least 32 characters)');
    }
    if (isProduction && !dbConfig.configured) {
        configProblems.push('Database connection (add the TiDB Cloud integration in Vercel, or set DB_HOST, DB_NAME, DB_USER and DB_PASS)');
    }
}
if (configProblems.length && !isProduction) {
    throw new Error(`Missing configuration: ${configProblems.join(', ')}`);
}
if (configProblems.length) {
    console.error(`PharmaCare is missing configuration: ${configProblems.join(', ')}`);
}

const pool = mysql.createPool({
    ...mysqlConnectionOptions(dbConfig),
    dateStrings: true,
    waitForConnections: true,
    connectionLimit: 5,
    maxIdle: 2,
    idleTimeout: 60000,
    queueLimit: 0,
    enableKeepAlive: true
});

const app = express();
const upload = multer({
    storage: multer.memoryStorage(),
    limits: { fileSize: 3 * 1024 * 1024, files: 1 }
});
const roles = ['Admin', 'Pharmacist', 'Cashier', 'Manager'];
const defaults = {
    pharmacy_name: 'PharmaCare',
    pharmacy_address: '',
    pharmacy_phone: '',
    pharmacy_logo_path: '',
    currency: 'PKR',
    invoice_footer: 'Thank you for choosing PharmaCare.',
    receipt_format: 'standard',
    tax_rate: '0'
};

class MySQLSessionStore extends session.Store {
    get(sessionId, callback) {
        pool.execute(
            'SELECT data FROM node_sessions WHERE session_id = ? AND expires > ?',
            [sessionId, Date.now()]
        ).then(([rows]) => {
            if (!rows.length) return callback(null, null);
            try {
                callback(null, JSON.parse(rows[0].data));
            } catch (error) {
                callback(error);
            }
        }).catch(callback);
    }

    set(sessionId, sessionData, callback = () => {}) {
        const expires = sessionData.cookie?.expires
            ? new Date(sessionData.cookie.expires).getTime()
            : Date.now() + 30 * 60 * 1000;
        pool.execute(
            `INSERT INTO node_sessions (session_id, expires, data) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE expires = VALUES(expires), data = VALUES(data)`,
            [sessionId, expires, JSON.stringify(sessionData)]
        ).then(() => callback()).catch(callback);
    }

    touch(sessionId, sessionData, callback = () => {}) {
        const expires = sessionData.cookie?.expires
            ? new Date(sessionData.cookie.expires).getTime()
            : Date.now() + 30 * 60 * 1000;
        pool.execute(
            'UPDATE node_sessions SET expires = ? WHERE session_id = ?',
            [expires, sessionId]
        ).then(() => callback()).catch(callback);
    }

    destroy(sessionId, callback = () => {}) {
        pool.execute('DELETE FROM node_sessions WHERE session_id = ?', [sessionId])
            .then(() => callback()).catch(callback);
    }
}

app.set('trust proxy', 1);
app.set('view engine', 'ejs');
app.set('views', path.join(root, 'views'));
app.disable('x-powered-by');
app.use((req, res, next) => {
    if (!configProblems.length) return next();
    res.status(503).type('html').send(
        '<!doctype html><meta charset="utf-8"><title>Setup required</title>' +
        '<body style="font-family:system-ui,sans-serif;max-width:560px;margin:12vh auto;padding:0 1rem;line-height:1.6">' +
        '<h1>Setup required</h1><p>PharmaCare is deployed but these environment variables are missing or invalid. ' +
        'Add them in Vercel under Project Settings &rarr; Environment Variables, then redeploy:</p><ul>' +
        configProblems.map((item) => `<li><code>${item}</code></li>`).join('') +
        '</ul></body>'
    );
});
let databaseReady = null;
app.use(async (req, res, next) => {
    if (process.env.NODE_ENV === 'test' || configProblems.length) return next();
    try {
        databaseReady ??= ensureDatabase(pool);
        await databaseReady;
        next();
    } catch (error) {
        databaseReady = null;
        console.error('Database is not ready:', error);
        res.status(503).type('html').send(
            '<!doctype html><meta charset="utf-8"><title>Database unavailable</title>' +
            '<body style="font-family:system-ui,sans-serif;max-width:560px;margin:12vh auto;padding:0 1rem;line-height:1.6">' +
            '<h1>Database unavailable</h1><p>PharmaCare could not connect to its database' +
            (error?.code ? ` (<code>${String(error.code).replace(/[^A-Z0-9_]/gi, '')}</code>)` : '') +
            '. Check the database variables in Vercel, then reload this page.</p></body>'
        );
    }
});
app.use(helmet({ contentSecurityPolicy: false }));
app.use(express.urlencoded({ extended: true, limit: '1mb', parameterLimit: 2000 }));
app.use(express.json({ limit: '1mb' }));
const sessionStore = process.env.NODE_ENV === 'test'
    ? new session.MemoryStore()
    : new MySQLSessionStore();
app.use(session({
    name: 'pharmacare.sid',
    secret: sessionSecret || crypto.randomBytes(48).toString('hex'),
    store: sessionStore,
    resave: false,
    saveUninitialized: false,
    rolling: true,
    cookie: {
        httpOnly: true,
        sameSite: 'lax',
        secure: isProduction,
        maxAge: DEFAULT_SESSION_MAX_AGE
    }
}));

app.use((req, res, next) => {
    if (req.method !== 'POST' || req.is('multipart/form-data')) return next();
    const token = req.body?.csrf_token;
    const expected = req.session.csrfToken;
    if (typeof token !== 'string' || typeof expected !== 'string' ||
        token.length !== expected.length ||
        !crypto.timingSafeEqual(Buffer.from(token), Buffer.from(expected))) {
        return res.status(400).send('Invalid form token. Please reload the page and try again.');
    }
    next();
});

app.use('/assets', express.static(path.join(root, 'assets'), {
    fallthrough: true,
    maxAge: isProduction ? '1d' : 0
}));

app.get(/^\/assets\/uploads\/(.+)$/, async (req, res, next) => {
    const relativePath = `assets/uploads/${req.params[0]}`;
    if (relativePath.includes('..')) return res.sendStatus(404);
    try {
        const [rows] = await pool.execute(
            'SELECT content_type, image_data FROM stored_uploads WHERE path = ?',
            [relativePath]
        );
        if (!rows.length) return next();
        res.type(rows[0].content_type).set('X-Content-Type-Options', 'nosniff')
            .set('Cache-Control', 'public, max-age=3600')
            .send(rows[0].image_data);
    } catch (error) {
        next(error);
    }
});

const loginLimiter = rateLimit({
    windowMs: 15 * 60 * 1000,
    limit: 10,
    standardHeaders: 'draft-7',
    legacyHeaders: false,
    message: 'Too many sign-in attempts. Please try again later.'
});

function asyncRoute(handler) {
    return (req, res, next) => Promise.resolve(handler(req, res, next)).catch(next);
}

function csrfToken(req) {
    if (!req.session.csrfToken) req.session.csrfToken = crypto.randomBytes(32).toString('hex');
    return req.session.csrfToken;
}

function setFlash(req, type, message) {
    req.session.flash = { ...(req.session.flash || {}), [type]: message };
}

function positiveInteger(value) {
    const number = Number(value);
    return Number.isSafeInteger(number) && number > 0;
}

function finiteNumber(value) {
    if ((typeof value !== 'string' && typeof value !== 'number') ||
        (typeof value === 'string' && value.trim() === '')) return null;
    const number = Number(value);
    return Number.isFinite(number) ? number : null;
}

function optionalInteger(value) {
    if (value === '' || value === null || value === undefined) return null;
    const number = Number(value);
    return Number.isSafeInteger(number) && number > 0 ? number : false;
}

async function rows(sql, params = [], connection = pool) {
    const [result] = await connection.execute(sql, params);
    return result;
}

async function one(sql, params = [], connection = pool) {
    const result = await rows(sql, params, connection);
    return result[0] || null;
}

async function scalar(sql, params = [], connection = pool) {
    const result = await rows(sql, params, connection);
    return result[0] ? Object.values(result[0])[0] : null;
}

async function transaction(work) {
    const connection = await pool.getConnection();
    try {
        await connection.beginTransaction();
        const result = await work(connection);
        await connection.commit();
        return result;
    } catch (error) {
        await connection.rollback();
        throw error;
    } finally {
        connection.release();
    }
}

async function settings(req) {
    if (!req.settingsPromise) {
        req.settingsPromise = rows('SELECT setting_key, setting_value FROM app_settings')
            .then((result) => Object.fromEntries([
                ...Object.entries(defaults),
                ...result.map(({ setting_key, setting_value }) => [setting_key, setting_value])
            ]));
    }
    return req.settingsPromise;
}

async function setting(req, key, fallback = '') {
    return (await settings(req))[key] ?? fallback;
}

async function logActivity(req, action, entityType, entityId = null, details = null) {
    await pool.execute(
        'INSERT INTO activity_logs (user_id, action, entity_type, entity_id, details) VALUES (?, ?, ?, ?, ?)',
        [req.session.user?.id || null, action, entityType, entityId, details]
    );
}

async function notificationCount(user) {
    const [stock, sales, purchases, adjustments] = await Promise.all([
        scalar(`SELECT
            (SELECT COUNT(*) FROM medicines WHERE is_active = 1 AND quantity <= low_stock_threshold) +
            (SELECT COUNT(DISTINCT medicine_id) FROM medicine_batches
             WHERE quantity > 0 AND expiry_date < CURDATE()) +
            (SELECT COUNT(DISTINCT medicine_id) FROM medicine_batches
             WHERE quantity > 0 AND expiry_date >= CURDATE()
               AND expiry_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY))`),
        ['Admin', 'Cashier', 'Manager'].includes(user.role)
            ? scalar('SELECT COUNT(*) FROM sales WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)')
            : 0,
        user.role === 'Admin'
            ? scalar('SELECT COUNT(*) FROM purchases WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)')
            : 0,
        scalar(`SELECT COUNT(*) FROM inventory_movements
                WHERE movement_type = 'adjustment'
                  AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)`)
    ]);
    return Number(stock) + Number(sales) + Number(purchases) + Number(adjustments);
}

async function renderPage(req, res, view, data = {}) {
    const user = req.session.user || null;
    const appSettings = await settings(req);
    const flash = req.session.flash || {};
    delete req.session.flash;
    const notificationTotal = user ? await notificationCount(user) : 0;
    const templateData = {
        ...data,
        error: data.error || null,
        user,
        appSettings,
        pageTitle: data.pageTitle || appSettings.pharmacy_name,
        pageName: view === 'invoice' ? 'sales' : view,
        csrfToken: csrfToken(req),
        flash,
        notificationTotal,
        money: (amount) => money(amount, appSettings.currency)
    };
    const body = await ejs.renderFile(path.join(root, 'views', `${view}.ejs`), templateData);
    const html = await ejs.renderFile(path.join(root, 'views', 'layout.ejs'), {
        ...templateData,
        body
    });
    res.send(html);
}

const authenticated = asyncRoute(async (req, res, next) => {
    if (!req.session.user) return res.redirect('/login');
    const user = await one('SELECT id, name, email, role, is_active FROM users WHERE id = ?', [req.session.user.id]);
    if (!user || !user.is_active) {
        req.session.destroy(() => {});
        res.clearCookie('pharmacare.sid');
        return res.redirect('/login');
    }
    req.session.user = { id: user.id, name: user.name, email: user.email, role: user.role };
    next();
});

function authorize(allowedRoles = []) {
    return asyncRoute(async (req, res, next) => {
        if (!req.session.user) return res.redirect('/login');
        const user = await one(
            'SELECT id, name, email, role, is_active FROM users WHERE id = ?',
            [req.session.user.id]
        );
        if (!user || !user.is_active) {
            req.session.destroy(() => {});
            res.clearCookie('pharmacare.sid');
            return res.redirect('/login');
        }
        req.session.user = { id: user.id, name: user.name, email: user.email, role: user.role };
        if (user.role !== 'Admin' && !allowedRoles.includes(user.role)) {
            return res.status(403).send('You do not have permission to access this page.');
        }
        next();
    });
}

function dateRange(start, end) {
    return validDate(start) && validDate(end) && start <= end;
}

function parseFormError(error) {
    if (error instanceof multer.MulterError && error.code === 'LIMIT_FILE_SIZE') {
        return 'The selected image is too large.';
    }
    return error.message || 'The submitted form is invalid.';
}

async function saveImage(file, prefix, maxBytes) {
    if (!file || file.size > maxBytes) throw new Error('Choose a supported image within the size limit.');
    const contentType = imageType(file.buffer);
    const dimensions = contentType ? imageDimensions(file.buffer, contentType) : null;
    if (!dimensions || !dimensions.width || !dimensions.height ||
        dimensions.width > 5000 || dimensions.height > 5000) {
        throw new Error('Use a valid JPEG, PNG, or WebP image.');
    }
    const extension = { 'image/jpeg': '.jpg', 'image/png': '.png', 'image/webp': '.webp' }[contentType];
    const relativePath = `assets/uploads/${prefix}${crypto.randomBytes(16).toString('hex')}${extension}`;
    await pool.execute(
        'INSERT INTO stored_uploads (path, content_type, image_data) VALUES (?, ?, ?)',
        [relativePath, contentType, file.buffer]
    );
    return relativePath;
}

async function generateSku(medicineId, connection = pool) {
    const base = `MED-${String(medicineId).padStart(6, '0')}`;
    let candidate = base;
    let suffix = 1;
    while (await scalar('SELECT id FROM medicines WHERE sku = ? AND id <> ? LIMIT 1',
        [candidate, medicineId], connection)) {
        candidate = `${base}-${suffix++}`;
    }
    return candidate;
}

function flashRedirect(req, res, pathName, type, message) {
    setFlash(req, type, message);
    res.redirect(pathName);
}

app.get('/', asyncRoute(async (req, res) => {
    if (req.session.user) return res.redirect('/dashboard');
    await renderPage(req, res, 'welcome', { pageTitle: 'Welcome' });
}));

app.get('/login', asyncRoute(async (req, res) => {
    if (req.session.user) return res.redirect('/dashboard');
    await renderPage(req, res, 'login', { pageTitle: 'Sign in' });
}));

const registrationLimiter = rateLimit({
    windowMs: 60 * 60 * 1000,
    limit: 5,
    standardHeaders: 'draft-7',
    legacyHeaders: false,
    message: 'Too many registration attempts. Please try again later.'
});

app.get('/register', asyncRoute(async (req, res) => {
    if (req.session.user) return res.redirect('/dashboard');
    await renderPage(req, res, 'register', {
        pageTitle: 'Create account',
        formData: { name: '', email: '' }
    });
}));

app.post('/register', registrationLimiter, asyncRoute(async (req, res) => {
    if (req.session.user) return res.redirect('/dashboard');
    const name = String(req.body.name || '').trim();
    const email = String(req.body.email || '').trim().toLowerCase();
    const password = String(req.body.password || '');
    const passwordConfirmation = String(req.body.password_confirmation || '');
    const formData = { name, email };
    let error = '';

    if (!name || name.length > 120 || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email) || email.length > 190) {
        error = 'Enter your name and a valid email address.';
    } else if (Buffer.byteLength(password) < 8 || Buffer.byteLength(password) > 72) {
        error = 'Choose a password with at least 8 characters and no more than 72 bytes.';
    } else if (password !== passwordConfirmation) {
        error = 'The password and confirmation do not match.';
    }

    if (!error) {
        const existing = await one('SELECT id FROM users WHERE email = ?', [email]);
        if (existing) error = 'An account with this email already exists. Sign in or contact your administrator.';
    }

    if (error) {
        return renderPage(req, res, 'register', {
            pageTitle: 'Create account',
            error,
            formData
        });
    }

    try {
        const passwordHash = await bcrypt.hash(password, 12);
        const [result] = await pool.execute(
            `INSERT INTO users (name, email, password_hash, role, is_active)
             VALUES (?, ?, ?, 'Cashier', 0)`,
            [name, email, passwordHash]
        );
        await logActivity(req, 'account_registration_requested', 'user', result.insertId);
        setFlash(req, 'success', 'Your account request was submitted. An administrator must activate it before you can sign in.');
        res.redirect('/login');
    } catch (error) {
        if (error.code !== 'ER_DUP_ENTRY') throw error;
        await renderPage(req, res, 'register', {
            pageTitle: 'Create account',
            error: 'An account with this email already exists. Sign in or contact your administrator.',
            formData
        });
    }
}));

const googleOAuthLimiter = rateLimit({
    windowMs: 15 * 60 * 1000,
    limit: 20,
    standardHeaders: 'draft-7',
    legacyHeaders: false
});

function constantTimeMatch(left, right) {
    if (typeof left !== 'string' || typeof right !== 'string' || left.length !== right.length) return false;
    return crypto.timingSafeEqual(Buffer.from(left), Buffer.from(right));
}

app.get('/auth/google', googleOAuthLimiter, asyncRoute(async (req, res) => {
    if (!googleOAuthClient) {
        setFlash(req, 'error', 'Google sign-in is temporarily unavailable. Please contact your pharmacy administrator.');
        return res.redirect('/login');
    }
    if (req.session.user) return res.redirect('/dashboard');

    const state = crypto.randomBytes(32).toString('hex');
    const nonce = crypto.randomBytes(32).toString('hex');
    const { codeVerifier, codeChallenge } = await googleOAuthClient.generateCodeVerifierAsync();
    req.session.googleOAuth = {
        state,
        nonce,
        codeVerifier,
        rememberMe: req.query.remember === '1',
        expiresAt: Date.now() + 10 * 60 * 1000
    };
    await new Promise((resolve, reject) => {
        req.session.save((error) => error ? reject(error) : resolve());
    });
    const authorizationUrl = googleOAuthClient.generateAuthUrl({
        access_type: 'online',
        scope: ['openid', 'email', 'profile'],
        state,
        nonce,
        code_challenge: codeChallenge,
        code_challenge_method: 'S256'
    });
    res.redirect(authorizationUrl);
}));

app.get('/auth/google/callback', googleOAuthLimiter, asyncRoute(async (req, res) => {
    const saved = req.session.googleOAuth;
    delete req.session.googleOAuth;

    if (!saved || saved.expiresAt < Date.now() ||
        !constantTimeMatch(String(req.query.state || ''), saved.state)) {
        setFlash(req, 'error', 'Google sign-in could not be verified. Please try again.');
        return res.redirect('/login');
    }
    if (req.query.error === 'access_denied') {
        setFlash(req, 'error', 'Google sign-in was cancelled. You can try again whenever you are ready.');
        return res.redirect('/login');
    }
    if (req.query.error || typeof req.query.code !== 'string' || !googleOAuthClient) {
        setFlash(req, 'error', 'Google sign-in could not be completed. Please try again.');
        return res.redirect('/login');
    }

    let payload;
    try {
        const { tokens } = await googleOAuthClient.getToken({
            code: req.query.code,
            codeVerifier: saved.codeVerifier,
            redirect_uri: googleRedirectUri
        });
        if (!tokens.id_token) throw new Error('Google did not return an ID token.');
        const ticket = await googleOAuthClient.verifyIdToken({
            idToken: tokens.id_token,
            audience: googleClientId
        });
        payload = ticket.getPayload();
    } catch (error) {
        console.warn('Google OAuth verification failed:', error.message);
        setFlash(req, 'error', 'Google could not verify this sign-in. Please try again.');
        return res.redirect('/login');
    }

    const email = String(payload?.email || '').trim().toLowerCase();
    const googleSubject = String(payload?.sub || '');
    if (!googleSubject || !email || payload.email_verified !== true ||
        !constantTimeMatch(String(payload.nonce || ''), saved.nonce)) {
        setFlash(req, 'error', 'Google must verify your email before it can be used to sign in.');
        return res.redirect('/login');
    }

    let account;
    let wasCreated = false;
    try {
        account = await transaction(async (connection) => {
            let linked = await one(
                `SELECT user.id, user.name, user.email, user.role, user.is_active
                 FROM oauth_accounts oauth
                 JOIN users user ON user.id = oauth.user_id
                 WHERE oauth.provider = 'google' AND oauth.subject = ?`,
                [googleSubject],
                connection
            );
            if (linked) {
                if (linked.email.toLowerCase() !== email) {
                    throw new Error('This Google account email changed. Contact your administrator.');
                }
                return linked;
            }

            linked = await one(
                'SELECT id, name, email, role, is_active FROM users WHERE email = ? FOR UPDATE',
                [email],
                connection
            );
            if (!linked) {
                const temporaryPassword = crypto.randomBytes(48).toString('base64url');
                const passwordHash = await bcrypt.hash(temporaryPassword, 12);
                const displayName = String(payload.name || email.split('@')[0]).trim().slice(0, 120);
                const [insert] = await connection.execute(
                    `INSERT INTO users (name, email, password_hash, role, is_active)
                     VALUES (?, ?, ?, 'Cashier', 0)`,
                    [displayName || email.split('@')[0], email, passwordHash]
                );
                linked = {
                    id: insert.insertId,
                    name: displayName || email.split('@')[0],
                    email,
                    role: 'Cashier',
                    is_active: 0
                };
                wasCreated = true;
            }

            await connection.execute(
                `INSERT INTO oauth_accounts (provider, subject, user_id)
                 VALUES ('google', ?, ?)`,
                [googleSubject, linked.id]
            );
            return linked;
        });
    } catch (error) {
        if (error.code === 'ER_DUP_ENTRY') {
            setFlash(req, 'error', 'This Google account is already linked. Sign in with the linked account or contact your administrator.');
            return res.redirect('/login');
        }
        if (error.message.includes('Google account email changed')) {
            setFlash(req, 'error', error.message);
            return res.redirect('/login');
        }
        throw error;
    }

    if (!account.is_active) {
        if (wasCreated) await logActivity(req, 'google_registration_requested', 'user', account.id);
        setFlash(req, 'success', 'Your Google account request was submitted. An administrator must activate it before you can sign in.');
        return res.redirect('/login');
    }

    await new Promise((resolve, reject) => {
        req.session.regenerate((error) => error ? reject(error) : resolve());
    });
    req.session.user = {
        id: account.id,
        name: account.name,
        email: account.email,
        role: account.role
    };
    req.session.cookie.maxAge = getSessionMaxAge(saved.rememberMe);
    await logActivity(req, 'google_login', 'user', account.id);
    res.redirect('/dashboard');
}));

async function loginHandler(req, res) {
    const email = String(req.body.email || '').trim();
    const password = String(req.body.password || '');
    const user = await one(
        'SELECT id, name, email, password_hash, role FROM users WHERE email = ? AND is_active = 1',
        [email]
    );
    if (!user || !(await bcrypt.compare(password, user.password_hash))) {
        return renderPage(req, res, 'login', {
            pageTitle: 'Sign in',
            error: 'Email or password is incorrect.'
        });
    }
    await new Promise((resolve, reject) => {
        req.session.regenerate((error) => error ? reject(error) : resolve());
    });
    req.session.user = { id: user.id, name: user.name, email: user.email, role: user.role };
    req.session.cookie.maxAge = getSessionMaxAge(req.body.remember === '1');
    await logActivity(req, 'user_login', 'user', user.id);
    res.redirect('/dashboard');
}

app.post('/login', loginLimiter, asyncRoute(loginHandler));
app.post('/login.php', loginLimiter, asyncRoute(loginHandler));

async function logoutHandler(req, res) {
    if (req.method !== 'POST') return res.redirect('/login');
    if (req.session.user) await logActivity(req, 'user_logout', 'user', req.session.user.id);
    req.session.destroy((error) => {
        if (error) return res.status(500).send('Could not end the session.');
        res.clearCookie('pharmacare.sid');
        res.redirect('/login');
    });
}

app.post('/logout', asyncRoute(logoutHandler));
app.post('/logout.php', asyncRoute(logoutHandler));

app.get('/dashboard', authenticated, asyncRoute(async (req, res) => {
    const now = new Date();
    const monthStartDate = new Date(now.getFullYear(), now.getMonth(), 1);
    const nextMonthDate = new Date(now.getFullYear(), now.getMonth() + 1, 1);
    const chartStartDate = new Date(now.getFullYear(), now.getMonth() - 5, 1);
    const isoDate = (date) => [
        date.getFullYear(),
        String(date.getMonth() + 1).padStart(2, '0'),
        String(date.getDate()).padStart(2, '0')
    ].join('-');
    const monthStart = isoDate(monthStartDate);
    const nextMonth = isoDate(nextMonthDate);
    const chartStart = isoDate(chartStartDate);
    const [stats, todaySales, monthlyRevenue, estimatedProfit, revenueRows, profitRows,
        dailyRows, recentSales, lowStockItems, expiryItems, topMedicines] = await Promise.all([
        Promise.all([
            scalar('SELECT COUNT(*) FROM medicines WHERE is_active = 1'),
            scalar('SELECT COALESCE(SUM(quantity), 0) FROM medicines WHERE is_active = 1'),
            scalar('SELECT COUNT(*) FROM medicines WHERE is_active = 1 AND quantity <= low_stock_threshold'),
            scalar('SELECT COUNT(DISTINCT medicine_id) FROM medicine_batches WHERE quantity > 0 AND expiry_date < CURDATE()'),
            scalar(`SELECT COUNT(DISTINCT medicine_id) FROM medicine_batches
                    WHERE quantity > 0 AND expiry_date >= CURDATE()
                      AND expiry_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)`),
            scalar('SELECT COUNT(*) FROM suppliers WHERE is_active = 1'),
            scalar('SELECT COUNT(*) FROM customers')
        ]),
        scalar(`SELECT COALESCE(SUM(total - tax_amount), 0) FROM sales
                WHERE created_at >= CURDATE() AND created_at < DATE_ADD(CURDATE(), INTERVAL 1 DAY)`),
        scalar(`SELECT COALESCE(SUM(total - tax_amount), 0) FROM sales
                WHERE created_at >= ? AND created_at < ?`, [monthStart, nextMonth]),
        scalar(`SELECT COALESCE(SUM(si.line_total - si.quantity * si.unit_cost_at_sale -
                    CASE WHEN s.subtotal > 0 THEN s.discount * si.line_total / s.subtotal ELSE 0 END), 0)
                FROM sales s JOIN sale_items si ON si.sale_id = s.id
                WHERE s.created_at >= ? AND s.created_at < ? AND si.unit_cost_at_sale IS NOT NULL`,
            [monthStart, nextMonth]),
        rows(`SELECT DATE_FORMAT(created_at, '%Y-%m') AS month_key, SUM(total - tax_amount) AS revenue
              FROM sales WHERE created_at >= ? AND created_at < ?
              GROUP BY DATE_FORMAT(created_at, '%Y-%m')`, [chartStart, nextMonth]),
        rows(`SELECT DATE_FORMAT(s.created_at, '%Y-%m') AS month_key,
                     SUM(si.line_total - si.quantity * si.unit_cost_at_sale -
                         CASE WHEN s.subtotal > 0 THEN s.discount * si.line_total / s.subtotal ELSE 0 END) AS profit
              FROM sales s JOIN sale_items si ON si.sale_id = s.id
              WHERE s.created_at >= ? AND s.created_at < ? AND si.unit_cost_at_sale IS NOT NULL
              GROUP BY DATE_FORMAT(s.created_at, '%Y-%m')`, [chartStart, nextMonth]),
        rows(`SELECT DATE(created_at) AS sale_day, SUM(total - tax_amount) AS revenue FROM sales
              WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
                AND created_at < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
              GROUP BY DATE(created_at)`),
        rows(`SELECT s.id, s.customer_name, s.total, s.created_at, u.name AS cashier
              FROM sales s JOIN users u ON u.id = s.created_by ORDER BY s.id DESC LIMIT 8`),
        rows(`SELECT name, quantity, low_stock_threshold, unit FROM medicines
              WHERE is_active = 1 AND quantity <= low_stock_threshold
              ORDER BY quantity, name LIMIT 6`),
        rows(`SELECT m.name, b.batch_number, b.quantity, b.expiry_date, m.unit
              FROM medicine_batches b JOIN medicines m ON m.id = b.medicine_id
              WHERE m.is_active = 1 AND b.quantity > 0 AND b.expiry_date IS NOT NULL
                AND b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)
              ORDER BY b.expiry_date, m.name LIMIT 6`),
        rows(`SELECT m.name, m.unit, SUM(si.quantity) AS units_sold,
                     SUM(si.line_total - CASE WHEN s.subtotal > 0
                         THEN s.discount * si.line_total / s.subtotal ELSE 0 END) AS revenue
              FROM sale_items si JOIN medicines m ON m.id = si.medicine_id
              JOIN sales s ON s.id = si.sale_id
              WHERE s.created_at >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
              GROUP BY m.id, m.name, m.unit ORDER BY units_sold DESC, m.name LIMIT 5`)
    ]);
    const revenueByMonth = Object.fromEntries(revenueRows.map((row) => [row.month_key, Number(row.revenue)]));
    const profitByMonth = Object.fromEntries(profitRows.map((row) => [row.month_key, Number(row.profit)]));
    const dailyByDate = Object.fromEntries(dailyRows.map((row) => [String(row.sale_day).slice(0, 10), Number(row.revenue)]));
    const chartData = [];
    const weeklySales = [];
    let maxRevenue = 1;
    let maxProfit = 1;
    let maxDailySales = 1;
    let weeklyRevenue = 0;
    for (let offset = 5; offset >= 0; offset -= 1) {
        const date = new Date(now.getFullYear(), now.getMonth() - offset, 1);
        const key = isoDate(date).slice(0, 7);
        const revenue = revenueByMonth[key] || 0;
        const profit = profitByMonth[key] || 0;
        chartData.push({ label: date.toLocaleString('en', { month: 'short' }), revenue, profit });
        maxRevenue = Math.max(maxRevenue, revenue);
        maxProfit = Math.max(maxProfit, profit);
    }
    for (let offset = 6; offset >= 0; offset -= 1) {
        const date = new Date(now.getFullYear(), now.getMonth(), now.getDate() - offset);
        const key = isoDate(date);
        const revenue = dailyByDate[key] || 0;
        weeklySales.push({
            date: key,
            label: date.toLocaleString('en', { weekday: 'short' }),
            revenue
        });
        weeklyRevenue += revenue;
        maxDailySales = Math.max(maxDailySales, revenue);
    }
    stats.today_sales = Number(todaySales);
    stats.monthly_revenue = Number(monthlyRevenue);
    stats.estimated_profit = Number(estimatedProfit);
    await renderPage(req, res, 'dashboard', {
        pageTitle: 'Dashboard',
        stats: {
            medicines: Number(stats[0]),
            stock_units: Number(stats[1]),
            low_stock: Number(stats[2]),
            expired: Number(stats[3]),
            near_expiry: Number(stats[4]),
            suppliers: Number(stats[5]),
            customers: Number(stats[6]),
            today_sales: stats.today_sales,
            monthly_revenue: stats.monthly_revenue,
            estimated_profit: stats.estimated_profit
        },
        chartData, weeklySales, weeklyRevenue, maxRevenue, maxProfit, maxDailySales,
        recentSales, lowStockItems, expiryItems, topMedicines
    });
}));

app.get('/medicines', authorize(['Pharmacist']), asyncRoute(async (req, res) => {
    const search = String(req.query.q || '').trim();
    const categoryFilter = positiveInteger(req.query.category_id) ? Number(req.query.category_id) : 0;
    const term = `%${search}%`;
    const [medicines, categories, viewMedicine, editMedicine] = await Promise.all([
        rows(`SELECT m.*, c.name AS category FROM medicines m
              LEFT JOIN categories c ON c.id = m.category_id
              WHERE m.is_active = 1 AND (? = 0 OR m.category_id = ?)
                AND (m.name LIKE ? OR COALESCE(m.generic_name, '') LIKE ?
                     OR COALESCE(m.brand_name, '') LIKE ? OR COALESCE(c.name, '') LIKE ?
                     OR COALESCE(m.sku, '') LIKE ? OR COALESCE(m.barcode, '') LIKE ?)
              ORDER BY m.name`, [categoryFilter, categoryFilter, term, term, term, term, term, term]),
        rows('SELECT id, name FROM categories ORDER BY name'),
        positiveInteger(req.query.view)
            ? one(`SELECT m.*, c.name AS category FROM medicines m
                   LEFT JOIN categories c ON c.id = m.category_id
                   WHERE m.id = ? AND m.is_active = 1`, [Number(req.query.view)])
            : null,
        positiveInteger(req.query.edit)
            ? one('SELECT * FROM medicines WHERE id = ? AND is_active = 1', [Number(req.query.edit)])
            : null
    ]);
    if (viewMedicine) {
        viewMedicine.batches = await rows(
            `SELECT batch_number, manufacturing_date, expiry_date, quantity, unit_cost
             FROM medicine_batches WHERE medicine_id = ?
             ORDER BY (expiry_date IS NULL), expiry_date, id`,
            [viewMedicine.id]
        );
    }
    await renderPage(req, res, 'medicines', {
        pageTitle: 'Medicines', medicines, categories, viewMedicine, editMedicine, search, categoryFilter
    });
}));

app.post('/medicines', authorize(['Pharmacist']), asyncRoute(async (req, res, next) => {
    upload.single('image')(req, res, async (uploadError) => {
        if (uploadError) return flashRedirect(req, res, '/medicines', 'error', parseFormError(uploadError));
        if (!req.body.csrf_token || req.body.csrf_token !== req.session.csrfToken) {
            return res.status(400).send('Invalid form token. Please reload the page and try again.');
        }
        try {
            const action = String(req.body.action || '');
            const id = Number(req.body.id || 0);
            if (action === 'deactivate' && positiveInteger(id)) {
                await pool.execute('UPDATE medicines SET is_active = 0 WHERE id = ?', [id]);
                await logActivity(req, 'medicine_deactivated', 'medicine', id);
                return flashRedirect(req, res, '/medicines', 'success', 'Medicine deactivated.');
            }
            if (!['create', 'update'].includes(action) || (action === 'update' && !positiveInteger(id))) {
                return flashRedirect(req, res, '/medicines', 'error', 'Invalid medicine action.');
            }

            const name = String(req.body.name || '').trim();
            const genericName = String(req.body.generic_name || '').trim();
            const brandName = String(req.body.brand_name || '').trim();
            const description = String(req.body.description || '').trim();
            const categoryId = optionalInteger(req.body.category_id);
            const sku = String(req.body.sku || '').trim();
            const barcode = String(req.body.barcode || '').trim();
            const unit = String(req.body.unit || 'unit').trim();
            const purchasePrice = finiteNumber(req.body.purchase_price);
            const unitPrice = finiteNumber(req.body.unit_price);
            const threshold = finiteNumber(req.body.low_stock_threshold);
            const quantity = action === 'create' ? finiteNumber(req.body.quantity) : 0;
            const batchNumber = String(req.body.batch_number || '').trim();
            const manufacturingDate = String(req.body.manufacturing_date || '');
            const expiryDate = String(req.body.expiry_date || '');
            if (!name || !unit || name.length > 150 || genericName.length > 150 || brandName.length > 150 ||
                description.length > 5000 || sku.length > 80 || barcode.length > 100 ||
                categoryId === false || !Number.isFinite(purchasePrice) || purchasePrice < 0 ||
                !Number.isFinite(unitPrice) || unitPrice < 0 ||
                !Number.isSafeInteger(threshold) || threshold < 0 ||
                (action === 'create' && (!Number.isSafeInteger(quantity) || quantity < 0)) ||
                (manufacturingDate && !validDate(manufacturingDate)) ||
                (expiryDate && !validDate(expiryDate)) ||
                (manufacturingDate && expiryDate && manufacturingDate > expiryDate) ||
                (action === 'create' && quantity > 0 && (!batchNumber || batchNumber.length > 100))) {
                return flashRedirect(req, res, '/medicines', 'error',
                    'Enter valid medicine details, prices, stock threshold, and batch dates.');
            }
            const imagePath = req.file ? await saveImage(req.file, 'medicines/medicine-', 3 * 1024 * 1024) : null;

            if (action === 'update') {
                const generatedSku = sku || await generateSku(id);
                const updateSql = `UPDATE medicines SET name = ?, generic_name = ?, brand_name = ?,
                    description = ?, category_id = ?, sku = ?, barcode = ?, unit = ?,
                    purchase_price = ?, unit_price = ?, low_stock_threshold = ?${imagePath ? ', image_path = ?' : ''}
                    WHERE id = ? AND is_active = 1`;
                const values = [
                    name, genericName || null, brandName || null, description || null, categoryId,
                    generatedSku, barcode || null, unit, purchasePrice, unitPrice, threshold
                ];
                if (imagePath) values.push(imagePath);
                values.push(id);
                await pool.execute(updateSql, values);
                await logActivity(req, 'medicine_updated', 'medicine', id);
                return flashRedirect(req, res, '/medicines', 'success', 'Medicine updated.');
            }

            await transaction(async (connection) => {
                const [insert] = await connection.execute(
                    `INSERT INTO medicines
                     (name, generic_name, brand_name, description, image_path, category_id, sku,
                      barcode, unit, purchase_price, unit_price, quantity, low_stock_threshold,
                      manufacturing_date, expiry_date)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
                    [name, genericName || null, brandName || null, description || null, imagePath,
                        categoryId, sku || null, barcode || null, unit, purchasePrice, unitPrice,
                        quantity, threshold, manufacturingDate || null, expiryDate || null]
                );
                const medicineId = insert.insertId;
                if (!sku) {
                    await connection.execute('UPDATE medicines SET sku = ? WHERE id = ?',
                        [await generateSku(medicineId, connection), medicineId]);
                }
                if (quantity > 0) {
                    const [batch] = await connection.execute(
                        `INSERT INTO medicine_batches
                         (medicine_id, batch_number, manufacturing_date, expiry_date, unit_cost, quantity)
                         VALUES (?, ?, ?, ?, ?, ?)`,
                        [medicineId, batchNumber, manufacturingDate || null, expiryDate || null, purchasePrice, quantity]
                    );
                    await connection.execute(
                        `INSERT INTO inventory_movements
                         (medicine_id, batch_id, movement_type, quantity_delta, reference_type,
                          reference_id, reason, created_by)
                         VALUES (?, ?, 'opening', ?, 'medicine', ?, ?, ?)`,
                        [medicineId, batch.insertId, quantity, medicineId,
                            'Initial stock entered with medicine setup.', req.session.user.id]
                    );
                }
                await logActivity(req, 'medicine_created', 'medicine', medicineId);
            });
            flashRedirect(req, res, '/medicines', 'success', 'Medicine added.');
        } catch (error) {
            next(error);
        }
    });
}));

app.get('/inventory', authenticated, asyncRoute(async (req, res) => {
    const search = String(req.query.q || '').trim();
    const term = `%${search}%`;
    const [medicines, batches, movements] = await Promise.all([
        rows('SELECT id, name, unit, quantity FROM medicines WHERE is_active = 1 ORDER BY name'),
        rows(`SELECT b.id, b.medicine_id, b.batch_number, b.manufacturing_date, b.expiry_date,
                     b.quantity, b.unit_cost, m.name, m.sku, m.barcode, m.unit,
                     m.low_stock_threshold, m.quantity AS total_quantity
              FROM medicine_batches b JOIN medicines m ON m.id = b.medicine_id
              WHERE m.is_active = 1 AND (m.name LIKE ? OR COALESCE(m.sku, '') LIKE ?
                  OR COALESCE(m.barcode, '') LIKE ? OR b.batch_number LIKE ?)
              ORDER BY (b.expiry_date IS NULL), b.expiry_date, m.name, b.id`,
            [term, term, term, term]),
        rows(`SELECT movement.movement_type, movement.quantity_delta, movement.reason,
                     movement.reference_type, movement.reference_id, movement.created_at,
                     medicine.name AS medicine_name, batch.batch_number, user.name AS staff_name
              FROM inventory_movements movement
              JOIN medicines medicine ON medicine.id = movement.medicine_id
              LEFT JOIN medicine_batches batch ON batch.id = movement.batch_id
              LEFT JOIN users user ON user.id = movement.created_by
              WHERE medicine.name LIKE ? OR COALESCE(medicine.sku, '') LIKE ?
                 OR COALESCE(medicine.barcode, '') LIKE ? OR COALESCE(batch.batch_number, '') LIKE ?
              ORDER BY movement.id DESC LIMIT 50`, [term, term, term, term])
    ]);
    await renderPage(req, res, 'inventory', {
        pageTitle: 'Inventory', medicines, batches, movements, search
    });
}));

app.post('/inventory', authorize(['Pharmacist']), asyncRoute(async (req, res) => {
    const medicineId = Number(req.body.medicine_id);
    const batchId = optionalInteger(req.body.batch_id);
    const change = Number(req.body.quantity_change);
    const batchNumber = String(req.body.batch_number || '').trim();
    const manufacturingDate = String(req.body.manufacturing_date || '');
    const expiryDate = String(req.body.expiry_date || '');
    const reason = String(req.body.reason || '').trim();
    if (!positiveInteger(medicineId) || !Number.isSafeInteger(change) || change === 0 ||
        (req.body.batch_id && (!batchId || batchId === false)) || reason.length < 3 || reason.length > 255 ||
        (manufacturingDate && !validDate(manufacturingDate)) || (expiryDate && !validDate(expiryDate)) ||
        (manufacturingDate && expiryDate && manufacturingDate > expiryDate) ||
        (change > 0 && (!batchNumber || batchNumber.length > 100 || batchId)) ||
        (change < 0 && !batchId)) {
        return flashRedirect(req, res, '/inventory', 'error',
            'Enter a medicine, non-zero quantity change, reason, and valid batch details.');
    }
    try {
        await transaction(async (connection) => {
            const medicine = await one(
                'SELECT id, purchase_price FROM medicines WHERE id = ? AND is_active = 1 FOR UPDATE',
                [medicineId], connection
            );
            if (!medicine) throw new Error('Select an active medicine.');
            let actualBatchId = batchId;
            if (change > 0) {
                if (expiryDate && expiryDate < new Date().toISOString().slice(0, 10)) {
                    throw new Error('New stock cannot be added with an expiry date in the past.');
                }
                const [batch] = await connection.execute(
                    `INSERT INTO medicine_batches
                     (medicine_id, batch_number, manufacturing_date, expiry_date, unit_cost, quantity)
                     VALUES (?, ?, ?, ?, ?, ?)`,
                    [medicineId, batchNumber, manufacturingDate || null, expiryDate || null,
                        medicine.purchase_price, change]
                );
                actualBatchId = batch.insertId;
            } else {
                const batch = await one(
                    'SELECT id, quantity FROM medicine_batches WHERE id = ? AND medicine_id = ? FOR UPDATE',
                    [batchId, medicineId], connection
                );
                if (!batch || Number(batch.quantity) < Math.abs(change)) {
                    throw new Error('The selected batch does not have enough stock for this reduction.');
                }
                const [updated] = await connection.execute(
                    'UPDATE medicine_batches SET quantity = quantity - ? WHERE id = ? AND quantity >= ?',
                    [Math.abs(change), batchId, Math.abs(change)]
                );
                if (updated.affectedRows !== 1) throw new Error('Stock changed during the adjustment. Please try again.');
            }
            await connection.execute(
                `INSERT INTO inventory_movements
                 (medicine_id, batch_id, movement_type, quantity_delta, reference_type, reason, created_by)
                 VALUES (?, ?, 'adjustment', ?, 'manual_adjustment', ?, ?)`,
                [medicineId, actualBatchId, change, reason, req.session.user.id]
            );
            await connection.execute(
                `UPDATE medicines SET
                    quantity = (SELECT COALESCE(SUM(quantity), 0) FROM medicine_batches WHERE medicine_id = ?),
                    expiry_date = (SELECT MIN(expiry_date) FROM medicine_batches
                                   WHERE medicine_id = ? AND quantity > 0 AND expiry_date IS NOT NULL)
                 WHERE id = ?`,
                [medicineId, medicineId, medicineId]
            );
            await logActivity(req, 'inventory_adjusted', 'medicine', medicineId, reason);
        });
        flashRedirect(req, res, '/inventory', 'success', 'Inventory adjustment recorded.');
    } catch (error) {
        if (error.code) throw error;
        flashRedirect(req, res, '/inventory', 'error', error.message);
    }
}));

app.get('/sales', authorize(['Cashier']), asyncRoute(async (req, res) => {
    const invoiceId = Number(req.query.invoice || 0);
    if (positiveInteger(invoiceId)) {
        const invoice = await one(
            `SELECT s.*, u.name AS cashier, p.method AS payment_method
             FROM sales s JOIN users u ON u.id = s.created_by
             LEFT JOIN payments p ON p.sale_id = s.id WHERE s.id = ?`,
            [invoiceId]
        );
        if (!invoice) return res.status(404).send('Invoice not found.');
        const items = await rows(
            `SELECT si.quantity, si.unit_price, si.line_total, m.name, m.unit
             FROM sale_items si JOIN medicines m ON m.id = si.medicine_id
             WHERE si.sale_id = ? ORDER BY si.id`, [invoiceId]
        );
        return renderPage(req, res, 'invoice', {
            pageTitle: `Invoice #${invoiceId}`, invoice, items, invoiceId
        });
    }
    const [sales, medicines, customers, appSettings] = await Promise.all([
        rows(`SELECT s.id, s.customer_name, s.total, s.created_at, u.name AS cashier
              FROM sales s JOIN users u ON u.id = s.created_by ORDER BY s.id DESC LIMIT 100`),
        rows(`SELECT m.id, m.name, m.barcode, m.unit, m.unit_price,
                     (SELECT COALESCE(SUM(b.quantity), 0) FROM medicine_batches b
                      WHERE b.medicine_id = m.id AND b.quantity > 0
                        AND (b.expiry_date IS NULL OR b.expiry_date >= CURDATE())) AS quantity
              FROM medicines m WHERE m.is_active = 1 AND EXISTS (
                  SELECT 1 FROM medicine_batches b WHERE b.medicine_id = m.id AND b.quantity > 0
                    AND (b.expiry_date IS NULL OR b.expiry_date >= CURDATE())
              ) ORDER BY m.name`),
        rows('SELECT id, name, phone FROM customers ORDER BY name LIMIT 500'),
        settings(req)
    ]);
    await renderPage(req, res, 'sales', {
        pageTitle: 'Sales and billing', sales, medicines, customers,
        taxRate: Number(appSettings.tax_rate || 0)
    });
}));

async function createSale(req, res) {
    const medicineIds = req.body.medicine_id;
    const quantities = req.body.quantity;
    const customerName = String(req.body.customer_name || '').trim();
    const customerId = optionalInteger(req.body.customer_id);
    const discountInput = finiteNumber(req.body.discount === undefined ? '0' : req.body.discount);
    const method = String(req.body.payment_method || '');
    if (!Array.isArray(medicineIds) || !Array.isArray(quantities) ||
        medicineIds.length < 1 || medicineIds.length > 100 ||
        medicineIds.length !== quantities.length ||
        (req.body.customer_id && (!customerId || customerId === false)) ||
        !Number.isFinite(discountInput) || discountInput < 0 || customerName.length > 150 ||
        !['Cash', 'Card', 'Mobile'].includes(method)) {
        return flashRedirect(req, res, '/sales', 'error', 'Check the sale details and try again.');
    }
    let resolvedCustomerName = customerName;
    if (customerId) {
        const customer = await one('SELECT name FROM customers WHERE id = ?', [customerId]);
        if (!customer) return flashRedirect(req, res, '/sales', 'error', 'Select a valid customer record.');
        resolvedCustomerName = customer.name;
    }
    const lines = medicineIds.map((id, index) => ({
        medicine_id: Number(id),
        quantity: Number(quantities[index])
    }));
    if (lines.some((line) => !positiveInteger(line.medicine_id) || !positiveInteger(line.quantity))) {
        return flashRedirect(req, res, '/sales', 'error',
            'Each sale line must have a valid medicine and positive quantity.');
    }
    try {
        const saleId = await transaction(async (connection) => {
            const saleLines = [];
            const affectedMedicines = new Set();
            let subtotal = 0;
            for (const line of lines) {
                const medicine = await one(
                    'SELECT id, name, unit_price FROM medicines WHERE id = ? AND is_active = 1 FOR UPDATE',
                    [line.medicine_id], connection
                );
                if (!medicine) throw new Error('A selected medicine is unavailable, expired, or has insufficient stock.');
                const batches = await rows(
                    `SELECT id, unit_cost, quantity FROM medicine_batches
                     WHERE medicine_id = ? AND quantity > 0
                       AND (expiry_date IS NULL OR expiry_date >= CURDATE())
                     ORDER BY (expiry_date IS NULL), expiry_date, id FOR UPDATE`,
                    [medicine.id], connection
                );
                let remaining = line.quantity;
                for (const batch of batches) {
                    if (!remaining) break;
                    const allocated = Math.min(remaining, Number(batch.quantity));
                    const [updated] = await connection.execute(
                        'UPDATE medicine_batches SET quantity = quantity - ? WHERE id = ? AND quantity >= ?',
                        [allocated, batch.id, allocated]
                    );
                    if (updated.affectedRows !== 1) {
                        throw new Error('Stock changed while the sale was being prepared. Please try again.');
                    }
                    const lineTotal = Math.round(Number(medicine.unit_price) * allocated * 100) / 100;
                    subtotal += lineTotal;
                    saleLines.push({
                        medicine_id: medicine.id,
                        batch_id: batch.id,
                        quantity: allocated,
                        unit_price: Number(medicine.unit_price),
                        unit_cost: Number(batch.unit_cost),
                        line_total: lineTotal
                    });
                    remaining -= allocated;
                }
                if (remaining > 0) {
                    throw new Error('A selected medicine is expired or has insufficient unexpired stock.');
                }
                affectedMedicines.add(medicine.id);
            }
            subtotal = Math.round(subtotal * 100) / 100;
            const discount = Math.round(discountInput * 100) / 100;
            if (discount > subtotal) throw new Error('Discount cannot exceed the sale subtotal.');
            const net = Math.round((subtotal - discount) * 100) / 100;
            const taxRate = Number(await setting(req, 'tax_rate', '0'));
            const tax = taxAmount(net, taxRate);
            const total = Math.round((net + tax) * 100) / 100;
            const [sale] = await connection.execute(
                `INSERT INTO sales
                 (customer_id, customer_name, created_by, subtotal, discount, tax_rate, tax_amount, total)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)`,
                [customerId, resolvedCustomerName || null, req.session.user.id,
                    subtotal, discount, taxRate, tax, total]
            );
            for (const line of saleLines) {
                await connection.execute(
                    `INSERT INTO sale_items
                     (sale_id, medicine_id, quantity, unit_price, line_total, batch_id, unit_cost_at_sale)
                     VALUES (?, ?, ?, ?, ?, ?, ?)`,
                    [sale.insertId, line.medicine_id, line.quantity, line.unit_price,
                        line.line_total, line.batch_id, line.unit_cost]
                );
                await connection.execute(
                    `INSERT INTO inventory_movements
                     (medicine_id, batch_id, movement_type, quantity_delta, reference_type,
                      reference_id, reason, created_by)
                     VALUES (?, ?, 'sale', ?, 'sale', ?, ?, ?)`,
                    [line.medicine_id, line.batch_id, -line.quantity, sale.insertId,
                        `Stock sold on invoice #${sale.insertId}.`, req.session.user.id]
                );
            }
            await connection.execute(
                'INSERT INTO payments (sale_id, amount, method) VALUES (?, ?, ?)',
                [sale.insertId, total, method]
            );
            for (const medicineId of affectedMedicines) {
                await connection.execute(
                    `UPDATE medicines SET
                        quantity = (SELECT COALESCE(SUM(quantity), 0) FROM medicine_batches WHERE medicine_id = ?),
                        expiry_date = (SELECT MIN(expiry_date) FROM medicine_batches
                                       WHERE medicine_id = ? AND quantity > 0 AND expiry_date IS NOT NULL)
                     WHERE id = ?`,
                    [medicineId, medicineId, medicineId]
                );
            }
            await logActivity(req, 'sale_created', 'sale', sale.insertId,
                'Sale completed with FEFO batch allocation.');
            return sale.insertId;
        });
        return res.redirect(`/sales?invoice=${saleId}`);
    } catch (error) {
        if (error.code) throw error;
        flashRedirect(req, res, '/sales', 'error', error.message);
    }
}

app.post('/sales', authorize(['Cashier']), asyncRoute(createSale));
app.post('/sale_store.php', authorize(['Cashier']), asyncRoute(createSale));

app.get('/purchases', authorize([]), asyncRoute(async (req, res) => {
    const [suppliers, medicines, purchases] = await Promise.all([
        rows('SELECT id, name FROM suppliers WHERE is_active = 1 ORDER BY name'),
        rows('SELECT id, name FROM medicines WHERE is_active = 1 ORDER BY name'),
        rows(`SELECT p.id, p.total, p.created_at, s.name AS supplier, u.name AS created_by,
                     COUNT(pi.id) AS line_count
              FROM purchases p JOIN suppliers s ON s.id = p.supplier_id
              JOIN users u ON u.id = p.created_by
              LEFT JOIN purchase_items pi ON pi.purchase_id = p.id
              GROUP BY p.id, p.total, p.created_at, s.name, u.name
              ORDER BY p.id DESC LIMIT 100`)
    ]);
    await renderPage(req, res, 'purchases', { pageTitle: 'Purchases', suppliers, medicines, purchases });
}));

app.post('/purchases', authorize([]), asyncRoute(async (req, res) => {
    const supplierId = Number(req.body.supplier_id);
    const names = ['medicine_id', 'quantity', 'unit_cost', 'batch_number', 'manufacturing_date', 'expiry_date'];
    const arrays = names.map((name) => req.body[name]);
    if (!positiveInteger(supplierId) || arrays.some((list) => !Array.isArray(list)) ||
        arrays[0].length < 1 || arrays[0].length > 100 ||
        arrays.some((list) => list.length !== arrays[0].length)) {
        return flashRedirect(req, res, '/purchases', 'error', 'Enter a supplier and at least one valid purchase line.');
    }
    const supplier = await one('SELECT id FROM suppliers WHERE id = ? AND is_active = 1', [supplierId]);
    if (!supplier) return flashRedirect(req, res, '/purchases', 'error', 'Select an active supplier.');
    const lines = arrays[0].map((medicineId, index) => ({
        medicine_id: Number(medicineId),
        quantity: Number(arrays[1][index]),
        cost: finiteNumber(arrays[2][index]),
        batch_number: String(arrays[3][index] || '').trim(),
        manufacturing_date: String(arrays[4][index] || ''),
        expiry_date: String(arrays[5][index] || '')
    }));
    if (lines.some((line) => !positiveInteger(line.medicine_id) || !positiveInteger(line.quantity) ||
        !Number.isFinite(line.cost) || line.cost < 0 || !line.batch_number || line.batch_number.length > 100 ||
        (line.manufacturing_date && !validDate(line.manufacturing_date)) ||
        (line.expiry_date && !validDate(line.expiry_date)) ||
        (line.manufacturing_date && line.expiry_date && line.manufacturing_date > line.expiry_date))) {
        return flashRedirect(req, res, '/purchases', 'error',
            'Each purchase line needs a medicine, positive quantity, valid cost, batch number, and valid dates.');
    }
    try {
        const purchaseId = await transaction(async (connection) => {
            let total = 0;
            for (const line of lines) {
                const medicine = await one(
                    'SELECT id FROM medicines WHERE id = ? AND is_active = 1 FOR UPDATE',
                    [line.medicine_id], connection
                );
                if (!medicine) throw new Error('A selected medicine is no longer active.');
                line.line_total = Math.round(line.quantity * line.cost * 100) / 100;
                total += line.line_total;
            }
            total = Math.round(total * 100) / 100;
            const [purchase] = await connection.execute(
                'INSERT INTO purchases (supplier_id, created_by, total) VALUES (?, ?, ?)',
                [supplierId, req.session.user.id, total]
            );
            for (const line of lines) {
                const [batch] = await connection.execute(
                    `INSERT INTO medicine_batches
                     (medicine_id, batch_number, manufacturing_date, expiry_date, unit_cost, quantity)
                     VALUES (?, ?, ?, ?, ?, ?)`,
                    [line.medicine_id, line.batch_number, line.manufacturing_date || null,
                        line.expiry_date || null, line.cost, line.quantity]
                );
                await connection.execute(
                    `INSERT INTO purchase_items
                     (purchase_id, medicine_id, quantity, unit_cost, line_total, expiry_date, batch_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?)`,
                    [purchase.insertId, line.medicine_id, line.quantity, line.cost,
                        line.line_total, line.expiry_date || null, batch.insertId]
                );
                await connection.execute(
                    `INSERT INTO inventory_movements
                     (medicine_id, batch_id, movement_type, quantity_delta, reference_type,
                      reference_id, reason, created_by)
                     VALUES (?, ?, 'purchase', ?, 'purchase', ?, ?, ?)`,
                    [line.medicine_id, batch.insertId, line.quantity, purchase.insertId,
                        `Stock received against purchase #${purchase.insertId}.`, req.session.user.id]
                );
                await connection.execute(
                    `UPDATE medicines SET
                        quantity = (SELECT COALESCE(SUM(quantity), 0) FROM medicine_batches WHERE medicine_id = ?),
                        expiry_date = (SELECT MIN(expiry_date) FROM medicine_batches
                                       WHERE medicine_id = ? AND quantity > 0 AND expiry_date IS NOT NULL),
                        purchase_price = ?
                     WHERE id = ?`,
                    [line.medicine_id, line.medicine_id, line.cost, line.medicine_id]
                );
            }
            await logActivity(req, 'purchase_created', 'purchase', purchase.insertId,
                'Purchase recorded with batch-level stock.');
            return purchase.insertId;
        });
        flashRedirect(req, res, '/purchases', 'success', `Purchase #${purchaseId} recorded and stock updated.`);
    } catch (error) {
        if (error.code) throw error;
        flashRedirect(req, res, '/purchases', 'error', error.message);
    }
}));

app.get('/suppliers', authorize([]), asyncRoute(async (req, res) => {
    const [suppliers, editSupplier] = await Promise.all([
        rows('SELECT * FROM suppliers ORDER BY is_active DESC, name'),
        positiveInteger(req.query.edit)
            ? one('SELECT * FROM suppliers WHERE id = ? AND is_active = 1', [Number(req.query.edit)])
            : null
    ]);
    await renderPage(req, res, 'suppliers', { pageTitle: 'Suppliers', suppliers, editSupplier });
}));

app.post('/suppliers', authorize([]), asyncRoute(async (req, res) => {
    const action = String(req.body.action || '');
    const id = Number(req.body.id || 0);
    if (action === 'deactivate' && positiveInteger(id)) {
        await pool.execute('UPDATE suppliers SET is_active = 0 WHERE id = ?', [id]);
        await logActivity(req, 'supplier_deactivated', 'supplier', id);
        return flashRedirect(req, res, '/suppliers', 'success', 'Supplier deactivated.');
    }
    const name = String(req.body.name || '').trim();
    const contact = String(req.body.contact_person || '').trim();
    const phone = String(req.body.phone || '').trim();
    const email = String(req.body.email || '').trim();
    const address = String(req.body.address || '').trim();
    if (!name || name.length > 150 || contact.length > 120 || phone.length > 40 ||
        email.length > 190 || address.length > 255 ||
        (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email))) {
        return flashRedirect(req, res, '/suppliers', 'error',
            'Enter a supplier name and a valid email address if provided.');
    }
    if (action === 'update' && positiveInteger(id)) {
        await pool.execute(
            'UPDATE suppliers SET name = ?, contact_person = ?, phone = ?, email = ?, address = ? WHERE id = ?',
            [name, contact || null, phone || null, email || null, address || null, id]
        );
        await logActivity(req, 'supplier_updated', 'supplier', id);
        return flashRedirect(req, res, '/suppliers', 'success', 'Supplier updated.');
    }
    if (action === 'create') {
        const [result] = await pool.execute(
            'INSERT INTO suppliers (name, contact_person, phone, email, address) VALUES (?, ?, ?, ?, ?)',
            [name, contact || null, phone || null, email || null, address || null]
        );
        await logActivity(req, 'supplier_created', 'supplier', result.insertId);
        return flashRedirect(req, res, '/suppliers', 'success', 'Supplier added.');
    }
    flashRedirect(req, res, '/suppliers', 'error', 'Invalid supplier action.');
}));

app.get('/customers', authorize(['Cashier', 'Manager']), asyncRoute(async (req, res) => {
    const search = String(req.query.q || '').trim();
    const term = `%${search}%`;
    const [customers, editCustomer] = await Promise.all([
        rows(`SELECT customer.id, customer.name, customer.phone, customer.email, customer.address,
                     customer.created_at, COUNT(sale.id) AS sale_count,
                     COALESCE(SUM(sale.total), 0) AS total_spent
              FROM customers customer LEFT JOIN sales sale ON sale.customer_id = customer.id
              WHERE customer.name LIKE ? OR COALESCE(customer.phone, '') LIKE ?
                 OR COALESCE(customer.email, '') LIKE ?
              GROUP BY customer.id, customer.name, customer.phone, customer.email,
                       customer.address, customer.created_at ORDER BY customer.name LIMIT 250`,
            [term, term, term]),
        positiveInteger(req.query.edit)
            ? one('SELECT * FROM customers WHERE id = ?', [Number(req.query.edit)])
            : null
    ]);
    let historyCustomer = null;
    let history = [];
    if (positiveInteger(req.query.history)) {
        historyCustomer = await one('SELECT id, name FROM customers WHERE id = ?', [Number(req.query.history)]);
        if (historyCustomer) {
            history = await rows(
                'SELECT id, customer_name, total, created_at FROM sales WHERE customer_id = ? ORDER BY id DESC LIMIT 100',
                [historyCustomer.id]
            );
        }
    }
    await renderPage(req, res, 'customers', {
        pageTitle: 'Customers', customers, editCustomer, search, historyCustomer, history,
        showHistory: req.query.history !== undefined
    });
}));

app.post('/customers', authorize(['Cashier', 'Manager']), asyncRoute(async (req, res) => {
    const action = String(req.body.action || '');
    const id = optionalInteger(req.body.id);
    const name = String(req.body.name || '').trim();
    const phone = String(req.body.phone || '').trim();
    const email = String(req.body.email || '').trim();
    const address = String(req.body.address || '').trim();
    if (!name || name.length > 150 || phone.length > 40 || email.length > 190 ||
        address.length > 255 || (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) ||
        (action === 'update' && (!id || id === false))) {
        return flashRedirect(req, res, '/customers', 'error', 'Enter a customer name and valid contact details.');
    }
    if (action === 'update') {
        const [result] = await pool.execute(
            'UPDATE customers SET name = ?, phone = ?, email = ?, address = ? WHERE id = ?',
            [name, phone || null, email || null, address || null, id]
        );
        if (!result.affectedRows && !(await one('SELECT id FROM customers WHERE id = ?', [id]))) {
            return flashRedirect(req, res, '/customers', 'error', 'Customer record not found.');
        }
        await logActivity(req, 'customer_updated', 'customer', id);
        return flashRedirect(req, res, '/customers', 'success', 'Customer details updated.');
    }
    if (action === 'create') {
        const [result] = await pool.execute(
            'INSERT INTO customers (name, phone, email, address) VALUES (?, ?, ?, ?)',
            [name, phone || null, email || null, address || null]
        );
        await logActivity(req, 'customer_created', 'customer', result.insertId);
        return flashRedirect(req, res, '/customers', 'success', 'Customer added.');
    }
    flashRedirect(req, res, '/customers', 'error', 'Invalid customer action.');
}));

app.get('/users', authorize([]), asyncRoute(async (req, res) => {
    const [users, editUser] = await Promise.all([
        rows('SELECT id, name, email, role, is_active, created_at FROM users ORDER BY name'),
        positiveInteger(req.query.edit)
            ? one('SELECT id, name, email, role FROM users WHERE id = ?', [Number(req.query.edit)])
            : null
    ]);
    await renderPage(req, res, 'users', {
        pageTitle: 'User management', users, editUser, roles
    });
}));

app.post('/users', authorize([]), asyncRoute(async (req, res) => {
    const action = String(req.body.action || '');
    const id = Number(req.body.id || 0);
    if (action === 'toggle' && positiveInteger(id)) {
        if (id === Number(req.session.user.id)) {
            return flashRedirect(req, res, '/users', 'error', 'You cannot deactivate your own account.');
        }
        const target = await one('SELECT role, is_active FROM users WHERE id = ?', [id]);
        if (!target) return flashRedirect(req, res, '/users', 'error', 'User not found.');
        const deactivate = Boolean(target.is_active);
        if (deactivate && target.role === 'Admin' &&
            Number(await scalar("SELECT COUNT(*) FROM users WHERE role = 'Admin' AND is_active = 1")) <= 1) {
            return flashRedirect(req, res, '/users', 'error',
                'At least one active administrator must remain.');
        }
        await pool.execute('UPDATE users SET is_active = ? WHERE id = ?', [deactivate ? 0 : 1, id]);
        await logActivity(req, deactivate ? 'user_deactivated' : 'user_activated', 'user', id);
        return flashRedirect(req, res, '/users', 'success',
            deactivate ? 'User deactivated.' : 'User activated.');
    }
    const name = String(req.body.name || '').trim();
    const email = String(req.body.email || '').trim();
    const role = String(req.body.role || '');
    const password = String(req.body.password || '');
    if (!name || name.length > 120 || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email) ||
        !roles.includes(role) ||
        ((action === 'create' || password) &&
            (Buffer.byteLength(password) < 8 || Buffer.byteLength(password) > 72))) {
        return flashRedirect(req, res, '/users', 'error',
            'Enter a name, valid email, allowed role, and a password of at least 8 characters.');
    }
    if (action === 'update' && positiveInteger(id)) {
        if (id === Number(req.session.user.id) && role !== 'Admin') {
            return flashRedirect(req, res, '/users', 'error', 'You cannot remove your own administrator role.');
        }
        const oldRole = await scalar('SELECT role FROM users WHERE id = ?', [id]);
        if (oldRole === 'Admin' && role !== 'Admin' &&
            Number(await scalar("SELECT COUNT(*) FROM users WHERE role = 'Admin' AND is_active = 1")) <= 1) {
            return flashRedirect(req, res, '/users', 'error',
                'At least one active administrator must remain.');
        }
        if (password) {
            await pool.execute(
                'UPDATE users SET name = ?, email = ?, role = ?, password_hash = ? WHERE id = ?',
                [name, email, role, await bcrypt.hash(password, 12), id]
            );
        } else {
            await pool.execute('UPDATE users SET name = ?, email = ?, role = ? WHERE id = ?',
                [name, email, role, id]);
        }
        if (id === Number(req.session.user.id)) {
            req.session.user.name = name;
            req.session.user.email = email;
        }
        await logActivity(req, 'user_updated', 'user', id);
        return flashRedirect(req, res, '/users', 'success', 'User updated.');
    }
    if (action === 'create') {
        const [result] = await pool.execute(
            'INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, ?)',
            [name, email, await bcrypt.hash(password, 12), role]
        );
        await logActivity(req, 'user_created', 'user', result.insertId);
        return flashRedirect(req, res, '/users', 'success', 'User account created.');
    }
    flashRedirect(req, res, '/users', 'error', 'Invalid user action.');
}));

app.get('/settings', authorize([]), asyncRoute(async (req, res) => {
    await renderPage(req, res, 'settings', { pageTitle: 'Settings' });
}));

app.post('/settings', authorize([]), asyncRoute(async (req, res, next) => {
    upload.single('pharmacy_logo')(req, res, async (uploadError) => {
        if (uploadError) return flashRedirect(req, res, '/settings', 'error', parseFormError(uploadError));
        if (!req.body.csrf_token || req.body.csrf_token !== req.session.csrfToken) {
            return res.status(400).send('Invalid form token. Please reload the page and try again.');
        }
        try {
            const values = {
                pharmacy_name: String(req.body.pharmacy_name || '').trim(),
                pharmacy_address: String(req.body.pharmacy_address || '').trim(),
                pharmacy_phone: String(req.body.pharmacy_phone || '').trim(),
                currency: String(req.body.currency || 'PKR').trim().toUpperCase(),
                tax_rate: finiteNumber(req.body.tax_rate),
                invoice_footer: String(req.body.invoice_footer || '').trim(),
                receipt_format: String(req.body.receipt_format || 'standard')
            };
            if (!values.pharmacy_name || values.pharmacy_name.length > 150 ||
                values.pharmacy_address.length > 255 || values.pharmacy_phone.length > 40 ||
                values.invoice_footer.length > 255 || !/^[A-Z]{3}$/.test(values.currency) ||
                !Number.isFinite(values.tax_rate) || values.tax_rate < 0 || values.tax_rate > 100 ||
                !['standard', 'compact'].includes(values.receipt_format)) {
                return flashRedirect(req, res, '/settings', 'error',
                    'Check the pharmacy details, tax rate (0–100%), three-letter currency code, and receipt format.');
            }
            values.tax_rate = values.tax_rate.toFixed(2);
            values.pharmacy_logo_path = req.file
                ? await saveImage(req.file, 'pharmacy-', 2 * 1024 * 1024)
                : (await setting(req, 'pharmacy_logo_path', ''));
            await transaction(async (connection) => {
                for (const [key, value] of Object.entries(values)) {
                    await connection.execute(
                        `INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)
                         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)`,
                        [key, String(value)]
                    );
                }
                await logActivity(req, 'settings_updated', 'settings', null,
                    'Pharmacy settings were updated.');
            });
            req.settingsPromise = null;
            flashRedirect(req, res, '/settings', 'success', 'Pharmacy settings saved.');
        } catch (error) {
            next(error);
        }
    });
}));

app.get('/change-password', authenticated, asyncRoute(async (req, res) => {
    await renderPage(req, res, 'change_password', { pageTitle: 'Change password' });
}));

app.post('/change-password', authenticated, asyncRoute(async (req, res) => {
    const currentPassword = req.body.current_password;
    const newPassword = req.body.new_password;
    const confirmPassword = req.body.confirm_password;
    const userId = Number(req.session.user.id);
    const user = await one('SELECT password_hash FROM users WHERE id = ? AND is_active = 1', [userId]);
    if (!user || !(await bcrypt.compare(String(currentPassword || ''), user.password_hash))) {
        return flashRedirect(req, res, '/change-password', 'error', 'Your current password is incorrect.');
    }
    if (Buffer.byteLength(String(newPassword || '')) < 8 || Buffer.byteLength(String(newPassword || '')) > 72) {
        return flashRedirect(req, res, '/change-password', 'error',
            'Choose a password with at least 8 characters and no more than 72 bytes.');
    }
    if (newPassword !== confirmPassword) {
        return flashRedirect(req, res, '/change-password', 'error',
            'The new password and confirmation do not match.');
    }
    if (await bcrypt.compare(newPassword, user.password_hash)) {
        return flashRedirect(req, res, '/change-password', 'error',
            'Choose a new password different from your current password.');
    }
    const [updated] = await pool.execute(
        'UPDATE users SET password_hash = ? WHERE id = ? AND password_hash = ? AND is_active = 1',
        [await bcrypt.hash(newPassword, 12), userId, user.password_hash]
    );
    if (updated.affectedRows !== 1) {
        return flashRedirect(req, res, '/change-password', 'error',
            'Your password could not be updated. Please try again.');
    }
    await new Promise((resolve, reject) => {
        req.session.regenerate((error) => error ? reject(error) : resolve());
    });
    req.session.user = { id: userId, ...await one(
        'SELECT name, email, role FROM users WHERE id = ?', [userId]
    ) };
    await logActivity(req, 'password_changed', 'user', userId);
    flashRedirect(req, res, '/change-password', 'success', 'Your password has been changed.');
}));

app.get('/activity', authorize(['Manager']), asyncRoute(async (req, res) => {
    const logs = await rows(
        `SELECT activity.action, activity.entity_type, activity.entity_id,
                activity.details, activity.created_at, user.name AS staff_name
         FROM activity_logs activity LEFT JOIN users user ON user.id = activity.user_id
         ORDER BY activity.id DESC LIMIT 100`
    );
    await renderPage(req, res, 'activity', { pageTitle: 'Activity log', logs });
}));

app.get('/notifications', authenticated, asyncRoute(async (req, res) => {
    const notifications = [];
    const add = (type, title, message, created_at, url, tone = 'info') =>
        notifications.push({ type, title, message, created_at, url, tone });
    const lowStock = await rows(`SELECT id, name, quantity, low_stock_threshold, unit FROM medicines
        WHERE is_active = 1 AND quantity <= low_stock_threshold ORDER BY quantity, name LIMIT 50`);
    for (const medicine of lowStock) {
        add('Inventory', 'Low stock',
            `${medicine.name}: ${Number(medicine.quantity).toLocaleString()} ${medicine.unit} remaining (reorder level ${Number(medicine.low_stock_threshold).toLocaleString()}).`,
            new Date().toISOString(), `/inventory?q=${encodeURIComponent(medicine.name)}`, 'warning');
    }
    const expiryItems = await rows(`SELECT medicine.name, batch.batch_number, batch.quantity, batch.expiry_date
        FROM medicine_batches batch JOIN medicines medicine ON medicine.id = batch.medicine_id
        WHERE medicine.is_active = 1 AND batch.quantity > 0 AND batch.expiry_date IS NOT NULL
          AND batch.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)
        ORDER BY batch.expiry_date, medicine.name LIMIT 100`);
    for (const batch of expiryItems) {
        const expired = String(batch.expiry_date).slice(0, 10) < new Date().toISOString().slice(0, 10);
        add('Expiry', expired ? 'Expired medicine batch' : 'Medicine nearing expiry',
            `${batch.name} · batch ${batch.batch_number} · ${Number(batch.quantity).toLocaleString()} units · expires ${String(batch.expiry_date).slice(0, 10)}.`,
            `${String(batch.expiry_date).slice(0, 10)}T00:00:00`, `/inventory?q=${encodeURIComponent(batch.batch_number)}`,
            expired ? 'danger' : 'warning');
    }
    const userRole = req.session.user.role;
    if (['Admin', 'Cashier', 'Manager'].includes(userRole)) {
        const recentSales = await rows(`SELECT sale.id, sale.customer_name, sale.total, sale.created_at,
            COALESCE(customer.name, sale.customer_name, 'Walk-in') AS customer
            FROM sales sale LEFT JOIN customers customer ON customer.id = sale.customer_id
            WHERE sale.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
            ORDER BY sale.created_at DESC LIMIT 30`);
        for (const sale of recentSales) {
            const day = new Date(sale.created_at).toISOString().slice(0, 10);
            const url = userRole === 'Manager'
                ? `/reports?start=${day}&end=${day}`
                : `/sales?invoice=${sale.id}`;
            add('Sales', `Sale #${sale.id} completed`,
                `${sale.customer} · ${money(sale.total, (await settings(req)).currency)}.`,
                sale.created_at, url);
        }
    }
    if (userRole === 'Admin') {
        const purchases = await rows(`SELECT purchase.id, purchase.total, purchase.created_at, supplier.name AS supplier
            FROM purchases purchase JOIN suppliers supplier ON supplier.id = purchase.supplier_id
            WHERE purchase.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
            ORDER BY purchase.created_at DESC LIMIT 30`);
        for (const purchase of purchases) {
            add('Purchases', `Purchase #${purchase.id} recorded`,
                `${purchase.supplier} · ${money(purchase.total, (await settings(req)).currency)}.`,
                purchase.created_at, '/purchases');
        }
    }
    const adjustments = await rows(`SELECT movement.quantity_delta, movement.reason, movement.created_at,
        medicine.name AS medicine, batch.batch_number
        FROM inventory_movements movement JOIN medicines medicine ON medicine.id = movement.medicine_id
        LEFT JOIN medicine_batches batch ON batch.id = movement.batch_id
        WHERE movement.movement_type = 'adjustment'
          AND movement.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
        ORDER BY movement.created_at DESC LIMIT 30`);
    for (const movement of adjustments) {
        add('Inventory', 'Inventory adjustment',
            `${movement.medicine} · ${movement.batch_number || 'batch not set'} · ${Number(movement.quantity_delta) > 0 ? '+' : ''}${movement.quantity_delta} units · ${movement.reason || 'No reason provided'}.`,
            movement.created_at, `/inventory?q=${encodeURIComponent(movement.medicine)}`);
    }
    notifications.sort((a, b) => new Date(b.created_at) - new Date(a.created_at));
    await renderPage(req, res, 'notifications', {
        pageTitle: 'Notifications', notifications: notifications.slice(0, 100)
    });
}));

app.get('/reports', authorize(['Manager']), asyncRoute(async (req, res) => {
    const today = new Date().toISOString().slice(0, 10);
    const defaultStart = `${today.slice(0, 7)}-01`;
    const start = String(req.query.start || defaultStart);
    const end = String(req.query.end || today);
    if (!dateRange(start, end)) return res.status(400).send('Select a valid report date range.');

    const exportType = String(req.query.export || '');
    const exports = {
        sales: {
            filename: 'sales.csv',
            headers: ['Invoice', 'Date', 'Customer', 'Subtotal', 'Discount', 'Tax rate %', 'Tax', 'Total', 'Cashier'],
            sql: `SELECT s.id, s.created_at, COALESCE(c.name, s.customer_name, 'Walk-in') AS customer,
                         s.subtotal, s.discount, s.tax_rate, s.tax_amount, s.total, u.name AS cashier
                  FROM sales s LEFT JOIN customers c ON c.id = s.customer_id
                  JOIN users u ON u.id = s.created_by
                  WHERE s.created_at >= ? AND s.created_at < DATE_ADD(?, INTERVAL 1 DAY)
                  ORDER BY s.created_at DESC`,
            params: [start, end]
        },
        purchases: {
            filename: 'purchases.csv',
            headers: ['Purchase', 'Date', 'Supplier', 'Total', 'Recorded by'],
            sql: `SELECT p.id, p.created_at, supplier.name AS supplier, p.total, user.name AS recorded_by
                  FROM purchases p JOIN suppliers supplier ON supplier.id = p.supplier_id
                  JOIN users user ON user.id = p.created_by
                  WHERE p.created_at >= ? AND p.created_at < DATE_ADD(?, INTERVAL 1 DAY)
                  ORDER BY p.created_at DESC`,
            params: [start, end]
        },
        inventory: {
            filename: 'inventory.csv',
            headers: ['Medicine', 'Batch', 'Quantity', 'Unit cost', 'Expiry date', 'Stock value'],
            sql: `SELECT medicine.name AS medicine, batch.batch_number, batch.quantity,
                         batch.unit_cost, batch.expiry_date, batch.quantity * batch.unit_cost AS stock_value
                  FROM medicine_batches batch JOIN medicines medicine ON medicine.id = batch.medicine_id
                  WHERE medicine.is_active = 1 ORDER BY medicine.name, batch.expiry_date, batch.id`,
            params: []
        },
        profit: {
            filename: 'estimated-profit.csv',
            headers: ['Date', 'Invoices with cost data', 'Net sales', 'Estimated cost of goods', 'Estimated profit'],
            sql: `SELECT DATE(s.created_at) AS sale_date, COUNT(*) AS invoices,
                         SUM(s.total - s.tax_amount) AS net_sales,
                         SUM(costs.cost_of_goods) AS estimated_cost,
                         SUM(s.total - s.tax_amount - costs.cost_of_goods) AS estimated_profit
                  FROM sales s JOIN (
                      SELECT sale_id, SUM(quantity * unit_cost_at_sale) AS cost_of_goods
                      FROM sale_items GROUP BY sale_id
                      HAVING COUNT(*) = COUNT(unit_cost_at_sale)
                  ) costs ON costs.sale_id = s.id
                  WHERE s.created_at >= ? AND s.created_at < DATE_ADD(?, INTERVAL 1 DAY)
                  GROUP BY DATE(s.created_at) ORDER BY sale_date DESC`,
            params: [start, end]
        }
    };
    if (exportType) {
        const config = exports[exportType];
        if (!config) return res.status(400).send('Select a valid report export.');
        const data = await rows(config.sql, config.params);
        const quote = (value) => {
            let cell = value === null || value === undefined ? '' : String(value);
            if (/^\s*[=+\-@]/.test(cell)) cell = `'${cell}`;
            return `"${cell.replace(/"/g, '""')}"`;
        };
        res.set('Content-Type', 'text/csv; charset=utf-8')
            .set('Content-Disposition', `attachment; filename="${config.filename}"`)
            .set('Cache-Control', 'no-store')
            .send([config.headers, ...data.map((row) => Object.values(row))]
                .map((row) => row.map(quote).join(',')).join('\r\n'));
        return;
    }

    const range = [start, end];
    const [daily, weekly, monthly, yearly, profitRows, topSelling, supplierRows, inventorySummary, expiryItems] =
        await Promise.all([
            rows(`SELECT DATE(created_at) AS sale_date, COUNT(*) AS sale_count, SUM(total) AS total
                  FROM sales WHERE created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY)
                  GROUP BY DATE(created_at) ORDER BY sale_date DESC`, range),
            rows(`SELECT YEARWEEK(created_at, 3) AS sale_week, MIN(DATE(created_at)) AS week_start,
                         MAX(DATE(created_at)) AS week_end, COUNT(*) AS sale_count, SUM(total) AS total
                  FROM sales WHERE created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY)
                  GROUP BY YEARWEEK(created_at, 3) ORDER BY sale_week DESC`, range),
            rows(`SELECT DATE_FORMAT(created_at, '%Y-%m') AS sale_month, COUNT(*) AS sale_count, SUM(total) AS total
                  FROM sales WHERE created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY)
                  GROUP BY DATE_FORMAT(created_at, '%Y-%m') ORDER BY sale_month DESC`, range),
            rows(`SELECT YEAR(created_at) AS sale_year, COUNT(*) AS sale_count, SUM(total) AS total
                  FROM sales WHERE created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY)
                  GROUP BY YEAR(created_at) ORDER BY sale_year DESC`, range),
            rows(`SELECT DATE(s.created_at) AS sale_date, COUNT(*) AS invoice_count,
                         SUM(s.total - s.tax_amount) AS net_sales, SUM(costs.cost_of_goods) AS cost_of_goods,
                         SUM(s.total - s.tax_amount - costs.cost_of_goods) AS estimated_profit
                  FROM sales s JOIN (
                      SELECT sale_id, SUM(quantity * unit_cost_at_sale) AS cost_of_goods
                      FROM sale_items GROUP BY sale_id
                      HAVING COUNT(*) = COUNT(unit_cost_at_sale)
                  ) costs ON costs.sale_id = s.id
                  WHERE s.created_at >= ? AND s.created_at < DATE_ADD(?, INTERVAL 1 DAY)
                  GROUP BY DATE(s.created_at) ORDER BY sale_date DESC`, range),
            rows(`SELECT medicine.name, SUM(item.quantity) AS units_sold,
                         SUM(item.line_total - CASE WHEN sale.subtotal > 0
                             THEN sale.discount * item.line_total / sale.subtotal ELSE 0 END) AS sales_total
                  FROM sale_items item JOIN sales sale ON sale.id = item.sale_id
                  JOIN medicines medicine ON medicine.id = item.medicine_id
                  WHERE sale.created_at >= ? AND sale.created_at < DATE_ADD(?, INTERVAL 1 DAY)
                  GROUP BY medicine.id, medicine.name ORDER BY units_sold DESC, medicine.name LIMIT 10`, range),
            rows(`SELECT supplier.name, COUNT(DISTINCT purchase.id) AS purchase_count,
                         SUM(purchase.total) AS total_spend
                  FROM purchases purchase JOIN suppliers supplier ON supplier.id = purchase.supplier_id
                  WHERE purchase.created_at >= ? AND purchase.created_at < DATE_ADD(?, INTERVAL 1 DAY)
                  GROUP BY supplier.id, supplier.name ORDER BY total_spend DESC`, range),
            one(`SELECT COUNT(DISTINCT medicine.id) AS item_count, COALESCE(SUM(batch.quantity), 0) AS units,
                        COALESCE(SUM(batch.quantity * batch.unit_cost), 0) AS stock_value
                 FROM medicines medicine LEFT JOIN medicine_batches batch ON batch.medicine_id = medicine.id
                 WHERE medicine.is_active = 1`),
            rows(`SELECT medicine.name, batch.batch_number, batch.quantity, batch.expiry_date
                  FROM medicine_batches batch JOIN medicines medicine ON medicine.id = batch.medicine_id
                  WHERE medicine.is_active = 1 AND batch.quantity > 0 AND batch.expiry_date IS NOT NULL
                    AND batch.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)
                  ORDER BY batch.expiry_date, medicine.name`)
        ]);
    await renderPage(req, res, 'reports', {
        pageTitle: 'Reports', start, end, today, daily, weekly, monthly, yearly,
        profitRows, topSelling, supplierRows, inventorySummary, expiryItems
    });
}));

const phpAliases = {
    '/index.php': '/',
    '/login.php': '/login',
    '/dashboard.php': '/dashboard',
    '/medicines.php': '/medicines',
    '/inventory.php': '/inventory',
    '/sales.php': '/sales',
    '/purchases.php': '/purchases',
    '/suppliers.php': '/suppliers',
    '/customers.php': '/customers',
    '/users.php': '/users',
    '/settings.php': '/settings',
    '/notifications.php': '/notifications',
    '/activity.php': '/activity',
    '/change_password.php': '/change-password'
};
for (const [source, destination] of Object.entries(phpAliases)) {
    app.get(source, (req, res) => res.redirect(301, `${destination}${req.url.includes('?') ? req.url.slice(req.url.indexOf('?')) : ''}`));
}

app.use((req, res) => res.status(404).send('Page not found.'));
app.use((error, req, res, next) => {
    console.error(error);
    if (res.headersSent) return next(error);
    res.status(500).send(isProduction
        ? 'Something went wrong. Please try again.'
        : `Something went wrong: ${error.message}`);
});

export default app;
