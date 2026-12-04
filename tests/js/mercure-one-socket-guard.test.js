/**
 * Holds the two spellings that decide whether the browser opens one Mercure socket or one
 * per tab.
 *
 * Mirrors: web/assets/js/app/mercure-worker.js, web/assets/js/app/mercure-stream.js
 *
 * The bug class is a capability fallback that degrades to the bug it replaced. The first fix
 * elected one tab with an exclusive Web Lock and fell back to a socket per tab where
 * navigator.locks is absent. navigator.locks is a secure-context API, so it is absent on the
 * plain-HTTP address a LAN install is reached at, which is every install this app has. The
 * fix measured clean on localhost and changed nothing in production, and no test could see
 * the difference because a test also runs in a secure context.
 *
 * A grep is what catches the next one. One EventSource in the tree means the worker owns the
 * socket, and no lock request means nothing has quietly reintroduced an election.
 *
 * The search is over the file's text, so a comment carries the same weight as a call. Prose
 * about the lock belongs in docs/MERCURE_HTMX.md, and a module that wants to explain what it
 * replaced names the Web Locks API rather than spelling the accessor.
 */

import {describe, expect, it} from 'vitest';
import {readFileSync, readdirSync} from 'node:fs';
import path from 'node:path';

const JS_ROOT = path.resolve(__dirname, '../../web/assets/js');

/**
 * Every JavaScript file the app serves, the app's own modules and the vendored players alike.
 *
 * @param {string} dir
 * @returns {string[]}
 */
function jsFiles(dir) {
    /** @type {string[]} */
    const found = [];
    readdirSync(dir, {withFileTypes: true}).forEach((entry) => {
        const full = path.join(dir, entry.name);
        if (entry.isDirectory()) {
            found.push(...jsFiles(full));
            return;
        }
        if (entry.isFile() && entry.name.endsWith('.js')) {
            found.push(full);
        }
    });
    return found;
}

/**
 * The files carrying a spelling, as repository-relative paths.
 *
 * @param {string} needle
 * @returns {string[]}
 */
function filesContaining(needle) {
    return jsFiles(JS_ROOT)
        .filter((file) => readFileSync(file, 'utf8').includes(needle))
        .map((file) => path.relative(JS_ROOT, file).split(path.sep).join('/'));
}

describe('one Mercure socket per browser', () => {
    it('constructs an EventSource in the worker and nowhere else', () => {
        // A second one is a second socket. Six is the whole HTTP/1.1 budget for the origin,
        // and an SSE stream never gives its socket back.
        expect(filesContaining('new EventSource')).toEqual(['app/mercure-worker.js']);
    });

    it('elects no leader, because navigator.locks is not there to elect one with', () => {
        expect(filesContaining('navigator.locks')).toEqual([]);
    });
});
