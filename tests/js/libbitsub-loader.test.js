/**
 * Tests for the libbitsub loader and the bitmap renderer adapter.
 *
 * Mirrors: web/assets/js/libbitsub.js and web/assets/js/bitmap-subtitle-adapter.js
 *
 * Both are classic scripts that the player runtime loads into the page, so each test runs
 * them into the window and stands in for the vendored module through `window.libbitsub.load`.
 */

import fs from "node:fs";
import path from "node:path";
import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

const root = path.resolve(__dirname, "../..");
const loaderSource = fs.readFileSync(path.join(root, "web/assets/js/libbitsub.js"), "utf8");
const adapterSource = fs.readFileSync(path.join(root, "web/assets/js/bitmap-subtitle-adapter.js"), "utf8");

/**
 * A stand-in for one of libbitsub's video renderers. `outcome` says what its load ends in:
 * a number of cues, or an error that its `onError` callback receives, as libbitsub reports a
 * stream its parser could not read.
 */
function fakeModule(outcome) {
    const made = [];
    const createAutoSubtitleRenderer = vi.fn((options) => {
        const renderer = {
            options,
            lastRenderedIndex: -1,
            renderAtMediaTime: vi.fn(),
            updateCanvasSize: vi.fn(),
            dispose: vi.fn(),
            getStats: () => ({totalEntries: typeof outcome === "number" ? outcome : 0}),
        };
        made.push(renderer);
        queueMicrotask(() => {
            if (outcome instanceof Error) {
                options.onError?.(outcome);
            } else {
                options.onLoaded?.();
            }
        });
        return renderer;
    });
    return {module: {createAutoSubtitleRenderer}, made};
}

function installScripts(outcome) {
    delete window.libbitsub;
    delete window.BitmapSubtitleRendererFactory;
    window.eval(loaderSource);
    window.eval(adapterSource);
    const fake = fakeModule(outcome);
    window.libbitsub.load = vi.fn(() => Promise.resolve(fake.module));
    return fake;
}

describe("the libbitsub loader", () => {
    beforeEach(() => {
        globalThis.fetch = vi.fn(() => Promise.resolve(new Response(new Uint8Array([1, 2, 3]))));
    });
    afterEach(() => {
        vi.restoreAllMocks();
        delete window.libbitsub;
        delete window.BitmapSubtitleRendererFactory;
    });

    const track = {filename: "track.mks"};

    it("fits the canvas to the video when it is told to, which the vendored renderer does by this name", async () => {
        const fake = installScripts(3);

        const handle = await window.BitmapSubtitleRendererFactory.create({video: document.createElement("video"), sourceUrl: "/sub", subtitleTrack: track});
        handle.resize();

        expect(fake.made[0].updateCanvasSize).toHaveBeenCalledTimes(1);
        expect(fs.readFileSync(path.join(root, "web/assets/js/libbitsub/libbitsub.mjs"), "utf8")).toContain("updateCanvasSize(){");
    });

    it("rejects with the renderer's own error when its parser cannot read the stream", async () => {
        const fake = installScripts(new Error("No S_VOBSUB track found in Matroska subtitle container"));
        const video = document.createElement("video");

        await expect(window.BitmapSubtitleRendererFactory.create({video, sourceUrl: "/sub?format=mks", subtitleTrack: track}))
            .rejects.toThrow("No S_VOBSUB track found in Matroska subtitle container");

        // The adapter asks once, so the stream is fetched once and the renderer it made is gone.
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        expect(fake.made).toHaveLength(1);
        expect(fake.made[0].dispose).toHaveBeenCalledTimes(1);
    });

    it("rejects a stream that the renderer reads as holding no cue", async () => {
        const fake = installScripts(0);
        const video = document.createElement("video");

        await expect(window.BitmapSubtitleRendererFactory.create({video, sourceUrl: "/sub?format=sup", subtitleTrack: {filename: "track.sup"}}))
            .rejects.toThrow("The subtitle track holds no picture that this browser can read.");
        expect(fake.made[0].dispose).toHaveBeenCalledTimes(1);
    });

    it("gives the handle back once the renderer has read its cues", async () => {
        const fake = installScripts(2);
        const video = document.createElement("video");

        const handle = await window.BitmapSubtitleRendererFactory.create({video, sourceUrl: "/sub?format=mks", subtitleTrack: track});

        expect(typeof handle.destroy).toBe("function");
        expect(fake.made[0].options.fileName).toBe("track.mks");
        expect(fake.made[0].dispose).not.toHaveBeenCalled();
        handle.destroy();
        expect(fake.made[0].dispose).toHaveBeenCalledTimes(1);
    });

    /**
     * libbitsub's own seek handler sets the index it last drew to -1, which is also the index
     * of a gap between cues, so a seek back into a gap kept the later cue on screen.
     */
    it("draws the frame again after a seek, so a seek into a gap clears the cue", async () => {
        const fake = installScripts(2);
        const video = document.createElement("video");
        Object.defineProperty(video, "currentTime", {value: 27, configurable: true});
        const handle = await window.BitmapSubtitleRendererFactory.create({video, sourceUrl: "/sub?format=mks", subtitleTrack: track});
        const renderer = fake.made[0];

        renderer.lastRenderedIndex = -1;
        video.dispatchEvent(new Event("seeked"));

        expect(renderer.lastRenderedIndex).toBe(-2);
        expect(renderer.renderAtMediaTime).toHaveBeenCalledWith(27);

        handle.destroy();
        video.dispatchEvent(new Event("seeked"));
        expect(renderer.renderAtMediaTime).toHaveBeenCalledTimes(1);
    });
});
