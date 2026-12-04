/**
 * Tests for task-dashboard-choices.js.
 *
 * Mirrors: web/assets/js/app/task-dashboard-choices.js
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import 'app/task-dashboard-choices';

const RANGE_KEY = 'task_dashboard_date_range';
const KIND_KEY = 'task_dashboard_kind';

/** What htmx sends for an element, after every listener had its say. */
function parametersOf(element) {
    const parameters = {};
    element.dispatchEvent(new CustomEvent('htmx:configRequest', {
        bubbles: true,
        detail: {elt: element, verb: 'get', path: '/partials/task-dashboard', parameters},
    }));

    return parameters;
}

function shell(remembers = true) {
    document.body.innerHTML = `<div id="task-activity-content"${remembers ? ' data-task-dashboard-remembered' : ''}></div>`;

    return document.getElementById('task-activity-content');
}

/** The loaded dashboard's controls, as task-dashboard-content.php draws them. */
function controls() {
    document.body.innerHTML = `
        <div id="task-activity-content">
            <input type="radio" name="date_range" value="day" data-action-change="task-dashboard.remember">
            <input type="radio" name="date_range" value="month" data-action-change="task-dashboard.remember" checked>
            <input type="radio" name="kind" value="all" data-action-change="task-dashboard.remember" checked>
            <input type="radio" name="kind" value="user" data-action-change="task-dashboard.remember">
            <input type="radio" name="kind" value="system" data-action-change="task-dashboard.remember">
            <input type="radio" name="status" value="failed">
            <input type="search" name="search" value="">
            <div id="td-history-results"></div>
        </div>`;
}

/** Presses one of the task kind buttons. */
function pickKind(value) {
    document.querySelector(`[name="kind"][value="${value}"]`).click();
}

beforeAll(() => installActionDelegation());
beforeEach(() => localStorage.clear());
afterEach(() => {
    vi.restoreAllMocks();
    document.body.innerHTML = '';
});

describe('the first request of a plain visit', () => {
    it('names nothing while this browser remembers nothing', () => {
        expect(parametersOf(shell())).toEqual({});
    });

    it('names the remembered range and kind, and nothing else', () => {
        localStorage.setItem(RANGE_KEY, 'day');
        localStorage.setItem(KIND_KEY, 'user');

        expect(parametersOf(shell())).toEqual({date_range: 'day', kind: 'user'});
    });

    it('opens as a first visit does when the browser refuses storage', () => {
        vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
            throw new Error('refused');
        });

        expect(parametersOf(shell())).toEqual({});
    });
});

describe('a request that is no plain visit', () => {
    beforeEach(() => {
        localStorage.setItem(RANGE_KEY, 'day');
        localStorage.setItem(KIND_KEY, 'user');
    });

    it('leaves a link as it names itself', () => {
        expect(parametersOf(shell(false))).toEqual({});
    });

    it('leaves a live reload with the page as it stands', () => {
        controls();

        expect(parametersOf(document.getElementById('td-history-results'))).toEqual({});
    });

    it('remembers nothing new', () => {
        parametersOf(shell(false));
        controls();
        parametersOf(document.getElementById('td-history-results'));

        expect(localStorage.getItem(RANGE_KEY)).toBe('day');
        expect(localStorage.getItem(KIND_KEY)).toBe('user');
    });
});

describe('a pick', () => {
    beforeEach(controls);

    it('remembers the range alone', () => {
        document.querySelector('[value="day"]').click();

        expect(localStorage.getItem(RANGE_KEY)).toBe('day');
        expect(localStorage.getItem(KIND_KEY)).toBeNull();
    });

    it('remembers the kind alone, and All Tasks again', () => {
        pickKind('user');
        expect(localStorage.getItem(KIND_KEY)).toBe('user');

        pickKind('all');
        expect(localStorage.getItem(KIND_KEY)).toBe('all');
        expect(localStorage.getItem(RANGE_KEY)).toBeNull();
    });

    it('remembers no status and no search', () => {
        document.querySelector('[name="status"]').click();
        const search = document.querySelector('[name="search"]');
        search.value = 'scan';
        search.dispatchEvent(new Event('change', {bubbles: true}));

        expect(localStorage.length).toBe(0);
    });

    it('still works when the browser refuses storage', () => {
        vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
            throw new Error('refused');
        });
        const failed = vi.fn();
        window.addEventListener('error', failed);

        document.querySelector('[value="day"]').click();

        expect(failed).not.toHaveBeenCalled();
        window.removeEventListener('error', failed);
    });
});

describe('the Active Now switch', () => {
    const ACTIVE_NOW_KEY = 'task_dashboard_active_now';

    /** The page head's switch and the loaded dashboard, as the panel and the content draw them. */
    function page() {
        document.body.innerHTML = `
            <input type="checkbox" role="switch" id="td-active-now-switch" checked
                   data-action-change="task-dashboard.active-now" data-on-mount="task-dashboard.active-now-mount">
            <div id="task-activity-content">
                <input type="hidden" name="active_now" value="on">
                <div id="td-active-results"></div>
            </div>`;

        return /** @type {HTMLInputElement} */ (document.getElementById('td-active-now-switch'));
    }

    it('asks for Active Now turned off in the first request, also of a link that names runs', () => {
        localStorage.setItem(ACTIVE_NOW_KEY, 'off');

        expect(parametersOf(shell())).toEqual({active_now: 'off'});
        expect(parametersOf(shell(false))).toEqual({active_now: 'off'});
    });

    it('turned off, remembers it, carries it in the dashboard field, and reads Active Now again', () => {
        const switchInput = page();
        window.htmx = {trigger: vi.fn()};

        switchInput.click();

        expect(localStorage.getItem(ACTIVE_NOW_KEY)).toBe('off');
        expect(/** @type {HTMLInputElement} */ (document.querySelector('[name="active_now"]')).value).toBe('off');
        expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById('td-active-results'), 'refresh');
        delete window.htmx;
    });

    it('turned on again, remembers that too', () => {
        localStorage.setItem(ACTIVE_NOW_KEY, 'off');
        const switchInput = page();
        switchInput.checked = false;
        window.htmx = {trigger: vi.fn()};

        switchInput.click();

        expect(localStorage.getItem(ACTIVE_NOW_KEY)).toBe('on');
        expect(/** @type {HTMLInputElement} */ (document.querySelector('[name="active_now"]')).value).toBe('on');
        delete window.htmx;
    });
});
