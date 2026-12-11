/**
 * Tests for track-editor-selector.js, the selector strip of the Edit tracks dialog.
 *
 * Mirrors: web/assets/js/app/track-editor-selector.js
 * The chips come from the tracks on screen, a click picks or adds, a chosen type limits the
 * other facets, the strip folds onto two lines, and Bulk Select shows or hides it with the
 * choice remembered. jsdom has no layout, so the fold tests flow the facets at
 * 60 px a chip.
 */
import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {postForm} from 'app/csrf';
import {toast} from 'app/toast';
import 'app/track-editor-selector';
import {clearTrackSelection, selectedTrackRows, trackSelection} from 'app/track-editor-selected';
import {mountDialog} from './support/edit-tracks-dialog.js';

vi.mock('app/csrf', () => ({postForm: vi.fn(async () => ({ok: true}))}));
vi.mock('app/toast', () => ({toast: {error: vi.fn()}}));

const FLAGS = ['forced', 'default', 'hearing_impaired', 'commentary', 'visual_impaired', 'original', 'enabled'];
const NAMES = {en: 'English', ja: 'Japanese', es: 'Spanish', fr: 'French', de: 'German', ko: 'Korean'};
const REGIONAL = {'en-US': 'English (United States)'};

function trackRow({uid, type, codec = 'AAC', channels = '', language = 'en', title = '', flags = {}}) {
    const flagInputs = FLAGS.map((flag) => `<input type="checkbox" data-field="${flag}"${flags[flag] ? ' checked' : ''}>`).join('');
    return `
        <div class="et-track" data-track-uid="${uid}" data-track-type="${type}" data-channels="${channels}">
            <input type="checkbox" class="et-select-check" data-select>
            <span class="et-codec">${codec}</span>
            <input type="text" data-field="language" value="${language}">
            <input type="text" data-field="title" value="${title}">
            ${flagInputs}
            <label class="et-keep"><input type="checkbox" data-field="keep" checked></label>
        </div>`;
}

const fileHtml = (id, rows) => `<div class="et-file" data-supported="1" data-media-file-id="${id}" data-path="/tv/${id}.mkv">
    <div class="et-tracks">${rows.join('')}</div></div>`;

/**
 * Three episodes, each with English 5.1, English stereo or Japanese stereo audio, as a typical
 * season holds.
 */
const SEASON = [1, 2, 3].map((id) => fileHtml(id, [
    trackRow({uid: 'v' + id, type: 'video', codec: 'HEVC'}),
    trackRow({uid: 'a' + id, type: 'audio', codec: 'E-AC-3', channels: '5.1', flags: {default: true}}),
    trackRow({uid: 'b' + id, type: 'audio', codec: 'AAC', channels: '2.0', language: 'ja', title: id === 1 ? 'Commentary' : ''}),
    trackRow({uid: 's' + id, type: 'text', codec: 'ASS', flags: {forced: id === 2}}),
])).join('');

async function mount(files = SEASON, stored = 'shown') {
    const shown = stored !== 'hidden';
    document.body.innerHTML = '';
    mountDialog(files, {outside: `
            <script type="application/json" id="et-title-format-config" data-lang-names>${JSON.stringify({languageNames: NAMES, regionalNames: REGIONAL})}</script>
            <button type="button" id="et-selector-toggle" aria-expanded="${shown}" aria-pressed="${shown}">
                Bulk select <i class="fa-solid fa-chevron-${shown ? 'up' : 'down'} et-selector-toggle-caret"></i>
            </button>
            <section class="et-selector" id="et-selector"${shown ? '' : ' hidden'}>
                <div class="et-selector-facets" id="et-selector-facets"></div>
                <span id="et-selector-tally"></span>
                <button type="button" id="et-selector-clear" hidden>Clear</button>
                <div id="et-selector-guide" hidden></div>
                <div class="menu menu--sm menu--fixed" id="et-selector-menu" role="menu" hidden></div>
            </section>`});
    document.dispatchEvent(new Event('htmx:afterSwap'));
}

