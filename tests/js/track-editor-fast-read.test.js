/**
 * A file whose MediaInfo comes from a fast read says so above its tracks in Edit Tracks, and the button
 * beside it reads every shown file that waits. The rows of the files it read change their codec and their
 * facts, and every edit a person made stays.
 *
 * Mirrors: web/assets/js/app/track-editor-fast-read.js
 */
import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {FACTS_READ, fileById, orderTracks, writeKeep, writeLanguage, writeTitle} from "app/track-editor-model";
import {FILES_AT_A_TIME, readDetailedOfShownFiles} from "app/track-editor-fast-read";
import {drawnFileElement, repaintDrawn} from "app/track-editor-view";
import {fileView, mountDialog, trackView} from "./support/edit-tracks-dialog.js";

const requestJson = vi.hoisted(() => vi.fn());
vi.mock("app/json-request", () => ({requestJson}));
const toastError = vi.hoisted(() => vi.fn());
vi.mock("app/toast", () => ({toast: {error: toastError, success: vi.fn(), info: vi.fn(), warning: vi.fn()}, dismissToastsWithin: vi.fn()}));

const tracks = (/** @type {number} */ id, codec = "DTS", spec = ["5.1"]) => [
    trackView({id: 0, uid: `v${id}`, type: "video", codec: "HEVC", spec: ["1080p"]}),
    trackView({id: 1, uid: `a${id}`, type: "audio", codec, spec, language: "en", title: "Main"}),
    trackView({id: 2, uid: `b${id}`, type: "audio", codec: "AAC", spec: ["2.0"], language: "ja", title: "Second"}),
];
const waiting = (/** @type {number} */ id) => ({...fileView({id, tracks: tracks(id)}), fastRead: true});
const answered = (/** @type {number} */ id) => ({mediaFileId: id, fastRead: false, tracks: tracks(id, "DTS-HD MA", ["7.1"])});
const notice = (/** @type {number} */ id) => /** @type {HTMLElement} */ (drawnFileElement(/** @type {any} */ (fileById(id)))?.querySelector("[data-fast-read]"));
const button = (/** @type {number} */ id) => /** @type {HTMLButtonElement} */ (notice(id).querySelector("button"));
const asked = () => requestJson.mock.calls.map(([, options]) => JSON.parse(options.form.file_ids));

beforeEach(() => {
    requestJson.mockReset();
    toastError.mockReset();
    requestJson.mockImplementation(async (_url, options) => ({ok: true, data: {ok: true, files: JSON.parse(options.form.file_ids).map(answered)}}));
});

afterEach(() => {
    document.body.innerHTML = "";
});

describe("the notice of a fast read", () => {
    it("stands above the tracks of a file that waits, and nowhere else, and reads nothing by itself", () => {
        mountDialog([waiting(1), fileView({id: 2, tracks: tracks(2)})]);

        expect(notice(1).hidden).toBe(false);
        expect(notice(2).hidden).toBe(true);
        expect(requestJson).not.toHaveBeenCalled();
    });

    it("reads every shown file that waits, and draws their codec and facts again with every edit kept", async () => {
        mountDialog([waiting(1), fileView({id: 2, tracks: tracks(2)}), waiting(3), {...waiting(4), hidden: true}]);
        const file = /** @type {any} */ (fileById(1));
        const [, main, second] = file.tracks;
        writeTitle(main, "My own title");
        writeLanguage(second, "de");
        writeKeep(second, false);
        orderTracks(file, ["v1", "b1", "a1"]);
        repaintDrawn();
        const row = document.querySelector(`[data-row-id="${main.rowId}"]`);
        const facts = vi.fn();
        document.addEventListener(FACTS_READ, facts, {once: true});

        await readDetailedOfShownFiles(button(1));

        expect(asked()).toEqual([[1, 3]]);
        expect(file.tracks.map((/** @type {any} */ track) => track.identity)).toEqual(["v1", "b1", "a1"]);
        expect([main.codec, main.spec, main.title, second.language, second.keep]).toEqual(["DTS-HD MA", ["7.1"], "My own title", "de", false]);
        expect(document.querySelector(`[data-row-id="${main.rowId}"]`)).toBe(row);
        expect(row?.querySelector(".et-codec")?.textContent).toBe("DTS-HD MA");
        expect(row?.querySelector(".et-spec")?.textContent).toContain("7.1");
        expect(/** @type {HTMLInputElement} */ (row?.querySelector('[data-field="title"]')).value).toBe("My own title");
        expect([notice(1).hidden, notice(3).hidden]).toEqual([true, true]);
        expect(fileById(4)?.fastRead).toBe(true);
        expect(facts).toHaveBeenCalledOnce();
        expect(toastError).not.toHaveBeenCalled();
    });

    it("sends a few files at a time and says how far it is, with every button held meanwhile", async () => {
        const count = FILES_AT_A_TIME + 2;
        mountDialog(Array.from({length: count}, (_, index) => waiting(index + 1)));
        const said = /** @type {string[]} */ ([]);
        requestJson.mockImplementation(async (_url, options) => {
            const waits = [...document.querySelectorAll("[data-fast-read]:not([hidden]) button")];
            said.push(waits[0]?.textContent || "");
            expect(waits.every((node) => /** @type {HTMLButtonElement} */ (node).disabled)).toBe(true);
            return {ok: true, data: {ok: true, files: JSON.parse(options.form.file_ids).map(answered)}};
        });

        await readDetailedOfShownFiles(button(1));

        expect(asked().map((ids) => ids.length)).toEqual([FILES_AT_A_TIME, 2]);
        expect(said).toEqual([`Reading 0 of ${count}…`, `Reading ${FILES_AT_A_TIME} of ${count}…`]);
    });

    it("keeps the notice of a file that could not be read, and says so", async () => {
        mountDialog([waiting(1), waiting(2)]);
        requestJson.mockResolvedValue({ok: true, data: {ok: true, files: [answered(1), {...answered(2), fastRead: true}]}});

        await readDetailedOfShownFiles(button(1));

        expect([notice(1).hidden, notice(2).hidden]).toEqual([true, false]);
        expect([button(2).disabled, button(2).textContent]).toEqual([false, "Read Detailed MediaInfo"]);
        expect(fileById(2)?.tracks[1].codec).toBe("DTS");
        expect(toastError).toHaveBeenCalledWith("The Detailed MediaInfo of 1 file could not be read, so its notice stays.");
    });

    it("takes nothing in of a file that has other tracks now", async () => {
        mountDialog([waiting(1)]);
        requestJson.mockResolvedValue({ok: true, data: {ok: true, files: [{...answered(1), tracks: tracks(9, "DTS-HD MA")}]}});

        await readDetailedOfShownFiles(button(1));

        expect(fileById(1)?.tracks[1].codec).toBe("DTS");
        expect(notice(1).hidden).toBe(false);
    });
});
