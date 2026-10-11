import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

export const projectRoot = fileURLToPath(new URL('../../', import.meta.url));
export const browserDirectory = path.join(projectRoot, 'storage/framework/testing/browser');
export const fixtureFile = path.join(browserDirectory, 'fixtures.json');
export const authFile = path.join(browserDirectory, '.auth/admin.json');

const port = process.env.BROWSER_PORT ?? '8765';
if (! /^\d+$/.test(port) || Number(port) < 1024 || Number(port) > 65535) {
    throw new Error('BROWSER_PORT must be an unprivileged TCP port (1024–65535).');
}
export const baseURL = `http://127.0.0.1:${port}`;
export const browserPort = Number(port);

export function testingEnvironment(environment = process.env) {
    const database = {
        APP_ENV: environment.APP_ENV ?? 'testing',
        DB_CONNECTION: environment.DB_CONNECTION ?? 'pgsql',
        DB_DATABASE: environment.DB_DATABASE ?? 'belbur_aqua_test',
        DB_HOST: environment.DB_HOST ?? '127.0.0.1',
        DB_PORT: environment.DB_PORT ?? '5432',
        DB_USERNAME: environment.DB_USERNAME ?? 'postgres',
        DB_PASSWORD: environment.DB_PASSWORD ?? '',
        DB_URL: environment.DB_URL ?? '',
    };
    for (const [name, expected] of Object.entries({
        APP_ENV: 'testing', DB_CONNECTION: 'pgsql', DB_DATABASE: 'belbur_aqua_test', DB_URL: '',
    })) {
        if (database[name] !== expected) {
            throw new Error(`Refusing browser tests: ${name} must be ${JSON.stringify(expected)}.`);
        }
    }
    for (const name of ['DB_HOST', 'DB_USERNAME']) {
        if (! database[name].trim()) {
            throw new Error(`Refusing browser tests: ${name} must not be empty.`);
        }
    }
    if (! /^\d+$/.test(database.DB_PORT) || Number(database.DB_PORT) < 1 || Number(database.DB_PORT) > 65535) {
        throw new Error('Refusing browser tests: DB_PORT must be a valid TCP port.');
    }
    if (existsSync(path.join(projectRoot, 'bootstrap/cache/config.php'))
        || (environment.APP_CONFIG_CACHE && existsSync(environment.APP_CONFIG_CACHE))) {
        throw new Error('Refusing browser tests with cached Laravel configuration. Clear it in a safe development checkout first.');
    }

    return {
        ...database,
        APP_NAME: 'Belbur Aqua Browser Tests',
        APP_CONFIG_CACHE: environment.APP_CONFIG_CACHE ?? path.join(projectRoot, 'bootstrap/cache/config.php'),
        APP_DEBUG: 'false',
        // Public test-only key. Never use this key or the fixture credentials in a deployed app.
        APP_KEY: 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
        APP_URL: baseURL,
        ASSET_URL: baseURL,
        APP_MAINTENANCE_DRIVER: 'file',
        BCRYPT_ROUNDS: '4',
        BROADCAST_CONNECTION: 'null',
        CACHE_STORE: 'array',
        MAIL_MAILER: 'array',
        QUEUE_CONNECTION: 'sync',
        SESSION_DRIVER: 'database',
        SESSION_CONNECTION: 'pgsql',
        SESSION_TABLE: 'sessions',
        SESSION_COOKIE: 'belbur_aqua_browser_test_session',
        SESSION_DOMAIN: 'null',
        SESSION_PATH: '/',
        SESSION_SECURE_COOKIE: 'false',
        LOG_CHANNEL: 'stderr',
        PULSE_ENABLED: 'false',
        TELESCOPE_ENABLED: 'false',
        NIGHTWATCH_ENABLED: 'false',
        PGCONNECT_TIMEOUT: '5',
        PGOPTIONS: '-c statement_timeout=10000 -c lock_timeout=5000',
    };
}

export function readFixtures() {
    const fixtures = JSON.parse(readFileSync(fixtureFile, 'utf8'));
    if (fixtures.version !== 2 || fixtures.database !== 'belbur_aqua_test'
        || ! /^BROWSER-[A-F0-9]{12}$/.test(fixtures.prefix)
                || ! Number.isSafeInteger(fixtures.admin?.id) || fixtures.admin.id < 1
                || ! fixtures.owned || ! Array.isArray(fixtures.sessionCookies)
                || (process.env.BROWSER_RUN_PREFIX && process.env.BROWSER_RUN_PREFIX !== fixtures.prefix)) {
        throw new Error('Invalid browser fixture manifest. Run Playwright with its global setup enabled.');
    }

    return fixtures;
}

export async function rememberSessionCookies(context) {
    const cookies = (await context.cookies(baseURL))
        .filter(cookie => cookie.name === 'belbur_aqua_browser_test_session')
        .map(cookie => cookie.value);
    if (! cookies.length) {
        return;
    }
    const fixtures = readFixtures();
    fixtures.sessionCookies = [...new Set([...fixtures.sessionCookies, ...cookies])];
    writeFileSync(fixtureFile, JSON.stringify(fixtures), { mode: 0o600 });
}
