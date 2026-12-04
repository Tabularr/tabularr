/**
 * Tests for online-presets.js. The website's presets in the templates view, and Import… opening the review.
 *
 * Mirrors: web/assets/js/app/online-presets.js
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { resetOnlinePresets, turnOnOnline, readList, retryList } from 'app/online-presets';
import { resetPresetBrowsers } from 'app/preset-browser';
import { backFromTemplates, enterTemplatesView, importSelectedTemplates, leaveTemplatesView, openTemplate, searchTemplates, setTemplateOrigin } from 'app/templates';
import { presetBrowserHtml } from './support/preset-browser-dom.js';
import { appState } from 'app/state';
import { backFromPresetReview, resetPresetReviews, savePresetReview } from 'app/preset-review';

const EVIL = '"><img src=x onerror=alert(1)>';
const ONLINE = 'presets.tabularr.com';

const entry = (id, extra = {}) => ({id, name: 'Preset ' + id, category: 'Video', description: 'Says ' + id, keywords: ['words of ' + id], author: 'marlowe-example', license: 'CC BY 4.0', number: 2, url: 'x', gone: false, ...extra});

const preview = (type, extra = {}) => ({
    entry: {}, source: {id: 'aaaa0001', author: 'marlowe-example', license: 'CC BY 4.0', number: 2, changed: false}, seal: 'a-seal', fingerprint: 'a-print', refused: '', made_with: 'The preset was made with Tabularr 0.1.0-beta.', maker: 'Tabularr 0.1.0-beta',
    config: type === 'column' ? [{key: 'file.filename', enabled: true}] : type === 'filter' ? {rules: [{source: 'file', field: 'file_size', operator: 'gt', values: ['1']}], additional_files: 'title'} : {version: 2, styles: [{columns: [{source: 'file', field: 'file_size'}], operator: 'gt', values: ['1'], when: [], decoration: {}}]},
    notes: [], words: {lead: 'It does this:', lines: [{text: 'One', join: 'AND'}, {text: EVIL, join: ''}]}, ...extra,
});

/** What the server answers, by the end of the address, and what was asked of it. */
let answers;
let asked;

const el = (type, part) => document.getElementById(`${type}-builder-templates-${part}`);
const rows = (type) => [...el(type, 'list').querySelectorAll('.preset-browser-item')];
const names = (type) => rows(type).map((row) => row.querySelector('h3').textContent);
/** What a part says, with the spaces that hold a number to its unit as plain ones. */
const said = (type, part) => el(type, part).textContent.replace(/ /g, ' ');
const online = () => asked.filter((request) => request.url.includes('/online/'));
const settle = async () => { for (let i = 0; i < 5; i++) { await Promise.resolve(); await new Promise((done) => setTimeout(done)); } };

