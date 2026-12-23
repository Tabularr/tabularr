import {readFileSync} from "node:fs";
import {resolve} from "node:path";
import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from "vitest";

import {mountShakaControls} from "app/player-mount";
import {followPlayerWindow, WINDOW_EVENT} from "app/player-runtime";
import {watchSizes} from "./support/player-window.js";

/**
 * The bundled Shaka Player opens the Picture-in-Picture window as app/player-runtime needs it.
 *
 * Shaka copies the page's styles into that window as `<style>` elements with no nonce, which the
 * page's policy refuses, and it sends the page no word once the player stands there. The corrections
 * in tools/shaka.json take the copies out and have it send one. This runs the bundled file itself, so
 * a newer Shaka for which the corrections were left out, or no longer do what they are for, fails here.
 */
describe("Picture-in-Picture in the bundled Shaka Player", () => {
    /** @type {*} */
    let shaka;
    /** @type {HTMLElement} */
    let host;
    /** @type {HTMLIFrameElement} stands in for the window, with a document and a window of its own */
    let frame;
    /** @type {*} */
    let overlay;
    /** @type {*} */
    let player;

    beforeAll(() => {
        const code = readFileSync(resolve(__dirname, "../../web/assets/shaka/shaka-player.ui.min.js"), "utf8");
        const scope = /** @type {*} */ ({});
        new Function("window", "self", "globalThis", "module", "exports", "define", code)
            .call(scope, window, window, window, undefined, undefined, undefined);
        shaka = scope.shaka ?? /** @type {*} */ (window).shaka;
    });

    beforeEach(async () => {
        // jsdom lacks these, which Shaka's icons and its watch of the video's size ask for.
        vi.stubGlobal("SVGPathElement", SVGElement);
        vi.stubGlobal("matchMedia", () => ({matches: false, addEventListener: () => undefined, removeEventListener: () => undefined}));
        frame = document.createElement("iframe");
        const style = document.createElement("style");
        style.textContent = ".any { color: red; }";
        document.head.append(style);
        document.body.append(frame);
        const pip = Object.assign(new EventTarget(), {
            window: /** @type {*} */ (null),
            requestWindow: vi.fn(async () => {
                pip.window = frame.contentWindow;
                return pip.window;
            }),
        });
        vi.stubGlobal("documentPictureInPicture", pip);
        const root = document.createElement("div");
        host = document.createElement("div");
        const video = document.createElement("video");
        host.append(video);
        root.append(host);
        document.body.append(root);
        player = new shaka.Player();
        await player.attach(video);
        overlay = mountShakaControls(shaka, player, host, video);
        /** @type {*} */ (frame.contentWindow).close = vi.fn(() => {
            frame.contentWindow?.dispatchEvent(new Event("pagehide"));
            pip.window = null;
        });
    });

    afterEach(async () => {
        await overlay.destroy();
        document.head.replaceChildren();
        document.body.replaceChildren();
        vi.unstubAllGlobals();
    });

    it("moves the player to the window, writes no style of its own there, and says so once the player stands there", async () => {
        const told = vi.fn((/** @type {*} */ event) => [event.detail === frame.contentWindow, host.ownerDocument === frame.contentDocument]);
        host.addEventListener(WINDOW_EVENT, told);

        await overlay.getControls().togglePiP();

        expect(told).toHaveBeenCalledTimes(1);
        expect(told.mock.results[0].value).toEqual([true, true]);
        expect(frame.contentDocument?.querySelectorAll("style, link")).toHaveLength(0);
        expect(document.querySelectorAll(".pip-placeholder")).toHaveLength(1);
    });

    it("puts the player back in its place when the window closes", async () => {
        const place = host.parentElement;
        await overlay.getControls().togglePiP();

        await overlay.getControls().togglePiP();

        expect(host.parentElement).toBe(place);
        expect(document.querySelector(".pip-placeholder")).toBeNull();
    });

    it("draws the icon app/player-runtime makes the button of, whose click puts the player back once", async () => {
        watchSizes(window);
        watchSizes(frame.contentWindow);
        followPlayerWindow(/** @type {HTMLElement} */ (host.parentElement), host, /** @type {HTMLVideoElement} */ (host.querySelector("video")), {moved: () => undefined, resized: () => undefined});
        await overlay.getControls().togglePiP();
        const back = document.querySelector(".pip-placeholder > button.pip-icon-wrapper");
        expect(back?.querySelectorAll("svg.shaka-ui-icon path")).toHaveLength(1);
        const close = vi.spyOn(/** @type {*} */ (frame.contentWindow), "close");

        back?.querySelector("svg")?.dispatchEvent(new MouseEvent("click", {bubbles: true}));
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(close).toHaveBeenCalledTimes(1);
        expect(host.ownerDocument).toBe(document);
    });

    it("keeps the window open when another stream follows, as after a change of the audio track", async () => {
        await overlay.getControls().togglePiP();

        await player.unload(true, false, true);
        expect(host.ownerDocument).toBe(frame.contentDocument);

        await player.unload();
        await vi.waitFor(() => expect(host.ownerDocument).toBe(document));
    });
});
