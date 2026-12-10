/**
 * Tests for settings-bundle.js, the Export Settings and Import Settings dialogs on Settings → Backups.
 *
 * Mirrors: web/assets/js/app/settings-bundle.js
 */

import {execFileSync} from 'node:child_process';
import {resolve} from 'node:path';
import {afterEach, describe, expect, it, vi} from 'vitest';
import {loadOnce} from './support/load-once.js';
import {
    afterImportNote,
    applyImportScope,
    applyLeftOut,
    countBundle,
    describeBundle,
    describeCounts,
    downloadSealed,
    exportQuery,
    extractError,
    inspectBundle,
    openImportReport,
    passwordProblem,
    refreshExportPreview,
    sealedImportNote,
    selectedGroups,
    selectedSealedGroups,
} from 'app/settings-bundle';

/** The export dialog's scope checkboxes, as rendered by settings-bundle-modals.php. */
function mountExportDialog(checked = ['settings', 'task_presets']) {
    const boxes = ['settings', 'task_presets', 'schedules', 'triggers', 'ui_presets', 'tags']
        .map((group) => `<input type="checkbox" name="groups[]" value="${group}"${checked.includes(group) ? ' checked' : ''}>`)
        .join('');
    document.body.innerHTML = `
        <div id="settings-bundle-export-modal">
            ${boxes}
            <textarea id="settings-bundle-export-json"></textarea>
            <div data-bundle-message></div>
        </div>
    `;
}

/**
 * The Settings bundle dialogs as the server renders them, rendered once. A PHP process for each
 * test took most of a test's time limit when two whole suites ran at once.
 */
const MODALS_MARKUP = execFileSync('php', [resolve('tests/Support/Web/SettingsBundleModalsMarkup.php')], {encoding: 'utf8'});

// The first test would load these modules cold inside its time limit. See support/load-once.
await loadOnce(() => import('app/settings-bundle'));

describe('selectedGroups()', () => {
    it('reads only the checked boxes', () => {
        mountExportDialog(['settings', 'schedules']);
        expect(selectedGroups()).toEqual(['settings', 'schedules']);
    });

    it('returns nothing when the dialog is not on the page', () => {
        document.body.innerHTML = '';
        expect(selectedGroups()).toEqual([]);
    });
});

describe('exportQuery()', () => {
    it('comma-joins the scope so the URL stays readable', () => {
        mountExportDialog(['settings', 'ui_presets']);
        expect(exportQuery()).toBe('?groups=settings%2Cui_presets');
    });

    it('sends no scope at all when nothing is checked, rather than an empty one', () => {
        // An empty `groups=` would read as "no groups" server-side; omitting the parameter
        // is what makes the endpoint fall back to its documented default set.
        mountExportDialog([]);
        expect(exportQuery()).toBe('');
    });
});

describe('extractError()', () => {
    it('surfaces the structured error returned by the export endpoint', () => {
        expect(extractError(JSON.stringify({ok: false, error: {code: 'settings_export_failed', message: 'Settings could not be read', meta: {}}})))
            .toBe('Settings could not be read');
    });

    it('surfaces the API error message', () => {
        expect(extractError('{"ok":false,"error":"Settings could not be read"}'))
            .toBe('Settings could not be read');
    });

    it('falls back to a generic message rather than showing a raw HTML error page', () => {
        expect(extractError('<html><body>500</body></html>')).toBe('The export failed.');
    });
});

describe('refreshExportPreview()', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    /** A fetch stub whose response body resolves only when the test says so. */
    function deferredFetch(body) {
        let release;
        const gate = new Promise((resolve) => {
            release = resolve;
        });
        const call = vi.fn(() => Promise.resolve({
            ok: true,
            json: () => gate.then(() => JSON.parse(body)),
        }));
        return {call, release: () => release()};
    }

    it('drops a stale response that arrives after a newer scope was requested', async () => {
        mountExportDialog(['settings']);
        const first = deferredFetch('{"stale":true}');
        const second = deferredFetch('{"fresh":true}');

        vi.stubGlobal('fetch', first.call);
        const firstRun = refreshExportPreview();

        vi.stubGlobal('fetch', second.call);
        const secondRun = refreshExportPreview();

        // The newer response lands first; the older one straggles in afterwards. The
        // out-of-order arrival that, unguarded, leaves the slowest scope on screen.
        second.release();
        await secondRun;
        first.release();
        await firstRun;

        const output = document.getElementById('settings-bundle-export-json');
        expect(output.value).toBe(JSON.stringify({fresh: true}, null, 2));
    });

    it('does not let a straggling response refill a preview the user has since emptied', async () => {
        mountExportDialog(['settings']);
        const slow = deferredFetch('{"old_scope":true}');
        vi.stubGlobal('fetch', slow.call);
        const run = refreshExportPreview();

        // Uncheck everything while the fetch is in flight: the preview clears, and the
        // straggler must not put the old scope back.
        document.querySelector("input[name='groups[]'][value='settings']").checked = false;
        await refreshExportPreview();
        slow.release();
        await run;

        expect(document.getElementById('settings-bundle-export-json').value).toBe('');
    });
});

