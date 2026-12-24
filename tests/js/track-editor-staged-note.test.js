// @vitest-environment jsdom
/**
 * The note beside Apply Edits in Edit Tracks shows the one form of its sentences that fits the
 * edits, which `StagedOutputNote::forms()` writes.
 *
 * Mirrors: web/assets/js/app/track-editor-modified.js
 */
import {beforeEach, describe, expect, it} from "vitest";
import {paintStagedNote} from "app/track-editor-modified";

const FORMS = ["waits", "at-once", "waits-one-at-once-one", "waits-one-at-once-many", "waits-many-at-once-one", "waits-many-at-once-many"];

/** @param {string[]} forms */
function mount(forms) {
    document.body.innerHTML = `<span id="et-staged-note" hidden>${forms.map((form) =>
        `<span data-staged-form="${form}" hidden>${form}: <b data-staged-count="waits">1</b> and <b data-staged-count="at-once">2</b></span>`).join("")}</span>`;
}

/** @returns {{hidden: boolean, shown: string[]}} */
function note() {
    const root = /** @type {HTMLElement} */ (document.getElementById("et-staged-note"));
    return {
        hidden: root.hidden,
        shown: Array.from(root.querySelectorAll("[data-staged-form]")).filter((form) => !(/** @type {HTMLElement} */ (form)).hidden).map((form) => form.textContent ?? ""),
    };
}

describe("the note beside Apply Edits", () => {
    beforeEach(() => mount(FORMS));

    it.each([
        ["no edit yet", 0, 0, []],
        ["a new video alone", 1, 0, ["waits: 1 and 0"]],
        ["an MKV edited where it stands", 0, 1, ["at-once: 0 and 1"]],
        ["several MKVs edited where they stand", 0, 3, ["at-once: 0 and 3"]],
        ["an MP4 beside an MKV", 1, 1, ["waits-one-at-once-one: 1 and 1"]],
        ["one that waits beside several", 1, 1200, ["waits-one-at-once-many: 1 and 1,200"]],
        ["several that wait beside one", 2, 1, ["waits-many-at-once-one: 2 and 1"]],
        ["several of each", 2, 3, ["waits-many-at-once-many: 2 and 3"]],
    ])("%s", (_name, newVideos, atOnce, shown) => {
        paintStagedNote({newVideos, atOnce});
        expect(note()).toEqual({hidden: shown.length === 0, shown});
    });

    it("follows the edits as they change", () => {
        paintStagedNote({newVideos: 0, atOnce: 1});
        paintStagedNote({newVideos: 0, atOnce: 0});
        expect(note()).toEqual({hidden: true, shown: []});
    });

    it("says no more than the replaced output on a dialog opened from Staged Files", () => {
        mount(["waits"]);
        paintStagedNote({newVideos: 0, atOnce: 1});
        expect(note().hidden).toBe(true);
        paintStagedNote({newVideos: 1, atOnce: 1});
        expect(note().shown).toEqual(["waits: 1 and 1"]);
    });
});
