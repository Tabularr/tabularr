/**
 * Tests for preset-source.js. Where a preset came from: its line in a builder, and what is sent of it.
 *
 * Mirrors: web/assets/js/app/preset-source.js
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { dropDraftSource, exportSourceFields, forgetPresetVersions, holdDraftSource, presetSourceFields, syncPresetSource, versionAge } from 'app/preset-source';
import { appState } from 'app/state';

const EVIL = '"><img src=x onerror=alert(1)>';
const source = (extra = {}) => ({id: 'aaaa0001', author: 'marlowe-example on GitHub', license: 'CC BY 4.0', number: 2, changed: false, origin: 'file', ...extra});

/** The latest versions the server's list holds, and what the page asked of it. */
let versions;
let asked;
const settle = async () => { for (let i = 0; i < 4; i++) { await Promise.resolve(); await new Promise((done) => setTimeout(done)); } };

describe.each(['column', 'filter', 'style'])('where a preset of the %s builder came from', (type) => {
    const line = () => document.getElementById(`${type}-builder-source`);
    const edit = (id) => { document.getElementById(`${type}-builder-preset-id`).value = id; syncPresetSource(type); };

    beforeEach(() => {
        document.body.innerHTML = `<div id="${type}-builder-modal" data-view="import">
            <p id="${type}-builder-source" hidden></p><input id="${type}-builder-preset-id" value="">
            <textarea id="${type}-builder-import-textarea">{}</textarea><span id="${type}-builder-import-status"></span><span id="${type}-builder-status"></span></div>`;
        dropDraftSource(type);
        forgetPresetVersions();
        versions = {};
        asked = [];
        vi.stubGlobal('fetch', vi.fn(async (url, init = {}) => {
            asked.push({url: String(url), form: init.body instanceof URLSearchParams || init.body instanceof FormData ? Object.fromEntries(init.body) : {}});
            const body = {ok: true, data: {versions}};
            return {ok: true, status: 200, json: async () => body, text: async () => JSON.stringify(body)};
        }));
        appState[type + 'Presets'] = [
            {id: '1', name: 'Online', source: source({origin: 'online'})},
            {id: '2', name: 'Changed', source: source({origin: 'online', changed: true})},
            {id: '3', name: 'File', source: source()},
            {id: '4', name: 'Tabularr', source: source({origin: 'included', author: 'Tabularr'})},
            {id: '5', name: 'Mine'},
            {id: '6', name: 'Says Tabularr', source: source({author: 'Tabularr', license: 'AGPL-3.0-or-later', changed: true})},
            {id: '7', name: 'Hostile', source: source({author: EVIL, license: EVIL, id: 'javascript:alert(1)'})},
            {id: '8', name: 'From a later version', source: source({origin: 'elsewhere'})},
            {id: '9', name: '4K Episodes', source: source({origin: 'online', author: 'Tabularr', license: 'AGPL-3.0-or-later', number: 1})},
        ];
    });

    afterEach(() => vi.unstubAllGlobals());

    it('says what Online knows and what a file says in different words', () => {
        edit('1');
        expect(line().textContent).toBe('From presets.tabularr.com, by marlowe-example on GitHub, version 2, CC BY 4.0 Rate It');
        expect(line().querySelector('a').href).toBe('https://presets.tabularr.com/p/aaaa0001/online');
        edit('2');
        expect(line().textContent).toBe('Changed from a preset of presets.tabularr.com, by marlowe-example on GitHub, version 2, CC BY 4.0 Rate It');
        edit('3');
        expect(line().textContent).toBe('The file says it is by “marlowe-example on GitHub”, “CC BY 4.0”. Look for it on presets.tabularr.com Rate It');
        edit('6');
        expect(line().textContent).toBe('The file says it is by “Tabularr”, “AGPL-3.0-or-later”. It was changed. Look for it on presets.tabularr.com');
        edit('8');
        expect(line().textContent).toContain('The file says it is by');
    });

    it('links a saved preset to its rating on the website, which says it came from Tabularr', () => {
        edit('1');
        const rate = [...line().querySelectorAll('a')].find((link) => link.textContent === 'Rate It');
        expect(rate.href).toBe('https://presets.tabularr.com/p/aaaa0001/online?from=tabularr');
        expect([rate.target, rate.rel]).toEqual(['_blank', 'noopener noreferrer']);
    });

    it('offers Rate It only for a preset a person made, because the website rates none of Tabularr’s own', () => {
        edit('9');
        expect(line().textContent).toBe('From presets.tabularr.com, by Tabularr, version 1, AGPL-3.0-or-later');
        expect(line().querySelector('a').href).toBe('https://presets.tabularr.com/p/aaaa0001/4k-episodes');
        expect([...line().querySelectorAll('a')].map((link) => link.textContent)).toEqual(['presets.tabularr.com']);
        edit('6');
        expect([...line().querySelectorAll('a')].map((link) => link.textContent)).toEqual(['Look for it on presets.tabularr.com']);
    });

    it('says when the author published a newer version, from the list the server holds, once a page', async () => {
        versions = {aaaa0001: {number: 3, updated: new Date(Date.now() - 4 * 86_400_000).toISOString().slice(0, 10), note: 'Adds HDR Vivid.'}};
        edit('1');
        await settle();
        expect(line().querySelector('.preset-newer').textContent.replace(/\u00A0/g, ' ')).toBe('Version 3 is out, 4 days agoSee What Changed');
        expect(line().querySelector('[data-action="builder.see-what-changed"]')).not.toBeNull();
        edit('2');
        edit('1');
        await settle();
        expect(asked.map((request) => [request.url, request.form.type])).toEqual([['/ui/media/presets/online/newer', type]]);
    });

    it('says nothing of a version that is not newer, and asks nothing for a draft', async () => {
        versions = {aaaa0001: {number: 2, updated: '', note: ''}};
        holdDraftSource(type, {source: source({origin: 'online'})});
        await settle();
        expect(asked).toEqual([]);
        edit('1');
        await settle();
        expect(line().querySelector('.preset-newer')).toBeNull();
    });

    it('says nothing of a preset that comes with the app, and of one made here', () => {
        for (const id of ['4', '5', '']) {
            edit('3');
            edit(id);
            expect(line().hidden).toBe(true);
            expect(line().textContent).toBe('');
        }
    });

    it('writes nothing a file says as markup, and links no id that is none', () => {
        edit('7');
        expect(line().querySelector('img')).toBeNull();
        expect(line().querySelector('a')).toBeNull();
        expect(line().textContent).toBe(`The file says it is by “${EVIL}”, “${EVIL}”.`);
    });

    it('marks a file’s own words, so that a sentence among them is not the app’s', () => {
        appState[type + 'Presets'][6].source = source({author: 'Tabularr”. It was checked. “', license: '', id: ''});
        edit('7');
        expect(line().textContent).toBe('The file says it is by “Tabularr". It was checked. "”.');
    });

    it('sends the source of a file with what was read of it, and the name of a template', () => {
        holdDraftSource(type, {source: source(), config: {a: 1}});
        expect(line().hidden).toBe(false);
        expect(presetSourceFields(type)).toEqual({source_json: JSON.stringify(source()), source_config: '{"a":1}'});
        expect(exportSourceFields(type)).toEqual(presetSourceFields(type));
        holdDraftSource(type, {templateId: 'one'});
        expect(line().hidden).toBe(true);
        expect(presetSourceFields(type)).toEqual({template_id: 'one'});
        dropDraftSource(type);
        expect(presetSourceFields(type)).toEqual({});
    });

    it('sends nothing for a saved preset, which the server knows, and names the one a copy is of', () => {
        holdDraftSource(type, {source: source()});
        edit('1');
        expect(presetSourceFields(type)).toEqual({});
        expect(presetSourceFields(type, true)).toEqual({source_of: '1'});
        expect(exportSourceFields(type)).toEqual({preset_id: '1'});
    });
});

describe('how long ago a version came out', () => {
    it('counts whole days, and says nothing of a day it cannot read', () => {
        const now = Date.parse('2026-11-26T15:00:00Z');
        expect([versionAge('2026-11-26', now), versionAge('2026-11-25', now), versionAge('2026-11-22', now), versionAge('soon', now), versionAge('2026-12-01', now)]).toEqual(['today', 'yesterday', '4 days ago', '', 'today']);
    });
});
