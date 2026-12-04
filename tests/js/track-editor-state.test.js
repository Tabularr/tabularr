/**
 * Tests for track-editor-state.js. The Edit Tracks shared tri-state model.
 *
 * Mirrors: web/assets/js/app/track-editor-state.js
 */
import {afterEach, describe, expect, it} from "vitest";
import {fileById} from "app/track-editor-model";
import {
    FLAG_FIELDS,
    cycleFlagDecision,
    flagDecision,
    isKept,
    restoreSourceBaseline,
    settleReachesTrackList,
} from "app/track-editor-state";
import {drawnRow, repaintDrawn} from "app/track-editor-view";
import {fileView, mountDialog as mountEditor, trackView} from "./support/edit-tracks-dialog.js";

/** One supported file, id 7, with a single audio track whose flags all start in `source`. @param {string} source */
function mount(source = "off") {
    mountEditor([fileView({id: 7, tracks: [trackView({id: 0, uid: "one", flags: Object.fromEntries(FLAG_FIELDS.map((field) => [field, source]))})]})]);
    return fileById("7").tracks[0];
}

/** @param {import("app/track-editor-model").TrackRecord} track @param {string} field */
const input = (track, field) => drawnRow(track).querySelector(`[data-field="${field}"]`);

afterEach(() => {
    document.body.innerHTML = "";
});

describe("a flag's starting state", () => {
    it("starts each flag with a leave decision, checked as its source state", () => {
        const track = mount("on");
        FLAG_FIELDS.forEach((field) => {
            expect(flagDecision(track, field)).toBe("leave");
            expect(input(track, field).checked).toBe(true);
            expect(input(track, field).indeterminate).toBe(false);
        });
    });

    it("marks unknown source flags indeterminate", () => {
        const track = mount("unknown");
        expect(input(track, "default").indeterminate).toBe(true);
        expect(input(track, "default").getAttribute("aria-checked")).toBe("mixed");
    });

    it("keeps an edit when the row is drawn again, as the list does while it scrolls", () => {
        const track = mount("off");
        cycleFlagDecision(track, "default");
        const row = drawnRow(track);
        row.querySelector('[data-field="default"]').checked = false;
        repaintDrawn();
        expect(flagDecision(track, "default")).toBe("on");
        expect(input(track, "default").checked).toBe(true);
    });

    it("goes back to the source state with the rest of the track", () => {
        const track = mount("off");
        cycleFlagDecision(track, "default");
        track.title = "Changed";
        restoreSourceBaseline();
        expect(flagDecision(track, "default")).toBe("leave");
        expect(track.title).toBe("");
    });
});

describe("cycleFlagDecision", () => {
    it("cycles an unknown-source flag leave -> on -> off -> leave", () => {
        const track = mount("unknown");

        cycleFlagDecision(track, "default");
        expect(flagDecision(track, "default")).toBe("on");
        expect(input(track, "default").checked).toBe(true);

        cycleFlagDecision(track, "default");
        expect(flagDecision(track, "default")).toBe("off");
        expect(input(track, "default").checked).toBe(false);

        cycleFlagDecision(track, "default");
        expect(flagDecision(track, "default")).toBe("leave");
        expect(input(track, "default").indeterminate).toBe(true);
    });

    it("flips a known-source flag between leave and the opposite of source", () => {
        const track = mount("off");

        cycleFlagDecision(track, "default");
        expect(flagDecision(track, "default")).toBe("on");
        expect(input(track, "default").checked).toBe(true);

        cycleFlagDecision(track, "default");
        expect(flagDecision(track, "default")).toBe("leave");
        expect(input(track, "default").checked).toBe(false);
    });
});

describe("settleReachesTrackList", () => {
    afterEach(() => {
        document.body.innerHTML = "";
    });

    /** A settle event whose target is `target`, as htmx dispatches it. */
    function settleOn(target) {
        let seen = null;
        const listener = (event) => { seen = settleReachesTrackList(event); };
        document.addEventListener("htmx:afterSettle", listener);
        target.dispatchEvent(new Event("htmx:afterSettle", {bubbles: true}));
        document.removeEventListener("htmx:afterSettle", listener);
        return seen;
    }

    function mountDialog() {
        document.body.innerHTML = `
            <span id="outside"></span>
            <div id="ctx-dialog-anchor"><div class="modal-content et-modal">
                <div id="et-editor-view"><div id="edit-tracks-preview"></div></div>
                <div id="et-builder-view"><form id="track-preset-form"><span id="tpb-count-audio"></span></form></div>
            </div></div>`;
    }

    it("skips a swap outside an open dialog", () => {
        mountDialog();
        expect(settleOn(document.getElementById("outside"))).toBe(false);
    });

    it("reaches the list from a swap inside the dialog, around it, or on the document", () => {
        mountDialog();
        expect(settleOn(document.getElementById("edit-tracks-preview"))).toBe(true);
        expect(settleOn(document.getElementById("ctx-dialog-anchor"))).toBe(true);
        expect(settleOn(document.querySelector(".et-modal"))).toBe(true);
        expect(settleOn(document)).toBe(true);
    });

    it("skips a swap inside the inline preset builder", () => {
        mountDialog();
        expect(settleOn(document.getElementById("track-preset-form"))).toBe(false);
        expect(settleOn(document.getElementById("tpb-count-audio"))).toBe(false);
        expect(settleOn(document.getElementById("et-builder-view"))).toBe(false);
    });

    it("reaches every hook when no dialog is open, so a closed dialog resets", () => {
        document.body.innerHTML = `<span id="outside"></span>`;
        expect(settleOn(document.getElementById("outside"))).toBe(true);
    });

    it("reaches the list when the target has left the page", () => {
        mountDialog();
        const detached = document.createElement("div");
        let seen = null;
        detached.addEventListener("htmx:afterSettle", (event) => { seen = settleReachesTrackList(event); });
        detached.dispatchEvent(new Event("htmx:afterSettle"));
        expect(seen).toBe(true);
    });
});

describe("isKept", () => {
    it("reads the track's keep", () => {
        const track = mount();
        expect(isKept(track)).toBe(true);
        track.keep = false;
        expect(isKept(track)).toBe(false);
    });

    it.each([null, undefined])("keeps an absent track for output-position calculations: %s", (track) => {
        expect(isKept(track)).toBe(true);
    });
});
