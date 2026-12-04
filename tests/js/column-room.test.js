/**
 * Tests for column-room.js: how wide an Auto column draws for the window's width.
 *
 * Mirrors: web/assets/js/app/column-room.js
 */

import {describe, expect, it} from 'vitest';
import {
    FULL_WIDTH_WINDOW_PX,
    NARROW_AUTO_COLUMN_PX,
    NARROWEST_WINDOW_PX,
    scaleAutoWidth,
    windowScale,
} from 'app/column-room';

describe('windowScale()', () => {
    it('is 0 at the full width and wider, and 1 at the narrowest and narrower', () => {
        expect(windowScale(FULL_WIDTH_WINDOW_PX)).toBe(0);
        expect(windowScale(1808)).toBe(0);
        expect(windowScale(3840)).toBe(0);
        expect(windowScale(NARROWEST_WINDOW_PX)).toBe(1);
        expect(windowScale(480)).toBe(1);
    });

    it('runs in a straight line between them', () => {
        expect(windowScale(1160)).toBeCloseTo(0.5, 10);
        expect(windowScale(1440)).toBeCloseTo(160 / 880, 10);
        expect(windowScale(1024)).toBeCloseTo(576 / 880, 10);
    });

    it('leaves a window with no width at the full scale', () => {
        expect(windowScale(0)).toBe(0);
        expect(windowScale(Number.NaN)).toBe(0);
    });
});

describe('scaleAutoWidth()', () => {
    it('keeps every base at 1600 px and wider', () => {
        for (const windowWidth of [1600, 1808, 2560]) {
            expect(scaleAutoWidth(840, windowWidth)).toBe(840);
            expect(scaleAutoWidth(253, windowWidth)).toBe(253);
        }
    });

    it('takes three quarters of the width above 150 px at 720 px', () => {
        expect(scaleAutoWidth(600, 720)).toBe(262.5);
        expect(scaleAutoWidth(840, 720)).toBe(322.5);
        expect(scaleAutoWidth(3150, 720)).toBe(900);
    });

    it('gives up a growing share as the base grows, nearing three quarters for the widest', () => {
        const share = (/** @type {number} */ base) => 1 - scaleAutoWidth(base, 720) / base;
        expect(share(200)).toBeLessThan(0.2);
        expect(share(300)).toBeLessThan(share(600));
        expect(share(600)).toBeLessThan(share(1200));
        expect(share(6000)).toBeGreaterThan(0.7);
        expect(share(6000)).toBeLessThan(0.75);
    });

    it('keeps a column of 150 px or less at every width', () => {
        for (const windowWidth of [720, 500, 1024, 1440]) {
            expect(scaleAutoWidth(NARROW_AUTO_COLUMN_PX, windowWidth)).toBe(150);
            expect(scaleAutoWidth(96, windowWidth)).toBe(96);
        }
    });

    it('scales in step with the window between 1600 and 720 px', () => {
        // 840 stands 690 above 150, of which 1440 px takes 160/880 of three quarters.
        expect(scaleAutoWidth(840, 1440)).toBeCloseTo(840 - 690 * 0.75 * 160 / 880, 2);
        expect(scaleAutoWidth(840, 1024)).toBeCloseTo(840 - 690 * 0.75 * 576 / 880, 2);
        expect(scaleAutoWidth(840, 1160)).toBe(581.25);
    });

    it('never draws a wider base narrower, nor a column wider than its base', () => {
        for (const windowWidth of [720, 900, 1024, 1440]) {
            let last = 0;
            for (let base = 25; base <= 1600; base += 25) {
                const width = scaleAutoWidth(base, windowWidth);
                expect(width).toBeGreaterThanOrEqual(last);
                expect(width).toBeLessThanOrEqual(base);
                last = width;
            }
        }
    });

    it('never widens a column as the window narrows', () => {
        let last = Number.POSITIVE_INFINITY;
        for (let windowWidth = 1700; windowWidth >= 600; windowWidth -= 37) {
            const width = scaleAutoWidth(840, windowWidth);
            expect(width).toBeLessThanOrEqual(last);
            last = width;
        }
    });

    it('writes whole hundredths of a pixel', () => {
        for (const windowWidth of [777, 1013, 1399]) {
            const width = scaleAutoWidth(517, windowWidth);
            expect(Math.abs(width * 100 - Math.round(width * 100))).toBeLessThan(1e-6);
        }
    });
});

describe('scaleAutoWidth() with a header width', () => {
    it('never draws a provider column narrower than its header', () => {
        // Original Language: 220 px wide while its "TMDB:" tag shows, and its header needs 201.
        for (const windowWidth of [720, 1024, 1280, 1440]) {
            expect(scaleAutoWidth(220, windowWidth, 201)).toBeGreaterThanOrEqual(201);
        }
        expect(scaleAutoWidth(220, 1280, 201)).toBe(201);
        expect(scaleAutoWidth(220, 1600, 201)).toBe(220);
    });

    it('scales as before where the header is narrower than the scaled width', () => {
        expect(scaleAutoWidth(840, 1160, 120)).toBe(581.25);
        expect(scaleAutoWidth(840, 1160, 0)).toBe(581.25);
    });

    it('never draws a column wider than its base for a header wider than the base', () => {
        expect(scaleAutoWidth(160, 720, 186)).toBe(160);
    });
});
