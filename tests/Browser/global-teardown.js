import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync, rmSync } from 'node:fs';
import { authFile, fixtureFile, projectRoot, readFixtures, testingEnvironment } from './environment.js';

export default function globalTeardown() {
    const prefix = process.env.BROWSER_RUN_PREFIX;
    if (! prefix) {
        return; // This invocation never committed a fixture manifest; do not touch an earlier run.
    }

    let removePrivateFiles = true;
    try {
        if (! existsSync(fixtureFile)) {
            throw new Error('Current browser fixture manifest is missing; refusing database cleanup.');
        }
        const candidate = JSON.parse(readFileSync(fixtureFile, 'utf8'));
        if (candidate.prefix && candidate.prefix !== prefix) {
            removePrivateFiles = false;
            throw new Error('Another run replaced the browser manifest; refusing cleanup or credential-file removal.');
        }
        const fixtures = readFixtures();
        const output = execFileSync('php', ['tests/Browser/setup.php', 'cleanup'], {
            cwd: projectRoot,
            env: { ...process.env, ...testingEnvironment() },
            input: JSON.stringify(fixtures),
            encoding: 'utf8',
            timeout: 60_000,
            maxBuffer: 1024 * 1024,
            stdio: ['pipe', 'pipe', 'pipe'],
        });
        console.log(`Browser fixture cleanup: ${output.trim()}`);
    } finally {
        if (removePrivateFiles) {
            rmSync(authFile, { force: true });
            rmSync(fixtureFile, { force: true });
        }
        delete process.env.BROWSER_RUN_PREFIX;
    }
}
