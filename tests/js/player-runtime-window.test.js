/**
 * Tests for player-runtime.js: what the Picture-in-Picture window gets, where the video is while it
 * stands there, and where the focus goes.
 *
 * Mirrors: web/assets/js/app/player-runtime.js
 */
import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

import {followPlayerWindow, hearInPageAndWindow, placeInPage, videoIn} from "app/player-runtime";
import {openPlayerWindow, sizeWatches, watchSizes} from "./support/player-window.js";

/** A player in the page as app/player-mount makes it, with Shaka's Play and settings buttons. */
function playerInPage(place = document.body) {
    const root = document.createElement("div");
    root.innerHTML = `<div class="preview-shaka-host"><video></video>
        <button class="shaka-play-button">Play</button><button class="settings">Settings</button></div>`;
    place.append(root);
    const host = /** @type {HTMLElement} */ (root.querySelector(".preview-shaka-host"));
    const video = /** @type {HTMLVideoElement} */ (root.querySelector("video"));
    // jsdom draws nothing, so each control says itself whether it shows.
    host.querySelectorAll("button").forEach((button) => {
        button.getClientRects = () => /** @type {*} */ (button.hidden ? [] : [{}]);
    });
    const told = {moved: vi.fn(), resized: vi.fn()};

    return {root, host, video, told, handle: followPlayerWindow(root, host, video, told)};
}

/** @param {{root: HTMLElement, host: HTMLElement}} player */
const openWindow = ({root, host}) => openPlayerWindow(root, host);

beforeEach(() => {
    sizeWatches.length = 0;
    watchSizes(window);
    window.mediaUiBootstrap = /** @type {*} */ ({playerAssets: {styles: ["/assets/shaka/controls.min.css?v=1"], scripts: []}});
});

afterEach(() => {
    document.querySelectorAll("iframe").forEach((frame) => frame.contentWindow?.dispatchEvent(new Event("pagehide")));
    document.head.replaceChildren();
    document.body.replaceChildren();
    document.documentElement.removeAttribute("data-theme");
    vi.unstubAllGlobals();
});

describe("the window a player moves to", () => {
    it("gets Shaka's stylesheet and each of the page's, in the page's order, as links the policy allows", () => {
        document.head.innerHTML = '<link rel="preload" as="style" href="/assets/css/app/tokens.css?v=2">'
            + '<link rel="preload" as="font" href="/assets/fonts/a.woff2">'
            + '<link rel="preload" as="style" href="/assets/css/app/preview.css?v=3">';

        const {view} = openWindow(playerInPage());

        expect([...view.document.head.children].map((/** @type {*} */ sheet) => [sheet.tagName, sheet.rel, new URL(sheet.href).pathname + new URL(sheet.href).search])).toEqual([
            ["LINK", "stylesheet", "/assets/shaka/controls.min.css?v=1"],
            ["LINK", "stylesheet", "/assets/css/app/tokens.css?v=2"],
            ["LINK", "stylesheet", "/assets/css/app/preview.css?v=3"],
        ]);
    });

    it("takes the theme that holds where the player stood", () => {
        document.documentElement.dataset.theme = "light";
        document.documentElement.dataset.thinScrollbars = "1";
        const dark = document.createElement("div");
        dark.dataset.theme = "dark";
        document.body.append(dark);

        const root = openWindow(playerInPage(dark)).view.document.documentElement;

        expect(root.dataset.theme).toBe("dark");
        expect(root.dataset.thinScrollbars).toBe("1");
    });

    it("leaves a placeholder of the picture's shape, sized by the player's own rules rather than in pixels", () => {
        const player = playerInPage();
        Object.defineProperties(player.video, {videoWidth: {value: 1280}, videoHeight: {value: 720}});

        const {placeholder} = openWindow(player);

        expect(placeholder.classList.contains("preview-shaka-host")).toBe(true);
        expect(placeholder.style.height).toBe("");
        expect(placeholder.style.aspectRatio).toBe("1280 / 720");
    });

    it("tells of the new window and of each new size there, by a watch started in that window", () => {
        const player = playerInPage();
        const {view} = openWindow(player);

        expect(player.told.moved).toHaveBeenCalledTimes(1);
        expect(sizeWatches.map((watch) => [watch.view === view, watch.watched, watch.ended])).toEqual([[true, [player.video], false]]);
        sizeWatches[0].told();
        expect(player.told.resized).toHaveBeenCalledTimes(1);

        view.close();
        expect(player.told.moved).toHaveBeenCalledTimes(2);
        expect(sizeWatches.map((watch) => [watch.view === window, watch.watched, watch.ended])).toEqual([[false, [player.video], true], [true, [player.video], false]]);
    });

    it("is closed with its own player and with no other", () => {
        const player = playerInPage();
        const other = playerInPage();
        const {view} = openWindow(player);
        const close = vi.spyOn(view, "close");

        other.handle.close();
        expect(close).not.toHaveBeenCalled();

        player.handle.close();
        expect(close).toHaveBeenCalledTimes(1);
    });
});

