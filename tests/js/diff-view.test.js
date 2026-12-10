/**
 * The shared diff view: each scope keeps its own filters and reveals, a reveal belongs to the
 * diff's key, and a fold names its rows with the diff's own noun.
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {diffState, paintDiffScope, resetDiffState} from 'app/diff-view';

/** @param {number} pos @param {string} kind @param {number} [run] */
function row(pos, kind, run = 0) {
    return `<div class="diff-view__row" data-pos="${pos}" data-kind="${kind}" data-kinds="${kind === 'same' ? '' : kind}"${run > 0 ? ` data-run="${run}"` : ''}>`
        + `<div class="diff-view__cell"><div class="cue-diff__cue"><span class="cue-diff__n">${pos + 1}</span></div></div><div class="diff-view__cell"></div></div>`;
}

/** @param {number} run */
function fold(run) {
    return `<div class="diff-view__fold" data-fold="${run}" hidden>`
        + `<button class="diff-view__fold-btn" data-action="diff-view.reveal" data-fold="${run}" data-edge="first"></button>`
        + '<span data-fold-count></span>'
        + `<button class="diff-view__fold-btn" data-action="diff-view.reveal" data-fold="${run}" data-edge="last"></button></div>`;
}

/**
 * A diff of one removed row and three unchanged rows after it, with its chips.
 *
 * @param {string} scope @param {string} key @param {string} [noun]
 */
function diff(scope, key, noun = '') {
    return `<section data-scope-box="${scope}">`
        + `<button data-action="diff-view.kind" data-diff-scope="${scope}" data-kind="removed" aria-pressed="true"></button>`
        + `<div class="diff-view" data-diff data-diff-scope="${scope}" data-diff-key="${key}"${noun === '' ? '' : ` data-fold-noun="${noun}"`}>`
        + `${row(0, 'removed')}${row(1, 'same', 1)}${row(2, 'same', 1)}${row(3, 'same', 1)}${fold(1)}</div></section>`;
}

/** @param {string} scope @returns {number[]} */
const shown = (scope) => Array.from(document.querySelectorAll(`[data-diff-scope="${scope}"] .diff-view__row`))
    .filter((node) => !(/** @type {HTMLElement} */ (node)).hidden)
    .map((node) => Number(/** @type {HTMLElement} */ (node).dataset.pos));

/** The time limit of a paint of thousands of rows, which only ends a paint that never finishes. */
const PAINT_LIMIT_MS = 60_000;

