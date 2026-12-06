/**
 * The script that fits the top bar to its window before the first paint.
 *
 * It runs the script's own text from the partial in jsdom, which has no layout, so the search
 * box's width is stubbed as a function of the steps the bar has taken, as a real window's would
 * be one of the bar's state.
 *
 * Mirrors: src/Web/Views/layout.php, whose script follows the bar.
 */

import {readFileSync} from 'node:fs';
import {afterEach, describe, expect, it} from 'vitest';

const SOURCE = readFileSync('src/Web/Views/layout.php', 'utf8');
const START = SOURCE.indexOf('data-topbar-fit>') + 'data-topbar-fit>'.length;
const SCRIPT = SOURCE.slice(START, SOURCE.indexOf('</script>', START));

/**
 * Builds a bar whose search box is as wide as `widths` says for the number of steps taken, and
 * whose width a count may change by `extra`. It holds the three-dot button, with the names the
 * server gives it for a bar that folded only the idle alerts and for one that folded them all.
 *
 * @param {number[]} widths the search box's width after 0, 1, ... 8 steps
 */
function bar(widths) {
    document.body.innerHTML = '<header class="topbar"><div class="top-search-shell"></div>'
        + '<div class="topbar-actions"><a id="alert" hidden>Matches</a>'
        + '<button type="button" class="topbar-more-btn" data-tooltip="More Pages" aria-label="More Pages"'
        + ' data-tooltip-idle="More Pages" data-name-idle="More Pages"'
        + ' data-tooltip-all="More Pages&#10;Staged Files, 3 waiting" data-name-all="More Pages: Staged Files, 3 waiting"></button>'
        + '</div></header>';
    const header = document.querySelector('header');
    const shell = header.querySelector('.top-search-shell');
    /** @type {{extra: number, taking: () => number}} `taking` is what else takes room at the moment. */
    const state = {extra: 0, taking: () => 0};
    Object.defineProperty(shell, 'clientWidth', {
        get() {
            const taken = (header.getAttribute('data-fit-steps') || '').split(' ').filter(Boolean).length;
            return widths[taken] - state.extra - state.taking();
        },
    });

    return {header, state};
}

function run() {
    new Function(SCRIPT)();
}

const steps = (header) => header.getAttribute('data-fit-steps');

