export const DEFAULT_SESSION_MAX_AGE = 30 * 60 * 1000;
export const REMEMBERED_SESSION_MAX_AGE = 30 * 24 * 60 * 60 * 1000;

export function getSessionMaxAge(rememberMe) {
    return rememberMe ? REMEMBERED_SESSION_MAX_AGE : DEFAULT_SESSION_MAX_AGE;
}

export function resolveGoogleRedirectUri(configuredUri, isProduction, port = 3000) {
    const configured = String(configuredUri || '').trim();
    if (configured) return configured;
    if (isProduction) return '';
    return `http://localhost:${port}/auth/google/callback`;
}

export function isValidGoogleRedirectUri(uri, isProduction) {
    try {
        const parsed = new URL(uri);
        if (parsed.pathname !== '/auth/google/callback' || parsed.search || parsed.hash) return false;
        if (isProduction) return parsed.protocol === 'https:';
        return parsed.protocol === 'https:' ||
            (parsed.protocol === 'http:' && ['localhost', '127.0.0.1'].includes(parsed.hostname));
    } catch {
        return false;
    }
}
