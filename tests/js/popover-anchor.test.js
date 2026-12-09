/**
 * Tests for popover-anchor.js. The fixed-layer anchoring shared by every
 * popover that has to escape a scrolling ancestor.
 *
 * Mirrors: web/assets/js/app/popover-anchor.js
 */

import {describe, it, expect, beforeEach, afterEach, vi} from 'vitest';
import {fixedContainingBlockRect, fixedOriginFor, opensTowardStart, pinPopoverToAnchor, trackAnchor, unpinPopover} from 'app/popover-anchor';

/**
 * jsdom does not lay out, so every getBoundingClientRect() is a zero rect.
 * Stub the ones the assertions depend on.
 * @param {HTMLElement} el
 * @param {{left: number, top: number, width: number, height: number}} box
 */
function stubRect(el, box) {
    el.getBoundingClientRect = () => ({
        left: box.left,
        top: box.top,
        width: box.width,
        height: box.height,
        right: box.left + box.width,
        bottom: box.top + box.height,
        x: box.left,
        y: box.top,
        toJSON: () => ({}),
    });
}

describe('fixedContainingBlockRect()', () => {
    let host, child;

    beforeEach(() => {
        host = document.createElement('div');
        child = document.createElement('div');
        host.appendChild(child);
        document.body.appendChild(host);
    });

    afterEach(() => {
        host.remove();
    });

    it('returns null when no ancestor establishes a fixed containing block', () => {
        expect(fixedContainingBlockRect(child)).toBeNull();
    });

    it('returns the rect of a transformed ancestor', () => {
        host.style.transform = 'scale(0.98)';
        stubRect(host, {left: 40, top: 60, width: 300, height: 200});
        expect(fixedContainingBlockRect(child)?.left).toBe(40);
    });

    it('reads an open popover against the viewport, whatever transforms its ancestors', () => {
        host.style.transform = 'scale(0.98)';
        stubRect(host, {left: 40, top: 60, width: 300, height: 200});
        child.matches = (selector) => selector === ':popover-open';

        const origin = fixedOriginFor(child);

        expect(origin.left).toBe(0);
        expect(origin.top).toBe(0);
        expect(origin.right).toBe(window.innerWidth);
    });

    it('falls back to the viewport box when there is no such ancestor', () => {
        const origin = fixedOriginFor(child);
        expect(origin.left).toBe(0);
        expect(origin.top).toBe(0);
        expect(origin.right).toBe(window.innerWidth);
    });
});

