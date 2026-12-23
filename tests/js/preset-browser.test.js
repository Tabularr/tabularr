/**
 * The preset browser in a builder's Templates view: Included and Online as cards, the List view,
 * the rail, one preset's details, and what each asks of the server.
 *
 * Mirrors: web/assets/js/app/preset-browser.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {resetOnlinePresets} from 'app/online-presets';
import {resetPresetBrowsers} from 'app/preset-browser';
import {backFromTemplates, enterTemplatesView, importSelectedTemplates, openTemplate, retryPresetTemplates, searchTemplates, setTemplateOrigin, toggleTemplateCheck, toggleTemplateMultiSelect} from 'app/templates';
import {backFromPresetReview, resetPresetReviews, savePresetReview} from 'app/preset-review';
import {drawOnYours, searchDetails, yoursLead, setBrowserCategory, setBrowserRating, setBrowserSort, setBrowserView, setBrowserWorks, setDetailsTab, stepPreset} from 'app/preset-browser';
import {appState} from 'app/state';
import {presetBrowserHtml} from './support/preset-browser-dom.js';

const EVIL = '"><img src=x onerror=alert(1)>';

const mark = (sample, columns, condition, styles = 1) => ({sample_html: `<span class="style-deco">${sample}</span>`, columns, condition, styles});

const card = (type, id) => ({
    column: {size: 3, columns: ['Filename', 'Title', 'Size'], marks: [], marked: 0, rules: [], headers: ['Filename', 'Title', 'Size']},
    filter: {size: 2, columns: ['Text · Format'], marks: [], marked: 0, rules: [{field: 'Text · Format', operator: '=', values: ['ASS', id], join: ''}, {field: 'General · Video Count', operator: '≥', values: ['1'], join: 'AND'}], headers: []},
    style: {size: 8, columns: ['Video · Format'], marks: [mark('HEVC', ['Video · Format'], '= HEVC'), mark(id, ['Video · Format'], '= ' + id)], marked: 2, rules: [], headers: []},
})[type];

const template = (type, id, name, category, extra = {}) => ({id, name, category, description: 'Says ' + name, keywords: ['word-' + id], preset_type: type, config: [], card: card(type, id), ...extra});

/** Each kind's rows in a preset file, which the details draw as the builder draws them. */
const CONFIGS = {
    column: [{key: 'file.filename', width: '300px'}, {key: 'video.format'}],
    filter: {rules: [{source: 'text', field: 'format', operator: 'eq', values: ['ASS']}, {source: 'audio', field: 'format', operator: 'eq', values: ['DTS'], connector: 'or'}]},
    style: {styles: [
        {columns: [{source: 'video', field: 'format'}], operator: 'eq', values: ['HEVC'], decoration: {color: 'style-green'}},
        {columns: [{source: 'audio', field: 'format'}], operator: 'eq', values: ['DTS'], decoration: {icon: 'fa-check'}},
        {columns: [{source: 'video', field: 'format'}], operator: 'eq', values: ['AV1'], decoration: {color: 'style-blue'}},
    ]},
};

const details = (type) => ({
    size: 4, columns: ['Video · Format', 'Audio · Format'], also: '', headers: [], lines: ['File · Filename', 'Video · Format'], file: JSON.stringify({name: 'Big', config: CONFIGS[type]}),
    rules: type === 'filter' ? [{field: 'Text · Format', operator: '=', values: ['ASS'], join: ''}, {field: 'Audio · Format', operator: '=', values: ['DTS'], join: 'OR'}] : [],
    marks: type === 'style' ? [mark('HEVC', ['Video · Format'], '= HEVC', 2), mark('DTS', ['Audio · Format'], '= DTS'), mark('AV1', ['Video · Format'], '= AV1')] : [],
});

const entry = (id, extra = {}) => ({id, name: 'Preset ' + id, category: 'Video', description: 'Says ' + id, keywords: [], author: 'marlowe-example', license: 'CC BY 4.0', number: 2,
    url: 'x', gone: false, standing: {count: 0, average: null, order: null}, saves: 0, published: '', updated: '', refused: '', card: null, ...extra});

let answers;
let asked;
const el = (type, part) => document.getElementById(`${type}-builder-templates-${part}`);
const names = (type) => [...el(type, 'list').querySelectorAll('h3, .preset-browser-td--name')].map((node) => node.textContent.trim());
const settle = async () => { for (let i = 0; i < 5; i++) { await Promise.resolve(); await new Promise((done) => setTimeout(done)); } };
/** Waits out the moment Preview waits before it asks, and the answer. */
const settlePreview = async () => { await new Promise((done) => setTimeout(done, 300)); await settle(); };
const yoursAsked = () => asked.filter((request) => request.url.endsWith('browse/yours'));
const DRAWN = '<table class="media-table"><tbody><tr class="media-row"><td><div class="vc">A Title</div></td></tr></tbody></table>';

