/**
 * Step 2's frame around the video: the size each action opens at, the size the actions share
 * and Cover's own, what the server remembers, and the list that opens folded for one subtitle.
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';
import {installActionDelegation} from 'app/actions';
import {autoScroll, paintAutoScroll, paintLayout, resetLayout, setVideoSize, videoSize} from 'app/subtitle-step-layout';
import {showVideo} from 'app/subtitle-step-player';
import {beginStep, endStep} from 'app/subtitle-step-table';

vi.mock('app/subtitle-step-player', () => ({showVideo: vi.fn()}));

/** @param {{subtitles?: number, refused?: number, empty?: boolean, size?: string, cover?: string}} [options] */
function drawStep({subtitles = 1, refused = 0, empty = false, size = '', cover = ''} = {}) {
    document.body.innerHTML = `<div id="subtitle-manager" data-video-size="${size}" data-cover-video-size="${cover}">
        <div class="sm-step">
            <button data-action="subtitles.step-list" data-fold="0">Show the list</button>
            <button data-action="subtitles.step-list" data-fold="1">Hide the list</button>
            <div class="sm-step-list">${'<div class="sm-si"></div>'.repeat(subtitles)}${'<div class="sm-si is-cant"></div>'.repeat(refused)}</div>
            <button data-action="subtitles.video-size" data-size="hidden">Hidden</button>
            <button data-action="subtitles.video-size" data-size="small">Small</button>
            <button data-action="subtitles.video-size" data-size="large">Large</button>
            <div class="sm-vl${empty ? ' is-empty' : ''}" data-step-layout></div>
        </div></div>`;
    const root = /** @type {HTMLElement} */ (document.getElementById('subtitle-manager'));
    paintLayout(root);

    return root;
}

/** @param {HTMLElement} root */
const shown = (root) => /** @type {HTMLElement} */ (root.querySelector('[data-step-layout]')).dataset.videoSize;
/** @param {HTMLElement} root */
const pressed = (root) => Array.from(root.querySelectorAll('[aria-pressed="true"]'), (button) => button.getAttribute('data-size'));
/** @param {HTMLElement} root @param {string} selector */
const click = (root, selector) => /** @type {HTMLElement} */ (root.querySelector(selector)).click();
/** @param {HTMLElement} root */
const folded = (root) => root.querySelector('.sm-step')?.classList.contains('is-list-folded');

