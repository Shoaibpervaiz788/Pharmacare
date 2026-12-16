import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import {
    DEFAULT_SESSION_MAX_AGE,
    getSessionMaxAge,
    isValidGoogleRedirectUri,
    REMEMBERED_SESSION_MAX_AGE,
    resolveGoogleRedirectUri
} from '../api/auth-config.js';
import { imageDimensions, imageType, money, taxAmount, validDate } from '../api/helpers.js';

test('Google OAuth callback defaults locally and requires an explicit production URL', () => {
    assert.equal(
        resolveGoogleRedirectUri('', false, 3000),
        'http://localhost:3000/auth/google/callback'
    );
    assert.equal(resolveGoogleRedirectUri('', true), '');
    assert.equal(
        isValidGoogleRedirectUri('https://pharmacare.example/auth/google/callback', true),
        true
    );
    assert.equal(
        isValidGoogleRedirectUri('http://pharmacare.example/auth/google/callback', true),
        false
    );
    assert.equal(
        isValidGoogleRedirectUri('https://pharmacare.example/other', true),
        false
    );
});

test('remember me selects a 30-day session while the default remains 30 minutes', () => {
    assert.equal(getSessionMaxAge(false), DEFAULT_SESSION_MAX_AGE);
    assert.equal(getSessionMaxAge(true), REMEMBERED_SESSION_MAX_AGE);
});

test('tax is calculated from the discounted taxable amount and rounded to cents', () => {
    assert.equal(taxAmount(1.99, 5), 0.1);
    assert.equal(taxAmount(100, 7.25), 7.25);
    assert.equal(taxAmount(-20, 10), 0);
});

test('date validation rejects impossible dates and accepts calendar dates', () => {
    assert.equal(validDate('2026-02-28'), true);
    assert.equal(validDate('2026-02-30'), false);
    assert.equal(validDate('2026/02/28'), false);
});

test('money formatting keeps the configured currency and two decimals', () => {
    assert.equal(money(25, 'USD'), 'USD 25.00');
    assert.equal(money(null, 'PKR'), 'PKR 0.00');
});

test('image validation identifies the shipped photo format and dimensions', async () => {
    const image = await readFile(new URL('../assets/pharmacy-interior.jpg', import.meta.url));
    const type = imageType(image);
    const dimensions = imageDimensions(image, type);
    assert.equal(type, 'image/jpeg');
    assert.ok(dimensions.width > 0 && dimensions.width <= 5000);
    assert.ok(dimensions.height > 0 && dimensions.height <= 5000);
});
