import {defineConfig} from 'vitest/config';
import os from 'os';
import path from 'path';

export default defineConfig({
    resolve: {
        alias: {
            'app': path.resolve(__dirname, 'web/assets/js/app'),
        },
    },
    test: {
        // Use jsdom to simulate a browser for DOM-dependent tests.
        environment: 'jsdom',

        // Mirror PHPUnit convention: tests/js/ mirrors web/assets/js/app/
        include: ['tests/js/**/*.test.js'],

        // Global setup: runs before every test file.
        // Injects window.mediaUiBootstrap so modules don't crash.
        setupFiles: ['./tests/js/setup.js'],

        // Allow describe/it/expect without imports
        globals: true,

        // A test's and a hook's time limit only ends one that never finishes. Each test waits on
        // what it needs, and while two whole suites share every core a test of many real waits runs
        // past the 5 s default, and a first hook that loads its module graph past the 10 s one.
        testTimeout: 30_000,
        hookTimeout: 60_000,

        // A coverage report, which `--coverage` asks for, goes under the system temp directory,
        // because a report is made again by every run and nothing reads it back.
        coverage: {
            reportsDirectory: path.join(os.tmpdir(), 'tabularr-vitest-coverage'),
        },
    },
});
