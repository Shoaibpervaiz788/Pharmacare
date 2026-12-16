import { readFile, readdir } from 'node:fs/promises';
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import ejs from 'ejs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
execFileSync(process.execPath, ['--check', path.join(root, 'server.js')], { stdio: 'inherit' });
const viewsDirectory = path.join(root, 'views');
const files = await readdir(viewsDirectory, { recursive: true });
const templates = files.filter((file) => file.endsWith('.ejs'));

if (templates.length === 0) {
    throw new Error('No EJS templates were found.');
}

for (const template of templates) {
    const templatePath = path.join(viewsDirectory, template);
    ejs.compile(await readFile(templatePath, 'utf8'), {
        filename: templatePath
    });
}

console.log(`Validated ${templates.length} EJS templates.`);
