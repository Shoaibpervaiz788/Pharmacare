import test from 'node:test';
import assert from 'node:assert/strict';
import { mysqlConnectionOptions, resolveDbConfig } from '../api/db-config.js';
import { splitSql } from '../api/bootstrap.js';

test('manual DB_* variables are used first and TLS stays off for local hosts', () => {
    const config = resolveDbConfig({ DB_HOST: 'db.local', DB_PORT: '3307', DB_NAME: 'x', DB_USER: 'u', DB_PASS: 'p' });
    assert.deepEqual([config.configured, config.source, config.host, config.port, config.ssl], [true, 'DB_*', 'db.local', 3307, false]);
});

test('TiDB Cloud integration variables are detected and use TLS on port 4000', () => {
    const config = resolveDbConfig({ TIDB_HOST: 'gateway01.tidbcloud.com', TIDB_USER: 'u.root', TIDB_PASSWORD: 'pw', TIDB_DATABASE: 'test' });
    assert.deepEqual([config.source, config.port, config.database, config.ssl], ['TIDB_*', 4000, 'test', true]);
    assert.equal(mysqlConnectionOptions(config).ssl.rejectUnauthorized, true);
});

test('DATABASE_URL is parsed, including encoded passwords', () => {
    const config = resolveDbConfig({ DATABASE_URL: 'mysql://user:p%40ss@host.example.com:4000/shop' });
    assert.deepEqual([config.source, config.user, config.password, config.database], ['DATABASE_URL', 'user', 'p@ss', 'shop']);
});

test('non-MySQL URLs and empty settings count as not configured; DB_SSL=false wins', () => {
    assert.equal(resolveDbConfig({ DATABASE_URL: 'postgres://a:b@c/d' }).configured, false);
    assert.equal(resolveDbConfig({}).configured, false);
    assert.equal(resolveDbConfig({ TIDB_HOST: 'x.tidbcloud.com', DB_SSL: 'false' }).ssl, false);
});

test('splitSql handles comments, quotes with semicolons and trailing statements', () => {
    const parts = splitSql("-- note;\nCREATE TABLE a (x INT);\r\nINSERT INTO a VALUES ('a;b');\nSELECT 1");
    assert.deepEqual(parts, ['CREATE TABLE a (x INT)', "INSERT INTO a VALUES ('a;b')", 'SELECT 1']);
});
