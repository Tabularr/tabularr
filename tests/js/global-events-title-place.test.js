/**
 * The title place a table fetch's answer names in `X-Media-Table-Title-Place`, which
 * app/global-events follows after the table is swapped in. Its own file, because the title
 * control is found through the control registry, which reads its descriptors as it loads.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

/** @type {Record<string, Function[]>} */
let handlers = {};

beforeEach(async () => {
    vi.resetModules();
    window.mediaUiBootstrap.controlRegistry = [{
        key: 'title',
        domId: 'filter-title-id',
        queryParam: 'title_id',
        settingKey: null,
        scope: 'ephemeral',
        gate: null,
        multiValue: false,
        inShareableUrl: true,
        default: '',
    }];
    handlers = {};
    window.htmx = {on: (/** @type {string} */ name, /** @type {Function} */ handler) => (handlers[name] ??= []).push(handler)};
    const {initHtmxHooks} = await import('app/global-events');
    initHtmxHooks();
});

afterEach(() => {
    window.mediaUiBootstrap.controlRegistry = [];
    delete window.htmx;
});

/**
 * The page with the title control on a title, its path, and the crumbs shown.
 *
 * @param {string} label the label the control holds
 */
function page(label) {
    document.body.innerHTML = `
        <input type="hidden" id="filter-title-id" value="42" data-title-name="The Office (US)"
               data-title-path="/tv/FOREIGN/The Office (US) (2005) (Spanish)" data-title-label="${label}">
        <input type="hidden" id="filter-path" value="/tv/FOREIGN/The Office (US) (2005) (Spanish)">
        <div id="path-nav-bar" data-library-paths='["/tv"]'>
            <input id="path-nav-input" value="/tv/FOREIGN/The Office (US) (2005) (Spanish)">
            <div id="path-nav-crumbs"></div>
        </div>
        <div id="media-table-wrapper"></div>`;
}

/** @param {object} place what the server names in the header */
function answer(place) {
    const wrapper = document.getElementById('media-table-wrapper');
    const header = JSON.stringify(place);
    (handlers['htmx:afterSwap'] || []).forEach((handler) => handler({
        target: wrapper,
        detail: {target: wrapper, xhr: {getResponseHeader: (/** @type {string} */ name) => name === 'X-Media-Table-Title-Place' ? header : null}},
    }));
}

const control = () => /** @type {HTMLInputElement} */ (document.getElementById('filter-title-id'));
const crumb = () => document.querySelector('[data-title-crumb]')?.textContent?.trim();

describe('the title place of a table answer', () => {
    it('takes the label the server gives, which the crumbs drawn after the swap show', () => {
        page('');

        answer({id: 42, name: 'The Office (US)', path: '/tv/FOREIGN/The Office (US) (2005) (Spanish)', crumb: 'The Office (US) (2005) (Spanish)'});

        expect(control().dataset.titleLabel).toBe('The Office (US) (2005) (Spanish)');
        expect(control().dataset.titlePath).toBe('/tv/FOREIGN/The Office (US) (2005) (Spanish)');
        expect(crumb()).toBe('The Office (US) (2005) (Spanish)');
    });
});
