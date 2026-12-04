/**
 * Tests for log-pane.js, the log pane the task log and Settings → Logs draw into.
 *
 * Mirrors: web/assets/js/app/log-pane.js
 */

import {afterEach, describe, expect, it} from 'vitest';
import {createLogPane} from 'app/log-pane';

afterEach(() => {
    document.body.replaceChildren();
});

function pane() {
    document.body.innerHTML = '<div id="pane"></div><button id="jump" hidden></button>';
    return /** @type {HTMLElement} */ (document.getElementById('pane'));
}

const line = (level, text) => ({text: `[${level}] 2026-10-08 16:19:36.812 -07:00: ${text}`, level});

describe('createLogPane', () => {
    it('draws each record as a line with its level class and the time apart', () => {
        const el = pane();
        createLogPane(el).append([line('INFO', 'one'), line('ERROR', 'two'), {text: '  at Foo.php:12', level: 'ERROR'}]);

        expect([...el.children].map((child) => child.className)).toEqual([
            'log-pane-line log-pane-line--info', 'log-pane-line log-pane-line--error', 'log-pane-line log-pane-line--error',
        ]);
        expect(el.children[0].querySelector('.log-pane-time').textContent).toBe('2026-10-08 16:19:36.812 -07:00: ');
        expect(el.children[2].querySelector('.log-pane-time')).toBeNull();
    });

    it('keeps the script tag of an app log line when the time is hidden', () => {
        const el = pane();
        const view = createLogPane(el);
        view.append([{text: '[DEBUG] 2026-10-08 16:18:16.986 -07:00 [library-scan:54504]: [MainDatabase] Opening', level: 'DEBUG'}]);
        view.setHideTimes(true);

        expect(view.text()).toBe('[DEBUG] [library-scan:54504]: [MainDatabase] Opening');
    });

    it('treats markup in a message as text', () => {
        const el = pane();
        createLogPane(el).append([line('INFO', '<b>bold</b>')]);

        expect(el.querySelector('b')).toBeNull();
        expect(el.textContent).toContain('<b>bold</b>');
    });

    it('filters by level and text, including lines added later, and never hides a notice', () => {
        const el = pane();
        const view = createLogPane(el);
        view.append([line('DEBUG', 'detail'), line('WARNING', 'careful'), line('INFO', 'Careful again')]);
        view.notice('Log file rotated.');
        view.setFilters({min: 'INFO', needle: ' careful '});
        view.append([line('ERROR', 'not it'), line('ERROR', 'careful too')]);

        expect([...el.children].map((child) => child.hidden)).toEqual([true, false, false, false, true, false]);
        expect(view.text()).toBe([
            '[WARNING] 2026-10-08 16:19:36.812 -07:00: careful',
            '[INFO] 2026-10-08 16:19:36.812 -07:00: Careful again',
            'Log file rotated.',
            '[ERROR] 2026-10-08 16:19:36.812 -07:00: careful too',
        ].join('\n'));
    });

    it('drops the oldest lines past the bound behind one notice', () => {
        const el = pane();
        const view = createLogPane(el, {maxLines: 3});
        view.append([line('INFO', '1'), line('INFO', '2'), line('INFO', '3')]);
        expect(el.querySelector('.log-pane-notice')).toBeNull();

        view.append([line('INFO', '4')]);
        view.append([line('INFO', '5'), line('INFO', '6')]);

        expect(el.querySelectorAll('.log-pane-notice')).toHaveLength(1);
        expect(el.firstElementChild.textContent).toBe('Older lines are no longer shown.');
        expect([...el.querySelectorAll('.log-pane-line')].map((child) => child.textContent.slice(-1))).toEqual(['5', '6']);
    });

    it('keeps every line when the bound is lifted', () => {
        const el = pane();
        const view = createLogPane(el, {maxLines: 2});
        view.setMaxLines(Infinity);
        view.replace([line('INFO', '1'), line('INFO', '2'), line('INFO', '3')]);

        expect(el.querySelectorAll('.log-pane-line')).toHaveLength(3);
        expect(el.querySelector('.log-pane-notice')).toBeNull();
    });

    it('follows the end until scrolled up, then shows the jump button', () => {
        const el = pane();
        const jump = document.getElementById('jump');
        Object.defineProperty(el, 'scrollHeight', {value: 2000, configurable: true});
        Object.defineProperty(el, 'clientHeight', {value: 300, configurable: true});
        const view = createLogPane(el, {jump});

        view.append([line('INFO', 'one')]);
        expect(el.scrollTop).toBe(2000);

        el.scrollTop = 100;
        el.dispatchEvent(new Event('scroll'));
        view.append([line('INFO', 'two')]);
        expect(view.isPinned()).toBe(false);
        expect(el.scrollTop).toBe(100);
        expect(jump.hidden).toBe(false);

        jump.click();
        expect(el.scrollTop).toBe(2000);
        expect(jump.hidden).toBe(true);
        expect(view.isPinned()).toBe(true);
    });

    it('stops listening once disposed', () => {
        const el = pane();
        const jump = document.getElementById('jump');
        const view = createLogPane(el, {jump});
        view.dispose();
        el.scrollTop = 0;
        Object.defineProperty(el, 'scrollHeight', {value: 2000, configurable: true});
        el.dispatchEvent(new Event('scroll'));

        expect(view.isPinned()).toBe(true);
    });
});
