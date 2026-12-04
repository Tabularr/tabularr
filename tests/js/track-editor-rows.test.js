/**
 * Tests for track-editor-rows.js: the plan the dialog's tracks produce.
 *
 * Mirrors: web/assets/js/app/track-editor-rows.js
 * The language picker the rows use is covered in language-field.test.js.
 */
import {afterEach, describe, expect, it} from "vitest";
import {fileById, orderTracks, writeKeep, writeTitle} from "app/track-editor-model";
import {collectPlan} from "app/track-editor-rows";
import {fileView, mountDialog, trackView} from "./support/edit-tracks-dialog.js";

const LEAVE = {forced: "leave", default: "leave", hearing_impaired: "leave", commentary: "leave",
    visual_impaired: "leave", original: "leave", enabled: "leave"};

afterEach(() => {
    document.body.innerHTML = "";
});

describe("collectPlan", () => {
    it("reads the tracks in their current order, with the source as the dialog opened on it", () => {
        mountDialog([fileView({id: 9, path: "/m/a.mkv", tracks: [
            trackView({id: 1, uid: "en", language: "en", title: "English"}),
            trackView({id: 2, uid: "ja", language: "ja", title: "Japanese"}),
        ]})]);
        const file = fileById("9");
        orderTracks(file, ["ja", "en"]);
        writeTitle(file.tracks[0], "Japanese 2.0");

        const plan = collectPlan();
        expect(plan).toEqual({version: 2, entries: [{
            media_file_id: 9,
            path: "/m/a.mkv",
            container: "mkv",
            source: [
                {source_stream_order: 2, uid: "ja", stream_kind: "audio", language: "ja", title: "Japanese"},
                {source_stream_order: 1, uid: "en", stream_kind: "audio", language: "en", title: "English"},
            ],
            tracks: [
                {source_stream_order: 2, uid: "ja", stream_kind: "audio", language_edit: null,
                    title_edit: {operation: "set", value: "Japanese 2.0"}, flags: expect.objectContaining(LEAVE)},
                {source_stream_order: 1, uid: "en", stream_kind: "audio", language_edit: null,
                    title_edit: {operation: "leave", value: "English"}, flags: expect.objectContaining(LEAVE)},
            ],
        }]});
        expect(Object.keys(plan.entries[0].tracks[0].flags)).toHaveLength(7);
    });

    it("covers every supported file, including the ones the list has not drawn", () => {
        const files = Array.from({length: 300}, (_, index) => fileView({id: index + 1, tracks: [
            trackView({id: 0, uid: `v${index}`, type: "video", codec: "HEVC"}),
            trackView({id: 1, uid: `a${index}`}),
        ]}));
        const root = mountDialog(files);
        writeKeep(fileById("300").tracks[1], false);

        const plan = collectPlan();
        expect(root.querySelectorAll(".et-file").length).toBeLessThan(300);
        expect(plan.entries).toHaveLength(300);
        expect(plan.entries[299].tracks.map((track) => track.uid)).toEqual(["v299"]);
        expect(plan.entries[299].source.map((track) => track.uid)).toEqual(["v299", "a299"]);
    });

    it("leaves out a file whose tracks cannot be edited", () => {
        mountDialog([
            fileView({id: 1, tracks: [trackView({id: 0, uid: "a"})]}),
            fileView({id: 2, container: "avi", supported: false, reason: "Convert to MKV first."}),
        ]);

        expect(collectPlan().entries.map((entry) => entry.media_file_id)).toEqual([1]);
    });
});