describe('pinPopoverToAnchor()', () => {
    let scroller, anchor, popover;

    beforeEach(() => {
        scroller = document.createElement('div');
        scroller.style.overflowY = 'auto';
        anchor = document.createElement('button');
        popover = document.createElement('div');
        scroller.append(anchor, popover);
        document.body.appendChild(scroller);
    });

    afterEach(() => {
        scroller.remove();
    });

    it('lifts the popover into a fixed layer so an overflow host cannot clip it', () => {
        stubRect(anchor, {left: 100, top: 200, width: 40, height: 30});
        pinPopoverToAnchor(anchor, popover);
        expect(popover.style.position).toBe('fixed');
    });

    it('takes the popover out of layout before measuring its anchor', () => {
        anchor.getBoundingClientRect = () => {
            expect(popover.style.position).toBe('fixed');
            return {
                left: 100, top: 200, width: 40, height: 30,
                right: 140, bottom: 230, x: 100, y: 200,
                toJSON: () => ({}),
            };
        };

        pinPopoverToAnchor(anchor, popover);
        expect(popover.style.top).toBe('234px');
    });

    it('places the popover just under its anchor', () => {
        stubRect(anchor, {left: 100, top: 200, width: 40, height: 30});
        pinPopoverToAnchor(anchor, popover, {gap: 6});
        expect(popover.style.top).toBe('236px');
        expect(popover.style.left).toBe('100px');
        expect(popover.style.bottom).toBe('auto');
    });

    /**
     * A popover with no width of its own is as wide as its text, up to the room to the right of
     * where it stands, so a stand-in gives it that width. It stands near the right edge before it
     * is pinned, where the footer holds it.
     *
     * @param {number} textWidth
     */
    function shrinkToFit(textWidth) {
        Object.defineProperty(popover, 'offsetWidth', {
            configurable: true,
            get: () => {
                const left = popover.style.left === '' ? 700 : parseFloat(popover.style.left);
                const cap = popover.style.maxWidth === '' ? Infinity : parseFloat(popover.style.maxWidth);
                return Math.min(textWidth, cap, window.innerWidth - left);
            },
        });
    }

    it.each([720, 800, 1024, 1920])('keeps a popover as wide as its text inside a window %ipx wide', (width) => {
        const innerWidth = window.innerWidth;
        window.innerWidth = width;
        try {
            stubRect(anchor, {left: width - 241, top: 500, width: 60, height: 30});
            shrinkToFit(400);
            pinPopoverToAnchor(anchor, popover, {above: true});

            const left = parseFloat(popover.style.left);
            expect(left + popover.offsetWidth).toBeLessThanOrEqual(width - 8);
            expect(popover.offsetWidth).toBe(400);
        } finally {
            window.innerWidth = innerWidth;
        }
    });

    it('holds a popover wider than the window to the window', () => {
        const innerWidth = window.innerWidth;
        window.innerWidth = 720;
        try {
            stubRect(anchor, {left: 500, top: 500, width: 60, height: 30});
            shrinkToFit(2000);
            pinPopoverToAnchor(anchor, popover);

            expect(popover.style.left).toBe('8px');
            expect(popover.offsetWidth).toBe(704);
            unpinPopover(popover);
            expect(popover.style.maxWidth).toBe('');
        } finally {
            window.innerWidth = innerWidth;
        }
    });

    it('lines its right edge up with the anchor at the end of a row', () => {
        stubRect(anchor, {left: 400, top: 200, width: 90, height: 28});
        Object.defineProperty(popover, 'offsetWidth', {configurable: true, value: 220});
        pinPopoverToAnchor(anchor, popover, {end: true});
        expect(popover.style.left).toBe('270px');
    });

    it('stays left of the open help panel, which sits above every dialog', () => {
        const root = document.documentElement;
        Object.defineProperty(root, 'clientWidth', {configurable: true, value: 1400});
        root.dataset.sidePanelWidth = '520';
        try {
            stubRect(anchor, {left: 820, top: 200, width: 40, height: 30});
            Object.defineProperty(popover, 'offsetWidth', {configurable: true, value: 350});
            pinPopoverToAnchor(anchor, popover);
            // 1400 - 520 is the panel's left edge, less the popover and the 8px margin.
            expect(popover.style.left).toBe('522px');
        } finally {
            delete root.dataset.sidePanelWidth;
            delete root.clientWidth;
        }
    });

    it('lets a popover inside the help panel use the whole window', () => {
        const root = document.documentElement;
        root.dataset.sidePanelWidth = '520';
        const panel = document.createElement('aside');
        panel.id = 'help-panel';
        panel.append(popover);
        document.body.appendChild(panel);
        try {
            stubRect(anchor, {left: 100, top: 200, width: 40, height: 30});
            pinPopoverToAnchor(anchor, popover);
            expect(popover.style.left).toBe('100px');
        } finally {
            delete root.dataset.sidePanelWidth;
            panel.remove();
        }
    });

    it('subtracts a transformed ancestor origin, because fixed resolves against it', () => {
        // A dragged/animated modal becomes the containing block for its fixed
        // descendants; without subtracting its origin the menu lands offset by
        // exactly the modal's position.
        scroller.style.transform = 'translate(0, 0) scale(0.98)';
        stubRect(scroller, {left: 30, top: 50, width: 800, height: 600});
        stubRect(anchor, {left: 100, top: 200, width: 40, height: 30});

        pinPopoverToAnchor(anchor, popover, {gap: 4});
        expect(popover.style.left).toBe('70px'); // 100 - 30
        expect(popover.style.top).toBe('184px'); // 200 + 30 + 4 - 50
    });

    it('uses the popover branch when the anchor and popover have different ancestors', () => {
        const transformedPage = document.createElement('div');
        transformedPage.style.transform = 'translate(0, 0)';
        transformedPage.appendChild(anchor);
        document.body.appendChild(transformedPage);
        document.body.appendChild(popover);
        stubRect(transformedPage, {left: 300, top: 120, width: 700, height: 600});
        stubRect(anchor, {left: 760, top: 180, width: 160, height: 30});

        pinPopoverToAnchor(anchor, popover, {gap: 4});

        expect(popover.style.left).toBe('760px');
        expect(popover.style.top).toBe('214px');
        transformedPage.remove();
    });

    it('flips above the anchor when there is more room up than down', () => {
        stubRect(anchor, {left: 100, top: window.innerHeight - 40, width: 40, height: 30});
        Object.defineProperty(popover, 'scrollHeight', {value: 300, configurable: true});

        pinPopoverToAnchor(anchor, popover, {gap: 4});
        expect(popover.style.top).toBe('auto');
        expect(popover.style.bottom).toBe(`${window.innerHeight - (window.innerHeight - 40) + 4}px`);
    });

    it('keeps the popover inside the window when the anchor moves below it', () => {
        stubRect(anchor, {left: 100, top: window.innerHeight + 100, width: 40, height: 30});
        Object.defineProperty(popover, 'scrollHeight', {value: 200, configurable: true});

        pinPopoverToAnchor(anchor, popover);

        expect(popover.style.top).toBe('auto');
        expect(popover.style.bottom).toBe('12px');
    });

    it('keeps the popover inside the window when the anchor moves above it', () => {
        stubRect(anchor, {left: 100, top: -100, width: 40, height: 30});
        Object.defineProperty(popover, 'scrollHeight', {value: 200, configurable: true});

        pinPopoverToAnchor(anchor, popover);

        expect(popover.style.top).toBe('12px');
        expect(popover.style.bottom).toBe('auto');
    });

    it('opens above the anchor when asked and there is room up there', () => {
        stubRect(anchor, {left: 100, top: 400, width: 40, height: 30});
        Object.defineProperty(popover, 'scrollHeight', {value: 200, configurable: true});

        pinPopoverToAnchor(anchor, popover, {gap: 4, above: true});
        expect(popover.style.top).toBe('auto');
        expect(popover.style.bottom).toBe(`${window.innerHeight - 400 + 4}px`);
    });

    it('opens below an anchor asked to open above when only below has the room', () => {
        stubRect(anchor, {left: 100, top: 60, width: 40, height: 30});
        Object.defineProperty(popover, 'scrollHeight', {value: 200, configurable: true});

        pinPopoverToAnchor(anchor, popover, {gap: 4, above: true});
        expect(popover.style.top).toBe('94px');
        expect(popover.style.bottom).toBe('auto');
    });

    it('stays below an anchor asked to open below and scrolls inside itself when it is taller than the room', () => {
        stubRect(anchor, {left: 100, top: window.innerHeight - 200, width: 40, height: 30});
        Object.defineProperty(popover, 'scrollHeight', {value: 600, configurable: true});

        pinPopoverToAnchor(anchor, popover, {gap: 4, below: true});
        expect(popover.style.top).toBe(`${window.innerHeight - 200 + 30 + 4}px`);
        expect(popover.style.bottom).toBe('auto');
        expect(popover.style.maxHeight).toBe(`${200 - 30 - 4 - 8}px`);
        expect(popover.style.overflowY).toBe('auto');
    });

    it('applies the requested z-index and anchor-width floor', () => {
        stubRect(anchor, {left: 10, top: 10, width: 210, height: 20});
        pinPopoverToAnchor(anchor, popover, {zIndex: '200', minWidth: true});
        expect(popover.style.zIndex).toBe('200');
        expect(popover.style.minWidth).toBe('210px');
    });

    it('clamps and scrolls only when the viewport actually constrains it', () => {
        stubRect(anchor, {left: 10, top: 300, width: 40, height: 20});
        Object.defineProperty(popover, 'scrollHeight', {value: 2000, configurable: true});

        pinPopoverToAnchor(anchor, popover, {gap: 4});
        expect(popover.style.maxHeight).toBe(`${window.innerHeight - 320 - 4 - 8}px`);
        expect(popover.style.overflowY).toBe('auto');
    });

    it('drops a stale clamp when a re-pin finds room, instead of ratcheting smaller', () => {
        stubRect(anchor, {left: 10, top: 300, width: 40, height: 20});
        Object.defineProperty(popover, 'scrollHeight', {value: 2000, configurable: true});
        pinPopoverToAnchor(anchor, popover, {gap: 4});
        expect(popover.style.maxHeight).not.toBe('');

        // Same popover, now short enough to fit: the clamp from the tight pin
        // must not survive, or every re-pin would shrink the menu further.
        Object.defineProperty(popover, 'scrollHeight', {value: 80, configurable: true});
        pinPopoverToAnchor(anchor, popover, {gap: 4});
        expect(popover.style.maxHeight).toBe('');
        expect(popover.style.overflowY).toBe('');
    });

    it('keeps a clamped popover scrolled where it was across a re-pin', () => {
        stubRect(anchor, {left: 10, top: 300, width: 40, height: 20});
        Object.defineProperty(popover, 'scrollHeight', {value: 2000, configurable: true});
        pinPopoverToAnchor(anchor, popover, {gap: 4});
        popover.scrollTop = 150;

        // jsdom does not lay out, so stand in for the browser, which scrolls an element back
        // to its top once dropping max-height leaves nothing to scroll.
        const removeProperty = popover.style.removeProperty.bind(popover.style);
        popover.style.removeProperty = (prop) => {
            if (prop === 'max-height') {
                popover.scrollTop = 0;
            }
            return removeProperty(prop);
        };

        pinPopoverToAnchor(anchor, popover, {gap: 4});
        expect(popover.scrollTop).toBe(150);
    });

    it('unpins back to the stylesheet position', () => {
        stubRect(anchor, {left: 100, top: 200, width: 40, height: 30});
        pinPopoverToAnchor(anchor, popover, {zIndex: '200', minWidth: true});
        unpinPopover(popover);
        expect(popover.style.position).toBe('');
        expect(popover.style.top).toBe('');
        expect(popover.style.left).toBe('');
        expect(popover.style.minWidth).toBe('');
        expect(popover.style.zIndex).toBe('');
    });
});