const facets = () => [...document.querySelectorAll('.et-selector-facet')].map((facet) => [
    facet.getAttribute('aria-label'),
    [...facet.querySelectorAll('.chip')].map((chip) => chip.textContent.trim()),
]);
const chip = (facet, value) => document.querySelector(`#et-selector-facets [data-facet="${facet}"][data-value="${value}"]`);
const menuChip = (menu) => document.querySelector(`#et-selector-facets [data-selector-menu="${menu}"]`);
const menu = () => document.getElementById('et-selector-menu');
const pressed = () => [...document.querySelectorAll('#et-selector-facets .chip[aria-pressed="true"]')].map((el) => el.textContent.trim());
const selected = () => selectedTrackRows({includeUnkept: true}).map((track) => track.uid);
const ctrlClick = (el) => el.dispatchEvent(new MouseEvent('click', {bubbles: true, ctrlKey: true}));

afterEach(() => {
    document.body.innerHTML = '';
    clearTrackSelection();
    localStorage.removeItem('mediaUi.editTracksSelector');
    vi.clearAllMocks();
});

describe('the chips', () => {
    it('draws the new dialog before the swap handler returns without scheduling a timer', async () => {
        vi.useFakeTimers();
        try {
            await mount();
            expect(chip('type', 'audio')).not.toBeNull();
            expect(chip('language', 'ja')).not.toBeNull();
            expect(vi.getTimerCount()).toBe(0);
        } finally {
            vi.useRealTimers();
        }
    });

    it('lists each facet in the strip\'s order with no counts', async () => {
        await mount();

        expect(facets()).toEqual([
            ['Type', ['Video', 'Audio', 'Subtitles']],
            ['Language', ['English', 'Japanese']],
            ['Track', ['1', '2']],
            ['Flags', ['Forced', 'Default', 'SDH', 'Other']],
            ['More', ['Codec', 'Channels', 'Title contains']],
        ]);
    });

    it('offers only the values of the chosen types', async () => {
        await mount();
        chip('type', 'text').click();

        expect(facets().find(([name]) => name === 'Language')[1]).toEqual(['English']);
        expect(facets().find(([name]) => name === 'Track')[1]).toEqual(['1']);
        menuChip('channels').click();
        expect(menu().textContent).toContain('none is among the chosen types');
    });

    it('names a language with no known name by its code, and no language as None', async () => {
        await mount(fileHtml(1, [
            trackRow({uid: 'a', type: 'audio', language: 'fil'}),
            trackRow({uid: 'b', type: 'audio', language: ''}),
        ]));

        expect(facets().find(([name]) => name === 'Language')[1]).toEqual(['fil', 'None']);
    });

    it('names a regional tag as the Language field does and writes one with no name in its own casing', async () => {
        await mount(fileHtml(1, [
            trackRow({uid: 'a', type: 'audio', language: 'en-US'}),
            trackRow({uid: 'b', type: 'audio', language: 'en-us'}),
            trackRow({uid: 'c', type: 'audio', language: 'en-AU'}),
        ]));

        expect(facets().find(([name]) => name === 'Language')[1]).toEqual(['English (United States)', 'en-AU']);
    });
});