describe('the shared diff view', () => {
    beforeAll(() => installActionDelegation());

    beforeEach(() => {
        resetDiffState('step');
        resetDiffState('compare');
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('keeps the filters of two diffs on one page apart', () => {
        document.body.innerHTML = diff('step', 'a') + diff('compare', 'pair');
        paintDiffScope(document, 'step');
        paintDiffScope(document, 'compare');

        /** @type {HTMLElement} */ (document.querySelector('[data-diff-scope="step"][data-kind="removed"]')).click();

        expect(shown('step')).toEqual([]);
        expect(shown('compare')).toEqual([0]);
        expect(document.querySelector('[data-diff-scope="compare"][data-kind="removed"]')?.getAttribute('aria-pressed')).toBe('true');
    });

    it('paints a kind with no row as not pressed, so it takes the look of a button that is off', () => {
        document.body.innerHTML = diff('step', 'a')
            + '<button data-action="diff-view.kind" data-diff-scope="step" data-kind="always_warn" aria-pressed="true" disabled></button>';
        paintDiffScope(document, 'step');

        expect(document.querySelector('[data-kind="always_warn"]')?.getAttribute('aria-pressed')).toBe('false');
        expect(document.querySelector('[data-diff-scope="step"][data-kind="removed"]')?.getAttribute('aria-pressed')).toBe('true');
    });

    it('remembers a reveal under the diff key it was made in', () => {
        document.body.innerHTML = diff('step', 'a');
        paintDiffScope(document, 'step');
        /** @type {HTMLElement} */ (document.querySelector('[data-edge="first"]')).click();
        expect(shown('step')).toEqual([0, 1]);

        document.body.innerHTML = diff('step', 'b');
        paintDiffScope(document, 'step');
        expect(shown('step')).toEqual([0], 'Another subtitle starts folded.');

        document.body.innerHTML = diff('step', 'a');
        paintDiffScope(document, 'step');
        expect(shown('step')).toEqual([0, 1]);
        expect(diffState('step').revealed.get('a')).toEqual(new Set([1]));
    });

    it("names the folded rows with the diff's own noun", () => {
        document.body.innerHTML = diff('compare', 'pair', 'unchanged track|unchanged tracks');
        paintDiffScope(document, 'compare');

        expect(document.querySelector('[data-fold-count]')?.textContent).toBe('3 unchanged tracks');
        expect(/** @type {HTMLElement} */ (document.querySelector('[data-edge="last"]')).hidden).toBe(true, 'The run ends the diff.');
    });

    it('names a row with a name of its own in the fold that covers it, and counts the rest', () => {
        const covered = (/** @type {string[]} */ names) => {
            resetDiffState('compare');
            const rows = names.map((name, index) => name === '' ? row(index + 1, 'same', 1) : row(index + 1, 'same', 1).replace('<div ', `<div data-fold-name="${name}" `));
            document.body.innerHTML = '<div class="diff-view" data-diff data-diff-scope="compare" data-diff-key="pair" data-fold-noun="unchanged track|unchanged tracks" data-fold-rest="track|tracks">'
                + `${row(0, 'removed')}${rows.join('')}${fold(1)}</div>`;
            paintDiffScope(document, 'compare');
            return document.querySelector('[data-fold-count]')?.textContent;
        };

        expect(covered(['General'])).toBe('General unchanged');
        expect(covered(['Tags'])).toBe('Tags unchanged');
        expect(covered([''])).toBe('1 unchanged track');
        expect(covered(['', ''])).toBe('2 unchanged tracks');
        expect(covered(['General', ''])).toBe('General and 1 track unchanged');
        expect(covered(['General', 'Tags', '', ''])).toBe('General, Tags, and 2 tracks unchanged');

        covered(['General', '', '']);
        /** @type {HTMLElement} */ (document.querySelector('[data-edge="first"]')).click();
        expect(document.querySelector('[data-fold-count]')?.textContent).toBe('2 unchanged tracks', 'A revealed row is no longer covered.');
    });

    it('paints a diff that lands with a mount, starting its scope afresh', () => {
        document.body.innerHTML = diff('compare', 'one');
        paintDiffScope(document, 'compare');
        /** @type {HTMLElement} */ (document.querySelector('[data-kind="removed"]')).click();
        expect(shown('compare')).toEqual([]);

        document.body.innerHTML = '<div id="anchor"></div>';
        const anchor = /** @type {HTMLElement} */ (document.getElementById('anchor'));
        anchor.innerHTML = `<div data-on-mount="diff-view.mount" data-diff-mount="compare">${diff('compare', 'two')}</div>`;
        expect(shown('compare')).toEqual([0, 1, 2, 3], 'Nothing is painted before the swap settles.');
        anchor.dispatchEvent(new CustomEvent('htmx:afterSettle', {bubbles: true}));

        expect(shown('compare')).toEqual([0], 'The unchanged rows fold and the earlier filter is gone.');
        expect(document.querySelector('[data-fold-count]')?.textContent).toBe('3 unchanged cues');
    });

    // Every second row changed gives a fold per two rows. A paint that reads every row for each
    // fold reads them millions of times. The reads are counted, because the time one pass takes
    // here grows from 2.7 s to 4.6 s on a busy machine, and past 5 s while two whole suites run at
    // once. What it checks is the count, so its time limit only ends a paint that never finishes.
    it('paints a diff of thousands of rows in one pass over them', {timeout: PAINT_LIMIT_MS}, () => {
        let rows = '';
        for (let pos = 0; pos < 4000; pos += 2) {
            rows += row(pos, 'text') + row(pos + 1, 'same', pos / 2 + 1) + fold(pos / 2 + 1);
        }
        document.body.innerHTML = `<div class="diff-view" data-diff data-diff-scope="step" data-diff-key="long">${rows}</div>`;

        const data = vi.spyOn(HTMLElement.prototype, 'dataset', 'get');
        const hidden = vi.spyOn(HTMLElement.prototype, 'hidden', 'get');
        paintDiffScope(document, 'step');
        const reads = data.mock.calls.length + hidden.mock.calls.length;
        data.mockRestore();
        hidden.mockRestore();

        expect(shown('step')).toHaveLength(2000);
        expect(document.querySelectorAll('.diff-view__fold:not([hidden])')).toHaveLength(2000);
        expect(reads).toBeGreaterThan(4000);
        expect(reads).toBeLessThan(20 * 4000);
    });

    /** A diff of two kinds, with a row of both, its chips and its hidden line. @param {string} [part] */
    function hidableDiff(part = '', also = '') {
        const chip = (kind, label) => `<button data-action="diff-view.kind" data-diff-scope="compare" data-kind="${kind}" data-label="${label}" aria-pressed="true"></button>`;
        const both = '<div class="diff-view__row" data-pos="2" data-kind="text" data-kinds="text timing"></div>';
        return `<section${part === '' ? '' : ` data-compare-part="${part}"`}>${chip('text', 'Text')}${chip('timing', 'Timing')}`
            + `<div data-diff-hidden="compare" data-hidden-noun="cue|cues" data-hidden-also="${also}" hidden><span data-hidden-text></span><button data-action="diff-view.show-all">Show All</button></div>`
            + `<div class="diff-view" data-diff data-diff-scope="compare" data-diff-key="k${part}"><div class="diff-view__head"></div>${row(0, 'text')}${row(1, 'timing')}${both}${row(3, 'same', 1)}${fold(1)}</div></section>`;
    }
    const lines = () => Array.from(document.querySelectorAll('[data-diff-hidden]'), (line) => (/** @type {HTMLElement} */ (line)).hidden ? '' : line.querySelector('[data-hidden-text]')?.textContent);
    const press = (kind) => /** @type {HTMLElement} */ (document.querySelector(`[data-kind="${kind}"][data-action]`)).click();

    it('says how many rows a kind that is off hides, and Show All turns every kind on', () => {
        document.body.innerHTML = hidableDiff();
        paintDiffScope(document, 'compare');
        expect(lines()).toEqual(['']);

        press('text');
        expect(shown('compare')).toEqual([1, 2], 'A row of two kinds shows while one is on.');
        expect(lines()).toEqual(['1 cue is hidden: Text is off.']);
        expect(document.querySelector('.hidden-line--place')).toBeNull();

        press('timing');
        expect(lines()).toEqual(['3 cues are hidden: Text is off and Timing is off.']);
        expect(document.querySelector('.diff-view__head + .hidden-line--place')?.textContent).toBe('3 cues are hidden: Text is off and Timing is off.');

        /** @type {HTMLElement} */ (document.querySelector('[data-action="diff-view.show-all"]')).click();
        expect(shown('compare')).toEqual([0, 1, 2]);
        expect(lines()).toEqual(['']);
        expect(document.querySelector('.hidden-line--place')).toBeNull();
        expect(document.querySelector('[data-kind="text"]')?.getAttribute('aria-pressed')).toBe('true');
    });

    it('says what else is true of the hidden rows, and counts each part of a split alone', () => {
        document.body.innerHTML = hidableDiff('0', 'with changes that still apply') + hidableDiff('1');
        document.querySelector('[data-compare-part="1"] [data-kind="text"].diff-view__row')?.remove();
        paintDiffScope(document, 'compare');
        press('text');

        expect(lines()).toEqual(['1 cue is hidden with changes that still apply: Text is off.', '']);
    });

    it('leaves the unchanged rows out of the count', () => {
        document.body.innerHTML = hidableDiff();
        paintDiffScope(document, 'compare');
        expect(shown('compare')).not.toContain(3);
        expect(lines()).toEqual(['']);
    });

    it('starts a scope again after a reset', () => {
        document.body.innerHTML = diff('step', 'a');
        paintDiffScope(document, 'step');
        /** @type {HTMLElement} */ (document.querySelector('[data-kind="removed"]')).click();

        resetDiffState('step');
        paintDiffScope(document, 'step');

        expect(shown('step')).toEqual([0]);
        expect(document.querySelector('[data-kind="removed"]')?.getAttribute('aria-pressed')).toBe('true');
    });
});
