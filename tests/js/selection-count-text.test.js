/**
 * How every selection readout words its count, and when it says that it counts.
 *
 * Mirrors: web/assets/js/app/selection-count-text.js
 */

import {describe, expect, it} from "vitest";
import {SELECTION_COUNTING_TEXT, isSelectionCounting, selectionCountText, selectionReadoutText} from "app/selection-count-text";

describe("selectionCountText()", () => {
    it("names the folders the files came from", () => {
        expect(selectionCountText(6, 1)).toBe("6 files selected across 1 folder");
        expect(selectionCountText(1, 2)).toBe("1 file selected across 2 folders");
    });

    it("names only the files when no folder is selected", () => {
        expect(selectionCountText(1, 0)).toBe("1 file selected");
        expect(selectionCountText(1200, 0)).toBe("1,200 files selected");
    });
});

describe("isSelectionCounting()", () => {
    it("waits only while a selected folder has not been counted", () => {
        expect(isSelectionCounting({folders: 1, accurate: false})).toBe(true);
        expect(isSelectionCounting({folders: 1, accurate: true})).toBe(false);
        expect(isSelectionCounting({folders: 0, accurate: false})).toBe(false);
    });

    it("says what the readout shows meanwhile", () => {
        expect(SELECTION_COUNTING_TEXT).toBe("Counting the selected files…");
    });

    it("stops waiting when the count failed", () => {
        expect(isSelectionCounting({folders: 1, accurate: false, failed: true})).toBe(false);
    });
});

describe("selectionReadoutText()", () => {
    it("says that Tabularr counts, that the count failed, or the count", () => {
        expect(selectionReadoutText({files: 2, folders: 1, accurate: false, failed: false})).toBe(SELECTION_COUNTING_TEXT);
        expect(selectionReadoutText({files: 2, folders: 3, accurate: false, failed: true}))
            .toBe("Counting the selected files failed.");
        expect(selectionReadoutText({files: 6, folders: 1, accurate: true, failed: false})).toBe("6 files selected across 1 folder");
        expect(selectionReadoutText({files: 2, folders: 0, accurate: false, failed: true})).toBe("2 files selected");
    });
});