describe('describeBundle()', () => {
    it('says nothing about an empty box', () => {
        expect(describeBundle('   ')).toBe('');
    });

    it('reports invalid JSON while the user is still typing', () => {
        expect(describeBundle('{"version":')).toBe('This is not valid JSON yet.');
    });

    it('counts each group the bundle carries', () => {
        const bundle = JSON.stringify({
            version: 2,
            settings: [{key: 'a'}, {key: 'b'}],
            schedules: [{schedule_name: 'Nightly'}],
            ui_presets: [],
        });
        expect(describeBundle(bundle)).toBe('Contains 2 settings, 1 schedule.');
    });

    it('mentions title tags when the bundle carries them', () => {
        const bundle = JSON.stringify({version: 2, tags: {version: 2, tags: []}});
        expect(describeBundle(bundle)).toBe('Contains title tags.');
    });

    /**
     * The config group rewrites config.json, so "this file also carries libraries and
     * connections" is the one thing the reader most needs before pressing Import, and the
     * count is not a row length like every other group, so it has its own branch to get wrong.
     */
    it('counts libraries and connections, and says the keys are not in there', () => {
        const bundle = JSON.stringify({
            version: 2,
            config: {
                libraries: [{id: 'films'}, {id: 'shows'}],
                connections: [{id: 'sonarr_main'}],
            },
        });
        expect(describeBundle(bundle)).toBe('Contains 2 libraries, 1 connection.');
    });

    /**
     * A config section holding only `global` still rewrites Tabularr preferences on import, so
     * calling it "nothing this app can import" was wrong, and it made the import scope
     * picker offer no checkbox for a group the server would then report as deliberately
     * left out.
     */
    it('names a config section that carries only preferences', () => {
        const bundle = JSON.stringify({version: 2, config: {global: {skip_hidden: true}}});
        expect(describeBundle(bundle)).toBe('Contains Tabularr preferences.');
    });

    it('says nothing about an empty config section', () => {
        expect(describeBundle('{"version":2,"config":{}}'))
            .toBe('This file carries nothing to import.');
    });

    /**
     * A version 1 bundle spells its task presets `presets` or `schedules`, and in that
     * format `schedules` never meant schedules. Counting it as one here would promise the
     * user something the import will not deliver.
     */
    it('reads a version 1 bundle task presets under either legacy spelling', () => {
        const viaPresets = JSON.stringify({version: 1, presets: [{preset_name: 'A'}, {preset_name: 'B'}]});
        expect(describeBundle(viaPresets)).toBe('Contains 2 task presets.');

        const viaSchedules = JSON.stringify({version: 1, schedules: [{preset_name: 'A'}]});
        expect(describeBundle(viaSchedules)).toBe('Contains 1 task preset.');
    });

    it('counts schedules as schedules in a version 2 bundle', () => {
        const bundle = JSON.stringify({version: 2, schedules: [{schedule_name: 'Nightly'}]});
        expect(describeBundle(bundle)).toBe('Contains 1 schedule.');
    });

    it('counts triggers in a version 6 bundle', () => {
        const bundle = JSON.stringify({version: 6, triggers: [{name: 'Bazarr cleans'}, {name: 'Sonarr remux'}]});
        expect(describeBundle(bundle)).toBe('Contains 2 triggers.');
    });

    it('warns when a valid JSON file carries nothing importable', () => {
        expect(describeBundle('{"version":2}')).toBe('This file carries nothing to import.');
        expect(describeBundle('[1,2,3]')).toBe('This file carries nothing to import.');
    });
});