describe('picking with chips', () => {
    it('widens within a facet and narrows across facets', async () => {
        await mount();
        chip('type', 'audio').click();
        expect(selected()).toEqual(['a1', 'b1', 'a2', 'b2', 'a3', 'b3']);

        chip('language', 'ja').click();
        expect(selected()).toEqual(['b1', 'b2', 'b3']);
        expect(pressed()).toEqual(['Audio', 'Japanese']);

        chip('language', 'en').click();
        expect(selected()).toEqual(['a1', 'b1', 'a2', 'b2', 'a3', 'b3']);
    });

    it('tells the English 5.1 from the English stereo track by Channels', async () => {
        await mount(fileHtml(1, [
            trackRow({uid: 'surround', type: 'audio', codec: 'E-AC-3', channels: '5.1'}),
            trackRow({uid: 'stereo', type: 'audio', codec: 'AAC', channels: '2.0'}),
        ]));
        menuChip('channels').click();
        menu().querySelector('[data-value="2.0"]').click();

        expect(selected()).toEqual(['stereo']);
        expect(menuChip('channels').getAttribute('aria-pressed')).toBe('true');
    });

    it('adds a chip\'s own tracks on Ctrl+click', async () => {
        await mount();
        chip('language', 'ja').click();
        ctrlClick(chip('properties', 'forced'));

        expect(selected()).toEqual(['b1', 'b2', 's2', 'b3']);
        expect(trackSelection().byHand).toBe(true);
        expect(pressed()).toEqual([]);
    });

    it('turns every chip off after a box is checked by hand, and a chip then starts a new selection', async () => {
        await mount();
        chip('type', 'audio').click();
        document.querySelector('[data-track-uid="s1"] .et-select-check').click();
        expect(pressed()).toEqual([]);
        expect(document.getElementById('et-selector-guide').hidden).toBe(false);

        chip('type', 'video').click();
        expect(selected()).toEqual(['v1', 'v2', 'v3']);
        expect(pressed()).toEqual(['Video']);
    });

    it('matches Commentary on the flag or on the word in the title', async () => {
        await mount();
        menuChip('other').click();
        expect(menu().textContent).toContain('Commentary also matches a track with "commentary" in its title.');
        menu().querySelector('[data-value="commentary"]').click();

        expect(selected()).toEqual(['b1']);
        expect(menuChip('other').getAttribute('aria-pressed')).toBe('true');
    });

    it('narrows by Title contains as it is typed', async () => {
        await mount();
        chip('type', 'audio').click();
        menuChip('title').click();
        const field = menu().querySelector('input');
        expect(document.activeElement).toBe(field);
        field.value = 'comm';
        field.dispatchEvent(new Event('input', {bubbles: true}));

        expect(selected()).toEqual(['b1']);
        expect(menu().hidden).toBe(false);
        expect(document.activeElement).toBe(field);
    });

    it('lists codecs by type, and only the chosen types\' codecs', async () => {
        await mount();
        menuChip('codec').click();
        expect([...menu().children].map((el) => el.textContent.trim())).toEqual(
            ['Video', 'HEVC', 'Audio', 'AAC', 'E-AC-3', 'Subtitles', 'ASS'],
        );

        chip('type', 'audio').click();
        menuChip('codec').click();
        expect([...menu().querySelectorAll('.menu-item')].map((el) => el.textContent.trim())).toEqual(['AAC', 'E-AC-3']);
    });

    it('empties the selection from Clear', async () => {
        await mount();
        chip('type', 'audio').click();
        document.getElementById('et-selector-clear').click();

        expect(selected()).toEqual([]);
        expect(pressed()).toEqual([]);
    });
});

describe('the menus and the keyboard', () => {
    it('closes a menu on Escape without closing the dialog, and returns focus to its chip', async () => {
        await mount();
        menuChip('other').click();
        let reachedDialog = false;
        const listener = () => { reachedDialog = true; };
        document.addEventListener('keydown', listener);
        document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        document.removeEventListener('keydown', listener);

        expect(menu().hidden).toBe(true);
        expect(reachedDialog).toBe(false);
        expect(document.activeElement).toBe(menuChip('other'));
    });

    it('moves among a facet\'s chips with the arrow keys and into a menu with Down', async () => {
        await mount();
        chip('type', 'video').focus();
        document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowRight', bubbles: true}));
        expect(document.activeElement).toBe(chip('type', 'audio'));

        menuChip('other').focus();
        document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowDown', bubbles: true}));
        expect(menu().hidden).toBe(false);
        expect(document.activeElement.textContent.trim()).toBe('Commentary');
        document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowDown', bubbles: true}));
        expect(document.activeElement.textContent.trim()).toBe('Audio Description');
    });

    it('closes a menu on a click outside it', async () => {
        await mount();
        menuChip('codec').click();
        document.body.click();

        expect(menu().hidden).toBe(true);
        expect(menuChip('codec').getAttribute('aria-expanded')).toBe('false');
    });
});

