/**
 * Holds that everything a live update refreshes is read again when live updates open.
 *
 * Mirrors: web/assets/js/app/mercure.js, web/assets/js/app/mercure-stream.js
 *
 * The hub replays nothing a tab was not subscribed for, so whatever is published between a
 * page's render and the moment its own topics reach the hub, and whatever is published while
 * the connection is down, reaches no tab. A page that shows a state therefore reads it again
 * each time its live updates open, the first time included. Settings → Script Tasks kept a row
 * at Checking because its check ended in that gap, and every page load in the browser pane of
 * Claude's desktop app waited 6.3 s in it.
 *
 * app/mercure raises `live-updates-opened` on the body each time a tab turns live. A region
 * whose `hx-trigger` names an event app/mercure raises names `live-updates-opened from:body`
 * too, and a module that listens for such an event, or registers on the stream itself, reads
 * its state again on `live-updates-opened` or through `onMercureOpen()`. A module that shows
 * no state, such as one that raises a toast, is listed below with the reason it is exempt.
 */

import {describe, expect, it} from 'vitest';
import {readFileSync, readdirSync} from 'node:fs';
import path from 'node:path';

const ROOT = path.resolve(__dirname, '../..');
const JS_ROOT = path.join(ROOT, 'web/assets/js/app');
const VIEWS_ROOT = path.join(ROOT, 'src/Web/Views');
const OPENED = 'live-updates-opened';

/**
 * Modules that hear a live update and keep no state a missed one would leave wrong, with why.
 *
 * @type {Record<string, string>}
 */
const EXEMPT = {
    'subtitle-arrival-toast.js': 'raises a toast for one arrival, and the New Subtitles link and page read their count on open',
    'subtitle-request-toast.js': 'raises a toast for one failed request, which leaves no state on the page',
    'desktop-notify.js': 'raises a desktop notification for one run, which leaves no state on the page',
    'task-monitor-actions.js': 'counts the open run\'s elapsed time on a timer and only reads a frame to stop counting, and the monitor reads the run again on open',
    'events-page.js': 'a flush only offers the New Events button and never changes the table, and the next flush offers it again',
    'staged-files.js': 'only asks the Staged Files region to read again when a run ends an install, and the region reads itself again on open',
    'presets.js': 'app/mercure calls its fetchTable only to read the table again when a title\'s tags change, and app/row-mutation reads the table\'s rows again on open',
    'review-matches-refill.js': 'only takes away a card another tab decided, and a card a missed update leaves keeps a Confirm that changes nothing and says so, while the view\'s counts read again on open',
};

/**
 * Views whose triggers come from a page's count events and which do not read them again on open, with why.
 *
 * @type {Record<string, string>}
 */
const COUNTS_KEPT = {};

/**
 * @param {string} dir
 * @param {string} extension
 * @returns {string[]}
 */
function filesUnder(dir, extension) {
    /** @type {string[]} */
    const found = [];
    readdirSync(dir, {withFileTypes: true}).forEach((entry) => {
        const full = path.join(dir, entry.name);
        if (entry.isDirectory()) {
            found.push(...filesUnder(full, extension));
        } else if (entry.name.endsWith(extension)) {
            found.push(full);
        }
    });
    return found;
}

/** @returns {string[]} the DOM event names app/mercure raises for a live update */
function raisedEvents() {
    const source = readFileSync(path.join(JS_ROOT, 'mercure.js'), 'utf8');
    const names = new Set();
    for (const match of source.matchAll(/new CustomEvent\("([^"]+)"/g)) {
        names.add(match[1]);
    }
    for (const match of source.matchAll(/htmx\.trigger\([^,]+,\s*"([^"]+)"\)/g)) {
        names.add(match[1]);
    }
    names.delete(OPENED);
    return [...names].sort();
}

const events = raisedEvents();

/**
 * The modules app/mercure hands a live update to by calling one of their functions, rather than
 * by an event, such as app/row-mutation, which changes the table's rows. The stream itself and
 * the helpers that only log, read the page's state, or read a task's key are left out.
 *
 * @returns {string[]} the file names of those modules under web/assets/js/app
 */
function calledModules() {
    const source = readFileSync(path.join(JS_ROOT, 'mercure.js'), 'utf8');
    const helpers = new Set(['mercure-stream', 'debug', 'core', 'state', 'dom']);
    /** @type {string[]} */
    const called = [];
    for (const match of source.matchAll(/^import \{([^}]+)\} from "app\/([^"]+)";/gm)) {
        const names = match[1].split(',').map((name) => name.trim()).filter((name) => name !== '');
        const body = source.replace(match[0], '');
        if (!helpers.has(match[2]) && names.some((name) => new RegExp(`\\b${name}\\(`).test(body))) {
            called.push(`${match[2]}.js`);
        }
    }
    return called.sort();
}

