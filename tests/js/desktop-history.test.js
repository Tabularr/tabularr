/**
 * Back, Forward and Reload in the desktop app.
 *
 * Mirrors: web/assets/js/app/desktop-history.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

import {installActionDelegation} from "app/actions";
import {installDesktopHistory, resetDesktopHistoryForTests} from "app/desktop-history";
import {installShippedShortcuts} from "./support/keyboard-shortcuts-fixture.js";

installActionDelegation();

/** A stand-in for `window.__TAURI__`. */
const shell = {core: {invoke: () => Promise.resolve(null)}};

/** @param {KeyboardEventInit} init */
function press(init) {
    const event = new KeyboardEvent("keydown", {bubbles: true, cancelable: true, ...init});
    document.body.dispatchEvent(event);
    return event;
}

/** A Navigation API stand-in whose answers a test sets. */
function fakeNavigation(canGoBack, canGoForward) {
    const target = new EventTarget();
    return Object.assign(target, {canGoBack, canGoForward});
}

/** @type {import("vitest").Mock} */
let reloadSpy;
/** @type {Location} */
let realLocation;

beforeEach(() => {
    installShippedShortcuts();
    resetDesktopHistoryForTests();
    document.body.innerHTML = `
        <button data-action="history.back"></button>
        <button data-action="history.forward"></button>
        <button data-action="page.reload"></button>
        <input id="field">`;
    vi.spyOn(history, "back").mockImplementation(() => {});
    vi.spyOn(history, "forward").mockImplementation(() => {});
    reloadSpy = vi.fn();
    // jsdom's location.reload is an own, non-configurable property, so the whole object is
    // swapped for one that keeps the address.
    realLocation = window.location;
    Object.defineProperty(window, "location", {
        configurable: true,
        value: {...realLocation, href: realLocation.href, reload: reloadSpy},
    });
});

afterEach(() => {
    vi.restoreAllMocks();
    delete window.navigation;
    Object.defineProperty(window, "location", {configurable: true, value: realLocation});
});

describe("installDesktopHistory", () => {
    it("steps back and forward on Alt+Left and Alt+Right inside the shell", () => {
        installDesktopHistory(shell);

        const back = press({key: "ArrowLeft", altKey: true});
        press({key: "ArrowRight", altKey: true});

        expect(history.back).toHaveBeenCalledTimes(1);
        expect(history.forward).toHaveBeenCalledTimes(1);
        // The webview's own Alt+Left would step back a second time.
        expect(back.defaultPrevented).toBe(true);
    });

    it("leaves the keys to a browser tab, which has its own history keys", () => {
        expect(installDesktopHistory(null)).toBe(false);

        const event = press({key: "ArrowLeft", altKey: true});

        expect(history.back).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(false);
    });

    it("runs from the buttons", () => {
        installDesktopHistory(shell);

        document.querySelector('[data-action="history.back"]').click();
        document.querySelector('[data-action="page.reload"]').click();

        expect(history.back).toHaveBeenCalledTimes(1);
        expect(reloadSpy).toHaveBeenCalledTimes(1);
    });

    it("reloads on F5 and Ctrl+R inside the shell, once per press", () => {
        installDesktopHistory(shell);

        const f5 = press({key: "F5"});
        const ctrlR = press({key: "r", code: "KeyR", ctrlKey: true});

        expect(reloadSpy).toHaveBeenCalledTimes(2);
        // WebView2's own F5 and Ctrl+R would reload a second time.
        expect(f5.defaultPrevented).toBe(true);
        expect(ctrlR.defaultPrevented).toBe(true);
    });

    it("reloads while the caret is in a field, as a browser does", () => {
        installDesktopHistory(shell);
        const field = /** @type {HTMLInputElement} */ (document.getElementById("field"));
        field.focus();

        field.dispatchEvent(new KeyboardEvent("keydown", {key: "F5", bubbles: true, cancelable: true}));

        expect(reloadSpy).toHaveBeenCalledTimes(1);
    });

    it("leaves F5 and Ctrl+R to a browser tab, which reloads on its own", () => {
        installDesktopHistory(null);

        const f5 = press({key: "F5"});
        const ctrlR = press({key: "r", code: "KeyR", ctrlKey: true});
        document.querySelector('[data-action="page.reload"]').click();

        expect(reloadSpy).not.toHaveBeenCalled();
        expect(f5.defaultPrevented).toBe(false);
        expect(ctrlR.defaultPrevented).toBe(false);
    });

    it("keeps Reload enabled when history has nowhere to go", () => {
        window.navigation = fakeNavigation(false, false);
        installDesktopHistory(shell);

        const reload = /** @type {HTMLButtonElement} */ (document.querySelector('[data-action="page.reload"]'));
        expect(reload.disabled).toBe(false);
    });

    it("disables a button with nowhere to go, and follows each history change", () => {
        const navigation = fakeNavigation(false, false);
        window.navigation = navigation;
        installDesktopHistory(shell);

        const back = /** @type {HTMLButtonElement} */ (document.querySelector('[data-action="history.back"]'));
        const forward = /** @type {HTMLButtonElement} */ (document.querySelector('[data-action="history.forward"]'));
        expect(back.disabled).toBe(true);
        expect(forward.disabled).toBe(true);

        navigation.canGoBack = true;
        navigation.dispatchEvent(new Event("currententrychange"));

        expect(back.disabled).toBe(false);
        expect(forward.disabled).toBe(true);
    });

    /**
     * WebKitGTK has no Navigation API, so an element with `id="navigation"` is
     * `window.navigation`, and reading it as the API disables both buttons.
     */
    it("leaves both buttons enabled when window.navigation is an element", () => {
        const section = document.createElement("section");
        section.id = "navigation";
        document.body.append(section);
        Object.defineProperty(window, "navigation", {configurable: true, value: section});
        installDesktopHistory(shell);

        const back = /** @type {HTMLButtonElement} */ (document.querySelector('[data-action="history.back"]'));
        const forward = /** @type {HTMLButtonElement} */ (document.querySelector('[data-action="history.forward"]'));
        expect(back.disabled).toBe(false);
        expect(forward.disabled).toBe(false);

        back.click();
        expect(history.back).toHaveBeenCalledTimes(1);
    });
});