describe('inspectBundle()', () => {
    it('names each group the bundle actually carries', () => {
        const bundle = JSON.stringify({
            version: 2,
            settings: [{key: 'a'}],
            ui_presets: [],
            tags: {version: 2},
        });
        // `ui_presets` is an EMPTY array. Present as a key, but with nothing to import.
        // Offering it as a checkable group would promise a row count of zero.
        expect(Object.keys(inspectBundle(bundle).groups).sort()).toEqual(['settings', 'tags']);
    });

    /**
     * In a v1 file `schedules` holds task presets. A picker that offered "Schedules" for
     * such a file would send back a scope the server correctly finds nothing under, and the
     * user would be told their schedules did not import. When the file never had any.
     */
    it('attributes a version 1 bundle schedules key to task presets, not to schedules', () => {
        const bundle = JSON.stringify({version: 1, schedules: [{preset_name: 'A'}]});
        expect(Object.keys(inspectBundle(bundle).groups)).toEqual(['task_presets']);
    });

    it('reports unreadable input rather than pretending it carries nothing', () => {
        expect(inspectBundle('{"version":').ok).toBe(false);
        expect(inspectBundle('   ')).toEqual({ok: false, error: '', sealed: false, groups: {}});
    });

    /** An encrypted file is unreadable before its password, so it offers no groups to pick. */
    it('recognizes an encrypted file and offers no groups', () => {
        const sealed = JSON.stringify({version: 11, encryption: {format: 'tabularr-settings-sealed-1'}, ciphertext: 'AAAA'});
        expect(inspectBundle(sealed)).toEqual({ok: true, error: '', sealed: true, groups: {}});
        expect(describeBundle(sealed)).toContain('This file is encrypted');
    });
});

describe('passwordProblem()', () => {
    it('asks for twelve characters and two matching entries', () => {
        expect(passwordProblem('short', 'short')).toContain('at least 12 characters');
        expect(passwordProblem('elevenchars', 'elevenchars')).toContain('at least 12 characters');
        expect(passwordProblem('twelve chars', 'twelve chars')).toBe('');
        expect(passwordProblem('long enough password', 'long enough passworD')).toBe('The two passwords differ.');
        expect(passwordProblem('long enough password', 'long enough password')).toBe('');
    });

    it('counts characters as the server does, so an emoji is one', () => {
        const sixEmoji = '\u{1F512}'.repeat(6);
        const twelveEmoji = '\u{1F512}'.repeat(12);
        expect(sixEmoji.length).toBe(12);
        expect(passwordProblem(sixEmoji, sixEmoji)).toContain('at least 12 characters');
        expect(passwordProblem(twelveEmoji, twelveEmoji)).toBe('');
    });
});

describe('downloadSealed()', () => {
    function mountSealedDialog(password, confirm) {
        document.body.innerHTML = `
            <div id="settings-bundle-export-modal">
                <input type="checkbox" name="groups[]" value="config" checked>
                <input type="checkbox" name="sealed[]" value="secrets" checked>
                <input type="password" id="settings-bundle-export-password" value="${password}">
                <input type="password" id="settings-bundle-export-password-confirm" value="${confirm}">
                <div data-bundle-message></div>
            </div>
        `;
    }

    afterEach(() => {
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('posts the scope and password and saves the answer under its own name', async () => {
        mountSealedDialog('long enough password', 'long enough password');
        const fetchMock = vi.fn().mockResolvedValue(new Response('{"version":11}', {
            status: 200,
            headers: {'Content-Disposition': 'attachment; filename="tabularr-settings-1-encrypted.json"'},
        }));
        vi.stubGlobal('fetch', fetchMock);
        URL.createObjectURL = vi.fn(() => 'blob:x');
        URL.revokeObjectURL = vi.fn();
        const clicked = [];
        vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function () {
            clicked.push(this.download);
        });

        await downloadSealed();

        const [url, init] = fetchMock.mock.calls[0];
        expect(url).toBe('/ui/settings/export');
        expect(init.method).toBe('POST');
        expect(init.body.getAll('groups[]')).toEqual(['config']);
        expect(init.body.getAll('sealed[]')).toEqual(['secrets']);
        expect(init.body.get('password')).toBe('long enough password');
        expect(clicked).toEqual(['tabularr-settings-1-encrypted.json']);
    });

    it('sends the current password when the dialog asks for it', async () => {
        mountSealedDialog('long enough password', 'long enough password');
        document.getElementById('settings-bundle-export-modal').insertAdjacentHTML(
            'beforeend',
            '<input type="password" id="settings-bundle-export-current-password" value="sign-in password">',
        );
        const fetchMock = vi.fn().mockResolvedValue(new Response('{"ok":false,"error":"x"}', {status: 403}));
        vi.stubGlobal('fetch', fetchMock);

        await downloadSealed();

        expect(fetchMock.mock.calls[0][1].body.get('current_password')).toBe('sign-in password');
    });

    it('sends nothing while the passwords differ', async () => {
        mountSealedDialog('long enough password', 'different!');
        const fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);

        await downloadSealed();

        expect(fetchMock).not.toHaveBeenCalled();
        expect(document.querySelector('[data-bundle-message]').textContent).toContain('The two passwords differ.');
    });
});

