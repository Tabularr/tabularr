/**
 * Edit Subtitles asks before an action converts a video to MKV: going back opens nothing, and
 * going on opens the step with the conversion on.
 */
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/confirm", () => ({confirmDialog: vi.fn(async () => true), confirmAsk: vi.fn()}));

import {installActionDelegation} from "app/actions";
import {confirmAsk} from "app/confirm";
import {conversionOf} from "app/subtitle-manager";
import {endStep, setOption, stepOptions, usePreset} from "app/subtitle-step-table";
import {resetTree} from "app/subtitle-tree";
import {KEYS, mountModal} from "./support/subtitle-manager-fixture.js";

/** @param {string} action @returns {HTMLButtonElement} */
const button = (action) => document.querySelector(`[data-subtitle-action="${action}"]`);
/** @param {string} key @returns {HTMLElement} */
const row = (key) => document.querySelector(`[data-key="${key}"]`);

describe("the question before a conversion to MKV", () => {
    /** @type {ReturnType<typeof vi.fn>} */
    let post;
    const steps = () => post.mock.calls.filter(([url]) => String(url).includes("/partials/subtitles/step/"));

    /**
     * Mounts the dialog, gives each row the conversions the server names, and selects the rows.
     *
     * @param {Record<string, string>} converts by row key
     */
    function open(converts) {
        const modal = mountModal({imageShown: true});
        Object.entries(converts).forEach(([key, value]) => {
            row(key).dataset.refuse = "";
            row(key).dataset.converts = value;
            row(key).querySelector(".sm-check").click();
        });
        return modal;
    }

    beforeAll(() => installActionDelegation());

    beforeEach(() => {
        confirmAsk.mockReset();
        post = vi.fn(() => Promise.resolve(new Response('<div data-step-part="body"></div>')));
        vi.stubGlobal("fetch", post);
        window.htmx = {ajax: vi.fn(() => Promise.resolve())};
    });

    afterEach(() => {
        endStep();
        resetTree();
        vi.unstubAllGlobals();
        delete window.htmx;
        document.body.innerHTML = "";
    });

    it("says that a step did not load when the server answers with no step", async () => {
        confirmAsk.mockResolvedValue({choice: "ok"});
        post.mockImplementation(() => Promise.resolve(new Response("<br>Fatal error: Allowed memory size of 268435456 bytes exhausted")));
        const modal = open({[KEYS.external]: "embed:avi"});

        button("embed").click();

        await vi.waitFor(() => expect(modal.querySelector("[data-subtitle-note]").textContent).toContain("Step 2 could not be loaded."));
        expect(modal.classList.contains("is-step-2")).toBe(false);
    });

    it("says what becomes of the video and opens nothing when the person goes back", async () => {
        confirmAsk.mockResolvedValue({choice: "cancel"});
        const modal = open({[KEYS.external]: "embed:avi"});
        expect(confirmAsk).not.toHaveBeenCalled();

        button("embed").click();
        await vi.waitFor(() => expect(confirmAsk).toHaveBeenCalledOnce());
        await Promise.resolve();
        await Promise.resolve();

        expect(confirmAsk.mock.calls[0][0]).toMatchObject({
            title: "Convert Video to MKV?",
            message: "This video is in the AVI format, which Tabularr cannot embed subtitles into. Tabularr converts it to MKV without encoding the video or the audio again.",
            detail: "The original file goes to the trash.",
            okLabel: "Convert to MKV",
            cancelLabel: "Go Back",
        });
        expect(steps()).toEqual([]);
        expect(modal.querySelector("[data-subtitle-body]").hidden).toBe(false);
        expect(document.querySelector("[data-subtitle-status]").textContent).toBe("1 subtitle selected in 1 file");
    });

    it("opens Embed with the conversion on for the videos that need it when the person goes on", async () => {
        confirmAsk.mockResolvedValue({choice: "ok"});
        open({[KEYS.external]: "embed:avi"});

        button("embed").click();
        await vi.waitFor(() => expect(steps()).toHaveLength(1));

        expect(String(steps()[0][0])).toMatch(/step\/embed$/);
        expect(JSON.parse(steps()[0][1].body).options).toMatchObject({convert_to_mkv: true, convert_only_needed: true});
    });

    it("asks once for several videos and names each format with its count", async () => {
        confirmAsk.mockResolvedValue({choice: "cancel"});
        open({[KEYS.external]: "embed:mov", [KEYS.french]: "embed:m4v"});

        button("embed").click();
        await vi.waitFor(() => expect(confirmAsk).toHaveBeenCalledOnce());

        expect(confirmAsk.mock.calls[0][0]).toMatchObject({
            title: "Convert Videos to MKV?",
            message: "2 videos are in a format that Tabularr cannot embed subtitles into: 1 MOV and 1 M4V. Tabularr converts them to MKV without encoding the video or the audio again.",
            detail: "The original files go to the trash.",
        });
    });

    it("asks the same way for an image subtitle and an MP4", async () => {
        confirmAsk.mockResolvedValue({choice: "cancel"});
        open({[KEYS.external]: "embed:mp4"});

        button("embed").click();
        await vi.waitFor(() => expect(confirmAsk).toHaveBeenCalledOnce());

        expect(confirmAsk.mock.calls[0][0].message).toMatch(/^This video is in the MP4 format, which cannot hold image subtitles\./);
    });

    it("asks nothing for a video that keeps its container, nor for a row the action refuses", async () => {
        open({[KEYS.external]: ""});
        button("embed").click();
        await vi.waitFor(() => expect(steps()).toHaveLength(1));

        expect(confirmAsk).not.toHaveBeenCalled();
        row(KEYS.embedded).dataset.converts = "embed:avi";
        expect(conversionOf(row(KEYS.embedded), "embed")).toBe("");
    });

    it("asks before Label changes a track of a video Edit Tracks cannot write, and sends the yes", async () => {
        confirmAsk.mockResolvedValue({choice: "ok"});
        const modal = open({[KEYS.embedded]: "name:webm trash:webm"});
        modal.dataset.conversionsWait = "1";

        button("name").click();
        await vi.waitFor(() => expect(steps()).toHaveLength(1));

        expect(confirmAsk.mock.calls[0][0].message).toMatch(/^This video is in the WebM format, which cannot hold these edits\./);
        expect(confirmAsk.mock.calls[0][0].detail).toBe("The original file stays in its place until you accept the new file in Staged Files, and then it goes to the trash.");
        expect(JSON.parse(steps()[0][1].body).options).toEqual({convert_to_mkv: true});
    });

    it("keeps the agreed conversion when a preset is chosen, until the option is changed by hand", async () => {
        confirmAsk.mockResolvedValue({choice: "ok"});
        open({[KEYS.external]: "embed:avi"});
        button("embed").click();
        await vi.waitFor(() => expect(steps()).toHaveLength(1));

        usePreset("preset-1", {convert_to_mkv: false, keep_subtitle_files: true});
        expect(stepOptions()).toMatchObject({convert_to_mkv: true, convert_only_needed: true, keep_subtitle_files: true});

        setOption("convert_to_mkv", false);
        setOption("convert_only_needed", undefined);
        usePreset("preset-1", {convert_to_mkv: false});
        expect(stepOptions().convert_to_mkv).toBe(false);
    });
});