beforeEach(() => {
    resetOnlinePresets();
    resetPresetReviews();
    resetPresetBrowsers();
    appState.templateSearch = {column: '', filter: '', style: ''};
    appState.templateImportIds = {column: [], filter: [], style: []};
    appState.templateMultiSelect = {column: false, filter: false, style: false};
    appState.activeStylePresetIds = [];
    localStorage.removeItem('media_ui_preset_browser_view');
    asked = [];
    answers = {};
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

describe.each(['column', 'filter', 'style'])('the %s browser', (type) => {
    beforeEach(() => {
        document.body.innerHTML = presetBrowserHtml(type);
        appState[type + 'TemplatesLoaded'] = false;
        appState._selectedTemplateId[type] = null;
        answers['presets/browse?'] = {status: 200, body: {ok: true, data: [
            template(type, 'ass', 'ASS Subtitles', 'Subtitles'),
            template(type, 'eng', 'English Audio', 'Audio'),
            template(type, 'forced', 'Forced Subtitles', 'Subtitles', {description: EVIL}),
        ]}};
        answers['browse/details'] = {status: 200, body: {ok: true, data: {details: details(type), preview: null}}};
    });

    it('opens on Tabularr\'s own as Expanded cards, by name, and asks only for the list', async () => {
        await enterTemplatesView(type);

        expect(el(type, 'browser').dataset.mode).toBe('browse');
        expect(el(type, 'browser').dataset.view).toBe('expanded');
        expect(names(type)).toEqual(['ASS Subtitles', 'English Audio', 'Forced Subtitles']);
        expect([...el(type, 'rail').querySelectorAll('.preset-browser-rail-item')].map((item) => item.textContent)).toEqual(['All3', 'Audio1', 'Subtitles2']);
        expect(el(type, 'summary').textContent).toMatch(/^3 /);
        expect(el(type, 'list').querySelector('.preset-browser-stars')).toBeNull();
        expect(el(type, 'list').textContent).not.toMatch(/saves/);
        expect(asked.map((request) => request.url)).toEqual(['/ui/media/presets/browse?type=' + type]);
        expect(el(type, 'list').querySelector('img')).toBeNull();
    });

    it('counts nothing while Tabularr\'s own are still being read', async () => {
        const entering = enterTemplatesView(type);

        expect(el(type, 'list').textContent).toContain('Reading the presets');
        expect(el(type, 'origin').querySelector('[data-origin="included"] .preset-browser-origin-count').textContent).toBe('');
        expect(el(type, 'summary').textContent).toBe('');
        expect(el(type, 'rail').textContent).not.toMatch(/\d/);
        await entering;
        expect(el(type, 'origin').querySelector('[data-origin="included"] .preset-browser-origin-count').textContent).toBe('3');
    });

    it('says what failed when Tabularr\'s own cannot be read, and reads them again on Try Again', async () => {
        answers['presets/browse?'] = {status: 500, body: {ok: false, error: 'The included presets could not be read.'}};
        await enterTemplatesView(type);

        expect(el(type, 'list').textContent).not.toContain('Reading the presets');
        expect(el(type, 'browser').dataset.mode).toBe('empty');
        expect(el(type, 'empty').hidden).toBe(false);
        expect(el(type, 'empty').textContent).toContain('The included presets could not be read.');
        expect(el(type, 'empty').querySelector('[data-action="builder.template-retry"]')).not.toBeNull();

        answers['presets/browse?'] = {status: 200, body: {ok: true, data: [template(type, 'ass', 'ASS Subtitles', 'Subtitles')]}};
        const retrying = retryPresetTemplates(type);
        expect(el(type, 'list').textContent).toContain('Reading the presets');
        await retrying;
        expect(el(type, 'browser').dataset.mode).toBe('browse');
        expect(names(type)).toEqual(['ASS Subtitles']);
    });

    it('says when a Try Again of Tabularr’s own presets fails again, with the time it tried', async () => {
        vi.useFakeTimers({toFake: ['Date']});
        try {
            vi.setSystemTime(new Date(2026, 10, 28, 12, 35, 10));
            answers['presets/browse?'] = {status: 500, body: {ok: false, error: 'The included presets could not be read.'}};
            await enterTemplatesView(type);
            expect(el(type, 'empty').textContent).not.toContain('Tried again');

            await retryPresetTemplates(type);
            expect(el(type, 'browser').dataset.mode).toBe('empty');
            expect(el(type, 'empty').textContent).toContain('The included presets could not be read.');
            expect(el(type, 'empty').textContent).toContain('Tried again at 12:35, and it failed again.');

            vi.setSystemTime(new Date(2026, 10, 28, 9, 5, 0));
            await retryPresetTemplates(type);
            expect(el(type, 'empty').textContent).toContain('Tried again at 09:05, and it failed again.');
            expect(el(type, 'empty').textContent).not.toContain('12:35');
        } finally {
            vi.useRealTimers();
        }
    });

    it('shows a server sentence with a dollar sign in it as written', async () => {
        answers['browse/details'] = {status: 500, body: {ok: false, error: 'It costs $& and $1, $$, and $` here.'}};
        await enterTemplatesView(type);
        openTemplate(type, 'ass');
        await settle();

        expect(el(type, 'details').textContent).toContain('It costs $& and $1, $$, and $` here.');
        expect(el(type, 'details').textContent).not.toContain('Reading the preset');
    });

    it('draws each kind\'s sample on its card', async () => {
        await enterTemplatesView(type);
        const first = el(type, 'list').querySelector('.preset-browser-item');

        if (type === 'style') {
            expect(first.querySelector('.preset-browser-marks .style-deco').textContent).toBe('HEVC');
            expect(first.querySelector('.preset-browser-sample-more').textContent).toBe('6 more styles. Open it to see all 8.');
        } else if (type === 'filter') {
            expect([...first.querySelectorAll('.preset-browser-rules li')].map((li) => li.textContent)).toEqual(['Text · Format = ASS, ass', 'ANDGeneral · Video Count ≥ 1']);
        } else {
            expect([...first.querySelectorAll('.preset-browser-headers span')].map((span) => span.textContent)).toEqual(['Filename', 'Title', 'Size']);
        }
    });

    it('switches views, keeps the choice, and narrows without asking', async () => {
        await enterTemplatesView(type);
        setBrowserView(type, 'list');
        expect(el(type, 'list').querySelector('table.preset-browser-list')).not.toBeNull();
        expect(localStorage.getItem('media_ui_preset_browser_view')).toBe('list');
        setBrowserView(type, 'compact');
        expect(el(type, 'list').querySelector('.preset-browser-item--compact')).not.toBeNull();

        searchTemplates(type, 'word-eng');
        expect(names(type)).toEqual(['English Audio']);
        searchTemplates(type, '');
        setBrowserCategory(type, 'Subtitles');
        expect(names(type)).toEqual(['ASS Subtitles', 'Forced Subtitles']);
        expect(el(type, 'summary').textContent).toBe('2 of 3 ' + {column: 'column presets', filter: 'filters', style: 'styles'}[type] + ' in Subtitles');
        setBrowserCategory(type, '');
        setBrowserSort(type, 'category');
        expect(names(type)).toEqual(['English Audio', 'ASS Subtitles', 'Forced Subtitles']);
        setBrowserSort(type, 'best');
        expect(names(type)).toEqual(['English Audio', 'ASS Subtitles', 'Forced Subtitles'], 'Tabularr\'s own have no standing to sort by.');
        expect(asked).toHaveLength(1);
    });

    it('opens one preset in the whole dialog, asks for its details once, and steps through the results', async () => {
        await enterTemplatesView(type);
        openTemplate(type, 'eng');
        await settle();

        expect(el(type, 'browser').dataset.mode).toBe('details');
        expect(el(type, 'details').hidden).toBe(false);
        expect(el(type, 'main').hidden).toBe(true);
        expect(el(type, 'details').querySelector('h2').textContent).toBe('English Audio');
        expect(el(type, 'details').querySelector('.preset-browser-detail-steps').textContent).toMatch(/^2 of 3/);
        expect(el(type, 'customize').hidden).toBe(false);
        expect(el(type, 'import').hidden).toBe(false);
        expect(el(type, 'import-label').textContent).toBe('Import Template');

        stepPreset(type, 1);
        await settle();
        expect(el(type, 'details').querySelector('h2').textContent).toBe('Forced Subtitles');
        stepPreset(type, -1);
        await settle();
        expect(asked.filter((request) => request.url.includes('browse/details'))).toHaveLength(2);

        setDetailsTab(type, 'file');
        expect(JSON.parse(el(type, 'details').querySelector('.preset-browser-file').textContent)).toEqual({name: 'Big', config: CONFIGS[type]});
        backFromTemplates(type);
        expect(el(type, 'browser').dataset.mode).toBe('browse');
        expect(document.getElementById(`${type}-builder-modal`).dataset.view).toBe('templates');
    });

    it('names its tabs for what the preset holds, then Preview, then JSON', async () => {
        await enterTemplatesView(type);
        openTemplate(type, 'eng');
        await settle();

        const tabs = [...el(type, 'details').querySelectorAll('[data-action="builder.template-details-tab"]')].map((tab) => tab.firstChild.textContent.trim());
        expect(tabs).toEqual([{column: 'Columns', filter: 'Rules', style: 'Styles'}[type], 'Preview', 'JSON']);
    });

    it('draws the preset\'s rows as its builder draws them, read-only', async () => {
        await enterTemplatesView(type);
        openTemplate(type, 'eng');
        await settle();

        const rows = el(type, 'detail-rows');
        expect(rows.hasAttribute('inert')).toBe(true);
        expect(rows.classList.contains('shared-builder-templates-preview-inner')).toBe(true);
        expect(rows.querySelectorAll('.shared-builder-row')).toHaveLength(type === 'style' ? 3 : 2);
        expect(rows.querySelector('.shared-builder-col-headers, .column-builder-headers, .style-builder-col-headers')).not.toBeNull();
        // The builder's own rows are its own again once the preset's are drawn.
        expect(appState[{column: 'columnBuilderColumns', filter: 'filterBuilderRules', style: 'styleBuilderRules'}[type]]).not.toEqual(expect.arrayContaining([expect.objectContaining({values: ['DTS']})]));
    });

    it('draws a preset on the person\'s own library as soon as Preview opens, and once', async () => {
        answers['browse/yours'] = {status: 200, body: {ok: true, data: {found: 1204, total: 2310, milliseconds: 1500, table_html: DRAWN}}};
        await enterTemplatesView(type);
        openTemplate(type, 'eng');
        await settle();
        setDetailsTab(type, 'looks');
        expect(el(type, 'details').querySelector('.preset-browser-yours').textContent).toContain('Drawing it on your library');
        expect(el(type, 'details').querySelector('[data-action="builder.template-yours"]')).toBeNull();
        await settlePreview();

        expect(yoursAsked()).toHaveLength(1);
        expect(yoursAsked()[0].form).toMatchObject({type, origin: 'included', id: 'eng'});
        expect(yoursAsked()[0].form.draw_id).toMatch(/^[0-9a-f]{16}-[0-9]+$/);
        const said = el(type, 'details').querySelector('.preset-browser-yours').textContent.replace(/ /g, ' ');
        expect(said).toContain('2,310');
        if (type !== 'column') {
            expect(said).toContain('1,204 files');
        }
        if (type === 'style') {
            // The count is of the files that meet a style's conditions, and the table draws nothing for some of them.
            expect(said).toContain('1,204 files of 2,310 in your library meet its conditions.');
            expect(said).not.toContain('marks');
        }
        expect(el(type, 'details').querySelector('.preset-browser-yours-frame td').textContent).toBe('A Title');
        expect(said).toContain('Nothing about your library is sent anywhere.');
        setDetailsTab(type, 'does');
        setDetailsTab(type, 'looks');
        await settlePreview();
        expect(yoursAsked()).toHaveLength(1);
    });

    it('drops a drawing nobody waits for when the person steps on or closes the dialog', async () => {
        const beacons = [];
        Object.defineProperty(navigator, 'sendBeacon', {configurable: true, value: (url, body) => {
            beacons.push({url: String(url), drawId: body.get('draw_id')});
            return true;
        }});
        const fetchAnswers = globalThis.fetch;
        vi.stubGlobal('fetch', vi.fn((url, init = {}) => String(url).endsWith('browse/yours')
            ? (asked.push({url: String(url), form: Object.fromEntries(init.body)}), new Promise((_, fail) => init.signal.addEventListener('abort', () => fail(new DOMException('Dropped', 'AbortError')))))
            : fetchAnswers(url, init)));
        await enterTemplatesView(type);
        openTemplate(type, 'eng');
        await settle();
        setDetailsTab(type, 'looks');
        await settlePreview();
        const first = yoursAsked()[0].form.draw_id;

        stepPreset(type, 1);
        await settle();
        expect(beacons).toEqual([{url: '/ui/media/presets/browse/yours/drop', drawId: first}]);
        expect(el(type, 'details').querySelector('.preset-browser-yours').textContent).toContain('Drawing it on your library');
        await settlePreview();
        expect(yoursAsked().map((request) => request.form.id)).toEqual(['eng', 'forced']);
        const second = yoursAsked()[1].form.draw_id;
        expect(second).not.toBe(first);
        expect(second.split('-')[0]).toBe(first.split('-')[0]);

        document.getElementById(`${type}-builder-modal`).hidden = true;
        await settle();
        expect(beacons.map((beacon) => beacon.drawId)).toEqual([first, second]);
        delete navigator.sendBeacon;
    });

    it('says what failed when a drawing fails, and draws again on Try Again', async () => {
        answers['browse/yours'] = {status: 409, body: {ok: false, error: 'Tabularr is drawing another preset on your library. Try again once it is done.'}};
        await enterTemplatesView(type);
        openTemplate(type, 'eng');
        await settle();
        setDetailsTab(type, 'looks');
        await settlePreview();
        expect(el(type, 'details').querySelector('.preset-browser-yours').textContent).toContain('Try again once it is done.');

        answers['browse/yours'] = {status: 200, body: {ok: true, data: {found: 1, total: 2310, milliseconds: 15, table_html: DRAWN}}};
        await drawOnYours(type);
        await settle();
        expect(yoursAsked()).toHaveLength(2);
        const said = el(type, 'details').querySelector('.preset-browser-yours').textContent.replace(/ /g, ' ');
        if (type === 'style') {
            expect(said).toContain('1 file of 2,310 in your library meets its conditions.');
        }
        if (type === 'filter') {
            expect(said).toContain('1 file of 2,310 in your library matches.');
        }
    });

    it('checks several of Tabularr\'s own and imports them together', async () => {
        await enterTemplatesView(type);
        answers['-presets/save'] = (form) => ({status: 200, body: {ok: true, data: {presets: [{id: 1, name: form.name}], saved_preset_id: 1}}});
        toggleTemplateMultiSelect(type);
        expect(el(type, 'import').hidden).toBe(false);
        expect(el(type, 'import').disabled).toBe(true);
        toggleTemplateCheck(type, 'ass');
        toggleTemplateCheck(type, 'eng');
        toggleTemplateCheck(type, 'ass');
        expect(appState.templateImportIds[type]).toEqual(['eng']);
        expect(el(type, 'list').querySelector('.is-checked').dataset.templateId).toBe('eng');
        expect(el(type, 'count').textContent).toBe('1 selected');
        expect(el(type, 'list').querySelector('[data-action="builder.check-template"]')).not.toBeNull();
    });
});

describe('a big style preset\'s details', () => {
    beforeEach(async () => {
        document.body.innerHTML = presetBrowserHtml('style');
        appState.styleTemplatesLoaded = false;
        answers['presets/browse?'] = {status: 200, body: {ok: true, data: [template('style', 'big', 'Everything Marked', 'Packs')]}};
        answers['browse/details'] = {status: 200, body: {ok: true, data: {details: details('style'), preview: null}}};
        await enterTemplatesView('style');
        openTemplate('style', 'big');
        await settle();
    });

    const shown = () => [...el('style', 'detail-rows').querySelectorAll('.shared-builder-row')].filter((row) => !row.hidden)
        .map((row) => [...row.querySelectorAll('input')].map((input) => input.value).find((value) => ['HEVC', 'DTS', 'AV1'].includes(value)));

    it('searches the drawn rows, by their text and their values, and keeps the search field', () => {
        const field = el('style', 'details').querySelector('.preset-browser-detail-search input');
        field.focus();
        searchDetails('style', 'dts');
        expect(shown()).toEqual(['DTS']);
        expect(document.activeElement).toBe(field);
        searchDetails('style', 'video');
        expect(shown()).toEqual(['HEVC', 'AV1']);
    });

    it('says so when no style matches', () => {
        searchDetails('style', 'nothing-like-this');
        expect(shown()).toEqual([]);
        expect(el('style', 'details').querySelector('[data-role="no-match"]').hidden).toBe(false);
        expect(el('style', 'details').querySelector('[data-role="no-match"]').textContent).toBe('No style matches.');
    });
});

describe('a preset drawn with the page\'s styles', () => {
    it.each(['column', 'filter', 'style'])('sends the style presets the page has on with a %s preset, and draws it again when they change', async (type) => {
        document.body.innerHTML = presetBrowserHtml(type);
        appState[type + 'TemplatesLoaded'] = false;
        appState._selectedTemplateId[type] = null;
        answers['presets/browse?'] = {status: 200, body: {ok: true, data: [template(type, 'eng', 'English Audio', 'Audio')]}};
        answers['browse/details'] = {status: 200, body: {ok: true, data: {details: details(type), preview: null}}};
        answers['browse/yours'] = {status: 200, body: {ok: true, data: {found: 3, total: 9, milliseconds: 5, table_html: DRAWN}}};
        appState.activeStylePresetIds = ['3', '5'];
        await enterTemplatesView(type);
        openTemplate(type, 'eng');
        await settle();
        setDetailsTab(type, 'looks');
        await settlePreview();
        appState.activeStylePresetIds = ['3'];
        setDetailsTab(type, 'does');
        setDetailsTab(type, 'looks');
        await settlePreview();

        if (type === 'style') {
            // A style preset is drawn with its own styles alone, so the page's styles neither go with it nor draw it again.
            expect(yoursAsked()).toHaveLength(1);
            expect(yoursAsked()[0].form.style_preset_ids).toBeUndefined();
        } else {
            expect(yoursAsked().map((request) => request.form.style_preset_ids)).toEqual(['3,5', '3']);
        }
    });

    it.each(['column', 'filter'])('draws a %s preset again when a style preset the page has on was changed and saved, and not when it was saved as it was', async (type) => {
        document.body.innerHTML = presetBrowserHtml(type);
        appState[type + 'TemplatesLoaded'] = false;
        appState._selectedTemplateId[type] = null;
        answers['presets/browse?'] = {status: 200, body: {ok: true, data: [template(type, 'eng', 'English Audio', 'Audio')]}};
        answers['browse/details'] = {status: 200, body: {ok: true, data: {details: details(type), preview: null}}};
        answers['browse/yours'] = {status: 200, body: {ok: true, data: {found: 3, total: 9, milliseconds: 5, table_html: DRAWN}}};
        appState.activeStylePresetIds = ['3'];
        appState.stylePresets = [{id: '3', type: 'style', name: 'Marks', styles: [{field: 'video_codec', color: 'red'}]}];
        await enterTemplatesView(type);
        openTemplate(type, 'eng');
        await settle();
        setDetailsTab(type, 'looks');
        await settlePreview();

        // The style builder replaces the list with the server's after a save, so a save that changed nothing holds the same styles.
        appState.stylePresets = [{id: '3', type: 'style', name: 'Marks', styles: [{field: 'video_codec', color: 'red'}]}];
        setDetailsTab(type, 'does');
        setDetailsTab(type, 'looks');
        await settlePreview();
        expect(yoursAsked()).toHaveLength(1);

        appState.stylePresets = [{id: '3', type: 'style', name: 'Marks', styles: [{field: 'video_codec', color: 'blue'}]}];
        setDetailsTab(type, 'does');
        setDetailsTab(type, 'looks');
        await settlePreview();
        expect(yoursAsked()).toHaveLength(2);
        expect(yoursAsked()[1].form.style_preset_ids).toBe('3');
        appState.stylePresets = [];
    });

    it('draws a column preset again under All Styles when any style preset was changed and saved', async () => {
        const type = 'column';
        document.body.innerHTML = presetBrowserHtml(type);
        appState[type + 'TemplatesLoaded'] = false;
        appState._selectedTemplateId[type] = null;
        answers['presets/browse?'] = {status: 200, body: {ok: true, data: [template(type, 'eng', 'English Audio', 'Audio')]}};
        answers['browse/details'] = {status: 200, body: {ok: true, data: {details: details(type), preview: null}}};
        answers['browse/yours'] = {status: 200, body: {ok: true, data: {found: 3, total: 9, milliseconds: 5, table_html: DRAWN}}};
        appState.activeStylePresetIds = ['__all__'];
        appState.stylePresets = [{id: '3', type: 'style', name: 'Marks', styles: [{field: 'video_codec', color: 'red'}]}];
        await enterTemplatesView(type);
        openTemplate(type, 'eng');
        await settle();
        setDetailsTab(type, 'looks');
        await settlePreview();

        appState.stylePresets = [{id: '3', type: 'style', name: 'Marks', styles: [{field: 'video_codec', color: 'blue'}]}];
        setDetailsTab(type, 'does');
        setDetailsTab(type, 'looks');
        await settlePreview();

        expect(yoursAsked()).toHaveLength(2);
        appState.stylePresets = [];
    });

    it('says a style marks more than the count read, and that the library\'s first files are drawn', () => {
        const said = yoursLead('style', {found: 1000, more: true, total: 137885, milliseconds: 40, table_html: ''}).replace(/ /g, ' ');

        expect(said).toBe('More than 1,000 files of 137,885 in your library meet its conditions. The first files of your library are drawn here with its styles.');
    });
});

describe('a tag set drawn on the library', () => {
    it('calls its total the titles Auto Tagging judges', () => {
        const said = yoursLead('tag_set', {found: 0, total: 13911, rules: [], milliseconds: 5}).replace(/ /g, ' ');

        expect(said).toBe('What each rule would tag, as if it were on, of the 13,911 titles in your library that Auto Tagging judges.');
        expect(said).not.toContain('Media Table');
    });
});

describe('Online', () => {
    const type = 'filter';
    const listed = (presets, extra = {}) => ({status: 200, body: {ok: true, data: {presets, read_at: Math.floor(Date.now() / 1000) - 7200, fresh_for: 86400 - 7200, kept: true, ...extra}}});

    beforeEach(async () => {
        document.body.innerHTML = presetBrowserHtml(type);
        appState.filterTemplatesLoaded = false;
        appState.filterPresets = [];
        answers['presets/browse?'] = {status: 200, body: {ok: true, data: [template(type, 'own', 'Own', 'Video')]}};
        answers['online/list'] = listed([
            entry('aaaa0001', {name: 'Old Codecs', standing: {count: 61, average: 4.8, order: 4.6}, saves: 744, card: card(type, 'a'), updated: '2026-11-20', updated_ago: '6 days ago', recent: true}),
            entry('aaaa0002', {name: 'Bloated', category: 'Series', standing: {count: 22, average: 4.4, order: 4.2}, saves: 900, card: card(type, 'b')}),
            entry('aaaa0003', {name: 'Broken', standing: {count: 2, average: null, order: null}, refused: 'It names a field this version does not have.', card: card(type, 'c')}),
        ]);
        answers['browse/details'] = {status: 200, body: {ok: true, data: {details: details(type), preview: null}}};
        answers['online/preview'] = {status: 200, body: {ok: true, data: {entry: {}, source: {id: 'aaaa0001', author: 'marlowe-example', license: 'CC BY 4.0', number: 2, changed: false},
            seal: 's', fingerprint: 'f', refused: '', made_with: 'Made with Tabularr 0.1.0-beta.', maker: 'Tabularr 0.1.0-beta', config: {rules: []}, notes: [], words: {lead: 'It does this:', lines: [{text: EVIL, join: ''}]}}}};
        answers['-presets/save'] = (form) => ({status: 200, body: {ok: true, data: {presets: [{id: 9, name: form.name}], saved_preset_id: 9}}});
        answers['online/saved'] = {status: 200, body: {ok: true, data: {told: true}}};
        await enterTemplatesView(type);
        setTemplateOrigin(type, 'online');
        await settle();
    });

    it('shows people\'s presets with gold stars and saves, best rated first, and hides what this version cannot read', () => {
        expect(el(type, 'browser').dataset.origin).toBe('online');
        expect(names(type)).toEqual(['Old Codecs', 'Bloated']);
        expect(el(type, 'list').querySelector('.preset-browser-stars').getAttribute('aria-label')).toBe('Rated 4.8 of 5 by 61 people');
        expect(el(type, 'list').textContent).toContain('744 saves');
        expect(el(type, 'list').textContent).toContain('Updated 6 days ago');
        expect(el(type, 'rating').hidden).toBe(false);
        expect(el(type, 'kept').textContent).toBe('List read 2 hours ago');
        setBrowserWorks(type, false);
        expect(names(type)).toContain('Broken');
        setBrowserRating(type, 4.5);
        expect(names(type)).toEqual(['Old Codecs']);
        setBrowserRating(type, 0);
        setBrowserSort(type, 'saved');
        expect(names(type)[0]).toBe('Bloated');
    });

    it('asks the website nothing to browse or open a preset, and asks once at Import…', async () => {
        openTemplate(type, 'aaaa0001');
        await settle();
        expect(asked.filter((request) => request.url.includes('/online/preview'))).toHaveLength(0);
        expect(el(type, 'details').querySelector('.preset-browser-score')).not.toBeNull();
        expect(el(type, 'details').querySelector('.preset-browser-facts').textContent).toContain('marlowe-example');
        expect(el(type, 'import-label').textContent).toBe('Import…');

        await importSelectedTemplates(type);
        await settle();
        expect(asked.filter((request) => request.url.includes('/online/preview'))).toHaveLength(1);
        expect(document.getElementById(`${type}-builder-modal`).dataset.view).toBe('review');
        expect(document.getElementById(`${type}-builder-review`).querySelector('img')).toBeNull();

        backFromPresetReview(type);
        expect(document.getElementById(`${type}-builder-modal`).dataset.view).toBe('templates');
        expect(el(type, 'browser').dataset.mode).toBe('details');
        await importSelectedTemplates(type);
        await settle();
        expect(asked.filter((request) => request.url.includes('/online/preview'))).toHaveLength(1);
        await savePresetReview(type);
        await settle();
        expect(asked.some((request) => request.url.includes('/filter-presets/save') && request.form.source_seal === 's')).toBe(true);
        expect(document.getElementById(`${type}-builder-modal`).dataset.view).toBe('default');
    });

    it('leaves out of a rating filter the presets too few people rated to show an average', async () => {
        answers['online/list'] = listed([
            entry('aaaa0011', {name: 'Rated Often', standing: {count: 40, average: 4.5, order: 4.3}, card: card(type, 'o')}),
            entry('aaaa0012', {name: 'Rated Twice', standing: {count: 2, average: 5, order: null}, card: card(type, 't')}),
        ]);
        resetOnlinePresets();
        setTemplateOrigin(type, 'included');
        setTemplateOrigin(type, 'online');
        await settle();
        expect(names(type)).toEqual(['Rated Often', 'Rated Twice']);

        setBrowserRating(type, 4);
        expect(names(type)).toEqual(['Rated Often']);
        setBrowserRating(type, 3);
        expect(names(type)).toEqual(['Rated Often']);
    });

    it('reads the list again once it is older than the server keeps it without asking', async () => {
        const reads = () => asked.filter((request) => request.url.includes('online/list')).length;
        answers['online/list'] = listed([entry('aaaa0013', {name: 'First Read', card: card(type, 'f')})], {fresh_for: 600});
        resetOnlinePresets();
        setTemplateOrigin(type, 'included');
        setTemplateOrigin(type, 'online');
        await settle();
        const first = reads();
        setTemplateOrigin(type, 'included');
        setTemplateOrigin(type, 'online');
        await settle();
        expect(reads()).toBe(first);

        const now = Date.now();
        const clock = vi.spyOn(Date, 'now').mockReturnValue(now + 601_000);
        try {
            answers['online/list'] = listed([entry('aaaa0014', {name: 'Second Read', card: card(type, 's')})]);
            setTemplateOrigin(type, 'included');
            setTemplateOrigin(type, 'online');
            await settle();
            expect(reads()).toBe(first + 1);
            expect(names(type)).toEqual(['Second Read']);
        } finally {
            clock.mockRestore();
        }
    });

    it('keeps in a rating filter what its stars show, at the edge of a star', async () => {
        answers['online/list'] = listed([
            entry('aaaa0015', {name: 'Just Under', standing: {count: 12, average: 3.96, order: 3.9}, card: card(type, 'u')}),
            entry('aaaa0016', {name: 'Well Under', standing: {count: 12, average: 3.94, order: 3.8}, card: card(type, 'w')}),
        ]);
        resetOnlinePresets();
        setTemplateOrigin(type, 'included');
        setTemplateOrigin(type, 'online');
        await settle();
        const shown = (name) => [...el(type, 'list').querySelectorAll('.preset-browser-item')].find((item) => item.textContent.includes(name));
        expect(shown('Just Under').querySelector('.preset-browser-stars b').textContent).toBe('4.0');
        expect(shown('Well Under').querySelector('.preset-browser-stars b').textContent).toBe('3.9');

        setBrowserRating(type, 4);
        expect(names(type)).toEqual(['Just Under']);
    });

    it('reads the list again when the computer\'s clock was set back after it was read', async () => {
        const reads = () => asked.filter((request) => request.url.includes('online/list')).length;
        answers['online/list'] = listed([entry('aaaa0017', {name: 'Before', card: card(type, 'b')})], {fresh_for: 600});
        resetOnlinePresets();
        setTemplateOrigin(type, 'included');
        setTemplateOrigin(type, 'online');
        await settle();
        const first = reads();

        const now = Date.now();
        const clock = vi.spyOn(Date, 'now').mockReturnValue(now - 2 * 86_400_000);
        try {
            answers['online/list'] = listed([entry('aaaa0018', {name: 'After', card: card(type, 'a')})]);
            setTemplateOrigin(type, 'included');
            setTemplateOrigin(type, 'online');
            await settle();
            expect(reads()).toBe(first + 1);
            expect(names(type)).toEqual(['After']);
        } finally {
            clock.mockRestore();
        }
    });

    it('invites a person to share on release day', async () => {
        answers['online/list'] = listed([]);
        resetOnlinePresets();
        setTemplateOrigin(type, 'included');
        setTemplateOrigin(type, 'online');
        await settle();
        expect(el(type, 'browser').dataset.mode).toBe('empty');
        expect(el(type, 'empty').textContent).toContain('No one has shared a filter yet');
        expect(el(type, 'empty').querySelectorAll('.preset-browser-steps li')).toHaveLength(3);
        expect(el(type, 'empty').textContent).toContain('The 1 filter that comes with Tabularr is on the Included tab.');
        expect(el(type, 'empty').querySelector('[data-origin="included"]')).not.toBeNull();
    });

    it('keeps an older list when the website is down, and says so', async () => {
        answers['online/list'] = listed([entry('aaaa0009', {card: card(type, 'z')})], {stale: true, problem: 'presets.tabularr.com could not be reached.', passing: true, read_at: Math.floor(Date.now() / 1000) - 3 * 86400});
        resetOnlinePresets();
        setTemplateOrigin(type, 'included');
        setTemplateOrigin(type, 'online');
        await settle();
        expect(el(type, 'browser').dataset.mode).toBe('browse');
        expect(el(type, 'note').hidden).toBe(false);
        expect(el(type, 'note').textContent.replace(/ /g, ' ')).toContain('this is the list from 3 days ago');
        expect(el(type, 'note').querySelector('[data-action="builder.online-retry"]')).not.toBeNull();
    });

    it('draws a long list a page at a time, more as it scrolls, and the open preset\'s card on the way back', async () => {
        const many = Array.from({length: 500}, (_, at) => entry('b' + String(at).padStart(7, '0'), {name: 'Many ' + String(at).padStart(3, '0'), card: card(type, 'm' + at)}));
        answers['online/list'] = listed(many);
        resetOnlinePresets();
        setTemplateOrigin(type, 'included');
        setTemplateOrigin(type, 'online');
        await settle();
        const drawn = () => el(type, 'list').querySelectorAll('article').length;
        expect(el(type, 'summary').textContent).toContain('500');
        expect(drawn()).toBeLessThan(100);

        el(type, 'list').dispatchEvent(new Event('scroll'));
        expect(drawn()).toBeGreaterThan(60);
        expect(names(type).slice(0, 2)).toEqual(['Many 000', 'Many 001']);

        searchTemplates(type, 'Many 4');
        expect(drawn()).toBeLessThan(100);
        openTemplate(type, 'b0000499');
        await settle();
        backFromTemplates(type);
        expect(el(type, 'list').querySelector('[data-template-id="b0000499"]')).not.toBeNull();
    });

    it('says what is wrong when no list is kept and the website is down', async () => {
        answers['online/list'] = {status: 502, body: {ok: false, error: 'presets.tabularr.com could not be reached.', problem: 'unreachable', passing: true}};
        resetOnlinePresets();
        setTemplateOrigin(type, 'included');
        setTemplateOrigin(type, 'online');
        await settle();
        expect(el(type, 'browser').dataset.mode).toBe('empty');
        expect(el(type, 'empty').textContent).toContain('presets.tabularr.com could not be reached.');
        expect(el(type, 'empty').querySelector('[data-action="builder.online-retry"]')).not.toBeNull();
    });
});
