/**
 * Mirrors: web/assets/js/app/task-monitor-unit-names.js
 *
 * 749 R4: the head of a season's or title's row name takes the width of the characters that fit
 * with the ellipsis, so the ellipsis ends where " in Anime Shows: Season 01" or ": Season 01" begins.
 */
import {afterEach, describe, expect, it, vi} from "vitest";
import {fitUnitName, fittedHeadWidth} from "../../web/assets/js/app/task-monitor-unit-names.js";

/** Each character 7 px wide but the narrow "i", 3 px, as a proportional font draws them. */
function widths(text) {
    return (count) => [...text.slice(0, count)].reduce((sum, character) => sum + (character === "i" ? 3 : 7), 0);
}

describe("fittedHeadWidth", () => {
    it("leaves a title that fits at its own width", () => {
        expect(fittedHeadWidth(widths("Index"), "Index", 35, 8)).toBeNull();
    });

    it("takes the width of the characters that fit with the ellipsis, and no more", () => {
        const title = "The Remarkably Long Chronicle";
        // 100 px of room: "The Remarkabl", 13 characters of 7 px, takes 91 px, and the ellipsis 8 more.
        expect(fittedHeadWidth(widths(title), title, 100, 8)).toBe(99);
    });

    it("ends the shortened title on its last letter, never on a space before the ellipsis", () => {
        const title = "Became the Strongest Adventurer";
        // 155 px of room fits "Became the Strongest ", 21 characters of 7 px, with the ellipsis, but
        // the head takes the 20 characters up to "Strongest", so it reads "Strongest…" and not "Strongest …".
        expect(fittedHeadWidth(widths(title), title, 155, 8)).toBe(148);
    });

    it("finds the same count as a walk from the start for every room", () => {
        const title = "That Time I Got Reincarnated as a Slime";
        const widthOf = widths(title);
        for (let room = 1; room < widthOf(title.length); room++) {
            let count = 0;
            while (count < title.length && widthOf(count + 1) + 8 <= room) {
                count++;
            }
            while (count > 0 && title[count - 1] === " ") {
                count--;
            }
            expect(fittedHeadWidth(widthOf, title, room, 8)).toBe(Math.min(room, widthOf(count) + 8));
        }
    });
});

describe("fitUnitName", () => {
    afterEach(() => {
        vi.restoreAllMocks();
        document.body.innerHTML = "";
    });

    /**
     * A row 600 px wide drawn at `scale`, as the monitor is while it opens with a scale animation:
     * every measured box is `scale` times its width on the page, and no resize follows the animation.
     */
    function row(title, tail, scale) {
        document.body.innerHTML = `<span class="tmr-name tmr-name--unit" style="width: 600px"><span class="tmr-name-head"><bdi>${title}</bdi></span><span class="tmr-name-tail"><bdi>${tail}</bdi></span></span>`;
        const name = /** @type {HTMLElement} */ (document.querySelector(".tmr-name--unit"));
        const head = /** @type {HTMLElement} */ (name.querySelector(".tmr-name-head"));
        const tailElement = /** @type {HTMLElement} */ (name.querySelector(".tmr-name-tail"));
        const box = (width) => ({left: 0, right: width * scale, width: width * scale});
        name.getBoundingClientRect = () => /** @type {DOMRect} */ (box(600));
        head.getBoundingClientRect = () => /** @type {DOMRect} */ (box(0));
        tailElement.getBoundingClientRect = () => /** @type {DOMRect} */ (box(tail.length * 7));
        Object.defineProperty(head, "scrollWidth", {get: () => title.length * 7});
        vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function () {
            return /** @type {DOMRect} */ (box(this.textContent === "…" ? 8 : 0));
        });
        document.createRange = () => {
            let end = 0;
            return /** @type {Range} */ (/** @type {unknown} */ ({
                setStart() {},
                setEnd(_node, offset) {
                    end = offset;
                },
                getBoundingClientRect: () => box(end * 7),
            }));
        };

        return head;
    }

    it("gives the head the width of what fits on the page, whatever scale the monitor is drawn at", () => {
        const title = "x".repeat(100);
        const tail = ": Season 01";
        // 600 px less the tail's 77 leaves 523 px: 73 characters of 7 px and the 8 px ellipsis take 519.
        for (const scale of [1, 0.98, 0.9]) {
            expect(row(title, tail, scale).style.width).toBe("");
            fitUnitName(/** @type {HTMLElement} */ (document.querySelector(".tmr-name--unit")));
            expect(/** @type {HTMLElement} */ (document.querySelector(".tmr-name-head")).style.width).toBe("519px");
        }
    });
});
