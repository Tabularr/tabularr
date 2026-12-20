/**
 * Tests for row-hand.js: when the person's hand is on the rows of the table, so that none may go.
 *
 * Mirrors: web/assets/js/app/row-hand.js
 */

import {describe, expect, it} from "vitest";

const {handIsOnRows, installRowHand, whileRangeLoads} = await import("../../web/assets/js/app/row-hand.js");

installRowHand();
installRowHand();

describe("the person's hand on the rows", () => {
    it.each(["dragend", "drop"])("is on them from the start of a drag until its %s", (end) => {
        expect(handIsOnRows()).toBe(false);
        document.dispatchEvent(new Event("dragstart"));
        expect(handIsOnRows()).toBe(true);
        document.dispatchEvent(new Event(end));
        expect(handIsOnRows()).toBe(false);
    });

    it("is on them while Shift is held, and no longer once the window lost the key", () => {
        document.dispatchEvent(new KeyboardEvent("keydown", {key: "Shift", shiftKey: true}));
        expect(handIsOnRows()).toBe(true);
        document.dispatchEvent(new KeyboardEvent("keyup", {key: "Shift"}));
        expect(handIsOnRows()).toBe(false);

        document.dispatchEvent(new MouseEvent("pointerdown", {shiftKey: true}));
        expect(handIsOnRows()).toBe(true);
        window.dispatchEvent(new Event("blur"));
        expect(handIsOnRows()).toBe(false);
    });

    it("is on them until the rows of a range arrived, or failed to", async () => {
        /** @type {(value: string) => void} */
        let arrive = () => {};
        const loading = whileRangeLoads(new Promise((done) => {
            arrive = done;
        }));
        const failing = whileRangeLoads(Promise.reject(new Error("no answer")));
        expect(handIsOnRows()).toBe(true);
        await expect(failing).rejects.toThrow("no answer");
        expect(handIsOnRows()).toBe(true);
        arrive("rows");
        expect(await loading).toBe("rows");
        expect(handIsOnRows()).toBe(false);
    });
});