describe('two lines with 20 languages and 20 tracks', () => {
    const LANGUAGES = ['en', 'ja', 'es', 'fr', 'de', 'it', 'pt', 'nl', 'sv', 'no', 'da', 'fi', 'pl', 'cs', 'hu', 'el', 'tr', 'ar', 'he', 'ko'];
    let stripWidth = 600;
    beforeEach(() => {
        stripWidth = 600;
        Object.defineProperty(HTMLElement.prototype, 'clientWidth', {configurable: true, get() {
            return this.id === 'et-selector-facets' ? stripWidth : 0;
        }});
        // Lays the facets out as the flow does: each is 60px a chip, and starts a line when it
        // does not fit after the one before it.
        vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function () {
            if (!this.classList.contains('et-selector-facet')) {
                return DOMRect.fromRect({width: this.clientWidth});
            }
            let x = 0;
            let y = 0;
            for (const facet of this.parentElement.querySelectorAll('.et-selector-facet')) {
                const width = facet.querySelectorAll('.chip').length * 60;
                if (x > 0 && x + width > stripWidth) {
                    x = 0;
                    y += 28;
                }
                if (facet === this) {
                    return DOMRect.fromRect({x, y, width, height: 24});
                }
                x += width;
            }
            return new DOMRect();
        });
    });

    afterEach(() => {
        vi.restoreAllMocks();
        delete HTMLElement.prototype.clientWidth;
    });

    const twenty = () => fileHtml(1, LANGUAGES.map((language, index) => trackRow({uid: 's' + (index + 1), type: 'text', language})));

    it('folds the chips that do not fit into their facet\'s menu', async () => {
        await mount(twenty());
        const boxes = [...document.querySelectorAll('.et-selector-facet')].map((facet) => facet.getBoundingClientRect());

        expect(new Set(boxes.map((box) => box.top)).size).toBe(2);
        expect(boxes.every((box) => box.right <= stripWidth)).toBe(true);
        const [, languages] = facets().find(([name]) => name === 'Language');
        const [, tracks] = facets().find(([name]) => name === 'Track');
        expect(languages.at(-1)).toMatch(/^\+\d+ more$/);
        expect(tracks.at(-1)).toMatch(/^\d+–20$/);
        expect(Number(languages.at(-1).match(/\d+/)[0]) + languages.length - 1).toBe(20);
    });

    it('lets the second line take the facets the first has no room for', async () => {
        stripWidth = 1200;
        await mount(twenty());
        const tops = Object.fromEntries([...document.querySelectorAll('.et-selector-facet')]
            .map((facet) => [facet.getAttribute('aria-label'), facet.getBoundingClientRect().top]));

        expect(tops.Track).toBe(tops.Flags);
        expect(facets().find(([name]) => name === 'Language')[1].length).toBeGreaterThan(6);
    });

    it('takes more lines once every fold is made, rather than hiding its last chips', async () => {
        stripWidth = 200;
        await mount(twenty());

        expect(facets().find(([name]) => name === 'Language')[1]).toHaveLength(2);
        expect(facets().find(([name]) => name === 'Language')[1][1]).toBe('+19 more');
        expect(facets().find(([name]) => name === 'Track')[1]).toEqual(['1', '2–20']);
        expect(new Set([...document.querySelectorAll('.et-selector-facet')].map((facet) => facet.getBoundingClientRect().top)).size).toBeGreaterThan(2);
    });

    it('lists the folded languages in a menu that finds by name and keeps it open while picking', async () => {
        await mount(twenty());
        menuChip('language').click();
        const find = menu().querySelector('.et-selector-menu-find');
        find.value = 'kor';
        find.dispatchEvent(new Event('input', {bubbles: true}));
        const visible = [...menu().querySelectorAll('.menu-item')].filter((item) => !item.hidden);
        expect(visible.map((item) => item.textContent.trim())).toEqual(['Koreanko']);

        visible[0].click();
        expect(selected()).toEqual(['s20']);
        expect(menu().hidden).toBe(false);
        expect(visible[0].getAttribute('aria-checked')).toBe('true');
        expect(menuChip('language').getAttribute('aria-pressed')).toBe('true');
    });

    it('picks a folded track number from the range menu', async () => {
        await mount(twenty());
        menuChip('track').click();
        menu().querySelector('[data-value="20"]').click();

        expect(selected()).toEqual(['s20']);
    });
});