describe('trackAnchor()', () => {
    let scroller, anchor, popover;

    beforeEach(() => {
        scroller = document.createElement('div');
        scroller.className = 'shared-builder-body';
        anchor = document.createElement('button');
        popover = document.createElement('div');
        scroller.append(anchor, popover);
        document.body.appendChild(scroller);
        stubRect(anchor, {left: 100, top: 200, width: 40, height: 30});
    });

    afterEach(() => {
        scroller.remove();
    });

    it('re-pins the popover when the scroll host scrolls', () => {
        const stop = trackAnchor(anchor, popover, {gap: 4});
        stubRect(anchor, {left: 100, top: 120, width: 40, height: 30});
        scroller.dispatchEvent(new Event('scroll'));
        expect(popover.style.top).toBe('154px');
        stop();
    });

    it('ignores a scroll inside the popover, which does not move its anchor', () => {
        const item = document.createElement('div');
        popover.appendChild(item);
        const stop = trackAnchor(anchor, popover, {gap: 4});
        window.dispatchEvent(new Event('resize'));
        expect(popover.style.top).toBe('234px');

        stubRect(anchor, {left: 100, top: 120, width: 40, height: 30});
        popover.dispatchEvent(new Event('scroll'));
        item.dispatchEvent(new Event('scroll', {bubbles: true}));
        expect(popover.style.top).toBe('234px');
        stop();
    });

    it('follows the modal while it is dragged', () => {
        const stop = trackAnchor(anchor, popover, {gap: 4});
        stubRect(anchor, {left: 100, top: 300, width: 40, height: 30});
        window.dispatchEvent(new Event('modaloffsetchange'));
        expect(popover.style.top).toBe('334px');
        stop();
    });

    // A row that grows above the field under an open calendar moves the field with no scroll
    // and no resize, so nothing but the field's own place says the popover must follow.
    it('follows its field when the page moves the field without a scroll or a resize', async () => {
        const stop = trackAnchor(anchor, popover, {gap: 4});
        window.dispatchEvent(new Event('resize'));
        expect(popover.style.top).toBe('234px');

        stubRect(anchor, {left: 100, top: 260, width: 40, height: 30});
        await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve(undefined))));

        expect(popover.style.top).toBe('294px');
        stop();
    });

    it('stops reading its field once tracking stops', async () => {
        const stop = trackAnchor(anchor, popover, {gap: 4});
        window.dispatchEvent(new Event('resize'));
        stop();

        stubRect(anchor, {left: 100, top: 260, width: 40, height: 30});
        await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve(undefined))));

        expect(popover.style.top).toBe('234px');
    });

    // A dialog swapped or closed under an open calendar takes the field and the calendar out of
    // the page with nobody to call stop(), and the check of the field's place once a frame would
    // then run for as long as the page stays open.
    it('stops by itself once its field and its popover have left the page', async () => {
        const frames = vi.spyOn(window, 'requestAnimationFrame');
        const removed = vi.spyOn(window, 'removeEventListener');
        trackAnchor(anchor, popover, {gap: 4});
        scroller.remove();
        await new Promise((resolve) => setTimeout(resolve, 80));
        const asked = frames.mock.calls.length;
        await new Promise((resolve) => setTimeout(resolve, 80));

        expect(frames.mock.calls.length).toBe(asked);
        expect(removed.mock.calls.map(([type]) => type)).toEqual(expect.arrayContaining(['resize', 'scroll', 'modaloffsetchange']));
        frames.mockRestore();
        removed.mockRestore();
    });

    // A frame a tracking left behind that lands after a later test turned on fake timers asks
    // the fake clock for the next frame, so the fake clock runs it for ever: settings-search.test.js
    // failed in the whole suite with "Aborting after running 10000 timers" when its first tests left
    // the search popover tracked.
    it('leaves no frame behind for fake timers to run once its field and its popover left the page', async () => {
        const realTimeout = setTimeout;
        trackAnchor(anchor, popover, {gap: 4});
        await new Promise((resolve) => realTimeout(resolve, 50));
        scroller.remove();
        vi.useFakeTimers();
        try {
            await new Promise((resolve) => realTimeout(resolve, 80));
            await vi.runAllTimersAsync();
        } finally {
            vi.useRealTimers();
        }
    });

    it('keeps following a field whose popover alone left the page for a moment', async () => {
        const stop = trackAnchor(anchor, popover, {gap: 4});
        popover.remove();
        await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve(undefined))));
        scroller.append(popover);
        stubRect(anchor, {left: 100, top: 260, width: 40, height: 30});
        await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve(undefined))));

        expect(popover.style.top).toBe('294px');
        stop();
    });

    it('stops repositioning after teardown', () => {
        const stop = trackAnchor(anchor, popover, {gap: 4});
        window.dispatchEvent(new Event('resize'));
        const pinned = popover.style.top;
        stop();
        stubRect(anchor, {left: 100, top: 900, width: 40, height: 30});
        window.dispatchEvent(new Event('resize'));
        expect(popover.style.top).toBe(pinned);
    });

    it('skips a hidden popover rather than pinning a closed menu', () => {
        popover.hidden = true;
        const stop = trackAnchor(anchor, popover);
        window.dispatchEvent(new Event('resize'));
        expect(popover.style.position).toBe('');
        stop();
    });
});

