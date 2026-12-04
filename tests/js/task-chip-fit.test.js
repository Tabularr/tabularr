/**
 * The footer's task chips show the leading chips that fit and a count chip for the rest.
 *
 * Mirrors: web/assets/js/app/task-chip-fit.js
 */

import {describe, expect, it} from "vitest";
import {visibleChipCount} from "app/task-chip-fit";

describe("visibleChipCount", () => {
    it("shows every chip when they all fit, without room for the count chip", () => {
        expect(visibleChipCount([100, 100, 100], 316, 8, 40)).toBe(3);
    });

    it("leaves room for the count chip once one chip does not fit", () => {
        // Three chips need 316; with 315 the count chip takes the third one's place.
        expect(visibleChipCount([100, 100, 100], 315, 8, 40)).toBe(2);
    });

    it("keeps the order, so a narrow chip after a wide one stays behind the count chip", () => {
        expect(visibleChipCount([180, 100, 60], 300, 8, 40)).toBe(1);
    });

    it("shows the count chip alone where not one chip fits beside it", () => {
        expect(visibleChipCount([180, 180], 150, 8, 40)).toBe(0);
    });

    it("shows nothing for no chips", () => {
        expect(visibleChipCount([], 0, 8, 40)).toBe(0);
    });

    it("never lets the shown chips and the count chip pass the room", () => {
        for (let room = 0; room <= 1200; room += 7) {
            const widths = [100, 171, 116, 142, 180, 100, 133];
            const shown = visibleChipCount(widths, room, 8, 32);
            const used = widths.slice(0, shown).reduce((sum, width) => sum + width + 8, 0)
                + (shown < widths.length ? 32 : -8);
            expect(used).toBeLessThanOrEqual(Math.max(room, shown < widths.length ? 32 : 0));
        }
    });
});