describe('selectedSealedGroups()', () => {
    it('reads only the checked sealed groups', () => {
        document.body.innerHTML = `
            <div id="settings-bundle-export-modal">
                <input type="checkbox" name="groups[]" value="settings" checked>
                <input type="checkbox" name="sealed[]" value="secrets" checked>
                <input type="checkbox" name="sealed[]" value="machine">
            </div>
        `;
        expect(selectedSealedGroups()).toEqual(['secrets']);
        expect(selectedGroups()).toEqual(['settings']);
    });
});

describe('a file the server reads another way', () => {
    it('counts what a data envelope holds, as the import applies it', () => {
        const json = JSON.stringify({data: {version: 13, task_presets: [{preset_name: 'a'}]}});
        expect(Object.keys(inspectBundle(json).groups)).toEqual(['task_presets']);
    });

    it('reads a sealed file inside a data envelope as sealed', () => {
        const json = JSON.stringify({data: {encryption: {format: 'x'}, ciphertext: 'y'}});
        expect(inspectBundle(json).sealed).toBe(true);
    });

    it('reads a file with a version at its top as it stands', () => {
        const json = JSON.stringify({version: 13, data: {task_presets: [{preset_name: 'a'}]}});
        expect(inspectBundle(json).groups).toEqual({});
    });
});

describe('applyImportScope()', () => {
    /** The import dialog's scope picker, as rendered by settings-bundle-modals.php. */
    function mountImportDialog() {
        const options = ['settings', 'task_presets', 'schedules', 'ui_presets', 'tags', 'config']
            .map((group) => `
                <label class="choice-card">
                    <input type="checkbox" name="groups[]" value="${group}" checked>
                    <span class="choice-card__body"><small data-bundle-group-count></small></span>
                </label>`)
            .join('');
        document.body.innerHTML = `
            <div id="settings-bundle-import-modal">
                <div class="field" id="settings-bundle-import-scope" hidden>${options}</div>
                <button id="settings-bundle-import-submit"></button>
            </div>
        `;
    }

    /** @param {string} group */
    function box(group) {
        return document.querySelector(`#settings-bundle-import-scope input[value='${group}']`);
    }

    it('disables Import for a file that carries nothing it can show', () => {
        mountImportDialog();
        const submit = /** @type {HTMLButtonElement} */ (document.getElementById('settings-bundle-import-submit'));
        applyImportScope({}, false, true);
        expect(submit.disabled).toBe(true);
        applyImportScope({settings: '2 settings'}, false, true);
        expect(submit.disabled).toBe(false);
        applyImportScope({}, true, true);
        expect(submit.disabled).toBe(false);
    });

    it('stays hidden until there is something to scope', () => {
        mountImportDialog();
        applyImportScope({});
        expect(document.getElementById('settings-bundle-import-scope').hidden).toBe(true);
    });

    /**
     * A disabled checkbox does not post, so this is what stops the browser from sending a
     * scope naming a group the file does not have. The narrowing is enforced, not merely
     * displayed.
     */
    it('disables and unchecks every group the file does not carry', () => {
        mountImportDialog();
        applyImportScope({settings: '2 settings', tags: 'title tags'});

        expect(document.getElementById('settings-bundle-import-scope').hidden).toBe(false);
        expect(box('settings').disabled).toBe(false);
        expect(box('settings').checked).toBe(true);
        expect(box('schedules').disabled).toBe(true);
        expect(box('schedules').checked).toBe(false);
    });

    it('says what the file has for a group, and says when it has nothing', () => {
        mountImportDialog();
        applyImportScope({settings: '2 settings'});

        const label = (group) => box(group).closest('.choice-card')
            .querySelector('[data-bundle-group-count]').textContent;
        // Bare, because it is rendered as a pill of its own. "This file has 2 settings."
        // buried the figure in a third sentence of prose.
        expect(label('settings')).toBe('2 settings');
        // Named rather than hidden: "Title tags, not in this file" answers the question a
        // missing row leaves the reader holding.
        expect(label('tags')).toBe('Not in this file');
    });

    /**
     * The pill is only meaningful once a bundle has been parsed. Before that the whole
     * picker is hidden, and it has to be hidden by the ATTRIBUTE, because `.field` sets
     * `display: flex`, which beat the UA's `[hidden] { display: none }` on source order and
     * left every group announcing "Not in this file" against an empty textarea.
     */
    it('leaves nothing to read in the count pill before a bundle is loaded', () => {
        mountImportDialog();
        applyImportScope({});

        const pills = document.querySelectorAll('[data-bundle-group-count]');
        pills.forEach((pill) => expect(pill.textContent).toBe(''));
    });

    it('leaves a group the user unchecked unchecked when the same file is re-read', () => {
        // This runs on every keystroke in the textarea; re-checking would make the picker
        // impossible to use.
        mountImportDialog();
        applyImportScope({settings: '2 settings', tags: 'title tags'});
        box('tags').checked = false;

        applyImportScope({settings: '2 settings', tags: 'title tags'});

        expect(box('tags').checked).toBe(false);
    });

    it('dims the card of a group the file lacks, and only while it lacks it', () => {
        mountImportDialog();
        const card = (group) => box(group).closest('.choice-card');
        applyImportScope({settings: '2 settings'});
        expect(card('tags').classList.contains('is-unavailable')).toBe(true);
        expect(card('settings').classList.contains('is-unavailable')).toBe(false);

        applyImportScope({settings: '2 settings', tags: 'title tags'});

        expect(card('tags').classList.contains('is-unavailable')).toBe(false);
    });

    it('re-checks a group that becomes available again, because a different file was loaded', () => {
        mountImportDialog();
        applyImportScope({settings: '2 settings'});
        expect(box('tags').checked).toBe(false);

        applyImportScope({settings: '2 settings', tags: 'title tags'});

        expect(box('tags').checked).toBe(true);
    });

    it('cannot be submitted with nothing checked', () => {
        mountImportDialog();
        applyImportScope({settings: '2 settings'});
        expect(document.getElementById('settings-bundle-import-submit').disabled).toBe(false);

        box('settings').checked = false;
        applyImportScope({settings: '2 settings'});

        expect(document.getElementById('settings-bundle-import-submit').disabled).toBe(true);
    });

    it('does not disable Import merely because no bundle has been pasted yet', () => {
        mountImportDialog();
        applyImportScope({});
        expect(document.getElementById('settings-bundle-import-submit').disabled).toBe(false);
    });
});