/**
 * A popover whose content grows or shrinks while it is open, such as a folder picker that opens
 * a folder, places itself again by the same rules, so it never runs off the window. It keeps the
 * side it opened on while it still fits there, so browsing does not make it jump above and below
 * its anchor.
 */
describe('trackAnchor() when the content changes size', () => {
    /** @type {Array<{callback: () => void, observed: Element[], disconnected: boolean}>} */
    let observers;
    let anchor, popover, realObserver;

    /** Delivers a size change to every observer that still watches, then waits for the frame. */
    async function contentResized() {
        observers.filter((observer) => !observer.disconnected).forEach((observer) => observer.callback());
        await new Promise((resolve) => requestAnimationFrame(() => resolve(undefined)));
    }

    /** @param {number} height */
    function contentHeight(height) {
        Object.defineProperty(popover, 'scrollHeight', {value: height, configurable: true});
    }

    beforeEach(() => {
        observers = [];
        realObserver = globalThis.ResizeObserver;
        globalThis.ResizeObserver = class {
            constructor(callback) {
                this.entry = {callback, observed: [], disconnected: false};
                observers.push(this.entry);
            }
            observe(element) {
                this.entry.observed.push(element);
            }
            disconnect() {
                this.entry.disconnected = true;
            }
        };
        anchor = document.createElement('button');
        popover = document.createElement('div');
        document.body.append(anchor, popover);
        // Near the bottom of the window: 158 pixels of room below, 556 above.
        stubRect(anchor, {left: 100, top: window.innerHeight - 200, width: 40, height: 30});
    });

    afterEach(() => {
        globalThis.ResizeObserver = realObserver;
        anchor.remove();
        popover.remove();
    });

    it('watches the popover while it is tracked and stops when tracking stops', () => {
        const stop = trackAnchor(anchor, popover, {gap: 4});
        expect(observers.map((observer) => observer.observed)).toEqual([[popover]]);

        stop();
        expect(observers[0].disconnected).toBe(true);
    });

    it('places a popover that grows past the room below it again, over its anchor', async () => {
        contentHeight(100);
        pinPopoverToAnchor(anchor, popover, {gap: 4});
        const stop = trackAnchor(anchor, popover, {gap: 4});
        expect(popover.style.bottom).toBe('auto');

        contentHeight(600);
        await contentResized();

        expect(popover.style.top).toBe('auto');
        expect(popover.style.bottom).toBe(`${200 + 4}px`);
        expect(popover.style.maxHeight).toBe(`${window.innerHeight - 200 - 4 - 8}px`);
        stop();
    });

    it('keeps the side it opened on while it still fits there', async () => {
        contentHeight(300);
        pinPopoverToAnchor(anchor, popover, {gap: 4});
        const stop = trackAnchor(anchor, popover, {gap: 4});
        expect(popover.style.top).toBe('auto');

        // It would fit below now, and a fresh pin would open it there.
        contentHeight(100);
        await contentResized();

        expect(popover.style.top).toBe('auto');
        expect(popover.style.bottom).toBe(`${200 + 4}px`);
        stop();
    });

    it('keeps a scrolled popover where it was scrolled when its content changes', async () => {
        contentHeight(2000);
        pinPopoverToAnchor(anchor, popover, {gap: 4});
        const stop = trackAnchor(anchor, popover, {gap: 4});
        popover.scrollTop = 120;

        contentHeight(2400);
        await contentResized();

        expect(popover.scrollTop).toBe(120);
        stop();
    });
});

describe('opensTowardStart()', () => {
    let anchor;

    beforeEach(() => {
        anchor = document.createElement('button');
        document.body.appendChild(anchor);
    });

    afterEach(() => {
        anchor.remove();
    });

    it('opens toward the start from an anchor with more room to its left', () => {
        stubRect(anchor, {left: window.innerWidth - 300, top: 10, width: 100, height: 30});
        expect(opensTowardStart(anchor)).toBe(true);
    });

    it('opens toward the end from an anchor with more room to its right', () => {
        stubRect(anchor, {left: 100, top: 10, width: 100, height: 30});
        expect(opensTowardStart(anchor)).toBe(false);
    });
});
