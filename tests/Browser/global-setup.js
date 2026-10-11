import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, rmSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { authFile, browserDirectory, fixtureFile, projectRoot, testingEnvironment } from './environment.js';

export default function globalSetup() {
    delete process.env.BROWSER_RUN_PREFIX;
    if (existsSync(fixtureFile)) {
        throw new Error('An earlier browser fixture manifest still exists. Resolve that run before starting another; do not discard its ownership IDs.');
    }
    mkdirSync(path.dirname(authFile), { recursive: true, mode: 0o700 });
    rmSync(authFile, { force: true });

    const output = execFileSync('php', ['tests/Browser/setup.php', 'fixtures'], {
        cwd: projectRoot,
        env: { ...process.env, ...testingEnvironment() },
        encoding: 'utf8',
        timeout: 60_000,
        maxBuffer: 1024 * 1024,
        stdio: ['ignore', 'pipe', 'pipe'],
    });
    const fixtures = JSON.parse(output);
    if (fixtures.version !== 2 || fixtures.database !== 'belbur_aqua_test') {
        throw new Error('The PHP browser fixture setup returned an invalid manifest.');
    }
    writeFileSync(fixtureFile, JSON.stringify(fixtures), { mode: 0o600 });
    process.env.BROWSER_RUN_PREFIX = fixtures.prefix;
    console.log(`Browser fixtures committed to ${fixtures.database}; private manifest in ${browserDirectory}.`);
}
