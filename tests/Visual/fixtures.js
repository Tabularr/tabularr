/**
 * The `test` every visual spec imports, which points each worker at its own fixture server.
 *
 * `playwright.config.mjs` starts one `php -S` and one data root per worker slot and lists their
 * URLs in `use.visualServerUrls`. Playwright's `parallelIndex` is the slot, stable for the life
 * of the run and reused by the worker that replaces a crashed one, so a slot never has two
 * workers at once and never shares its database with another slot.
 *
 * The URLs come from the config rather than from `fixture-paths.mjs`, because a spec is loaded
 * through Playwright's CommonJS transform, where that module's `import.meta` is a syntax error.
 * Each slot's data root comes the same way, in `use.visualFixtureDirs`, for a spec that changes
 * its own worker's config.json and puts it back.
 */

import {expect, test as base} from "@playwright/test";

export const test = base.extend({
    visualServerUrls: [[], {option: true, scope: "worker"}],

    baseURL: async ({visualServerUrls}, use, testInfo) => {
        const url = visualServerUrls[testInfo.parallelIndex];
        if (url === undefined) {
            throw new Error(`No fixture server for worker slot ${testInfo.parallelIndex}; `
                + `playwright.config.mjs lists ${visualServerUrls.length}.`);
        }
        await use(url);
    },

    visualFixtureDirs: [[], {option: true, scope: "worker"}],

    visualFixtureDir: [async ({visualFixtureDirs}, use, workerInfo) => {
        const folder = visualFixtureDirs[workerInfo.parallelIndex];
        if (folder === undefined) {
            throw new Error(`No fixture data root for worker slot ${workerInfo.parallelIndex}; `
                + `playwright.config.mjs lists ${visualFixtureDirs.length}.`);
        }
        await use(folder);
    }, {scope: "worker"}],
});

export {expect};
