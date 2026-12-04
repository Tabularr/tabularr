/**
 * Tests for player-volume.js. The starting level both preview players open at.
 *
 * Mirrors: web/assets/js/app/player-volume.js
 */

import {afterEach, beforeEach, describe, expect, it} from "vitest";
import {readStoredVolume, serverDefaultVolume, storeVolume} from "app/player-volume";

const KEY = "mediaUi.audioVolume";

beforeEach(() => {
    window.localStorage.clear();
    window.mediaUiBootstrap = window.mediaUiBootstrap || {};
    delete window.mediaUiBootstrap.player;
});

afterEach(() => {
    window.localStorage.clear();
});

describe("readStoredVolume()", () => {
    /**
     * The bug this module was extracted for.
     *
     * The audio player read `Number(localStorage.getItem(KEY))`. With no row stored,
     * `getItem` returns null and `Number(null)` is 0. Finite, inside 0…1, and therefore
     * indistinguishable from someone having deliberately dragged the slider to silence.
     * Every first audio preview opened muted, and the declared default of 1 could only
     * ever be reached by localStorage throwing.
     */
    it("does not read an absent key as silence", () => {
        expect(window.localStorage.getItem(KEY)).toBeNull();
        expect(readStoredVolume()).toBe(0.5);
    });

    it("treats an empty string the same as absent", () => {
        window.localStorage.setItem(KEY, "");

        expect(readStoredVolume()).toBe(0.5);
    });

    it("returns a level this browser actually stored", () => {
        window.localStorage.setItem(KEY, "0.42");

        expect(readStoredVolume()).toBeCloseTo(0.42, 5);
    });

    /** Zero is a legitimate stored choice. Only the ABSENCE of a value is not. */
    it("honors a deliberately stored zero", () => {
        window.localStorage.setItem(KEY, "0");

        expect(readStoredVolume()).toBe(0);
    });

    it.each(["", "loud", "-0.5", "2", "NaN"])("falls back when the stored value is %o", (raw) => {
        window.localStorage.setItem(KEY, raw);

        expect(readStoredVolume()).toBe(0.5);
    });

    it("prefers the install's configured default over the built-in one", () => {
        window.mediaUiBootstrap.player = {defaultVolume: 0.2};

        expect(readStoredVolume()).toBeCloseTo(0.2, 5);
    });

    it("still prefers a browser's own level over the install default", () => {
        window.mediaUiBootstrap.player = {defaultVolume: 0.2};
        window.localStorage.setItem(KEY, "0.9");

        expect(readStoredVolume()).toBeCloseTo(0.9, 5);
    });
});

describe("serverDefaultVolume()", () => {
    it("is the middle when the layout published nothing", () => {
        expect(serverDefaultVolume()).toBe(0.5);
    });

    it.each([[-1], [1.5], ["loud"], [null]])("ignores the out-of-range published value %o", (published) => {
        window.mediaUiBootstrap.player = {defaultVolume: published};

        expect(serverDefaultVolume()).toBe(0.5);
    });

    it("accepts both ends of the legal range", () => {
        window.mediaUiBootstrap.player = {defaultVolume: 0};
        expect(serverDefaultVolume()).toBe(0);

        window.mediaUiBootstrap.player = {defaultVolume: 1};
        expect(serverDefaultVolume()).toBe(1);
    });
});

describe("storeVolume()", () => {
    it("round-trips through readStoredVolume", () => {
        storeVolume(0.33);

        expect(readStoredVolume()).toBeCloseTo(0.33, 5);
    });

    /**
     * A rejected write must leave the previous value alone rather than clearing it.
     * Clearing would put the reader back on the default and look like the preference
     * was forgotten.
     */
    it.each([[-0.1], [1.1], [Number.NaN]])("refuses to store the illegal level %o", (level) => {
        storeVolume(0.7);
        storeVolume(level);

        expect(readStoredVolume()).toBeCloseTo(0.7, 5);
    });
});
