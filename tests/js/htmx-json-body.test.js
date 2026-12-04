import {describe, expect, it, vi} from 'vitest';
import {formFieldsAsJson, htmxValuesOf, installHtmxJsonBody, JSON_BODY_EXTENSION, jsonBodySource} from '../../web/assets/js/app/htmx-json-body.js';

/** The fields a form of these name and value pairs posts. */
function fieldsOf(pairs) {
    const data = new FormData();
    pairs.forEach(([name, value]) => data.append(name, value));
    return formFieldsAsJson(data.entries());
}

describe('formFieldsAsJson', () => {
    it('reads the fields as PHP reads a form, with every value a string', () => {
        expect(fieldsOf([
            ['_csrf', 't'],
            ['file_ids[]', '7'],
            ['file_ids[]', '8'],
            ['note_text', 'first'],
            ['note_text', 'last'],
            ['folder_paths[]', '/library/A & B [2020]/Season 01'],
        ])).toEqual({
            _csrf: 't',
            file_ids: [7, 8],
            note_text: 'last',
            folder_paths: ['/library/A & B [2020]/Season 01'],
        });
    });

    it('sends a selection\'s id lists as numbers, and a list that holds another value as strings', () => {
        expect(fieldsOf([
            ['files[]', '12'],
            ['files[]', '345'],
            ['titles[]', '9'],
            ['file_ids[]', '7'],
            ['file_ids[]', '07'],
            ['other_ids[]', '5'],
        ])).toEqual({files: [12, 345], titles: [9], file_ids: ['7', '07'], other_ids: ['5']});
    });

    it('nests a name with keys in brackets, and counts an empty pair on from the highest number', () => {
        expect(fieldsOf([
            ['scope[mode]', 'files'],
            ['scope[ids][]', '1'],
            ['scope[ids][]', '2'],
            ['list[3]', 'c'],
            ['list[]', 'd'],
            ['file_ids[0]', '4'],
            ['file_ids[1]', '5'],
            ['mixed[]', 'a'],
            ['mixed[5]', 'b'],
            ['mixed[]', 'c'],
        ])).toEqual({
            scope: {mode: 'files', ids: ['1', '2']},
            list: {3: 'c', 4: 'd'},
            file_ids: [4, 5],
            mixed: {0: 'a', 5: 'b', 6: 'c'},
        });
    });

    it('keeps a name PHP would not read as brackets as it is', () => {
        expect(fieldsOf([['a]b', '1'], ['[x]', '2'], ['ui.show', '3']])).toEqual({'a]b': '1', '[x]': '2', 'ui.show': '3'});
    });

    it('encodes a selection of every row of a library of 1,000,000 files under the body limit', () => {
        // The pairs go in as they are, because the test's FormData is far slower than a browser's.
        const pairs = Array.from({length: 1_000_000}, (_, index) => ['file_ids[]', String(1_000_000 + index)]);
        const body = JSON.stringify(formFieldsAsJson(pairs));

        expect(JSON.parse(body).file_ids).toHaveLength(1_000_000);
        expect(body.length).toBeLessThan(8 * 1024 * 1024);
    });
});

describe('installHtmxJsonBody', () => {
    it('defines the extension that sends JSON with the header that says so', () => {
        const defineExtension = vi.fn();
        installHtmxJsonBody({defineExtension});

        expect(defineExtension).toHaveBeenCalledWith(JSON_BODY_EXTENSION, expect.any(Object));
        const extension = defineExtension.mock.calls[0][1];
        const event = new CustomEvent('htmx:configRequest', {detail: {headers: {'Content-Type': 'application/x-www-form-urlencoded'}}});
        extension.onEvent('htmx:configRequest', event);
        expect(event.detail.headers['Content-Type']).toBe('application/json');
        const data = new FormData();
        data.append('file_ids[]', '7');
        expect(JSON.parse(extension.encodeParameters({}, data, document.body))).toEqual({file_ids: [7]});
    });
});

describe('the helpers a post of a selection uses', () => {
    it('gives each repeated name its values in one list', () => {
        const params = new URLSearchParams('file_ids%5B%5D=1&file_ids%5B%5D=2&mode=files');

        expect(htmxValuesOf(params)).toEqual({'file_ids[]': ['1', '2'], mode: ['files']});
    });

    it('sends from a hidden element outside any form that carries the extension', () => {
        document.body.innerHTML = '<form id="outer"></form>';
        const source = jsonBodySource();

        expect(source.hidden).toBe(true);
        expect(source.getAttribute('hx-ext')).toBe(JSON_BODY_EXTENSION);
        expect(source.closest('form')).toBeNull();
        expect(source.parentElement).toBe(document.body);
    });
});
