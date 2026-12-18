/**
 * Mirrors: web/assets/js/app/task-monitor-unit-names.js
 *
 * 749 R4: the head of a season's or title's row name takes the width of the characters that fit
 * with the ellipsis, so the ellipsis ends where " in Anime Shows: Season 01" or ": Season 01" begins.
 */
import {describe, expect, it} from "vitest";
import {fittedHeadWidth} from "../../web/assets/js/app/task-monitor-unit-names.js";

/** Each character 7 px wide but the narrow "i", 3 px, as a proportional font draws them. */
function widths(text) {
    return (count) => [...text.slice(0, count)].reduce((sum, character) => sum + (character === "i" ? 3 : 7), 0);
}

describe("fittedHeadWidth", () => {
    it("leaves a title that fits at its own width", () => {
        expect(fittedHeadWidth(widths("Index"), 5, 35, 8)).toBeNull();
    });

    it("takes the width of the characters that fit with the ellipsis, and no more", () => {
        const title = "The Remarkably Long Chronicle";
        // 100 px of room: "The Remarkabl", 13 characters of 7 px, takes 91 px, and the ellipsis 8 more.
        expect(fittedHeadWidth(widths(title), title.length, 100, 8)).toBe(99);
    });

    it("finds the same count as a walk from the start for every room", () => {
        const title = "That Time I Got Reincarnated as a Slime";
        const widthOf = widths(title);
        for (let room = 1; room < widthOf(title.length); room++) {
            let count = 0;
            while (count < title.length && widthOf(count + 1) + 8 <= room) {
                count++;
            }
            expect(fittedHeadWidth(widthOf, title.length, room, 8)).toBe(Math.min(room, widthOf(count) + 8));
        }
    });
});