describe('the frame around step 2\'s video', () => {
    /** @type {ReturnType<typeof vi.fn>} */
    let post;

    beforeAll(() => installActionDelegation());

    beforeEach(() => {
        post = vi.fn(() => Promise.resolve(new Response('{"ok":true}')));
        vi.stubGlobal('fetch', post);
        resetLayout();
    });

    afterEach(() => {
        endStep();
        vi.unstubAllGlobals();
        vi.clearAllMocks();
        document.body.innerHTML = '';
    });

    /** Gives the panel a height, with the cues starting at `top`, which a shown video pushes down. */
    function measure(root, height, top, video = 160) {
        const layout = root.querySelector('[data-step-layout]');
        layout.innerHTML = '<div class="sm-vl-kinds"><div class="diff-kinds"></div></div><div class="sm-vl-cues"></div>';
        Object.defineProperty(layout.parentElement, 'clientHeight', {configurable: true, value: height});
        layout.parentElement.getBoundingClientRect = () => ({bottom: height});
        layout.querySelector('.sm-vl-cues').getBoundingClientRect = () => ({top: top + (layout.dataset.videoSize === 'hidden' ? 0 : video)});
        paintLayout(root);
        return layout;
    }

    it('opens Hidden with its counts on one line where fewer than four cues would show', () => {
        beginStep('fix', ['a']);
        const root = drawStep();
        const layout = measure(root, 400, 80);

        expect(shown(root)).toBe('hidden');
        expect(pressed(root)).toEqual(['hidden']);
        expect(layout.hasAttribute('data-short')).toBe(true);
        expect(layout.querySelector('.diff-kinds').classList.contains('diff-kinds--line')).toBe(true);
        expect(showVideo).toHaveBeenLastCalledWith(root, false);
        expect(post).not.toHaveBeenCalled();

        // The window grew.
        measure(root, 800, 80);
        expect(shown(root)).toBe('small');
        expect(root.querySelector('[data-step-layout]').hasAttribute('data-short')).toBe(false);
    });

    it('keeps a size the user picked in a short panel, and gives the counts one line', () => {
        beginStep('fix', ['a']);
        const root = drawStep({size: 'small'});
        const layout = measure(root, 400, 80);

        expect(shown(root)).toBe('small');
        expect(layout.hasAttribute('data-short')).toBe(true);
    });

    it('keeps the video of Cover in a short panel, whose box is dragged on it', () => {
        beginStep('cover', ['a']);
        const root = drawStep();
        const layout = measure(root, 400, 80);

        expect(shown(root)).toBe('large');
        expect(layout.querySelector('.diff-kinds').classList.contains('diff-kinds--line')).toBe(true);
    });

    it('leaves a panel with room for four cues as it opens', () => {
        beginStep('fix', ['a']);
        const root = drawStep();
        const layout = measure(root, 540, 80);

        expect(shown(root)).toBe('small');
        expect(layout.hasAttribute('data-short')).toBe(false);
    });

    it('opens the list folded in a narrow window, and unfolded in a wider one', () => {
        const query = {matches: true};
        vi.stubGlobal('matchMedia', () => query);
        const root = drawStep({subtitles: 3});
        expect(folded(root)).toBe(true);

        click(root, '[data-fold="0"]');
        expect(folded(root)).toBe(false);
        paintLayout(root);
        expect(folded(root)).toBe(false);

        query.matches = false;
        resetLayout();
        paintLayout(root);
        expect(folded(root)).toBe(false);
    });

    it.each([['clean', 'hidden'], ['fix', 'small'], ['sync', 'hidden'], ['convert', 'small'], ['cover', 'large']])('opens %s at %s until a size is picked', (action, size) => {
        beginStep(action, ['a']);
        const root = drawStep();

        expect(shown(root)).toBe(size);
        expect(pressed(root)).toEqual([size]);
        expect(showVideo).toHaveBeenCalledWith(root, size !== 'hidden');
        expect(post).not.toHaveBeenCalled();
    });

    it('remembers Auto Scroll, which is on until it is turned off, and draws it on a new step', () => {
        const root = drawStep();
        root.insertAdjacentHTML('beforeend', '<input type="checkbox" checked data-auto-scroll-toggle data-action-change="subtitles.auto-scroll">');
        const toggle = /** @type {HTMLInputElement} */ (root.querySelector('[data-auto-scroll-toggle]'));
        expect(autoScroll(root)).toBe(true);

        toggle.checked = false;
        toggle.dispatchEvent(new Event('change', {bubbles: true}));

        expect(autoScroll(root)).toBe(false);
        expect(Object.fromEntries(post.mock.calls[0][1].body.entries())).toMatchObject({field: 'auto_scroll', value: '0'});

        // Step 2 is drawn again, and its switch arrives on.
        toggle.checked = true;
        paintAutoScroll(root, autoScroll(root));
        expect(toggle.checked).toBe(false);
    });

    it('shares the picked size between the actions and remembers it', () => {
        beginStep('fix', ['a']);
        const root = drawStep();

        click(root, '[data-size="large"]');

        expect(shown(root)).toBe('large');
        expect(pressed(root)).toEqual(['large']);
        expect(Object.fromEntries(post.mock.calls[0][1].body.entries())).toMatchObject({field: 'video_size', value: 'large'});
        beginStep('clean', ['a']);
        expect(videoSize(root)).toBe('large');
        beginStep('cover', ['a']);
        expect(videoSize(root)).toBe('large');
    });

    it('keeps Cover\'s size apart from the one the other actions share', () => {
        beginStep('cover', ['a']);
        const root = drawStep({size: 'hidden'});
        expect(shown(root)).toBe('large');

        setVideoSize(root, 'small');

        expect(Object.fromEntries(post.mock.calls[0][1].body.entries())).toMatchObject({field: 'cover_video_size', value: 'small'});
        beginStep('fix', ['a']);
        expect(videoSize(root)).toBe('hidden');
    });

    it('gives a panel with no subtitle to show no room for a video, and keeps the switch', () => {
        beginStep('fix', ['a']);
        const root = drawStep({empty: true, size: 'large'});

        expect(shown(root)).toBe('hidden');
        expect(pressed(root)).toEqual(['large']);
    });

    it('folds the list for one subtitle, and opens it for several or for one no task processes', () => {
        beginStep('fix', ['a']);

        expect(folded(drawStep())).toBe(true);
        expect(folded(drawStep({subtitles: 2}))).toBe(false);
        expect(folded(drawStep({subtitles: 1, refused: 1}))).toBe(false);
    });

    it('holds the user\'s fold across redraws until a new step 2, and moves the focus to the other button', () => {
        beginStep('fix', ['a']);
        const root = drawStep();

        click(root, '[data-fold="0"]');
        expect(folded(root)).toBe(false);
        expect(document.activeElement?.getAttribute('data-fold')).toBe('1');
        expect(folded(drawStep())).toBe(false);

        click(drawStep({subtitles: 2}), '[data-fold="1"]');
        expect(folded(drawStep({subtitles: 2}))).toBe(true);

        resetLayout();
        expect(folded(drawStep({subtitles: 2}))).toBe(false);
    });
});
