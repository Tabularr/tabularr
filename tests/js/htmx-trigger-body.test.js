import {readFileSync} from 'node:fs';
import {afterEach, beforeAll, describe, expect, it, vi} from 'vitest';
import {detailWithRows, installHtmxTriggerBody, rowsOfAnswer, TRIGGER_BODY_HEADER} from '../../web/assets/js/app/htmx-trigger-body.js';

/** The `htmx:beforeSwap` HTMX raises for an answer with these headers and this body. */
function beforeSwap(headers, body) {
    const detail = {
        xhr: {getResponseHeader: (name) => headers[name] ?? null, responseText: body},
        serverResponse: body,
        shouldSwap: true,
    };
    document.getElementById('anchor').dispatchEvent(new CustomEvent('htmx:beforeSwap', {detail, bubbles: true}));
    return detail;
}

/** The event HTMX fires from `HX-Trigger-After-Swap`, with the run as its detail. */
function fire(name, run) {
    const event = new CustomEvent(name, {detail: {...run}, bubbles: true});
    document.getElementById('anchor').dispatchEvent(event);
    return event;
}

describe('htmx-trigger-body', () => {
    beforeAll(() => {
        document.body.innerHTML = '<div id="anchor"></div>';
        installHtmxTriggerBody(document);
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('gives a listener on the body the run and the rows, and swaps nothing', () => {
        const heard = [];
        document.body.addEventListener('ctx:filesRenamed', (event) => heard.push(event.detail));
        const body = JSON.stringify({'ctx:filesRenamed': {fileIds: [7, 8], renamed: [{fileId: 7, newFilename: 'A.mkv'}]}});

        const swap = beforeSwap({[TRIGGER_BODY_HEADER]: 'ctx:filesRenamed'}, body);
        fire('ctx:filesRenamed', {jobId: 12, taskKey: 'a1'});

        expect(swap.serverResponse).toBe('');
        expect(heard).toEqual([{jobId: 12, taskKey: 'a1', fileIds: [7, 8], renamed: [{fileId: 7, newFilename: 'A.mkv'}]}]);
    });

    it('adds the rows of each event an answer names', () => {
        const heard = {};
        ['metadataChoicesSaved', 'titleTagsChanged'].forEach((name) => document.addEventListener(name, (event) => {
            heard[name] = event.detail;
        }));
        beforeSwap({[TRIGGER_BODY_HEADER]: 'metadataChoicesSaved, titleTagsChanged'}, JSON.stringify({
            metadataChoicesSaved: {titleIds: [3, 4]},
            titleTagsChanged: {media_title_ids: [3, 4]},
        }));
        fire('metadataChoicesSaved', {message: 'Saved.'});
        fire('titleTagsChanged', {catalog_changed: false});

        expect(heard).toEqual({
            metadataChoicesSaved: {message: 'Saved.', titleIds: [3, 4]},
            titleTagsChanged: {catalog_changed: false, media_title_ids: [3, 4]},
        });
    });

    it('gives the rows to one event only, and drops rows no event took by the next task', () => {
        vi.useFakeTimers();
        beforeSwap({[TRIGGER_BODY_HEADER]: 'ctx:pathMoved'}, JSON.stringify({'ctx:pathMoved': {fileIds: [1]}}));
        expect(fire('ctx:pathMoved', {jobId: 1}).detail).toEqual({jobId: 1, fileIds: [1]});
        expect(fire('ctx:pathMoved', {jobId: 2}).detail).toEqual({jobId: 2}, 'A second event never gets the rows of the first.');

        beforeSwap({[TRIGGER_BODY_HEADER]: 'ctx:pathMoved'}, JSON.stringify({'ctx:pathMoved': {fileIds: [2]}}));
        vi.runAllTimers();
        expect(fire('ctx:pathMoved', {jobId: 3}).detail).toEqual({jobId: 3}, 'An event a live update fires later gets no stale rows.');
    });

    it('leaves an answer without the header as HTMX has it', () => {
        const swap = beforeSwap({}, '<p>dialog</p>');
        expect(swap.serverResponse).toBe('<p>dialog</p>');
    });

    it('reads no rows from a body that is no JSON object', () => {
        expect(rowsOfAnswer('ctx:x', 'not json').size).toBe(0);
        expect(rowsOfAnswer('ctx:x', '[1]').size).toBe(0);
        expect(rowsOfAnswer('', '{"ctx:x":{"a":1}}').size).toBe(0);
        expect(detailWithRows('ctx:x', {jobId: 1}, 'ctx:x', '{"ctx:x":{"fileIds":[4]}}')).toEqual({jobId: 1, fileIds: [4]});
    });

    it('is installed on every page by app/main', () => {
        const main = readFileSync(new URL('../../web/assets/js/app/main.js', import.meta.url), 'utf8');
        expect(main).toMatch(/^installHtmxTriggerBody\(document\);$/m);
    });
});
