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

        // A worker of the vmThreads pool keeps every file's module graph until it is replaced, and
        // Vitest replaces it only once its heap passes this limit. Without one the limit is a share
        // of the machine's memory, 16 GB for four workers on 64 GB, which is past the 4 GB that V8
        // allows a worker's heap, so a worker that runs a few hundred files dies with "Worker exited
        // unexpectedly" before it is replaced. 2 GB leaves room for the file that runs past it.
        vmMemoryLimit: "2GB",

        // A coverage report, which `--coverage` asks for, goes under the system temp directory,
        // because a report is made again by every run and nothing reads it back.
        coverage: {
            reportsDirectory: path.join(os.tmpdir(), 'tabularr-vitest-coverage'),
        },
    },
});
