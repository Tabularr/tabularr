/**
 * The Edit Subtitles modal: the header's status, the action bar's counts and reasons, the
 * preview column's fold and its failure message, and the hand-off of received files.
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {getComboboxFromElement, initComboboxAuto} from 'app/combobox';
import {installActionDelegation} from 'app/actions';
import {dismissCtxDialog} from 'app/context-menus';
import {labelFlagValue, labelRowsOf, refusalOf, startedNote, stepOptionsOf} from 'app/subtitle-manager';
import {beginStep, beginUploadStep, endStep, stepOptions, stepRequest, uploadValuesOf, valuesOf} from 'app/subtitle-step-table';
import {receivedLanguage, receivedSummary, resetTree} from 'app/subtitle-tree';
import {KEYS, mountModal} from './support/subtitle-manager-fixture.js';

/** @param {string} id */
const chip = (id) => /** @type {HTMLElement} */ (document.querySelector(`.sm-chips .sm-lc[data-source="${id}"]`));
/** @param {string} action @returns {HTMLButtonElement} */
const button = (action) => document.querySelector(`[data-subtitle-action="${action}"]`);

describe('the Edit Subtitles modal', () => {
    /** @type {ReturnType<typeof vi.fn>} */
    let post;

    beforeAll(() => installActionDelegation());

    beforeEach(() => {
        post = vi.fn(() => Promise.resolve(new Response('{"ok":true}')));
        vi.stubGlobal('fetch', post);
        window.htmx = {ajax: vi.fn(() => Promise.resolve())};
    });

    afterEach(() => {
        endStep();
        resetTree();
        vi.unstubAllGlobals();
        delete window.htmx;
        document.body.innerHTML = '';
    });

    it('includes and excludes every step subtitle with the master checkbox', () => {
        beginStep('clean', ['a', 'b']);
        document.body.innerHTML = `<div id="subtitle-manager">
            <input type="checkbox" data-step-master data-action-change="subtitles.step-master" checked>
            <input type="checkbox" data-step-include value="a" checked>
            <input type="checkbox" data-step-include value="b" checked>
        </div>`;
        const master = /** @type {HTMLInputElement} */ (document.querySelector('[data-step-master]'));

        master.click();
        expect(stepRequest().excluded).toEqual(['a', 'b']);
        master.click();
        expect(stepRequest().excluded).toEqual([]);
    });

    it('names the task that did not start and the subtitles left out beside the one that started', () => {
        const label = {task_label: 'Rename Subtitle Files', job: {job_id: 4}};
        expect(startedNote([label], [], 0)).toBe('Rename Subtitle Files is running, and the list updates when it finishes.');
        expect(startedNote([label, {task_label: 'Clean Subtitles', job: {job_id: 5}}], [], 0))
            .toBe('Rename Subtitle Files and Clean Subtitles are running, and the list updates when they finish.');
        expect(startedNote([label, {task_label: 'Clean Subtitles'}, {task_label: 'Edit Tracks'}], [], 0))
            .toBe('Rename Subtitle Files, Clean Subtitles, and Edit Tracks are running, and the list updates when they finish.');
        expect(startedNote([label], [{task_label: 'Edit Tracks', job: null, error: 'The run limit is reached.'}], 2))
            .toBe('Rename Subtitle Files is running, and the list updates when it finishes. Edit Tracks did not start: The run limit is reached. 2 subtitles were left out.');
        expect(startedNote([], [{task_key: 'abc', job: null, error: ''}], 0)).toBe('No task was started. abc did not start.');
    });

    it('starts with nothing selected and every action disabled', () => {
        mountModal();

        expect(document.querySelector('[data-subtitle-status]').textContent).toBe('Nothing selected');
        expect(button('clean').disabled).toBe(true);
        expect(button('clean').dataset.tooltip).toBe('Select subtitles first');
        expect(document.querySelector('[data-action="subtitles.clear"]').disabled).toBe(true);
        expect(document.querySelector('[data-subtitle-select-hint]').hidden).toBe(false);
    });

    it('counts the selection across files in the header and the bar', () => {
        mountModal();

        chip('1-a').click();
        chip('2-a').click();

        expect(document.querySelector('[data-subtitle-status]').textContent).toBe('2 subtitles selected in 2 files');
        expect(document.querySelector('[data-subtitle-sum]').textContent).toBe('2 subtitles in 2 files');
        expect(document.querySelector('[data-action="subtitles.clear"]').disabled).toBe(false);
        expect(document.querySelector('[data-subtitle-select-hint]').hidden).toBe(true);

        document.querySelector('[data-action="subtitles.clear"]').click();
        expect(document.querySelector('[data-subtitle-status]').textContent).toBe('Nothing selected');
        expect(document.querySelector('[data-subtitle-select-hint]').hidden).toBe(false);
    });

    it('shows how many selected subtitles an action can take and says why the rest cannot', () => {
        mountModal({imageShown: true});

        chip('1-a').click();
        chip('1-b').click();
        chip('1-c').click();

        expect(button('name').disabled).toBe(false);
        expect(button('name').querySelector('[data-subtitle-part]').hidden).toBe(true);
        expect(button('clean').disabled).toBe(false);
        expect(button('clean').querySelector('[data-subtitle-part]').textContent).toBe('2/3');
        expect(button('clean').dataset.tooltip).toBe('1 subtitle will be left out.\nS01E01 Track 5: Image-based subtitles have no text.');
        expect(button('convert').querySelector('[data-subtitle-part]').textContent).toBe('1/3');
    });

    it('disables an action no selected subtitle can take, with the reason', () => {
        mountModal({imageShown: true});

        chip('1-c').click();

        expect(button('clean').disabled).toBe(true);
        expect(button('clean').dataset.tooltip).toBe('None of the selected subtitles can be cleaned.\nS01E01 Track 5: Image-based subtitles have no text.');
    });

    it('enables More when any of its actions can take the selection', () => {
        mountModal();
        const more = document.querySelector('[data-subtitle-more]');

        expect(more.disabled).toBe(true);
        chip('1-b').click();
        expect(button('convert').disabled).toBe(true);
        expect(button('embed').disabled).toBe(true);
        expect(button('extract').disabled).toBe(false);
        expect(button('trash').disabled).toBe(false);
        expect(more.disabled).toBe(false);

        chip('1-a').click();
        expect(button('embed').disabled).toBe(false);
        expect(button('embed').querySelector('[data-subtitle-part]').textContent).toBe('1/2');
        expect(more.disabled).toBe(false);
    });

    it('opens Embed into the video from the More menu and closes the menu', async () => {
        mountModal();
        chip('1-a').click();
        const more = document.querySelector('[data-subtitle-more]');
        const menu = more.parentElement.querySelector('.sm-menu');

        more.click();
        expect(menu.hidden).toBe(false);
        expect(document.activeElement).toBe(button('convert'));

        button('embed').click();
        await Promise.resolve();

        expect(menu.hidden).toBe(true);
        expect(more.getAttribute('aria-expanded')).toBe('false');
        expect(post.mock.calls.some(([url]) => String(url).endsWith('/partials/subtitles/step/embed'))).toBe(true);
    });

    it('opens More in the top layer, so the preview column cannot cover it', () => {
        mountModal();
        chip('1-a').click();
        const more = document.querySelector('[data-subtitle-more]');
        const menu = more.parentElement.querySelector('.sm-menu');
        const show = vi.spyOn(menu, 'showPopover');
        const hide = vi.spyOn(menu, 'hidePopover');

        more.click();
        expect(menu.getAttribute('popover')).toBe('manual');
        expect(show).toHaveBeenCalledTimes(1);

        more.click();
        expect(hide).toHaveBeenCalledTimes(1);
        expect(menu.hidden).toBe(true);
    });

    it('keeps Convert, Extract and Move to Trash in More with their selection hints', () => {
        mountModal({imageShown: true});

        const menu = document.querySelector('[data-subtitle-more]').parentElement.querySelector('.sm-menu');
        expect(Array.from(menu.querySelectorAll('[data-subtitle-action]')).map((item) => item.dataset.subtitleAction))
            .toEqual(['convert', 'extract', 'embed', 'trash']);
        expect(button('trash').dataset.tooltip).toBe('Select subtitles first');
        chip('1-a').click();
        expect(button('trash').title).toBe('');
        expect(button('trash').disabled).toBe(false);
    });

    it('reads a refusal from its file row, and names none for an action the row allows', () => {
        mountModal();
        const row = document.querySelector('.sm-row-track[data-source="1-b"]');

        expect(refusalOf(row, 'convert')).toBe('An embedded SRT track has no other format to convert to.');
        expect(refusalOf(row, 'clean')).toBe('');
    });

    it('turns a Label flag into its row value, with forced and default as one role', () => {
        expect(labelFlagValue('forced', true)).toEqual(['role', 'forced']);
        expect(labelFlagValue('default', true)).toEqual(['role', 'default']);
        expect(labelFlagValue('forced', false)).toEqual(['role', 'none']);
        expect(labelFlagValue('sdh', true)).toEqual(['sdh', 'on']);
        expect(labelFlagValue('original', false)).toEqual(['original', 'off']);
    });

    it('opens Fix from a Text errors alert with only the options the alert names, and from another alert with none', async () => {
        post.mockImplementation(() => Promise.resolve(new Response('<div data-step-part="body"></div>')));
        const modal = mountModal();
        chip('1-a').click();
        const options = {normalize_text: true, clean_first: true, repair_timing: false, break_long_lines: false, cleaning_languages: []};
        modal.insertAdjacentHTML('beforeend', `<button type="button" data-action="subtitles.open-step" data-step="fix" data-step-options='${JSON.stringify(options)}'>Text errors</button>
            <button type="button" data-action="subtitles.open-step" data-step="fix">Long lines</button>`);

        modal.querySelector('[data-step-options]').click();
        expect(stepOptions()).toEqual(options);

        modal.querySelector('[data-action="subtitles.open-step"]:not([data-step-options])').click();
        expect(stepOptions()).toEqual({});
        await new Promise((resolve) => setTimeout(resolve, 0));
    });

    it('opens Label from a language alert with the strip subtitle\'s language set, and from May be forced with its role Forced', async () => {
        post.mockImplementation(() => Promise.resolve(new Response('<div data-step-part="body"></div>')));
        const modal = mountModal({opened: '1-a', strip: '<div id="new-subtitles-strip" data-new-subtitle-id="41"></div>'
            + '<div hidden data-new-subtitle-walk=\'{"steps":[41],"sources":{"41":"1-a"},"checked":[]}\'></div>'});
        modal.insertAdjacentHTML('beforeend', `<button type="button" data-action="subtitles.open-step" data-step="name" data-label-values='{"language":"en"}'>English, no tag</button>
            <button type="button" data-action="subtitles.open-step" data-step="name" data-label-values='{"role":"forced"}'>May be forced</button>
            <button type="button" data-action="subtitles.open-step" data-step="name">Label</button>`);

        modal.querySelector('[data-label-values*="language"]').click();
        expect(valuesOf(KEYS.external)).toMatchObject({language: 'en', role: 'keep'});

        modal.querySelector('[data-label-values*="role"]').click();
        expect(valuesOf(KEYS.external)).toMatchObject({language: '', role: 'forced'});

        modal.querySelector('[data-action="subtitles.open-step"]:not([data-label-values])').click();
        expect(valuesOf(KEYS.external)).toMatchObject({language: '', role: 'keep'});
        await new Promise((resolve) => setTimeout(resolve, 0));
    });

    it('names the row of the strip\'s subtitle by its key, and no row without a strip or a value', () => {
        const root = document.createElement('div');
        root.innerHTML = '<div id="new-subtitles-strip" data-new-subtitle-id="41"></div>'
            + '<div data-new-subtitle-walk=\'{"steps":[41],"sources":{"41":"1-a"},"checked":[]}\'></div>'
            + '<button data-source="1-a" data-action="subtitles.check-chip">en</button>'
            + '<div data-source="1-a" data-key="external:1:/tv/Show/Show - S01E01.srt"></div>';

        expect(labelRowsOf('{"language":"en","flag":true}', root)).toEqual({'external:1:/tv/Show/Show - S01E01.srt': {language: 'en'}});
        expect(labelRowsOf('{}', root)).toEqual({});
        expect(labelRowsOf('{"language":"en"}', document.createElement('div'))).toEqual({});
    });

    it('reads the options an alert opens its step with, and none from JSON that holds no object', () => {
        expect(stepOptionsOf('{"normalize_text":true}')).toEqual({normalize_text: true});
        expect(stepOptionsOf(undefined)).toEqual({});
        expect(stepOptionsOf('[1]')).toEqual({});
        expect(stepOptionsOf('not json')).toEqual({});
    });

    it('says an action is not available yet and changes nothing', () => {
        mountModal();
        chip('1-a').click();

        button('clean').click();

        expect(document.querySelector('[data-subtitle-note-text]').textContent).toBe('Clean is not available yet. Nothing was changed.');
        expect(document.querySelector('[data-subtitle-note]').classList.contains('is-warning')).toBe(true);
        expect(window.htmx.ajax).not.toHaveBeenCalledWith('POST', expect.anything(), expect.anything());
    });

    it('folds the preview column and remembers it', () => {
        mountModal();

        document.querySelector('[data-action="subtitles.toggle-preview"]').click();

        expect(document.querySelector('[data-subtitle-body]').classList.contains('is-preview-collapsed')).toBe(true);
        expect(Object.fromEntries(post.mock.calls.at(-1)[1].body.entries())).toEqual({_csrf: 'test-csrf', field: 'preview_collapsed', value: '1'});
    });

    it('opens with the preview folded in a narrow window, and remembers no fold made there', () => {
        vi.stubGlobal('matchMedia', () => ({matches: true, addEventListener() {}}));
        mountModal();
        const body = document.querySelector('[data-subtitle-body]');
        const calls = post.mock.calls.length;
        expect(body.classList.contains('is-preview-collapsed')).toBe(true);

        document.querySelector('[data-action="subtitles.toggle-preview"]').click();
        expect(body.classList.contains('is-preview-collapsed')).toBe(false);
        expect(post.mock.calls.length).toBe(calls);
        vi.stubGlobal('matchMedia', undefined);
    });

    it('follows the fold a loaded column reports, and loads the next column folded', () => {
        const modal = mountModal();
        const column = document.createElement('section');
        column.className = 'subtitle-preview';
        document.getElementById('subtitle-preview').replaceChildren(column);

        column.dispatchEvent(new CustomEvent('subtitle-preview:toggle', {bubbles: true, detail: {collapsed: true}}));

        expect(document.querySelector('[data-subtitle-body]').classList.contains('is-preview-collapsed')).toBe(true);
        expect(Object.fromEntries(post.mock.calls.at(-1)[1].body.entries())).toEqual({_csrf: 'test-csrf', field: 'preview_collapsed', value: '1'});

        modal.dispatchEvent(new CustomEvent('subtitles:focus', {detail: {key: 'embedded:1:uid:333'}}));
        expect(window.htmx.ajax).toHaveBeenLastCalledWith(
            'GET',
            '/partials/subtitles/preview?source=embedded%3A1%3Auid%3A333&collapsed=1',
            expect.objectContaining({swap: 'innerHTML'}),
        );

        const calls = post.mock.calls.length;
        column.dispatchEvent(new CustomEvent('subtitle-preview:toggle', {bubbles: true, detail: {collapsed: true}}));
        expect(post.mock.calls.length).toBe(calls);
    });

    it('matches the grid to the fold of a column that lands', () => {
        mountModal({collapsed: true});
        const column = document.createElement('section');
        document.getElementById('subtitle-preview').replaceChildren(column);

        column.dispatchEvent(new CustomEvent('subtitle-preview:toggle', {bubbles: true, detail: {collapsed: false}}));

        expect(document.querySelector('[data-subtitle-body]').classList.contains('is-preview-collapsed')).toBe(false);
    });

    it('marks the column while a loaded preview fills it, so the fold shows the rail until then', () => {
        mountModal({collapsed: true});
        const body = document.getElementById('subtitle-preview');
        const section = document.querySelector('.sm-preview');
        expect(section.classList.contains('has-preview')).toBe(false);

        const column = document.createElement('section');
        column.dataset.onMount = 'subtitle-preview.mount';
        body.replaceChildren(column);
        body.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true}));
        expect(section.classList.contains('has-preview')).toBe(true);

        body.replaceChildren(document.createElement('p'));
        body.dispatchEvent(new CustomEvent('htmx:afterSwap', {bubbles: true}));
        expect(section.classList.contains('has-preview')).toBe(false);
    });

    it('says so when the preview answers with an error', () => {
        const modal = mountModal();
        const preview = document.getElementById('subtitle-preview');

        modal.dispatchEvent(new CustomEvent('htmx:responseError', {detail: {target: preview}}));

        expect(preview.textContent.trim()).toBe('The preview could not be loaded.');
    });

    it('hands received files to the tree, which shows the matched row', async () => {
        const id = 'a'.repeat(32);
        post.mockImplementation((url) => {
            const json = (data) => Promise.resolve(new Response(JSON.stringify({ok: true, data})));
            if (url === '/ui/subtitles/received') return json({id, chunk_bytes: 1024});
            if (url.includes('?offset=')) return json({received: 1, complete: true});
            if (url.endsWith('/analyze')) return json({
                id, name: 'Show.S01E01.en.srt', video_id: 1, name_language: 'en',
                row_html: `<div class="sm-row sm-row-received" data-received-id="${id}">Received subtitle</div>`,
            });
            return json({});
        });
        const modal = mountModal();
        const file = new File(['1'], 'Show.S01E01.en.srt');
        const input = document.querySelector('[data-subtitle-file-input]');
        Object.defineProperty(input, 'files', {value: [file], configurable: true});
        const taken = vi.fn();
        modal.addEventListener('subtitles:received', taken);
        input.dispatchEvent(new Event('change', {bubbles: true}));

        expect(taken).toHaveBeenCalledTimes(1);
        expect(taken.mock.calls[0][0].detail.files).toEqual([file]);
        expect(taken.mock.calls[0][0].detail.handled).toBe(true);
        await vi.waitFor(() => expect(modal.querySelector('.sm-row-received')?.textContent).toBe('Received subtitle'));
        expect(modal.querySelector('[data-subtitle-received]').hidden).toBe(false);

        dismissCtxDialog();
        await vi.waitFor(() => expect(document.getElementById('subtitle-manager')).toBeNull());
        const discard = post.mock.calls.find(([url]) => url === '/ui/subtitles/received/discard');
        expect(JSON.parse(discard[1].body)).toEqual({ids: [id]});
    });

    it('lets an unmatched received file be placed on a video', async () => {
        const id = 'b'.repeat(32);
        let analysisCount = 0;
        post.mockImplementation((url) => {
            const json = (data) => Promise.resolve(new Response(JSON.stringify({ok: true, data})));
            if (url === '/ui/subtitles/received') return json({id, chunk_bytes: 1024});
            if (url.includes('?offset=')) return json({received: 1, complete: true});
            if (url.endsWith('/analyze')) {
                analysisCount += 1;
                return json(analysisCount === 1
                    ? {id, name: 'subs_final.srt', video_id: null,
                        row_html: `<div class="sm-received-unmatched-row" data-received-id="${id}"><div class="sm-received-picker" data-received-picker data-label="Pick a video for subs_final.srt"></div></div>`}
                    : {id, name: 'subs_final.srt', video_id: 2, name_language: 'pt',
                        row_html: `<div class="sm-row sm-row-received" data-received-id="${id}">Placed subtitle</div>`});
            }
            return json({});
        });
        const modal = mountModal();
        const input = document.querySelector('[data-subtitle-file-input]');
        Object.defineProperty(input, 'files', {value: [new File(['1'], 'subs_final.srt')], configurable: true});
        input.dispatchEvent(new Event('change', {bubbles: true}));
        await vi.waitFor(() => expect(modal.querySelector('.sm-received-picker')).not.toBeNull());

        const picker = modal.querySelector('.sm-received-picker');
        expect(picker.querySelector('.combobox-input').getAttribute('aria-label')).toBe('Pick a video for subs_final.srt');
        getComboboxFromElement(picker).open();
        expect(Array.from(picker.querySelectorAll('.combobox-option')).map((option) => option.textContent.trim())).toEqual(['Pick a Video', 'S01E01 Pilot', 'S01E02 Low Water']);
        expect(modal.querySelector('[data-subtitle-received] span')?.textContent)
            .toBe('1 file received. 0 are matched and 1 needs a video. None is saved yet.');
        picker.querySelector('.combobox-option[data-value="2"]').click();

        await vi.waitFor(() => expect(modal.querySelector('[data-video-id="2"] .sm-row-received')?.textContent).toBe('Placed subtitle'));
        expect(modal.querySelector('.sm-received-unmatched')).toBeNull();
        const placement = post.mock.calls.find(([url, options]) => url.endsWith('/analyze') && JSON.parse(options.body).placed_video_id === 2);
        expect(placement).toBeDefined();
    });

    /** A row's Language and Type are Tabularr's own lists, and a pick sets that row's value. */
    it("sets a received row's language and type from the row's own lists", () => {
        beginUploadStep([{id: 'a', name: 'Episode.srt', video_id: 1, name_language: 'en', forced: false}]);
        const list = (field, value, options) => `<div data-action-change="subtitles.upload-row-select" data-field="${field}" data-combo='${JSON.stringify({value, changeEvent: true, options})}'></div>`;
        document.body.innerHTML = `<table><tbody><tr data-step-row="received:a">
            <td>${list('language', 'en', [{value: '', label: 'Choose…'}, {value: 'en', label: 'English'}, {value: 'fr', label: 'French'}])}</td>
            <td>${list('type', 'full', [{value: 'full', label: 'Full'}, {value: 'sdh', label: 'SDH'}])}</td></tr></tbody></table>`;
        initComboboxAuto();
        const [language, type] = document.querySelectorAll('[data-combo]');

        getComboboxFromElement(language).open();
        language.querySelector('.combobox-option[data-value="fr"]').click();
        getComboboxFromElement(type).open();
        type.querySelector('.combobox-option[data-value="sdh"]').click();

        expect(uploadValuesOf('received:a')).toMatchObject({language: 'fr', type: 'sdh'});
    });

    it('names a received file by its tag, else by its text only when the detector is sure', () => {
        expect(receivedLanguage({name_language: 'es', text_language: 'en', text_language_reliable: true})).toBe('es');
        expect(receivedLanguage({name_language: '', text_language: 'pt', text_language_reliable: true})).toBe('pt');
        expect(receivedLanguage({name_language: '', text_language: 'pt', text_language_reliable: false})).toBe('??');
        expect(receivedLanguage({})).toBe('??');
    });

    it('opens step 2, sends each change back, and returns to step 1 as it was left', async () => {
        const step = `<div data-step-part="header"><span class="sm-stepper-now">Label</span></div>
            <div data-step-part="body"><div data-step-controls><button data-action="subtitles.step-value" data-field="sdh" data-value="on">SDH</button><span data-step-applies></span></div>
                <table><tbody><tr data-step-row="${KEYS.external}"><td>a</td></tr><tr data-step-row="${KEYS.embedded}"><td>b</td></tr></tbody></table></div>
            <div data-step-part="footer"><span class="sm-foot-note"><span data-step-note>Runs Rename Subtitle Files on 1 file.</span></span>
                <input type="checkbox" name="ask_connections_to_rescan" checked>
                <button data-action="subtitles.back">Back</button><button data-action="subtitles.apply">Apply to 2 files</button></div>`;
        post.mockImplementation(() => Promise.resolve(new Response(step)));
        const modal = mountModal();
        chip('1-a').click();
        chip('1-b').click();

        button('name').click();
        await vi.waitFor(() => expect(modal.querySelector('[data-step-slot="body"]').hidden).toBe(false));

        const [url, options] = post.mock.calls.at(-1);
        expect(url).toBe('/partials/subtitles/step/name');
        expect(JSON.parse(options.body).sources.map((source) => source.key)).toEqual([KEYS.external, KEYS.embedded]);
        expect(modal.querySelector('[data-subtitle-body]').hidden).toBe(true);
        expect(modal.querySelector('[data-step-slot="header"]').textContent).toContain("Label");

        // A Ctrl+click on a Mac is the right-click macOS sends, which selects nothing.
        const rows = () => [...modal.querySelectorAll('[data-step-row]')].map((row) => row.classList.contains('is-selected'));
        const before = rows();
        document.documentElement.dataset.commandKey = 'Cmd';
        modal.querySelector(`[data-step-row="${KEYS.embedded}"] td`).dispatchEvent(new MouseEvent('click', {bubbles: true, ctrlKey: true}));
        delete document.documentElement.dataset.commandKey;
        expect(rows()).toEqual(before);
        expect(post).toHaveBeenCalledTimes(1);

        modal.querySelector(`[data-step-row="${KEYS.embedded}"] td`).click();
        expect(modal.querySelector(`[data-step-row="${KEYS.embedded}"]`).classList.contains('is-selected')).toBe(true);
        // A picked row draws Label again, which lists that row's cues.
        await vi.waitFor(() => expect(post).toHaveBeenCalledTimes(2));
        expect(JSON.parse(post.mock.calls.at(-1)[1].body).focus).toBe(KEYS.embedded);
        modal.querySelector('[data-action="subtitles.step-value"]').click();
        await vi.waitFor(() => expect(post).toHaveBeenCalledTimes(3));
        const body = JSON.parse(post.mock.calls.at(-1)[1].body);
        expect(body.sources.map((source) => source.name.sdh)).toEqual(['keep', 'on'], 'The control sets the selected row only.');
        expect(body.selected).toEqual([KEYS.embedded]);
        expect(body.ask_connections_to_rescan).toBe(true);

        modal.querySelector('[data-step-slot="footer"] [data-action="subtitles.back"]').click();
        expect(modal.querySelector('[data-subtitle-body]').hidden).toBe(false);
        expect(modal.querySelector('[data-step-slot="body"]').hidden).toBe(true);
        expect(document.querySelector('[data-subtitle-status]').textContent).toBe('2 subtitles selected in 1 file');
    });

    it('opens Basic Sync with the speed a New Subtitles row named, on the subtitle it opened on', async () => {
        post.mockImplementation(() => Promise.resolve(new Response('<div data-step-part="body"></div>')));
        mountModal({opened: '1-a', openSpeed: '23.976_25'});

        await vi.waitFor(() => expect(post.mock.calls.some(([url]) => String(url).endsWith('/partials/subtitles/step/sync'))).toBe(true));
        const [, options] = post.mock.calls.find(([url]) => String(url).endsWith('/partials/subtitles/step/sync'));
        const body = JSON.parse(options.body);
        expect(body.sources.map((source) => source.key)).toEqual([KEYS.external]);
        expect(body.options.speed).toBe('23.976_25');
    });

    it('opens Basic Sync with the speed and the offset a timing comparison named', async () => {
        post.mockImplementation(() => Promise.resolve(new Response('<div data-step-part="body"></div>')));
        mountModal({opened: '1-a', openSpeed: 'none', openOffset: '-1400'});

        await vi.waitFor(() => expect(post.mock.calls.some(([url]) => String(url).endsWith('/partials/subtitles/step/sync'))).toBe(true));
        const [, options] = post.mock.calls.find(([url]) => String(url).endsWith('/partials/subtitles/step/sync'));
        const body = JSON.parse(options.body);
        expect(body.options.speed).toBe('none');
        expect(body.options.offset_ms).toBe(-1400);
    });

    it('opens Basic Sync from the strip with the change its button names', async () => {
        post.mockImplementation(() => Promise.resolve(new Response('<div data-step-part="body"></div>')));
        const modal = mountModal({opened: '1-a', strip: '<button type="button" data-action="subtitles.open-sync" data-speed="25_23.976" data-offset="2000">Basic Sync</button>'});
        await Promise.resolve();
        expect(post.mock.calls.some(([url]) => String(url).includes('/partials/subtitles/step/'))).toBe(false);

        /** @type {HTMLElement} */ (modal.querySelector('[data-action="subtitles.open-sync"]')).click();

        await vi.waitFor(() => expect(post.mock.calls.some(([url]) => String(url).endsWith('/partials/subtitles/step/sync'))).toBe(true));
        const [, options] = post.mock.calls.find(([url]) => String(url).endsWith('/partials/subtitles/step/sync'));
        const body = JSON.parse(options.body);
        expect(body.options.speed).toBe('25_23.976');
        expect(body.options.offset_ms).toBe(2000);
    });

    it('draws the chosen video size into step 2 before it enters the page, so the choice is never missing', async () => {
        const step = `<div data-step-part="header"><div class="sm-vl-size"><div class="segmented-control">
                <button type="button" class="segmented-control__item" aria-pressed="false" data-action="subtitles.video-size" data-size="hidden">Hidden</button>
                <button type="button" class="segmented-control__item" aria-pressed="false" data-action="subtitles.video-size" data-size="small">Small</button>
            </div></div></div>
            <div data-step-part="body"><div class="sm-vl" data-step-layout></div></div>`;
        post.mockImplementation(() => Promise.resolve(new Response(step)));
        const modal = mountModal({opened: '1-a', openSpeed: 'none'});
        /** @type {MutationRecord[]} */
        const records = [];
        const observer = new MutationObserver((found) => records.push(...found));
        observer.observe(modal, {subtree: true, attributes: true, attributeOldValue: true, attributeFilter: ['aria-pressed', 'class', 'data-video-size']});

        await vi.waitFor(() => expect(modal.querySelector('[data-size="hidden"]')?.getAttribute('aria-pressed')).toBe('true'));
        await Promise.resolve();
        observer.disconnect();

        const chosen = /** @type {HTMLElement} */ (modal.querySelector('[data-size="hidden"]'));
        const repainted = records.filter((record) => record.target === chosen && (record.attributeName === 'aria-pressed' ? record.oldValue === 'false' : !String(record.oldValue).includes('is-active')));
        expect(repainted).toEqual([]);
        // The frame arrives at its size as well, so a list that scrolls to a row as it is drawn has its height.
        expect(records.filter((record) => record.attributeName === 'data-video-size' && record.oldValue === null)).toEqual([]);
    });

    it('opens on the tree when no speed is named', async () => {
        mountModal({opened: '1-a'});
        await Promise.resolve();

        expect(post.mock.calls.some(([url]) => String(url).includes('/partials/subtitles/step/'))).toBe(false);
    });

    it('gives the focus back to the field a person is editing when step 2 is drawn again', async () => {
        const schema = JSON.stringify({fields: [{key: 'cleaning_languages', type: 'tag-input', label: 'Languages to clean'}], values: {cleaning_languages: ['en']}});
        const step = `<div data-step-part="header"></div>
            <div data-step-part="body"><button data-action="subtitles.diff-options">Options</button>
                <div data-step-options hidden><script type="application/json" data-step-options-schema>${schema}</script>
                <div data-step-options-fields data-step-keep="options-fields"></div></div></div>
            <div data-step-part="footer"><span class="sm-foot-note"><span data-step-note></span></span></div>`;
        post.mockImplementation(() => Promise.resolve(new Response(step)));
        const modal = mountModal();
        chip('1-a').click();
        button('name').click();
        await vi.waitFor(() => expect(modal.querySelector('[data-step-slot="body"]').hidden).toBe(false));
        modal.querySelector('[data-action="subtitles.diff-options"]').click();
        const text = /** @type {HTMLInputElement} */ (modal.querySelector('[data-option-key="cleaning_languages"] .token-field-text'));
        text.focus();

        text.value = 'de';
        text.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true}));
        await vi.waitFor(() => expect(post).toHaveBeenCalledTimes(2));
        expect(stepOptions()).toEqual({cleaning_languages: ['en', 'de']});
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(modal.querySelector('[data-option-key="cleaning_languages"] .token-field-text')).toBe(text);
        expect(document.activeElement).toBe(text);
    });

    it('keeps the options panel scrolled where it was when an option change draws step 2 again', async () => {
        const schema = JSON.stringify({fields: [{key: 'remove_hi', type: 'checkbox', label: 'Remove Hearing Impaired Text'}], values: {remove_hi: true}});
        const step = `<div data-step-part="header"></div>
            <div data-step-part="body"><button data-action="subtitles.diff-options">Options</button>
                <div class="sm-step-options" data-step-options hidden><script type="application/json" data-step-options-schema>${schema}</script>
                <div data-step-options-fields></div></div></div>
            <div data-step-part="footer"><span class="sm-foot-note"><span data-step-note></span></span></div>`;
        post.mockImplementation(() => Promise.resolve(new Response(step)));
        const modal = mountModal();
        chip('1-a').click();
        button('name').click();
        await vi.waitFor(() => expect(modal.querySelector('[data-step-slot="body"]').hidden).toBe(false));
        modal.querySelector('[data-action="subtitles.diff-options"]').click();
        /** @type {HTMLElement} */ (modal.querySelector('.sm-step-options')).scrollTop = 240;

        const box = /** @type {HTMLInputElement} */ (modal.querySelector('[data-option-key="remove_hi"]'));
        box.checked = false;
        box.dispatchEvent(new Event('change', {bubbles: true}));
        await vi.waitFor(() => expect(post).toHaveBeenCalledTimes(2));
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(modal.querySelector('[data-option-key="remove_hi"]')).not.toBe(box, 'The panel was drawn again.');
        expect(/** @type {HTMLElement} */ (modal.querySelector('.sm-step-options')).scrollTop).toBe(240);
    });

    it('keeps the place of each subtitle\'s cues, so another subtitle opens at its own place and not at the last one\'s', async () => {
        const schema = JSON.stringify({fields: [{key: 'remove_hi', type: 'checkbox', label: 'Remove Hearing Impaired Text'}], values: {remove_hi: true}});
        let shown = 'a.srt';
        post.mockImplementation(() => Promise.resolve(new Response(`<div data-step-part="header"></div>
            <div data-step-part="body"><button data-action="subtitles.diff-options">Options</button>
                <div data-step-focus="${shown}"></div><div class="sm-step-scroll sm-diff-scroll"></div><div data-step-player data-source="${shown}"></div>
                <div class="sm-step-options" data-step-options hidden><script type="application/json" data-step-options-schema>${schema}</script>
                <div data-step-options-fields></div></div></div>
            <div data-step-part="footer"><span class="sm-foot-note"><span data-step-note></span></span></div>`)));
        const modal = mountModal();
        chip('1-a').click();
        button('name').click();
        await vi.waitFor(() => expect(modal.querySelector('[data-step-slot="body"]').hidden).toBe(false));
        modal.querySelector('[data-action="subtitles.diff-options"]').click();
        const cues = () => /** @type {HTMLElement} */ (modal.querySelector('.sm-step-scroll'));
        const draw = async (/** @type {string} */ source) => {
            shown = source;
            const before = cues();
            const box = /** @type {HTMLInputElement} */ (modal.querySelector('[data-option-key="remove_hi"]'));
            box.checked = !box.checked;
            box.dispatchEvent(new Event('change', {bubbles: true}));
            await vi.waitFor(() => expect(cues()).not.toBe(before));
        };
        cues().scrollTop = 900;

        await draw('a.srt');
        expect(cues().scrollTop, 'the same subtitle stays where it was').toBe(900);
        await draw('b.srt');
        expect(cues().scrollTop, 'another subtitle starts at its first cue').toBe(0);
        cues().scrollTop = 50;
        await draw('a.srt');
        expect(cues().scrollTop, 'and the first one is where it was left').toBe(900);
        await draw('b.srt');
        expect(cues().scrollTop).toBe(50);
    });

    it('keeps the cues of Label at their row and the list above them at its place, though the rows before became higher', async () => {
        let high = 30;
        const own = Element.prototype.getBoundingClientRect;
        Element.prototype.getBoundingClientRect = function () {
            const list = this.closest('[data-list-scroll]');
            const row = Number(this.dataset.high);
            return list && row ? new DOMRect(0, this.rowIndex * row - list.scrollTop, 900, row) : new DOMRect(0, 0, 900, 600);
        };
        post.mockImplementation(() => Promise.resolve(new Response(`<div data-step-part="header"></div>
            <div data-step-part="body"><div class="sm-step-scroll sm-label-rows"></div><div data-step-focus="a"></div>
                <div class="sm-step-scroll" data-list-scroll><table data-label-cues><tbody>${`<tr data-high="${high}"><td>cue</td></tr>`.repeat(50)}</tbody></table></div>
                <button data-action="subtitles.step-refresh">Again</button></div>
            <div data-step-part="footer"><span class="sm-foot-note"><span data-step-note></span></span></div>`)));
        const modal = mountModal();
        chip('1-a').click();
        button('name').click();
        await vi.waitFor(() => expect(modal.querySelector('[data-label-cues]')).not.toBeNull());
        const cues = () => modal.querySelector('[data-list-scroll]');
        const first = cues();
        first.scrollTop = 20 * 30 + 5;
        modal.querySelector('.sm-label-rows').scrollTop = 12;
        high = 40;
        modal.querySelector('[data-action="subtitles.step-refresh"]').click();
        await vi.waitFor(() => expect(cues()).not.toBe(first));
        Element.prototype.getBoundingClientRect = own;

        expect(cues().scrollTop).toBe(20 * 40 + 5);
        expect(modal.querySelector('.sm-label-rows').scrollTop).toBe(12);
    });

    it('folds the list and opens the options before it scrolls the cues back, whose rows are as high as their width makes them', async () => {
        post.mockImplementation(() => Promise.resolve(new Response(`<div data-step-part="header"></div>
            <div data-step-part="body"><div class="sm-step"><div class="sm-step-list"><div class="sm-si"></div></div>
                <div data-step-layout><button data-action="subtitles.diff-options">Options</button><div class="sm-step-scroll"></div>
                <div class="sm-step-options" data-step-options hidden></div></div></div>
                <button data-action="subtitles.step-refresh">Again</button></div>
            <div data-step-part="footer"><span class="sm-foot-note"><span data-step-note></span></span></div>`)));
        const modal = mountModal();
        chip('1-a').click();
        button('name').click();
        await vi.waitFor(() => expect(modal.querySelector('.sm-step-scroll')).not.toBeNull());
        modal.querySelector('[data-action="subtitles.diff-options"]').click();
        const first = modal.querySelector('.sm-step-scroll');
        /** @type {any[]} */
        const placed = [];
        const own = Object.getOwnPropertyDescriptor(Element.prototype, 'scrollTop');
        Object.defineProperty(Element.prototype, 'scrollTop', {...own, set(/** @type {number} */ value) {
            if (this.matches('.sm-step-scroll')) {
                placed.push([this.closest('.sm-step').classList.contains('is-list-folded'), this.closest('[data-step-layout]').hasAttribute('data-options-open')]);
            }
            own.set.call(this, value);
        }});
        modal.querySelector('[data-action="subtitles.step-refresh"]').click();
        await vi.waitFor(() => expect(modal.querySelector('.sm-step-scroll')).not.toBe(first));
        Object.defineProperty(Element.prototype, 'scrollTop', own);

        expect(placed.length).toBeGreaterThan(0);
        expect(placed.every(([folded, options]) => folded && options)).toBe(true);
    });

    it('keeps the video in the page for another subtitle of its file, and draws a new one for another file', async () => {
        const schema = JSON.stringify({fields: [{key: 'remove_hi', type: 'checkbox', label: 'Remove Hearing Impaired Text'}], values: {remove_hi: true}});
        let [source, videoId] = ['external:5:/tv/a.srt', 5];
        post.mockImplementation(() => Promise.resolve(new Response(`<div data-step-part="header"></div>
            <div data-step-part="body"><button data-action="subtitles.diff-options">Options</button><div data-step-focus="${source}"></div>
                <div data-step-player data-video-id="${videoId}" data-source="${source}" data-player-kind="${source.endsWith('.ass') ? 'ass' : 'text'}" data-step-keep="player:${videoId}" data-step-keep-always></div>
                <div class="sm-step-options" data-step-options hidden><script type="application/json" data-step-options-schema>${schema}</script>
                <div data-step-options-fields></div></div></div>
            <div data-step-part="footer"><span class="sm-foot-note"><span data-step-note></span></span></div>`)));
        const modal = mountModal();
        chip('1-a').click();
        button('name').click();
        await vi.waitFor(() => expect(modal.querySelector('[data-step-slot="body"]').hidden).toBe(false));
        modal.querySelector('[data-action="subtitles.diff-options"]').click();
        const host = () => /** @type {HTMLElement} */ (modal.querySelector('[data-step-player]'));
        const draw = async (/** @type {string} */ next, /** @type {number} */ id) => {
            [source, videoId] = [next, id];
            const box = /** @type {HTMLInputElement} */ (modal.querySelector('[data-option-key="remove_hi"]'));
            box.checked = !box.checked;
            box.dispatchEvent(new Event('change', {bubbles: true}));
            await vi.waitFor(() => expect(host().dataset.source).toBe(next));
        };
        const first = host();

        await draw('external:5:/tv/a.ass', 5);
        expect(host(), 'the video stays').toBe(first);
        expect(host().dataset.playerKind).toBe('ass');
        await draw('external:6:/tv/b.srt', 6);
        expect(host(), 'another file has a video of its own').not.toBe(first);
        expect(host().dataset.videoId).toBe('6');
    });

    it('launches the Apply, returns to step 1 and refreshes the tree when the jobs finish', async () => {
        const step = `<div data-step-part="header"></div><div data-step-part="body"></div>
            <div data-step-part="footer"><span class="sm-foot-note"><span data-step-note></span></span><button data-action="subtitles.apply">Apply to 1 file</button></div>`;
        post.mockImplementation((url) => Promise.resolve(url === '/ui/subtitles/apply/name'
            ? new Response(JSON.stringify({ok: true, data: {routes: [{task_label: 'Rename Subtitle Files', job: {job_id: 71}}], refused: [], unchanged: []}}))
            : new Response(step)));
        const modal = mountModal();
        chip('1-a').click();
        button('name').click();
        await vi.waitFor(() => expect(modal.querySelector('[data-step-slot="body"]').hidden).toBe(false));

        modal.querySelector('[data-action="subtitles.apply"]').click();
        await vi.waitFor(() => expect(modal.querySelector('[data-subtitle-body]').hidden).toBe(false));

        expect(document.querySelector('[data-subtitle-note-text]').textContent).toBe('Rename Subtitle Files is running, and the list updates when it finishes.');
        // Refresh sits at the end of the note bar that says what runs, never on a row of its own.
        const note = modal.querySelector('[data-subtitle-note]');
        expect(modal.querySelector('[data-subtitle-refresh]').hidden).toBe(false);
        expect(modal.querySelector('[data-subtitle-refresh]').parentElement).toBe(note);
        expect(note.lastElementChild).toBe(modal.querySelector('[data-subtitle-refresh]'));
        expect(note.classList.contains('is-running')).toBe(true);
        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: JSON.stringify({task_job_id: 71, status: 'running'})}));
        expect(window.htmx.ajax).not.toHaveBeenCalledWith('POST', '/partials/subtitles/tree', expect.anything());
        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: JSON.stringify({task_job_id: 71, status: 'completed'})}));
        // The scope is posted, because a thousand files are too long for an address.
        expect(window.htmx.ajax).toHaveBeenCalledWith('POST', '/partials/subtitles/tree', expect.objectContaining({values: {folder_path: ['/tv/Show']}}));
        expect(modal.querySelector('[data-subtitle-refresh]').hidden).toBe(true);
        expect(note.classList.contains('is-running')).toBe(false);
    });

    it('says which files Move to Trash left because they were written too recently, once the run has ended', async () => {
        const step = `<div data-step-part="header"></div><div data-step-part="body"></div>
            <div data-step-part="footer"><span class="sm-foot-note"><span data-step-note></span></span><button data-action="subtitles.apply">Apply to 1 file</button></div>`;
        const sentence = 'Move to Trash left episode.en.srt where it is, because a program wrote it less than 2 minutes before.';
        post.mockImplementation((url) => Promise.resolve(url === '/ui/subtitles/apply/trash'
            ? new Response(JSON.stringify({ok: true, data: {routes: [{task_label: 'Move to Trash', kind: 'external', job: {job_id: 73}}], refused: [], unchanged: []}}))
            : (String(url).startsWith('/ui/subtitles/trash/waited')
                ? new Response(JSON.stringify({ok: true, data: {sentence}}))
                : new Response(step))));
        const modal = mountModal();
        chip('1-a').click();
        /** @type {HTMLElement} */ (document.querySelector('[data-subtitle-action="trash"]')).click();
        await vi.waitFor(() => expect(modal.querySelector('[data-step-slot="body"]').hidden).toBe(false));
        modal.querySelector('[data-action="subtitles.apply"]').click();
        await vi.waitFor(() => expect(modal.querySelector('[data-subtitle-body]').hidden).toBe(false));

        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: JSON.stringify({task_job_id: 73, status: 'completed'})}));

        await vi.waitFor(() => expect(document.querySelector('[data-subtitle-note-text]').textContent).toBe(sentence));
        expect(post).toHaveBeenCalledWith('/ui/subtitles/trash/waited?job=73', expect.anything());
        expect(modal.querySelector('[data-subtitle-note]').classList.contains('is-warning')).toBe(true);
        expect(modal.querySelector('[data-subtitle-note]').hidden).toBe(false);
    });

    it('says in a toast which files a run of Edit, Clean, or Fix left because they changed after the dialog read them', async () => {
        const step = `<div data-step-part="header"></div><div data-step-part="body"></div>
            <div data-step-part="footer"><span class="sm-foot-note"><span data-step-note></span></span><button data-action="subtitles.apply">Apply to 1 file</button></div>`;
        const sentence = 'The file episode.en.srt changed after Edit Subtitles read it, so it was left as it is. Open it in Edit Subtitles again.';
        post.mockImplementation((url) => Promise.resolve(url === '/ui/subtitles/apply/clean'
            ? new Response(JSON.stringify({ok: true, data: {routes: [{task_label: 'Clean Subtitle Files', kind: 'external', job: {job_id: 75}}], refused: [], unchanged: []}}))
            : (String(url).startsWith('/ui/subtitles/changed')
                ? new Response(JSON.stringify({ok: true, data: {sentence}}))
                : new Response(step))));
        const modal = mountModal();
        chip('1-a').click();
        const clean = /** @type {HTMLElement} */ (modal.querySelector('[data-subtitle-action="clean"]'));
        clean.dataset.stepReady = '1';
        clean.click();
        await vi.waitFor(() => expect(modal.querySelector('[data-step-slot="body"]').hidden).toBe(false));
        modal.querySelector('[data-action="subtitles.apply"]').click();
        await vi.waitFor(() => expect(modal.querySelector('[data-subtitle-body]').hidden).toBe(false));

        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: JSON.stringify({task_job_id: 75, status: 'completed'})}));

        await vi.waitFor(() => expect(document.querySelector('.toast--warning')?.textContent).toContain(sentence));
        expect(post).toHaveBeenCalledWith('/ui/subtitles/changed?job=75', expect.anything());
        expect(post).not.toHaveBeenCalledWith(expect.stringContaining('/ui/subtitles/trash/waited'), expect.anything());
    });

    it('says that a run of Edit left edits unsaved, and gives them back when Edit opens again', async () => {
        const step = `<div data-step-part="header"></div><div data-step-part="body"></div>
            <div data-step-part="footer"><span class="sm-foot-note"><span data-step-note></span></span><button data-action="subtitles.apply">Save 1 file</button></div>`;
        const table = await import('app/subtitle-step-table');
        const cues = [{start: 0, end: 1000, text: 'Hi.', from: '0:Hello.'}];
        post.mockImplementation((url) => Promise.resolve(url === '/ui/subtitles/apply/edit'
            ? new Response(JSON.stringify({ok: true, data: {routes: [{task_label: 'Edit Subtitle Files', kind: 'external', sources: ['1-a'], job: {job_id: 76}}], refused: []}}))
            : (String(url).startsWith('/ui/subtitles/changed')
                ? new Response(JSON.stringify({ok: true, data: {sentence: '', saved: []}}))
                : new Response(step))));
        const modal = mountModal();
        chip('1-a').click();
        const edit = document.createElement('button');
        edit.dataset.action = 'subtitles.run-action';
        edit.dataset.subtitleAction = 'edit';
        edit.dataset.stepReady = '1';
        button('name').after(edit);
        edit.click();
        await vi.waitFor(() => expect(modal.querySelector('[data-step-slot="body"]').hidden).toBe(false));
        const [key] = table.includedKeys();
        table.setCues(key, cues);
        modal.querySelector('[data-action="subtitles.apply"]').click();
        await vi.waitFor(() => expect(modal.querySelector('[data-subtitle-body]').hidden).toBe(false));
        expect(table.cuesOf(key)).toBeNull();

        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: JSON.stringify({task_job_id: 76, status: 'failed'})}));

        await vi.waitFor(() => expect(document.querySelector('.toast--warning')?.textContent).toContain('The edits of 1 subtitle were not saved, and Edit shows them again when you open it.'));
        edit.click();
        await vi.waitFor(() => expect(table.cuesOf(key)).toEqual(cues));
        expect(document.body.textContent).toContain('The edits that were not saved are back.');
    });

    it('asks nothing about waiting files after a run that was not Move to Trash', async () => {
        const step = `<div data-step-part="header"></div><div data-step-part="body"></div>
            <div data-step-part="footer"><span class="sm-foot-note"><span data-step-note></span></span><button data-action="subtitles.apply">Apply to 1 file</button></div>`;
        post.mockImplementation((url) => Promise.resolve(url === '/ui/subtitles/apply/name'
            ? new Response(JSON.stringify({ok: true, data: {routes: [{task_label: 'Rename Subtitle Files', job: {job_id: 74}}], refused: [], unchanged: []}}))
            : new Response(step)));
        const modal = mountModal();
        chip('1-a').click();
        button('name').click();
        await vi.waitFor(() => expect(modal.querySelector('[data-step-slot="body"]').hidden).toBe(false));
        modal.querySelector('[data-action="subtitles.apply"]').click();
        await vi.waitFor(() => expect(modal.querySelector('[data-subtitle-body]').hidden).toBe(false));

        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: JSON.stringify({task_job_id: 74, status: 'completed'})}));
        await vi.waitFor(() => expect(document.querySelector('[data-subtitle-note-text]').textContent).toBe('Nothing is written until you apply an action.'));

        expect(post).not.toHaveBeenCalledWith(expect.stringContaining('/ui/subtitles/trash/waited'), expect.anything());
        expect(post).not.toHaveBeenCalledWith(expect.stringContaining('/ui/subtitles/changed'), expect.anything());
    });

    it('loads the focused subtitle\'s preview and draws the New Subtitles strip again when the tree refreshes after a step', async () => {
        const step = `<div data-step-part="header"></div><div data-step-part="body"></div>
            <div data-step-part="footer"><span class="sm-foot-note"><span data-step-note></span></span><button data-action="subtitles.apply">Apply to 1 file</button></div>`;
        post.mockImplementation((url) => Promise.resolve(url === '/ui/subtitles/apply/clean'
            ? new Response(JSON.stringify({ok: true, data: {routes: [{task_label: 'Clean Subtitle Files', job: {job_id: 72}}], refused: [], unchanged: []}}))
            : new Response(step)));
        const modal = mountModal({opened: '1-a', strip: '<div class="sm-foot-strip"><div id="new-subtitles-strip" data-new-subtitle-id="41">'
            + '<div class="callout callout--info ns-strip-callout"><span>Bazarr downloaded this subtitle.</span></div></div><div class="sm-foot-strip-note"></div></div>'});
        await Promise.resolve();
        /** @type {HTMLElement} */ (modal.querySelector('.sm-row-track[data-source="1-a"]')).click();
        window.htmx.ajax.mockClear();
        const clean = /** @type {HTMLElement} */ (modal.querySelector('[data-subtitle-action="clean"]'));
        clean.dataset.stepReady = '1';
        clean.click();
        await vi.waitFor(() => expect(modal.querySelector('[data-step-slot="body"]').hidden).toBe(false));

        modal.querySelector('[data-action="subtitles.apply"]').click();
        await vi.waitFor(() => expect(modal.querySelector('[data-subtitle-body]').hidden).toBe(false));
        expect(window.htmx.ajax).not.toHaveBeenCalledWith('GET', expect.stringContaining('/partials/new-subtitles/strip/'), expect.anything());
        // While Clean runs, the note and its Refresh close the strip's blue callout above the strip's buttons.
        const note = /** @type {HTMLElement} */ (modal.querySelector('[data-subtitle-note]'));
        expect(note.parentElement).toBe(modal.querySelector('#new-subtitles-strip .ns-strip-callout'));
        expect(note.lastElementChild).toBe(modal.querySelector('[data-subtitle-refresh]'));
        expect(note.classList.contains('callout')).toBe(false);
        window.dispatchEvent(new CustomEvent('task-progress-event', {detail: JSON.stringify({task_job_id: 72, status: 'completed'})}));
        expect(note.parentElement).toBe(modal.querySelector('.sm-foot-strip-note'));
        expect(/** @type {HTMLElement} */ (modal.querySelector('[data-subtitle-refresh]')).hidden).toBe(true);

        await vi.waitFor(() => expect(window.htmx.ajax).toHaveBeenCalledWith('GET', '/partials/new-subtitles/strip/41', {source: modal.querySelector('#new-subtitles-strip'), target: '#new-subtitles-strip', swap: 'outerHTML'}));
        // The preview column loads the focused subtitle again after the tree and before the strip.
        const urls = window.htmx.ajax.mock.calls.map(([, url]) => String(url));
        const preview = urls.findIndex((url) => url === '/partials/subtitles/preview?' + new URLSearchParams({source: KEYS.external}).toString());
        expect(preview).toBeGreaterThan(urls.findIndex((url) => url.startsWith('/partials/subtitles/tree')));
        expect(preview).toBeLessThan(urls.indexOf('/partials/new-subtitles/strip/41'));
        expect(modal.querySelector('[data-subtitle-note]').hidden).toBe(true);
    });

    it('puts the preview column back to its hint when a refreshed list holds no subtitle, as after Move to Trash', async () => {
        const modal = mountModal();
        await Promise.resolve();
        /** @type {HTMLElement} */ (modal.querySelector('.sm-row-track[data-source="1-a"]')).click();
        const body = /** @type {HTMLElement} */ (document.getElementById('subtitle-preview'));
        body.innerHTML = '<p>The cues of the trashed subtitle</p>';
        window.htmx.ajax.mockClear();
        // The list comes back with no subtitle at all, as Move to Trash on every one leaves it.
        window.htmx.ajax.mockImplementation((method, url) => {
            if (String(url).startsWith('/partials/subtitles/tree')) {
                modal.querySelectorAll('.sm-row-track').forEach((row) => row.remove());
            }
            return Promise.resolve();
        });

        /** @type {HTMLElement} */ (modal.querySelector('[data-action="subtitles.refresh"]')).click();

        await vi.waitFor(() => expect(body.textContent).toContain('Click a subtitle to see its cues.'));
        expect(body.textContent).not.toContain('The cues of the trashed subtitle');
        expect(window.htmx.ajax).not.toHaveBeenCalledWith('GET', expect.stringContaining('/partials/subtitles/preview'), expect.anything());
    });

    it('asks for no strip when the dialog was not opened from New Subtitles', async () => {
        const modal = mountModal();
        await Promise.resolve();

        /** @type {HTMLElement} */ (modal.querySelector('[data-action="subtitles.refresh"]')).click();
        await Promise.resolve();
        await Promise.resolve();

        expect(window.htmx.ajax).toHaveBeenCalledWith('POST', '/partials/subtitles/tree', expect.anything());
        expect(window.htmx.ajax).not.toHaveBeenCalledWith('GET', expect.stringContaining('/partials/new-subtitles/strip/'), expect.anything());
    });

    it('says in words why step 2 did not open when a guard answers with JSON', async () => {
        post.mockImplementation(() => Promise.resolve(new Response(JSON.stringify({ok: false, error: 'Invalid CSRF token', code: 'csrf'}), {status: 403})));
        const modal = mountModal();
        chip('1-a').click();
        button('name').click();

        await vi.waitFor(() => expect(document.querySelector('[data-subtitle-note-text]').textContent).toBe('Invalid CSRF token'));
        expect(modal.querySelector('[data-subtitle-body]').hidden).toBe(false);
    });

    it('keeps step 2 open and says why when the Apply is refused', async () => {
        const step = `<div data-step-part="header"></div><div data-step-part="body"></div>
            <div data-step-part="footer"><span class="sm-foot-note"><span data-step-note></span></span><button data-action="subtitles.apply">Apply to 1 file</button></div>`;
        post.mockImplementation((url) => Promise.resolve(url === '/ui/subtitles/apply/name'
            ? new Response(JSON.stringify({ok: false, error: {message: 'None of the selected subtitles can be processed.'}}), {status: 422})
            : new Response(step)));
        const modal = mountModal();
        chip('1-a').click();
        button('name').click();
        await vi.waitFor(() => expect(modal.querySelector('[data-step-slot="body"]').hidden).toBe(false));

        modal.querySelector('[data-action="subtitles.apply"]').click();

        await vi.waitFor(() => expect(modal.querySelector('[data-step-note]').textContent).toBe('None of the selected subtitles can be processed.'));
        expect(modal.querySelector('[data-step-slot="footer"] .sm-foot-note').classList.contains('is-warning')).toBe(true);
        expect(modal.querySelector('[data-action="subtitles.apply"]').disabled).toBe(false);
    });

    it('counts received files in the bar with the right number', () => {
        expect(receivedSummary(8, 6, 2)).toBe('8 files received. 6 are matched and 2 need a video. None is saved yet.');
        expect(receivedSummary(1, 1, 0)).toBe('1 file received. 1 is matched and 0 need a video. None is saved yet.');
    });
});