describe('openImportReport()', () => {
    /** @type {import('vitest').Mock} */
    let reload;

    /** jsdom's Location is unforgeable, so the whole object is replaced for the test. */
    function stubReload() {
        reload = vi.fn();
        const location = {...window.location, reload};
        Object.defineProperty(window, 'location', {configurable: true, value: location});
    }

    function mountReport() {
        document.body.innerHTML = `
            <div id="import-report-modal" class="modal-backdrop" hidden>
                <div class="modal-content">
                    <button class="modal-close" data-import-report-close>&times;</button>
                    <button class="btn btn--primary" data-import-report-close>Done</button>
                </div>
            </div>
        `;
        return document.getElementById('import-report-modal');
    }

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('opens the report the import brought with it', () => {
        stubReload();
        const modal = mountReport();

        openImportReport();

        expect(modal.hidden).toBe(false);
        expect(reload).not.toHaveBeenCalled();
    });

    /** A changed trigger URL is pasted whole into another app, so it carries this page's address. */
    it('puts this page\'s address in front of each new trigger URL', () => {
        stubReload();
        const modal = mountReport();
        modal.querySelector('.modal-content').insertAdjacentHTML('beforeend',
            '<code data-hook-path="/hooks/triggers/12/bazarr-cleans">/hooks/triggers/12/bazarr-cleans</code>'
            + '<code>/hooks/triggers/9/bazarr-cleans</code>');

        openImportReport();

        const codes = modal.querySelectorAll('code');
        expect(codes[0].textContent).toBe(window.location.origin + '/hooks/triggers/12/bazarr-cleans');
        expect(codes[1].textContent).toBe('/hooks/triggers/9/bazarr-cleans');
    });

    /**
     * The reload used to be an `HX-Refresh` on the import response, which destroyed the
     * report before it could be read. It now belongs to the dialog. So EVERY way out of it
     * has to perform one, or the user is left on a page rendered from the settings that the
     * import replaced.
     */
    it('reloads the page whichever way the report is closed', () => {
        const closers = ['.modal-close', '.btn--primary'];
        closers.forEach((selector) => {
            stubReload();
            const modal = mountReport();
            openImportReport();

            modal.querySelector(selector).click();

            expect(modal.hidden).toBe(true);
            expect(reload).toHaveBeenCalledTimes(1);
        });
    });

    /**
     * A failed import answers a plain error banner, and HTMX counts that 200 as successful,
     * so this runs for it too. Reloading would wipe the message explaining the failure.
     */
    it('does nothing at all when the response carried no report', () => {
        stubReload();
        document.body.innerHTML = '<div id="settings-import-status">Import failed.</div>';

        openImportReport();

        expect(reload).not.toHaveBeenCalled();
        expect(document.getElementById('settings-import-status').textContent).toBe('Import failed.');
    });
});