describe('the top bar fit', () => {
    afterEach(() => {
        document.documentElement.className = '';
        document.body.innerHTML = '';
    });

    it('takes no step while the search box has its room', () => {
        const {header} = bar([568, 600, 620, 640, 660, 680, 700, 720]);
        run();
        expect(steps(header)).toBe('');
    });

    it('takes the steps in order and keeps the first that leaves the search box 340 pixels', () => {
        const {header} = bar([0, 120, 250, 345, 400, 450, 500, 550]);
        run();
        expect(steps(header)).toBe('idle-folded alert-icons mark-icons');
    });

    it('needs 280 pixels in the desktop app, whose own buttons take room a browser does not spend', () => {
        document.documentElement.className = 'is-desktop-shell';
        const {header} = bar([0, 120, 290, 345, 400, 450, 500, 550]);
        run();
        expect(steps(header)).toBe('idle-folded alert-icons');
    });

    it('takes every step when nothing leaves the search box its room', () => {
        const {header} = bar([0, 0, 0, 0, 0, 0, 0, 0, 10]);
        run();
        expect(steps(header)).toBe('idle-folded alert-icons mark-icons alerts-folded control-icons brand-mark memory-icon history-keys');
    });

    /**
     * A desktop window 1024 pixels wide with a four-digit count on every alert page left the search
     * box 254 pixels once the memory widget showed its icon alone, and 370 once Back, Forward, and
     * Reload left.
     */
    it('lets Back, Forward, and Reload leave last in the desktop app, whose keys still do what they do', () => {
        document.documentElement.className = 'is-desktop-shell has-app-title-bar';
        const {header} = bar([0, 0, 0, 0, 0, 0, 0, 254, 370]);
        run();
        expect(steps(header)).toBe('idle-folded alert-icons mark-icons alerts-folded control-icons brand-mark memory-icon history-keys');
    });

    /** A count that appears takes room, and the bar measures again before the next paint. */
    it('measures again when an alert appears, and again when it leaves', async () => {
        const {header, state} = bar([400, 420, 440, 460, 480, 500, 520, 540]);
        run();
        expect(steps(header)).toBe('');

        state.extra = 90;
        header.querySelector('#alert').hidden = false;
        await Promise.resolve();
        expect(steps(header)).toBe('idle-folded alert-icons');

        state.extra = 0;
        header.querySelector('#alert').hidden = true;
        await Promise.resolve();
        expect(steps(header), 'the room comes back, so the names do').toBe('');
    });

    it('measures again when a count is rewritten', async () => {
        const {header, state} = bar([400, 420, 440, 460, 480, 500, 520, 540]);
        const alert = header.querySelector('#alert');
        alert.hidden = false;
        run();
        expect(steps(header)).toBe('');

        state.extra = 70;
        alert.textContent = 'Matches 2,516';
        await Promise.resolve();
        expect(steps(header)).toBe('idle-folded');
    });

    it('measures again when the desktop app marks the page', async () => {
        const {header} = bar([300, 320, 340, 360, 380, 400, 420, 440]);
        run();
        expect(steps(header)).toBe('idle-folded alert-icons');

        document.documentElement.classList.add('is-desktop-shell');
        await Promise.resolve();
        expect(steps(header)).toBe('');
    });

    /**
     * The three-dot button names what waits among the alerts folded into it, which are none while
     * only the idle ones are folded and all of them from the step that folds every alert.
     */
    it('names the three-dot button by what waits among the alerts it holds', () => {
        const more = () => document.querySelector('.topbar-more-btn');

        bar([0, 345, 400, 450, 500, 550, 600, 650]);
        run();
        expect(more().getAttribute('data-tooltip')).toBe('More Pages');
        expect(more().getAttribute('aria-label')).toBe('More Pages');

        const {header} = bar([0, 0, 0, 0, 345, 400, 450, 500]);
        run();
        expect(steps(header)).toBe('idle-folded alert-icons mark-icons alerts-folded');
        expect(more().getAttribute('data-tooltip')).toBe('More Pages\nStaged Files, 3 waiting');
        expect(more().getAttribute('aria-label')).toBe('More Pages: Staged Files, 3 waiting');
    });

    /** A refresh of the alerts gives the button the server's name again, and the bar puts its own back. */
    it('names the button again when a refresh puts back the name the server gave', async () => {
        bar([0, 0, 0, 0, 345, 400, 450, 500]);
        run();
        const more = document.querySelector('.topbar-more-btn');

        more.setAttribute('data-tooltip', 'More Pages');
        more.setAttribute('aria-label', 'More Pages');
        await Promise.resolve();

        expect(more.getAttribute('data-tooltip')).toBe('More Pages\nStaged Files, 3 waiting');
        expect(more.getAttribute('aria-label')).toBe('More Pages: Staged Files, 3 waiting');
    });

    /**
     * Tasks shows its name always and its count while tasks run, and the fit reckons the count's
     * room as if it showed, so a task starting or ending never changes the step the bar is at.
     */
    it('reckons the room of the Tasks count as if it showed, so a task starting or ending keeps the step', async () => {
        const {header, state} = bar([370, 400, 420, 440, 460, 480, 500, 520]);
        header.querySelector('.topbar-actions').insertAdjacentHTML('beforeend', '<a class="topbar-tasks-btn"><span class="topbar-task-count" hidden></span><span class="topbar-btn-label">Tasks</span></a>');
        const count = header.querySelector('.topbar-task-count');
        // The count takes 40 pixels where it is laid out: while it shows, and while the bar
        // measures with it held in place.
        state.taking = () => (!count.hidden || header.classList.contains('is-fitting') ? 40 : 0);
        run();
        expect(steps(header), 'the hidden count is reckoned, so the search box is 330 pixels').toBe('idle-folded');
        expect(header.classList.contains('is-fitting'), 'the bar measures with the count held in place only while it measures').toBe(false);

        count.hidden = false;
        count.textContent = '1';
        await Promise.resolve();
        expect(steps(header), 'a task that starts keeps the step').toBe('idle-folded');

        count.hidden = true;
        count.textContent = '';
        await Promise.resolve();
        expect(steps(header), 'a task that ends keeps the step').toBe('idle-folded');
    });

    it('does nothing on a page with no bar', () => {
        document.body.innerHTML = '<main></main>';
        expect(() => run()).not.toThrow();
    });
});