const called = calledModules();

/**
 * @param {string} source
 * @param {string} [name] the module's file name under web/assets/js/app
 * @returns {boolean} whether a module registers on the stream, listens for an event app/mercure
 *   raises, or is called by app/mercure when a live update arrives
 */
function hearsLiveUpdate(source, name = '') {
    return called.includes(name)
        || source.includes('onMercureEvent(')
        || events.some((event) => source.includes(`addEventListener("${event}"`) || source.includes(`addEventListener('${event}'`));
}

/**
 * @param {string} source
 * @returns {boolean} whether a module reads its state again on open, through the stream or the body's event
 */
function rereadsOnOpen(source) {
    const uses = source.split(/\r?\n/).filter((line) => !line.startsWith('import') && line.includes('onMercureOpen'));
    return uses.length > 0 || source.includes(`"${OPENED}"`);
}

describe('everything a live update refreshes reads its state again when live updates open', () => {

    it('finds the events app/mercure raises', () => {
        expect(events).toContain('script-tasks-updated');
        expect(events).toContain('task-progress-event');
    });

    it('finds the modules app/mercure calls when a live update arrives', () => {
        expect(called).toContain('row-mutation.js');
    });

    it('raises live-updates-opened on each open', () => {
        const source = readFileSync(path.join(JS_ROOT, 'mercure.js'), 'utf8');
        expect(source).toMatch(/onMercureOpen\(/);
        expect(source).toContain(`"${OPENED}"`);
    });

    it('gives every region an event refreshes the open as a trigger too', () => {
        /** @type {string[]} */
        const missing = [];
        filesUnder(VIEWS_ROOT, '.php').forEach((file) => {
            const source = readFileSync(file, 'utf8');
            // An hx-trigger attribute, and a trigger list a view builds as a PHP string first.
            const triggers = new Set([
                ...[...source.matchAll(/hx-trigger="([^"]*)"/g)].map((match) => match[1]),
                ...[...source.matchAll(/'([^'\n]*from:body[^'\n]*)'/g)].map((match) => match[1]),
            ]);
            for (const trigger of triggers) {
                const heard = events.filter((name) => new RegExp(`(^|[\\s,])${name}([\\s,]|$)`).test(trigger));
                if (heard.length > 0 && !trigger.includes(`${OPENED} from:body`)) {
                    missing.push(`${path.relative(ROOT, file).split(path.sep).join('/')}: ${trigger}`);
                }
            }
        });
        expect(missing).toEqual([]);
    });

    it('gives every view that takes its triggers from a page\'s count events the open too', () => {
        // AppDestination::countEvents() names the events, so the text of such a view names none.
        const named = readFileSync(path.join(ROOT, 'src/Web/Config/AppDestination.php'), 'utf8');
        expect(events.filter((name) => named.includes(`${name} from:body`)).length).toBeGreaterThan(0);
        const missing = filesUnder(VIEWS_ROOT, '.php')
            .filter((file) => {
                const source = readFileSync(file, 'utf8');
                return source.includes('->countEvents()') && !source.includes(`${OPENED} from:body`);
            })
            .map((file) => path.relative(VIEWS_ROOT, file).split(path.sep).join('/'))
            .filter((name) => !COUNTS_KEPT[name]);
        expect(missing).toEqual([]);
    });

    it('has every module that hears a live update read its state again on open', () => {
        /** @type {string[]} */
        const missing = [];
        filesUnder(JS_ROOT, '.js').forEach((file) => {
            const name = path.relative(JS_ROOT, file).split(path.sep).join('/');
            if (name.startsWith('mercure') || EXEMPT[name]) {
                return;
            }
            const source = readFileSync(file, 'utf8');
            if (hearsLiveUpdate(source, name) && !rereadsOnOpen(source)) {
                missing.push(name);
            }
        });
        expect(missing).toEqual([]);
    });

    it('lists no exemption for a module that no longer hears a live update', () => {
        const stale = Object.keys(EXEMPT).filter((name) => !hearsLiveUpdate(readFileSync(path.join(JS_ROOT, name), 'utf8'), name));
        expect(stale).toEqual([]);
    });
});
