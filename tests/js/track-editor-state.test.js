/**
 * Tests for track-editor-state.js. The Edit Tracks shared tri-state model.
 *
 * Mirrors: web/assets/js/app/track-editor-state.js
 */
import {afterEach, describe, expect, it} from "vitest";
import {fileById, orderTracks, writeFlag, writeKeep, writeLanguage, writeTitle} from "app/track-editor-model";
import {
    FLAG_FIELDS,
    applyManualOverrides,
    clearManualState,
    clearPresetBase,
    cycleFlagDecision,
    flagDecision,
    handEditsByStreamOrder,
    handEditsFromPlan,
    isHandEdited,
    isKept,
    recordManualOrder,
    recordManualOverride,
    restoreManualState,
    restoreSourceBaseline,
    setPresetBase,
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
    clearManualState();
    clearPresetBase();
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

describe("a hand edit put back", () => {
    /** File 7 with a Spanish subtitle, uid `es`, whose flags are all off. */
    function mountSubtitle() {
        mountEditor([fileView({id: 7, tracks: [
            trackView({id: 0, uid: "v", type: "video", codec: "HEVC"}),
            trackView({id: 1, uid: "es", type: "text", codec: "ASS", language: "es", title: "Spanish", flags: Object.fromEntries(FLAG_FIELDS.map((field) => [field, "off"]))}),
        ]})]);
        return fileById("7").tracks[1];
    }

    /** A plan in which a preset changes the subtitle as `edit` says, or removes it when `edit` is null. @param {object|null} edit */
    const planWith = (edit) => ({entries: [{media_file_id: 7, tracks: [
        {uid: "v", source_stream_order: 0, language_edit: null, title_edit: {operation: "leave", value: null}, flags: {}},
        ...(edit === null ? [] : [{uid: "es", source_stream_order: 1, language_edit: null, title_edit: {operation: "leave", value: null}, flags: {}, ...edit}]),
    ]}]});

    /** The subtitle as a plan with the hand edits laid over it holds it. @param {*} plan */
    const subtitleIn = (plan) => applyManualOverrides(plan).entries[0].tracks.find((track) => track.uid === "es");

    it("lets a preset applied afterwards remove a track whose trash was clicked twice", () => {
        const track = mountSubtitle();
        writeKeep(track, false);
        recordManualOverride(track, "keep");
        writeKeep(track, true);
        recordManualOverride(track, "keep");

        expect(isHandEdited("7")).toBe(false);
        expect(subtitleIn(planWith(null))).toBeUndefined();
    });

    it("lets a preset applied afterwards change a flag set and cleared, a title typed and restored, and a language changed back", () => {
        const track = mountSubtitle();
        cycleFlagDecision(track, "default");
        recordManualOverride(track, "default");
        cycleFlagDecision(track, "default");
        recordManualOverride(track, "default");
        writeTitle(track, "Typed");
        recordManualOverride(track, "title");
        writeTitle(track, "Spanish");
        recordManualOverride(track, "title");
        writeLanguage(track, "fr");
        recordManualOverride(track, "language");
        writeLanguage(track, "es");
        recordManualOverride(track, "language");

        expect(isHandEdited("7")).toBe(false);
        expect(subtitleIn(planWith({language_edit: "spa", title_edit: {operation: "set", value: "Español"}, flags: {default: "on"}}))).toMatchObject({
            language_edit: "spa",
            title_edit: {operation: "set", value: "Español"},
            flags: {default: "on"},
        });
    });

    it("keeps a track kept by hand against a preset that removes it, until it is removed again", () => {
        const track = mountSubtitle();
        setPresetBase(planWith(null));
        writeKeep(track, false);
        writeKeep(track, true);
        recordManualOverride(track, "keep");

        expect(subtitleIn(planWith(null))).toBeDefined();

        writeKeep(track, false);
        recordManualOverride(track, "keep");

        expect(isHandEdited("7")).toBe(false);
        expect(subtitleIn(planWith({}))).toBeDefined();
    });

    it("keeps a value set by hand to what the dialog opened with, where a preset changes it", () => {
        const track = mountSubtitle();
        setPresetBase(planWith({language_edit: "spa"}));
        writeLanguage(track, "spa");
        writeLanguage(track, "es");
        recordManualOverride(track, "language");

        expect(subtitleIn(planWith({language_edit: "spa"})).language_edit).toBeNull();
    });

    it("gives the Tracks Preset Builder's result the hand edits by file and stream order", () => {
        const track = mountSubtitle();
        writeKeep(track, false);
        recordManualOverride(track, "keep");
        writeTitle(track, "By hand");
        recordManualOverride(track, "title");
        cycleFlagDecision(track, "forced");
        recordManualOverride(track, "forced");

        expect(handEditsByStreamOrder()).toEqual({7: {1: {keep: false, title: "By hand", flags: {forced: "on"}}}});
    });

    it("gives the Tracks Preset Builder's result the track's own language for a language cleared by hand, which Apply writes", () => {
        const track = mountSubtitle();
        setPresetBase(planWith({language_edit: "fr"}));
        writeLanguage(track, "fr");
        writeLanguage(track, "");
        recordManualOverride(track, "language");

        expect(subtitleIn(planWith({language_edit: "fr"})).language_edit).toBeNull();
        expect(handEditsByStreamOrder()).toEqual({7: {1: {language: "es"}}});
    });

    it("gives the Tracks Preset Builder's result a track order dragged by hand, each track's place by its stream order", () => {
        const track = mountSubtitle();
        const file = fileById("7");
        writeKeep(track, false);
        recordManualOverride(track, "keep");
        orderTracks(file, ["es", "v"]);
        recordManualOrder([file]);

        expect(handEditsByStreamOrder()).toEqual({7: {0: {order: 1}, 1: {keep: false, order: 0}}});
    });

    it("drops a flag decision that shows the state the flag has without it", () => {
        const track = mountSubtitle();
        writeFlag(track, "forced", "off");
        recordManualOverride(track, "forced");

        expect(isHandEdited("7")).toBe(false);
    });
});

describe("handEditsFromPlan", () => {
    /** File 7 with an English and a French audio track and a Spanish subtitle, all flags off. */
    function mountThree() {
        const off = Object.fromEntries(FLAG_FIELDS.map((field) => [field, "off"]));
        mountEditor([fileView({id: 7, tracks: [
            trackView({id: 0, uid: "en", language: "en", flags: off}),
            trackView({id: 1, uid: "fr", language: "fr", flags: off}),
            trackView({id: 2, uid: "es", type: "text", codec: "SRT", language: "es", title: "Spanish", flags: off}),
        ]})]);
    }

    /** @param {string} uid @param {object} edit */
    const kept = (uid, edit = {}) => ({uid, source_stream_order: 0, language_edit: null, title_edit: {operation: "leave", value: null}, flags: {}, ...edit});

    it("makes the tracks show the run's plan as hand edits, over the presets the run applied", () => {
        mountThree();
        // The presets alone keep every track as it is.
        setPresetBase({entries: [{media_file_id: 7, tracks: [kept("en"), kept("fr"), kept("es")]}]});
        // The run removed English by hand, put the subtitle first, retitled it, and made it default.
        restoreManualState(handEditsFromPlan({media_file_id: 7, tracks: [
            kept("es", {title_edit: {operation: "set", value: "Spanish SDH"}, flags: {default: "on"}}),
            kept("fr"),
        ]}));

        const plan = applyManualOverrides({entries: [{media_file_id: 7, tracks: [kept("en"), kept("fr"), kept("es")]}]});
        expect(plan.entries[0].tracks.map((track) => track.uid)).toEqual(["es", "fr"]);
        expect(plan.entries[0].tracks[0]).toMatchObject({title_edit: {operation: "set", value: "Spanish SDH"}, flags: {default: "on"}});
        expect(isHandEdited("7")).toBe(true);
    });

    it("adds no hand edit where the plan holds what the presets give", () => {
        mountThree();
        const presets = {entries: [{media_file_id: 7, tracks: [kept("en", {language_edit: "eng"}), kept("fr")]}]};
        setPresetBase(presets);
        const edits = handEditsFromPlan({media_file_id: 7, tracks: [kept("en", {language_edit: "eng"}), kept("fr")]});

        expect([...edits.overrides]).toEqual([]);
        expect(edits.orders.get("7")).toEqual(["en", "fr", "es"]);
    });
});
