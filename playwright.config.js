import { defineConfig, devices } from '@playwright/test';
import path from 'node:path';
import { authFile, baseURL, browserDirectory, browserPort, projectRoot, testingEnvironment } from './tests/Browser/environment.js';

export default defineConfig({
    testDir: './tests/Browser',
    globalSetup: './tests/Browser/global-setup.js',
    globalTeardown: './tests/Browser/global-teardown.js',
    fullyParallel: false,
    workers: 1,
    retries: 0,
    forbidOnly: Boolean(process.env.CI),
    timeout: 45_000,
    globalTimeout: 5 * 60_000,
    expect: { timeout: 10_000 },
    outputDir: path.join(browserDirectory, 'test-results'),
    reporter: [
        ['list'],
        ['html', { outputFolder: path.join(browserDirectory, 'report'), open: 'never' }],
    ],
    use: {
        baseURL,
        actionTimeout: 10_000,
        navigationTimeout: 30_000,
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    projects: [
        {
            name: 'auth',
            testMatch: /auth\.setup\.js$/,
            use: { ...devices['Desktop Chrome'] },
        },
        {
            name: 'chromium',
            testMatch: /.*\.spec\.js$/,
            dependencies: ['auth'],
            use: { ...devices['Desktop Chrome'], storageState: authFile },
        },
    ],
    // Never attach to an existing (potentially non-testing) app. Playwright owns startup and shutdown.
    webServer: {
        command: `php tests/Browser/setup.php check && php artisan serve --host=127.0.0.1 --port=${browserPort} --tries=1 --no-reload`,
        cwd: projectRoot,
        url: `${baseURL}/up`,
        env: testingEnvironment(),
        reuseExistingServer: false,
        timeout: 60_000,
        gracefulShutdown: { signal: 'SIGTERM', timeout: 5_000 },
        stdout: 'pipe',
        stderr: 'pipe',
    },
});