// The import dialog settles on its own request only

describe('the import dialog closing itself', () => {
    /**
     * Both dialogs mounted, plus a nested hx-* control inside the import form.
     * The shape this form does not have yet, and the one that broke the Settings
     * → Libraries path dialog the moment it grew one.
     *
     * @returns {Promise<{form: HTMLFormElement, nested: HTMLButtonElement, modal: HTMLElement}>}
     */
    async function mountAndInit() {
        document.body.innerHTML = `
            <div id="settings-bundle-export-modal" class="modal-backdrop" hidden>
                <textarea id="settings-bundle-export-json"></textarea>
                <div data-bundle-message></div>
            </div>
            <div id="settings-bundle-import-modal" class="modal-backdrop">
                <form id="settings-bundle-import-form">
                    <textarea id="settings-bundle-import-json"></textarea>
                    <button type="button" id="bundle-inspect-probe">Check this file</button>
                </form>
                <div data-bundle-message></div>
            </div>
        `;
        // Fresh module: bindListeners() latches after its first run.
        vi.resetModules();
        const mod = await import('app/settings-bundle');
        mod.initSettingsBundle();
        return {
            form: /** @type {HTMLFormElement} */ (document.getElementById('settings-bundle-import-form')),
            nested: /** @type {HTMLButtonElement} */ (document.getElementById('bundle-inspect-probe')),
            modal: /** @type {HTMLElement} */ (document.getElementById('settings-bundle-import-modal')),
        };
    }

    /** What HTMX dispatches: on the requesting element, bubbling, elt in detail. */
    function fireAfterRequest(elt) {
        elt.dispatchEvent(new CustomEvent('htmx:afterRequest', {
            bubbles: true,
            detail: {elt, successful: true},
        }));
    }

    it('closes on the form\'s own successful import', async () => {
        const {form, modal} = await mountAndInit();

        fireAfterRequest(form);

        expect(modal.hidden).toBe(true);
    });

    it('stays open when a control inside it makes its own request', async () => {
        const {nested, modal} = await mountAndInit();

        // A clean 200 from something that is not the import. Closing here would
        // also open an import report for an import that never ran.
        fireAfterRequest(nested);

        expect(modal.hidden).toBe(false);
    });
});

// Left Out of This File follows the checked encrypted parts

describe('the export dialog\'s left-out list', () => {
    /** The real dialogs, rendered by the partial, with the module's listeners bound. */
    async function mountRenderedDialogs() {
        document.body.innerHTML = MODALS_MARKUP;
        vi.stubGlobal('fetch', vi.fn(async () => new Response('{"version":11}', {status: 200, headers: {'Content-Type': 'application/json'}})));
        vi.resetModules();
        const mod = await import('app/settings-bundle');
        mod.initSettingsBundle();
        return mod;
    }

    /** The headings of the groups on screen. */
    function visibleHeadings() {
        return Array.from(document.querySelectorAll('#settings-bundle-export-modal .bundle-left-out__group'))
            .filter((group) => !group.hidden)
            .map((group) => group.querySelector('.bundle-left-out__head').textContent.trim());
    }

    /** @param {string} part @param {boolean} checked */
    function checkPart(part, checked) {
        const box = document.querySelector(`#settings-bundle-export-modal input[name='sealed[]'][value='${part}']`);
        box.checked = checked;
        box.dispatchEvent(new Event('change', {bubbles: true}));
    }

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('lists every group for a shareable file', async () => {
        await mountRenderedDialogs();

        expect(visibleHeadings()).toEqual([
            'Secrets adds these',
            "This Machine's Settings adds these",
            'Every installation keeps its own',
        ]);
    });

    it('drops what an encrypted part carries while it is checked, and brings it back when unchecked', async () => {
        await mountRenderedDialogs();

        checkPart('secrets', true);
        expect(visibleHeadings()).toEqual(["This Machine's Settings adds these", 'Every installation keeps its own']);
        expect(document.body.textContent).toContain('Connection API keys');
        expect(document.querySelector('[data-carried-by="secrets"]').hidden).toBe(true);

        checkPart('machine', true);
        expect(visibleHeadings()).toEqual(['Every installation keeps its own']);

        checkPart('secrets', false);
        checkPart('machine', false);
        expect(visibleHeadings()).toHaveLength(3);
    });

    it('swaps the preview and Copy for the warning and the password while an encrypted part is checked', async () => {
        await mountRenderedDialogs();
        const modal = document.getElementById('settings-bundle-export-modal');

        checkPart('machine', true);

        expect(modal.querySelector('[data-bundle-preview]').hidden).toBe(true);
        expect(document.getElementById('settings-bundle-export-copy').hidden).toBe(true);
        expect(modal.querySelector('[data-bundle-sealed-only]').hidden).toBe(false);
        expect(modal.querySelector('[data-bundle-password]').hidden).toBe(false);
        expect(modal.querySelector('[data-bundle-download-label]').textContent).toBe('Download Encrypted File');

        checkPart('machine', false);

        expect(modal.querySelector('[data-bundle-preview]').hidden).toBe(false);
        expect(modal.querySelector('[data-bundle-download-label]').textContent).toBe('Download File');
    });
});

