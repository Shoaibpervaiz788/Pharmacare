import 'dotenv/config';
import bcrypt from 'bcryptjs';
import mysql from 'mysql2/promise';
import { createInterface } from 'node:readline/promises';
import { stdin as input, stdout as output } from 'node:process';

const prompt = createInterface({ input, output });
let connection;

try {
    const name = (await prompt.question('Admin name: ')).trim();
    const email = (await prompt.question('Admin email: ')).trim();
    const password = await prompt.question('Admin password (minimum 8 characters): ');

    if (!name || name.length > 120 || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email) ||
        Buffer.byteLength(password, 'utf8') < 8 || Buffer.byteLength(password, 'utf8') > 72) {
        throw new Error('Provide a name, valid email, and a password between 8 and 72 bytes.');
    }

    connection = await mysql.createConnection({
        host: process.env.DB_HOST || '127.0.0.1',
        port: Number(process.env.DB_PORT || 3306),
        database: process.env.DB_NAME || 'pharmacare',
        user: process.env.DB_USER || 'root',
        password: process.env.DB_PASS || ''
    });
    const passwordHash = await bcrypt.hash(password, 12);
    await connection.execute(
        'INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, ?)',
        [name, email, passwordHash, 'Admin']
    );
    console.log('Admin account created.');
} catch (error) {
    console.error(error.message);
    process.exitCode = 1;
} finally {
    prompt.close();
    if (connection) await connection.end();
}