beforeEach(() => {
    resetOnlinePresets();
    resetPresetBrowsers();
    resetPresetReviews();
    appState.templateSearch = {column: '', filter: '', style: ''};
    appState.templateImportIds = {column: [], filter: [], style: []};
    appState.templateMultiSelect = {column: false, filter: false, style: false};
    localStorage.removeItem('media_ui_preset_browser_view');
    asked = [];
    answers = {
        'online/list': {status: 200, body: {ok: true, data: {presets: [entry('aaaa0001'), entry('aaaa0002', {category: 'Audio', author: ''})], read_at: Math.floor(Date.now() / 1000) - 7200, kept: true}}},
        'online/saved': {status: 200, body: {ok: true, data: {told: true}}},
        'settings/save': {status: 200, body: {ok: true}},
    };
    vi.stubGlobal('fetch', vi.fn(async (url, init = {}) => {
        const form = init.body instanceof URLSearchParams || init.body instanceof FormData ? Object.fromEntries(init.body) : {};
        asked.push({url: String(url), form});
        const key = Object.keys(answers).find((end) => String(url).includes(end));
        const answer = typeof answers[key] === 'function' ? answers[key](form) : answers[key];
        if (!answer) {
            throw new Error('Nothing answers ' + url);
        }
        return {ok: answer.status < 400, status: answer.status, json: async () => answer.body, text: async () => JSON.stringify(answer.body)};
    }));
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe.each(['column', 'filter', 'style'])('online presets in the %s builder', (type) => {
    beforeEach(async () => {
        document.body.innerHTML = presetBrowserHtml(type);
        el(type, 'import').dataset.tooltip = 'Saves templates as presets.';
        answers['online/preview'] = {status: 200, body: {ok: true, data: preview(type)}};
        answers['presets/save'] = {status: 200, body: {ok: true, data: {presets: [{id: '9', name: 'Preset aaaa0001'}], saved_preset_id: '9'}}};
        answers['browse/details'] = {status: 200, body: {ok: true, data: {details: {size: 1, columns: [], marks: [], rules: [], also: '', headers: [], lines: [], file: '{}'}, preview: null}}};
        appState[type + 'TemplatesLoaded'] = true;
        appState.presetTemplates[type] = [{id: 'included', name: 'An Included One', category: 'Video', description: 'It ships.', keywords: [], config: type === 'column' ? [] : {rules: [], styles: []}, card: null}];
        appState[type + 'Presets'] = [];
        await enterTemplatesView(type);
    });

    const openOnline = async () => {
        setTemplateOrigin(type, 'online');
        await settle();
    };

    const openPreset = async (id) => {
        openTemplate(type, id);
        await settle();
    };

    const review = () => document.getElementById(`${type}-builder-review`);
    const reviewSaid = () => review().textContent.replace(/\u00A0/g, ' ');
    const reviewStatus = () => document.getElementById(`${type}-builder-review-status`).textContent;
    const view = () => document.getElementById(`${type}-builder-modal`).getAttribute('data-view');
    const nameField = () => document.getElementById(`${type}-builder-review-name`);
    const saveButton = () => document.getElementById(`${type}-builder-review-save`);

    it('opens on the included templates and asks the website nothing', async () => {
        await settle();
        expect(online()).toEqual([]);
        expect(names(type)).toEqual(['An Included One']);
    });

    it('is offered with one sentence while it is off, and turned on by its button', async () => {
        answers['online/list'] = {status: 409, body: {ok: false, error: 'Online presets are off.', problem: 'off', passing: false}};
        await openOnline();
        expect(said(type, 'empty')).toContain('at most once a day, asks once for each preset you preview, and tells the site once more when you save one');
        expect(el(type, 'empty').querySelector('button').dataset.action).toBe('builder.online-turn-on');
        expect([el(type, 'main').hidden, el(type, 'import').hidden]).toEqual([true, true]);

        answers['online/list'] = {status: 200, body: {ok: true, data: {presets: [entry('aaaa0001')], read_at: 0, kept: true}}};
        await turnOnOnline(type);
        expect(asked.find((request) => request.url.includes('settings/save')).form).toMatchObject({key: 'ui.online_presets', value: '1'});
        expect(rows(type)).toHaveLength(1);
        expect(el(type, 'empty').hidden).toBe(true);
    });

    it('says why it could not be turned on', async () => {
        answers['online/list'] = {status: 409, body: {ok: false, error: 'off', problem: 'off'}};
        await openOnline();
        answers['settings/save'] = {status: 500, body: {ok: false, error: 'The database is read-only.'}};
        await turnOnOnline(type);
        expect(el(type, 'status').textContent).toContain('The database is read-only.');
        expect(rows(type)).toEqual([]);
    });

    it('lists who made each, and opens none by itself', async () => {
        await openOnline();
        expect(names(type)).toEqual(['Preset aaaa0001', 'Preset aaaa0002']);
        expect(el(type, 'list').textContent).toContain('by marlowe-example');
        expect(el(type, 'kept').textContent).toBe('List read 2 hours ago');
        expect(el(type, 'browser').dataset.mode).toBe('browse');
        expect(['selection-control', 'customize', 'add', 'count', 'import'].map((part) => el(type, part).hidden)).toEqual([true, true, true, true, true]);
        expect(online()).toHaveLength(1);
    });

    it('searches what it has without asking', async () => {
        await openOnline();
        searchTemplates(type, 'words AAAA0002');
        expect(rows(type).map((row) => row.dataset.templateId)).toEqual(['aaaa0002']);
        searchTemplates(type, 'nothing at all');
        expect(rows(type)).toEqual([]);
        expect(online()).toHaveLength(1);
        expect(asked.every((request) => !JSON.stringify(request).includes('nothing at all'))).toBe(true);
    });

    it('opens a preset\'s details from this server and asks the website nothing', async () => {
        await openOnline();
        await openPreset('aaaa0001');
        expect(online().filter((request) => request.url.endsWith('preview'))).toHaveLength(0);
        expect(asked.find((request) => request.url.includes('browse/details')).form).toMatchObject({type, origin: 'online', id: 'aaaa0001'});
        expect(said(type, 'details')).toContain('marlowe-example');
        expect(el(type, 'import').disabled).toBe(false);
        expect(el(type, 'import-label').textContent).toBe('Import…');
    });

    it('reviews before it saves, and saves with the source', async () => {
        await openOnline();
        await openPreset('aaaa0001');
        appState[type + 'Presets'] = [{id: '1', name: 'Preset aaaa0001'}];
        await importSelectedTemplates(type);
        expect(asked.some((request) => request.url.includes('presets/save'))).toBe(false);
        expect(view()).toBe('review');
        expect(nameField().value).toBe('Preset aaaa0001 (1)');
        expect(reviewSaid()).toContain('It does this:');
        expect(reviewSaid()).toContain('It never changes by itself.');
        expect(reviewSaid()).not.toContain('left out');
        expect(saveButton().textContent).toBe('Save');

        backFromPresetReview(type);
        expect(view()).toBe('templates');
        expect([el(type, 'details').hidden, el(type, 'import-label').textContent]).toEqual([false, 'Import…']);
        await importSelectedTemplates(type);
        nameField().value = 'My Own Name';
        await savePresetReview(type);
        await settle();

        const saved = asked.find((request) => request.url.endsWith(`/${type}-presets/save`));
        expect(saved.form).toMatchObject({name: 'My Own Name', preset_id: '', source_seal: 'a-seal', source_fingerprint: 'a-print'});
        expect(JSON.parse(saved.form.source_json)).toEqual({id: 'aaaa0001', author: 'marlowe-example', license: 'CC BY 4.0', number: 2, changed: false});
        expect(online().filter((request) => request.url.endsWith('preview'))).toHaveLength(1);
        expect(online().filter((request) => request.url.endsWith('saved')).map((request) => request.form.id)).toEqual(['aaaa0001']);
        expect(view()).toBe('default');
    });

    it('saves the preset all the same when the website does not hear of it', async () => {
        answers['online/saved'] = () => { throw new Error('gone'); };
        await openOnline();
        await openPreset('aaaa0001');
        await importSelectedTemplates(type);
        await savePresetReview(type);
        await settle();
        expect(view()).toBe('default');
        expect(reviewStatus()).toBe('');
    });

    it('tells the website nothing when the save fails, and stays in the review', async () => {
        answers['presets/save'] = {status: 400, body: {ok: false, error: 'The styles could not be read.'}};
        await openOnline();
        await openPreset('aaaa0001');
        await importSelectedTemplates(type);
        await savePresetReview(type);
        await settle();
        expect(reviewStatus()).toContain('The styles could not be read.');
        expect(view()).toBe('review');
        expect(saveButton().disabled).toBe(false);
        expect(online().some((request) => request.url.endsWith('saved'))).toBe(false);
    });

    it('reviews what a save keeps of a preset, when the list is older', async () => {
        answers['online/preview'] = {status: 200, body: {ok: true, data: preview(type, {
            entry: entry('aaaa0001', {name: 'Renamed', author: 'someone-else on GitHub', license: 'CC0 1.0', number: 3}),
            source: {id: 'aaaa0001', author: 'someone-else on GitHub', license: 'CC0 1.0', number: 3, changed: false},
        })}};
        await openOnline();
        await openPreset('aaaa0001');
        await importSelectedTemplates(type);
        expect(reviewSaid()).toContain('Renamed, version 3, by someone-else on GitHub, under CC0 1.0, from presets.tabularr.com.');
    });

    it('asks for a name', async () => {
        await openOnline();
        await openPreset('aaaa0001');
        await importSelectedTemplates(type);
        nameField().value = '   ';
        await savePresetReview(type);
        expect(reviewStatus()).toContain('Give the preset a name.');
        expect(asked.some((request) => request.url.includes('presets/save'))).toBe(false);
    });

    it('names what is left out, and the saved preset counts as changed', async () => {
        answers['online/preview'] = {status: 200, body: {ok: true, data: preview(type, {source: {id: 'aaaa0001', author: 'marlowe-example', license: 'CC BY 4.0', number: 2, changed: true}, notes: ['Part 1 was left out.', EVIL]})}};
        await openOnline();
        await openPreset('aaaa0001');
        await importSelectedTemplates(type);
        expect(reviewSaid()).toContain('2 parts of this preset are left out by this version.');
        expect(reviewSaid()).toContain('Part 1 was left out.');
        await savePresetReview(type);
        await settle();
        expect(JSON.parse(asked.find((request) => request.url.endsWith(`/${type}-presets/save`)).form.source_json).changed).toBe(true);
    });

    it('imports nothing that would lose a rule, and says why in the review', async () => {
        answers['online/preview'] = {status: 200, body: {ok: true, data: preview(type, {refused: 'Condition 2 is on a field this version lacks.', config: [], words: null})}};
        await openOnline();
        await openPreset('aaaa0001');
        await importSelectedTemplates(type);
        expect(reviewSaid()).toContain('cannot be imported. Condition 2 is on a field this version lacks.');
        expect(saveButton().disabled).toBe(true);
        expect(await savePresetReview(type)).toBe('');
        expect(asked.some((request) => request.url.includes('presets/save'))).toBe(false);
    });

    it('says a preset is no longer online, and lets it come back', async () => {
        answers['online/preview'] = {status: 502, body: {ok: false, error: 'This preset is no longer on presets.tabularr.com.', problem: 'gone', passing: false}};
        await openOnline();
        await openPreset('aaaa0001');
        await importSelectedTemplates(type);
        expect(el(type, 'status').textContent).toBe('This preset is no longer on presets.tabularr.com.');
        expect(view()).toBe('templates');

        answers['online/preview'] = {status: 200, body: {ok: true, data: preview(type)}};
        await importSelectedTemplates(type);
        await settle();
        expect(view()).toBe('review');
        backFromPresetReview(type);
        expect(el(type, 'status').textContent).toBe('');
    });

    it('offers another try where one can help', async () => {
        answers['online/list'] = {status: 502, body: {ok: false, error: 'presets.tabularr.com took too long to answer.', problem: 'slow', passing: true}};
        await openOnline();
        expect(said(type, 'empty')).toContain('presets.tabularr.com took too long to answer.');
        expect(el(type, 'empty').querySelector('[data-action="builder.online-retry"]')).not.toBeNull();

        answers['online/list'] = {status: 502, body: {ok: false, error: 'Update Tabularr to read it.', problem: 'later', passing: false}};
        await readList(type);
        expect(el(type, 'empty').querySelector('[data-action="builder.online-retry"]')).toBeNull();

        answers['online/list'] = {status: 200, body: {ok: true, data: {presets: [], read_at: 0, kept: true}}};
        await readList(type);
        expect(said(type, 'empty')).toContain('No one has shared a');
    });

    it('says when a Try Again of the list fails again, with the time it tried', async () => {
        vi.useFakeTimers({toFake: ['Date']});
        try {
            vi.setSystemTime(new Date(2026, 10, 28, 12, 35, 10));
            answers['online/list'] = {status: 502, body: {ok: false, error: 'presets.tabularr.com took too long to answer.', problem: 'slow', passing: true}};
            await openOnline();
            expect(said(type, 'empty')).not.toContain('Tried again');

            await retryList(type);
            expect(said(type, 'empty')).toContain('presets.tabularr.com took too long to answer.');
            expect(said(type, 'empty')).toContain('Tried again at 12:35, and it failed again.');

            await readList(type);
            expect(said(type, 'empty')).not.toContain('Tried again');
        } finally {
            vi.useRealTimers();
        }
    });

    it('says when Tabularr asks again after a failed read, and offers no try before then', async () => {
        vi.useFakeTimers({toFake: ['Date', 'setTimeout', 'clearTimeout']});
        try {
            vi.setSystemTime(new Date(2026, 10, 27, 14, 31, 15));
            const at = new Date(2026, 10, 27, 14, 32, 15).toLocaleTimeString([], {hour: 'numeric', minute: '2-digit', second: '2-digit'});
            answers['online/list'] = {status: 502, body: {ok: false, error: 'presets.tabularr.com took too long to answer.', problem: 'slow', passing: true, retry_in: 60}};
            const opened = openOnline();
            for (let step = 0; step < 10; step++) {
                await vi.advanceTimersByTimeAsync(10);
            }
            await opened;
            const retry = () => el(type, 'empty').querySelector('[data-action="builder.online-retry"]');
            expect(said(type, 'empty')).toContain(`Tabularr waits a minute after a request that failed, so it asks ${ONLINE} again after ${at}.`);
            expect(retry().disabled).toBe(true);

            await vi.advanceTimersByTimeAsync(61_000);
            expect(retry().disabled).toBe(false);
            expect(said(type, 'empty')).not.toContain('Tabularr waits a minute');
        } finally {
            vi.useRealTimers();
        }
    });

    it('ends the wait after a minute even when the clock is set back meanwhile', async () => {
        vi.useFakeTimers({toFake: ['Date', 'setTimeout', 'clearTimeout']});
        try {
            vi.setSystemTime(new Date(2026, 10, 27, 14, 31, 15));
            answers['online/list'] = {status: 502, body: {ok: false, error: 'presets.tabularr.com took too long to answer.', problem: 'slow', passing: true, retry_in: 60}};
            const opened = openOnline();
            for (let step = 0; step < 10; step++) {
                await vi.advanceTimersByTimeAsync(10);
            }
            await opened;
            const retry = () => el(type, 'empty').querySelector('[data-action="builder.online-retry"]');
            expect(retry().disabled).toBe(true);

            vi.setSystemTime(new Date(2026, 10, 27, 13, 31, 20));
            await vi.advanceTimersByTimeAsync(61_000);
            expect(retry().disabled).toBe(false);
            expect(said(type, 'empty')).not.toContain('Tabularr waits a minute');
        } finally {
            vi.useRealTimers();
        }
    });

    it('says when a Try Again of a list kept from before finds the website down again', async () => {
        vi.useFakeTimers({toFake: ['Date']});
        try {
            vi.setSystemTime(new Date(2026, 10, 28, 12, 35, 10));
            answers['online/list'].body.data.stale = true;
            answers['online/list'].body.data.read_at = Math.floor(Date.now() / 1000) - 7200;
            await openOnline();
            expect(el(type, 'note').textContent).toContain('could not be reached');
            expect(el(type, 'note').textContent).not.toContain('Tried again');

            await retryList(type);
            expect(el(type, 'note').textContent.replace(/ /g, ' ')).toContain('Tried again at 12:35, and it failed again.');

            answers['online/list'].body.data.stale = false;
            await retryList(type);
            expect(el(type, 'note').hidden).toBe(true);
            expect(el(type, 'note').textContent).not.toContain('Tried again');
        } finally {
            vi.useRealTimers();
        }
    });

    it('says when Tabularr asks again under a kept list that is old', async () => {
        answers['online/list'].body.data = {...answers['online/list'].body.data, stale: true, problem: 'presets.tabularr.com took too long to answer.', passing: true, retry_in: 45};
        await openOnline();
        expect(said(type, 'note')).toContain('Tabularr waits a minute after a request that failed, so it asks');
        expect(el(type, 'note').querySelector('[data-action="builder.online-retry"]').disabled).toBe(true);
    });

    it('says the list was cut and how many presets it holds', async () => {
        answers['online/list'].body.data = {...answers['online/list'].body.data, cut: true, held: 2500};
        await openOnline();
        expect(el(type, 'note').hidden).toBe(false);
        expect(said(type, 'note')).toBe(`${ONLINE} lists more presets than Tabularr reads, so Tabularr keeps only its newest 2,500 presets, counting every kind together, and the older ones are not shown here.`);
    });

    it('says nothing of a whole list', async () => {
        answers['online/list'].body.data = {...answers['online/list'].body.data, cut: false, held: 2};
        await openOnline();
        expect(el(type, 'note').hidden).toBe(true);
    });

    it('says when the list cannot be kept', async () => {
        answers['online/list'].body.data.kept = false;
        await openOnline();
        expect(el(type, 'kept').textContent).toContain('could not be kept on this server');
    });

    it('says so when it is turned off elsewhere', async () => {
        await openOnline();
        await openPreset('aaaa0001');
        answers['online/preview'] = {status: 409, body: {ok: false, error: 'off', problem: 'off'}};
        await importSelectedTemplates(type);
        await settle();
        backFromTemplates(type);
        expect(said(type, 'empty')).toContain('Online presets are off');
    });

    it('puts the included templates back', async () => {
        await openOnline();
        await openPreset('aaaa0001');
        setTemplateOrigin(type, 'included');
        expect(names(type)).toEqual(['An Included One']);
        expect(['empty', 'note', 'kept', 'rating', 'works-control'].map((part) => el(type, part).hidden)).toEqual([true, true, true, true, true]);
        expect(['main', 'selection-control'].map((part) => el(type, part).hidden)).toEqual([false, false]);
        expect([el(type, 'import-label').textContent, el(type, 'import').dataset.tooltip]).toEqual(['Import Template', 'Saves templates as presets.']);

        // A slow answer that comes now draws nothing.
        setTemplateOrigin(type, 'online');
        setTemplateOrigin(type, 'included');
        await settle();
        expect(names(type)).toEqual(['An Included One']);
    });

    it('writes nothing a stranger wrote as markup', async () => {
        answers['online/list'].body.data.presets = [entry('aaaa0001', {name: EVIL, author: EVIL, description: EVIL, category: EVIL, license: EVIL, keywords: [EVIL]})];
        answers['online/preview'] = {status: 200, body: {ok: true, data: preview(type, {made_with: EVIL, maker: EVIL, notes: [EVIL], words: {lead: EVIL, lines: [{text: EVIL, join: EVIL}]}})}};
        await openOnline();
        const strangers = () => document.querySelectorAll('img, [onerror]');
        expect(strangers()).toHaveLength(0);
        await openPreset('aaaa0001');
        expect(strangers()).toHaveLength(0);
        await importSelectedTemplates(type);
        expect(strangers()).toHaveLength(0);
        expect(nameField().value).toBe(EVIL);
        expect(reviewSaid()).toContain(EVIL);
        backFromPresetReview(type);

        answers['online/preview'] = {status: 502, body: {ok: false, error: EVIL, problem: 'unreadable', passing: true}};
        answers['online/list'].body.data.presets = [entry('aaaa0009')];
        await readList(type);
        await openPreset('aaaa0009');
        await importSelectedTemplates(type);
        expect(strangers()).toHaveLength(0);
        leaveTemplatesView(type);
    });
});
