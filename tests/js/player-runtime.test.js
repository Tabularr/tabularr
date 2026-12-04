import {beforeEach, describe, expect, it, vi} from "vitest";

/**
 * jsdom never fires load/error on an injected <script>, so each test installs a
 * head-insertion observer that resolves them by hand. That is also what makes the
 * ordering assertion meaningful: the module's contract is that the scripts carry
 * `async = false`, which is what preserves document order while still letting them
 * download in parallel. Nothing else in the app enforces that.
 */
function autoResolveInjectedScripts({failOn = null} = {}) {
    const injected = [];
    const observer = new MutationObserver((records) => {
        for (const record of records) {
            for (const node of record.addedNodes) {
                if (!(node instanceof HTMLScriptElement)) {
                    continue;
                }
                injected.push(node);
                const event = failOn !== null && node.src.includes(failOn) ? "error" : "load";
                queueMicrotask(() => node.dispatchEvent(new Event(event)));
            }
        }
    });
    observer.observe(document.head, {childList: true});

    return {injected, stop: () => observer.disconnect()};
}

async function freshModule() {
    vi.resetModules();

    return import("app/player-runtime");
}

describe("player-runtime", () => {
    beforeEach(() => {
        document.head.innerHTML = "";
        window.mediaUiBootstrap = {
            playerAssets: {
                styles: ["https://cdn.example/controls.min.css"],
                scripts: [
                    "https://cdn.example/shaka-player.ui.min.js",
                    "/assets/js/jassub.js?v=1",
                    "/assets/js/bitmap-subtitle-adapter.js?v=2",
                ],
            },
        };
    });

    it("loads nothing until it is asked to", async () => {
        await freshModule();

        expect(document.head.querySelectorAll("script")).toHaveLength(0);
        expect(document.head.querySelectorAll("style")).toHaveLength(0);
    });

    it("injects every published script, in document order, without blocking on each other", async () => {
        const {injected, stop} = autoResolveInjectedScripts();
        const {ensurePlayerRuntime} = await freshModule();

        await ensurePlayerRuntime();
        stop();

        expect(injected.map((s) => s.getAttribute("src"))).toEqual([
            "https://cdn.example/shaka-player.ui.min.js",
            "/assets/js/jassub.js?v=1",
            "/assets/js/bitmap-subtitle-adapter.js?v=2",
        ]);
        // The whole point: parallel download, document-order execution. A truthy
        // async here would let the adapter run before the library it wraps.
        expect(injected.every((s) => s.async === false)).toBe(true);
    });

    it("imports player CSS into the vendor layer rather than linking it unlayered", async () => {
        const {stop} = autoResolveInjectedScripts();
        const {ensurePlayerRuntime} = await freshModule();

        await ensurePlayerRuntime();
        stop();

        // An unlayered <link> would beat every layered app rule; the cascade
        // declares `vendor` first precisely so the player's CSS loses to ours.
        expect(document.head.querySelector("link[rel=stylesheet]")).toBeNull();

        const style = document.head.querySelector("style[data-player-runtime]");
        expect(style).not.toBeNull();
        expect(style.textContent).toContain('@import url("https://cdn.example/controls.min.css") layer(vendor)');
    });

    it("loads the runtime once however many previews open", async () => {
        const {injected, stop} = autoResolveInjectedScripts();
        const {ensurePlayerRuntime} = await freshModule();

        await Promise.all([ensurePlayerRuntime(), ensurePlayerRuntime()]);
        await ensurePlayerRuntime();
        stop();

        expect(injected).toHaveLength(3);
        expect(document.head.querySelectorAll("style[data-player-runtime]")).toHaveLength(1);
    });

    it("lets a later preview retry after a failed load instead of staying broken", async () => {
        const failing = autoResolveInjectedScripts({failOn: "jassub"});
        const {ensurePlayerRuntime} = await freshModule();

        await expect(ensurePlayerRuntime()).rejects.toThrow(/jassub/);
        failing.stop();

        // A dead CDN must not poison the memoised promise for the rest of the session.
        const retry = autoResolveInjectedScripts();
        await expect(ensurePlayerRuntime()).resolves.toBeUndefined();
        retry.stop();

        expect(retry.injected.length).toBe(3);
    });

    it("does not throw when the layout published no player assets", async () => {
        window.mediaUiBootstrap = {};
        const {ensurePlayerRuntime} = await freshModule();

        await expect(ensurePlayerRuntime()).resolves.toBeUndefined();
    });
});