describe('applyLeftOut()', () => {
    it('keeps a group no encrypted part carries', () => {
        document.body.innerHTML = `
            <div id="m">
                <div class="bundle-left-out__group" data-carried-by="secrets"></div>
                <div class="bundle-left-out__group"></div>
            </div>`;
        const modal = document.getElementById('m');

        applyLeftOut(modal, ['secrets', 'machine']);

        const groups = modal.querySelectorAll('.bundle-left-out__group');
        expect(groups[0].hidden).toBe(true);
        expect(groups[1].hidden).toBe(false);
    });
});

describe('afterImportNote()', () => {
    it('names what to enter for each checked part that needs something', () => {
        expect(afterImportNote(['config', 'notifications', 'triggers'])).toBe(
            'This file carries no secrets. After importing, enter the API key of each new connection and switch it on, '
            + 'enter the address of each new notification target and switch it on, and choose a token for each new trigger and switch it on.',
        );
        expect(afterImportNote(['settings', 'triggers'])).toBe('This file carries no secrets. After importing, choose a token for each new trigger and switch it on.');
    });

    it('says nothing when no checked part needs anything', () => {
        expect(afterImportNote(['settings', 'paths', 'ui_presets'])).toBe('');
    });
});

describe('inspectBundle() favorites and recent paths', () => {
    it('counts the paths group of a format 11 file', () => {
        const file = JSON.stringify({version: 11, paths: {favorites: [{path: '/a'}], recent: ['/b', '/c']}});
        expect(inspectBundle(file).groups).toEqual({paths: '3 folders'});
    });

    it('finds them in the settings rows of an older file, and leaves them out of the settings count', () => {
        const file = JSON.stringify({version: 10, settings: [
            {key: 'theme', value: 'dark'},
            {key: 'path_nav_favorites', value: '[{"path":"/a"}]'},
            {key: 'path_nav_recent_paths', value: '[]'},
        ]});
        expect(inspectBundle(file).groups).toEqual({paths: '1 folder', settings: '1 setting'});
    });
});

// An encrypted file offers its parts once the password opens it

describe('describeCounts()', () => {
    it('words the counts an encrypted file answers with as a plain file would be worded', () => {
        expect(describeCounts({
            settings: 4,
            paths: 1,
            tags: true,
            config: {libraries: 2, connections: 0},
            secrets: {connections: 3, notifications: 0, account: 1, api_tokens: 2, triggers: 0},
            machine: 12,
        })).toEqual({
            paths: '1 folder',
            settings: '4 settings',
            tags: 'title tags',
            config: '2 libraries',
            secrets: '3 connection keys, the sign-in account, 2 API tokens',
            machine: '12 machine settings',
        });
    });

    it('agrees with inspectBundle() on a plain file', () => {
        const file = {version: 11, settings: [{key: 'a'}], config: {global: {a: 1}}};
        expect(describeCounts(countBundle(file))).toEqual(inspectBundle(JSON.stringify(file)).groups);
    });
});

describe('sealedImportNote()', () => {
    it('says what each checked encrypted part replaces, and nothing when neither is checked', () => {
        expect(sealedImportNote(['settings', 'secrets'])).toContain("replaces this installation's sign-in account");
        expect(sealedImportNote(['secrets'])).not.toContain('folders');
        expect(sealedImportNote(['machine'])).toContain('folders, tool paths, server settings');
        expect(sealedImportNote(['settings', 'config'])).toBe('');
    });
});