describe("the focus", () => {
    it("stays on the control that had it, in the window and back in the page", () => {
        const player = playerInPage();
        const settings = /** @type {HTMLElement} */ (player.host.querySelector(".settings"));
        settings.focus();

        const {view} = openWindow(player);
        expect(view.document.activeElement).toBe(settings);

        view.close();
        expect(document.activeElement).toBe(settings);
    });

    it("goes to Play when no control had it, or when the one that had it is gone, as an entry of a closed menu is", () => {
        const player = playerInPage();
        const settings = /** @type {HTMLElement} */ (player.host.querySelector(".settings"));
        settings.focus();
        settings.hidden = true;

        const {view} = openWindow(player);
        expect(view.document.activeElement).toBe(player.host.querySelector(".shaka-play-button"));

        view.close();
        expect(document.activeElement).toBe(player.host.querySelector(".shaka-play-button"));
        expect(player.host.hasAttribute("tabindex")).toBe(false);
    });

    it("stays where a person went on in the page while the window was open", () => {
        const field = document.createElement("input");
        document.body.append(field);
        const {view} = openWindow(playerInPage());
        field.focus();

        view.close();

        expect(document.activeElement).toBe(field);
    });
});

describe("the button that puts the video back", () => {
    const backButton = (/** @type {HTMLElement} */ placeholder) => /** @type {HTMLButtonElement} */ (placeholder.querySelector("button"));

    it("is a button Tab reaches, with its name as its tooltip and Shaka's icon and look", () => {
        const {placeholder} = openWindow(playerInPage());

        const back = backButton(placeholder);
        expect([back.type, back.tabIndex, back.getAttribute("aria-label"), back.dataset.tooltip]).toEqual(["button", 0, "Put the Video Back", "Put the Video Back"]);
        expect(back.classList.contains("pip-icon-wrapper")).toBe(true);
        expect(back.querySelectorAll("svg.shaka-ui-icon path")).toHaveLength(1);
        expect(placeholder.children).toHaveLength(1);
        expect(document.activeElement).not.toBe(back);
    });

    it("closes the window once for a press on it and for a press on its icon", () => {
        for (const target of ["button", "svg"]) {
            const {view, placeholder} = openWindow(playerInPage());
            const close = vi.spyOn(view, "close");

            placeholder.querySelector(target)?.dispatchEvent(new MouseEvent("click", {bubbles: true}));

            expect(close).toHaveBeenCalledTimes(1);
        }
    });

    it("gives the focus back to the control of the player that had it", () => {
        const player = playerInPage();
        const settings = /** @type {HTMLElement} */ (player.host.querySelector(".settings"));
        settings.focus();
        const {placeholder} = openWindow(player);
        backButton(placeholder).focus();

        backButton(placeholder).click();

        expect(document.activeElement).toBe(settings);
    });
});

describe("the video while its player stands in the window", () => {
    it("is found where its placeholder stands, and nowhere else", () => {
        const place = document.createElement("section");
        const elsewhere = document.createElement("section");
        document.body.append(place, elsewhere);
        const player = playerInPage(place);
        expect([videoIn(place), placeInPage(player.video)]).toEqual([player.video, player.video]);

        const {view, placeholder} = openWindow(player);
        expect([videoIn(place), videoIn(elsewhere)]).toEqual([player.video, null]);
        expect(placeInPage(player.video)).toBe(placeholder);

        view.close();
        expect([videoIn(place), placeInPage(player.video)]).toEqual([player.video, player.video]);
    });

    it("is still found when the window of another player says only then that it closed", () => {
        const first = openWindow(playerInPage());
        const place = document.createElement("section");
        document.body.append(place);
        const second = playerInPage(place);
        openWindow(second);

        first.view.close();

        expect(videoIn(place)).toBe(second.video);
    });

    it("is heard in the page and in the window", () => {
        vi.stubGlobal("documentPictureInPicture", new EventTarget());
        const heard = vi.fn((/** @type {Event} */ event) => event.target);
        hearInPageAndWindow(document, ["timeupdate"], heard);
        const player = playerInPage();
        player.video.dispatchEvent(new Event("timeupdate"));
        expect(heard).toHaveBeenCalledTimes(1);

        openWindow(player);
        player.video.dispatchEvent(new Event("timeupdate"));

        expect(heard).toHaveBeenCalledTimes(2);
        expect(heard.mock.results[1].value).toBe(player.video);
    });
});