describe('showing and hiding the strip', () => {
    it.each(['refused', 'network'])('restores the saved visibility after a %s failure', async (failure) => {
        await mount();
        if (failure === 'refused') {
            vi.mocked(postForm).mockResolvedValueOnce({ok: false});
        } else {
            vi.mocked(postForm).mockRejectedValueOnce(new Error('offline'));
        }
        document.getElementById('et-selector-toggle').click();

        await vi.waitFor(() => expect(document.getElementById('et-selector').hidden).toBe(false));
        expect(toast.error).toHaveBeenCalledWith('Could not save the Bulk Select preference.');
        expect(document.getElementById('et-selector-toggle').getAttribute('aria-expanded')).toBe('true');
    });

    it('saves rapid toggles in click order while an earlier save is pending', async () => {
        await mount();
        let finish;
        vi.mocked(postForm).mockImplementationOnce(() => new Promise((resolve) => { finish = resolve; }));
        const toggle = document.getElementById('et-selector-toggle');
        toggle.click();
        toggle.click();
        await vi.waitFor(() => expect(postForm).toHaveBeenCalledTimes(1));
        expect(document.getElementById('et-selector').hidden).toBe(false);
        finish({ok: true});
        await vi.waitFor(() => expect(postForm).toHaveBeenCalledTimes(2));
        expect(vi.mocked(postForm).mock.calls.map(([, fields]) => fields.value)).toEqual(['0', '1']);
    });

    it('shows and hides from Bulk select and remembers each choice', async () => {
        await mount();
        const strip = document.getElementById('et-selector');
        const toggle = document.getElementById('et-selector-toggle');

        toggle.click();
        expect(strip.hidden).toBe(true);
        expect(toggle.getAttribute('aria-pressed')).toBe('false');
        expect(toggle.querySelector('.et-selector-toggle-caret').classList.contains('fa-chevron-down')).toBe(true);
        await vi.waitFor(() => expect(postForm).toHaveBeenLastCalledWith('/settings/save', {
            key: 'ui.edit_tracks_selector_shown', value: '0',
        }));

        toggle.click();
        expect(strip.hidden).toBe(false);
        toggle.focus();
        toggle.click();
        expect(strip.hidden).toBe(true);
        expect(document.activeElement).toBe(toggle);
        await vi.waitFor(() => expect(postForm).toHaveBeenCalledTimes(3));
        expect(vi.mocked(postForm).mock.calls.map(([, fields]) => fields.value)).toEqual(['0', '1', '0']);
    });

    it('opens a fresh dialog with the remembered state', async () => {
        localStorage.setItem('mediaUi.editTracksSelector', 'shown');
        await mount(SEASON, 'hidden');
        document.dispatchEvent(new Event('htmx:afterSettle'));
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(document.getElementById('et-selector').hidden).toBe(true);

        localStorage.setItem('mediaUi.editTracksSelector', 'hidden');
        await mount(SEASON, 'shown');
        document.dispatchEvent(new Event('htmx:afterSettle'));
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(document.getElementById('et-selector').hidden).toBe(false);
    });

    it('keeps the selection while the strip is hidden', async () => {
        await mount();
        chip('type', 'audio').click();
        document.getElementById('et-selector-toggle').click();

        expect(selected()).toHaveLength(6);
    });
});