describe('the import dialog with an encrypted file', () => {
    const SEALED = JSON.stringify({version: 12, encryption: {format: 'tabularr-settings-sealed-1'}, ciphertext: 'AAAA'});

    /** The rendered dialogs with listeners bound, and `fetch` answering with `answer`. */
    async function mountWithAnswer(answer, status = 200) {
        document.body.innerHTML = MODALS_MARKUP;
        const fetchMock = vi.fn(async () => new Response(JSON.stringify(answer), {status, headers: {'Content-Type': 'application/json'}}));
        vi.stubGlobal('fetch', fetchMock);
        vi.resetModules();
        const mod = await import('app/settings-bundle');
        mod.initSettingsBundle();
        mod.openBundleImportModal();
        return {mod, fetchMock};
    }

    /** @param {string} id @param {string} value */
    function type(id, value) {
        const field = document.getElementById(id);
        field.value = value;
        field.dispatchEvent(new Event('input', {bubbles: true}));
    }

    /** What HTMX dispatches before it posts the form, cancelable as HTMX's own is. */
    function submitImport() {
        const form = document.getElementById('settings-bundle-import-form');
        const event = new CustomEvent('htmx:beforeRequest', {bubbles: true, cancelable: true, detail: {elt: form}});
        form.dispatchEvent(event);
        return event;
    }

    const scope = () => document.getElementById('settings-bundle-import-scope');
    const card = (group) => scope().querySelector(`input[value='${group}']`).closest('.choice-card');
    const label = () => document.querySelector('[data-bundle-import-label]').textContent;

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('asks for the password first, and the button opens the file rather than importing it', async () => {
        const {fetchMock} = await mountWithAnswer({ok: true, data: {groups: {settings: 4, secrets: {account: 1}}}});
        type('settings-bundle-import-json', SEALED);

        expect(document.getElementById('settings-bundle-import-password-field').hidden).toBe(false);
        expect(scope().hidden).toBe(true);
        expect(label()).toBe('Open File');

        type('settings-bundle-import-password', 'correct horse battery');
        const event = submitImport();
        expect(event.defaultPrevented).toBe(true);
        await vi.waitFor(() => expect(scope().hidden).toBe(false));

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(String(fetchMock.mock.calls[0][0])).toBe('/ui/settings/import/contents');
        expect(card('settings').querySelector('[data-bundle-group-count]').textContent).toBe('4 settings');
        expect(card('secrets').hidden).toBe(false);
        expect(card('secrets').querySelector('input').checked).toBe(true);
        expect(card('machine').querySelector('input').disabled).toBe(true);
        expect(document.getElementById('settings-bundle-import-sealed-note').hidden).toBe(false);
        expect(label()).toBe('Import');
        // Opened, the next submit is the import itself.
        expect(submitImport().defaultPrevented).toBe(false);
    });

    it('keeps this installation\'s secrets when Secrets is unchecked, and says nothing replaces them', async () => {
        await mountWithAnswer({ok: true, data: {groups: {settings: 4, secrets: {account: 1}}}});
        type('settings-bundle-import-json', SEALED);
        type('settings-bundle-import-password', 'correct horse battery');
        submitImport();
        await vi.waitFor(() => expect(scope().hidden).toBe(false));

        const secrets = card('secrets').querySelector('input');
        secrets.checked = false;
        secrets.dispatchEvent(new Event('change', {bubbles: true}));

        expect(document.getElementById('settings-bundle-import-sealed-note').hidden).toBe(true);
        const posted = Array.from(document.querySelectorAll("#settings-bundle-import-scope input[name='groups[]']"))
            .filter((input) => input.checked && !input.disabled).map((input) => input.value);
        expect(posted).toEqual(['settings']);
    });

    it('says a wrong password is wrong and offers nothing', async () => {
        await mountWithAnswer({ok: false, error: {code: 'settings_file_unreadable', message: 'The password is wrong. Nothing was imported.', meta: {}}}, 422);
        type('settings-bundle-import-json', SEALED);
        type('settings-bundle-import-password', 'wrong horse battery');
        submitImport();

        await vi.waitFor(() => expect(document.querySelector('#settings-bundle-import-modal [data-bundle-message]').textContent)
            .toContain('The password is wrong'));
        expect(scope().hidden).toBe(true);
        expect(label()).toBe('Open File');
    });

    it('closes the opened file again when the password changes', async () => {
        await mountWithAnswer({ok: true, data: {groups: {settings: 4}}});
        type('settings-bundle-import-json', SEALED);
        type('settings-bundle-import-password', 'correct horse battery');
        submitImport();
        await vi.waitFor(() => expect(scope().hidden).toBe(false));

        type('settings-bundle-import-password', 'something else');

        expect(scope().hidden).toBe(true);
        expect(label()).toBe('Open File');
    });

    it('hides the encrypted parts for a plain file', async () => {
        await mountWithAnswer({});
        type('settings-bundle-import-json', JSON.stringify({version: 11, settings: [{key: 'a'}]}));

        expect(scope().hidden).toBe(false);
        expect(card('secrets').hidden).toBe(true);
        expect(card('secrets').querySelector('input').disabled).toBe(true);
        expect(label()).toBe('Import');
    });
});
