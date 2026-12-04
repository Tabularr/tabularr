/**
 * Tests for row-focus.js: the media table's single row focus, held as a key that the canvas
 * grid draws.
 *
 * Mirrors: web/assets/js/app/row-focus.js
 */

import {beforeEach, describe, expect, it, vi} from "vitest";
import {
    carryRowFocusToReplacement,
    clearRowFocus,
    clearRowFocusKey,
    focusRowKey,
    getFocusedKey,
    onFocusKeyChange,
} from "app/row-focus";

beforeEach(() => {
    clearRowFocus();
});

describe("focus by key", () => {
    it("focuses a row and tells each listener the key once", () => {
        const listener = vi.fn();
        const stop = onFocusKeyChange(listener);

        focusRowKey("path:/movies");
        focusRowKey("path:/movies");

        expect(getFocusedKey()).toBe("path:/movies");
        expect(listener).toHaveBeenCalledTimes(1);
        expect(listener).toHaveBeenLastCalledWith("path:/movies");
        stop();
    });

    it("moves the focus, so only one row is focused at a time", () => {
        focusRowKey("1");
        focusRowKey("2");
        expect(getFocusedKey()).toBe("2");
    });

    it("clears a focus, and clears it by key only when the key matches", () => {
        const listener = vi.fn();
        const stop = onFocusKeyChange(listener);
        focusRowKey("7");

        clearRowFocusKey("8");
        expect(getFocusedKey()).toBe("7");
        clearRowFocusKey("7");
        expect(getFocusedKey()).toBe("");

        focusRowKey("9");
        clearRowFocus();
        expect(getFocusedKey()).toBe("");
        expect(listener.mock.calls.map(([key]) => key)).toEqual(["7", "", "9", ""]);
        stop();
    });

    it("ignores an empty key when clearing by key", () => {
        clearRowFocusKey("");
        expect(getFocusedKey()).toBe("");
    });

    it("stops telling a listener once it is stopped", () => {
        const listener = vi.fn();
        const stop = onFocusKeyChange(listener);
        stop();
        focusRowKey("3");
        expect(listener).not.toHaveBeenCalled();
    });
});

describe("carryRowFocusToReplacement()", () => {
    it("moves the focus to the file that replaced the focused file", () => {
        const listener = vi.fn();
        const stop = onFocusKeyChange(listener);
        focusRowKey("7");

        carryRowFocusToReplacement(7, 70);

        expect(getFocusedKey()).toBe("70");
        expect(listener).toHaveBeenLastCalledWith("70");
        stop();
    });

    it("keeps the focus where it is when another file was replaced", () => {
        focusRowKey("1");
        carryRowFocusToReplacement(2, 9);
        expect(getFocusedKey()).toBe("1");
    });

    it("ignores a replacement with no id", () => {
        focusRowKey("1");
        carryRowFocusToReplacement(1, 0);
        expect(getFocusedKey()).toBe("1");
    });
});
