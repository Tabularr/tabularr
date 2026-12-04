/**
 * The desktop app's window: the title bar buttons, moving it by the top bar, and its theme.
 *
 * Mirrors: web/assets/js/app/desktop-window.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

import {installDesktopWindow, windowTheme} from "app/desktop-window";

/** The top bar as layout.php and partials/topbar-window-controls.php render it. */
const BAR = `
<header class="topbar">
  <div class="brand"><a href="/" class="brand-link"><span class="brand-logo"></span></a></div>
  <div class="topbar-history"><button type="button" data-action="history.back">Back</button></div>
  <div class="top-search-shell"><input id="top-search"></div>
  <div class="topbar-actions"><a href="/tasks" class="topbar-tasks-btn"><span>Tasks</span></a>
    <div class="menu" role="menu"><span class="menu-note">Restart</span></div></div>
  <div class="topbar-window-controls" data-window-controls role="group">
    <button type="button" data-window-action="minimize" data-tooltip="Minimize" aria-label="Minimize"></button>
    <button type="button" data-window-action="maximize" data-tooltip="Maximize" aria-label="Maximize"></button>
    <button type="button" data-window-action="close" data-tooltip="Close" aria-label="Close"></button>
  </div>
</header>`;

/** A stand-in for `window.__TAURI__` whose window records every call. */
function fakeShell({maximized = false} = {}) {
    const resized = [];
    const current = {
        minimize: vi.fn(() => Promise.resolve()),
        toggleMaximize: vi.fn(() => Promise.resolve()),
        close: vi.fn(() => Promise.resolve()),
        startDragging: vi.fn(() => Promise.resolve()),
        isMaximized: vi.fn(() => Promise.resolve(maximized)),
        setTheme: vi.fn(() => Promise.resolve()),
        onResized: vi.fn((handler) => {
            resized.push(handler);
            return Promise.resolve(() => {});
        }),
    };

    return {tauri: {window: {getCurrentWindow: () => current}}, current, resized};
}

/** @param {Element} target @param {number} [detail] */
function press(target, detail = 1) {
    const event = new MouseEvent("mousedown", {bubbles: true, cancelable: true, button: 0, detail, screenX: 500, screenY: 20});
    target.dispatchEvent(event);
    return event;
}

/** @param {number} dx @param {number} [buttons] @param {Document} [doc] */
function move(dx, buttons = 1, doc = document) {
    doc.dispatchEvent(new MouseEvent("mousemove", {bubbles: true, buttons, screenX: 500 + dx, screenY: 20}));
}

/**
 * A page of its own with the top bar, for a test whose body observer must not outlive it into
 * the next test's page.
 */
function pageOfItsOwn() {
    const doc = document.implementation.createHTMLDocument("");
    doc.documentElement.className = "is-desktop-shell has-app-title-bar";
    doc.body.innerHTML = BAR;
    return doc;
}

beforeEach(() => {
    document.body.innerHTML = BAR;
    document.documentElement.className = "is-desktop-shell has-app-title-bar";
    document.documentElement.setAttribute("data-theme", "dark");
});

afterEach(() => {
    document.documentElement.className = "";
    document.documentElement.removeAttribute("data-theme");
    document.documentElement.style.colorScheme = "";
});

describe("installDesktopWindow", () => {
    it("does nothing in a browser tab", () => {
        expect(installDesktopWindow(null)).toBe(false);
        expect(installDesktopWindow({})).toBe(false);
    });

    it("sends each button to the window call it names", () => {
        const {tauri, current} = fakeShell();
        installDesktopWindow(tauri);

        document.querySelector('[data-window-action="minimize"]').click();
        document.querySelector('[data-window-action="maximize"]').click();
        document.querySelector('[data-window-action="close"]').click();

        expect(current.minimize).toHaveBeenCalledOnce();
        expect(current.toggleMaximize).toHaveBeenCalledOnce();
        expect(current.close).toHaveBeenCalledOnce();
    });

    it("answers the buttons the power overlay puts up later", () => {
        const {tauri, current} = fakeShell();
        installDesktopWindow(tauri);
        document.body.insertAdjacentHTML("beforeend", "<div class=\"power-overlay-bar\"></div>");
        const bar = document.querySelector(".power-overlay-bar");
        bar.appendChild(document.querySelector("[data-window-controls]").cloneNode(true));

        bar.querySelector("[data-window-action=close]").click();
        expect(current.close).toHaveBeenCalledTimes(1);

        press(bar);
        move(8);
        expect(current.startDragging).toHaveBeenCalledTimes(1);
    });

    it("moves the window once a press on the bar's background travels", () => {
        const {tauri, current} = fakeShell();
        installDesktopWindow(tauri);

        for (const surface of [".topbar", ".brand", ".topbar-history", ".topbar-actions"]) {
            expect(press(document.querySelector(surface)).defaultPrevented).toBe(true);
            move(2);
            move(6);
            document.dispatchEvent(new MouseEvent("mouseup", {bubbles: true}));
        }
        expect(current.startDragging).toHaveBeenCalledTimes(4);
    });

    it("leaves the window where it is for a press that does not travel", () => {
        const {tauri, current} = fakeShell();
        installDesktopWindow(tauri);

        press(document.querySelector(".topbar"));
        move(3);
        document.dispatchEvent(new MouseEvent("mouseup", {bubbles: true}));
        move(40);

        press(document.querySelector(".topbar"));
        move(40, 0);

        expect(current.startDragging).not.toHaveBeenCalled();
    });

    it("maximizes the window on a double press, and starts no move from it", () => {
        const {tauri, current} = fakeShell();
        installDesktopWindow(tauri);

        press(document.querySelector(".topbar"));
        document.dispatchEvent(new MouseEvent("mouseup", {bubbles: true}));
        press(document.querySelector(".topbar"), 2);
        move(40);

        expect(current.toggleMaximize).toHaveBeenCalledOnce();
        expect(current.startDragging).not.toHaveBeenCalled();
    });

    it("leaves a press on a control, a field, a link or a menu with that element", () => {
        const {tauri, current} = fakeShell();
        installDesktopWindow(tauri);

        for (const selector of ["#top-search", ".top-search-shell", ".brand-link", ".brand-logo", ".topbar-tasks-btn span", ".menu-note", '[data-action="history.back"]']) {
            expect(press(document.querySelector(selector)).defaultPrevented).toBe(false);
            move(40);
        }
        expect(current.startDragging).not.toHaveBeenCalled();
    });

    it("does not move the window while the system draws the title bar", () => {
        const {tauri, current} = fakeShell();
        document.documentElement.classList.remove("has-app-title-bar");
        installDesktopWindow(tauri);

        press(document.querySelector(".topbar"));
        move(40);
        press(document.querySelector(".topbar"), 2);

        expect(current.startDragging).not.toHaveBeenCalled();
        expect(current.toggleMaximize).not.toHaveBeenCalled();
    });

    it("gives a dialog's backdrop a band over the title bar that moves the window and holds its buttons", async () => {
        const {tauri, current} = fakeShell();
        const doc = pageOfItsOwn();
        installDesktopWindow(tauri, doc);
        doc.body.insertAdjacentHTML("beforeend", "<div class=\"modal-backdrop\" role=\"dialog\"><div class=\"modal-content\"><button type=\"button\" class=\"modal-close\">Close</button></div></div>");
        const backdrop = doc.querySelector(".modal-backdrop");
        const closedByBackdrop = vi.fn();
        backdrop.addEventListener("mousedown", (event) => {
            if (event.target === backdrop) {
                closedByBackdrop();
            }
        });

        await vi.waitFor(() => expect(backdrop.querySelector(".topbar-window-band")).not.toBeNull());
        const band = backdrop.querySelector(".topbar-window-band");
        expect(band.getAttribute("aria-hidden")).toBe("true");
        expect([...band.querySelectorAll("button")].map((button) => button.tabIndex)).toEqual([-1, -1, -1]);

        band.querySelector("[data-window-action=minimize]").click();
        band.querySelector("[data-window-action=close]").click();
        expect(current.minimize).toHaveBeenCalledOnce();
        expect(current.close).toHaveBeenCalledOnce();

        expect(press(band).defaultPrevented).toBe(true);
        move(8, 1, doc);
        expect(current.startDragging).toHaveBeenCalledOnce();
        press(band, 2);
        expect(current.toggleMaximize).toHaveBeenCalledOnce();
        expect(closedByBackdrop).not.toHaveBeenCalled();

        expect(press(backdrop.querySelector(".modal-close")).defaultPrevented).toBe(false);
        move(40, 1, doc);
        expect(current.startDragging).toHaveBeenCalledOnce();
    });

    it("bands a backdrop already in the page once, and again after a swap takes its band away", async () => {
        const {tauri} = fakeShell();
        const doc = pageOfItsOwn();
        doc.body.insertAdjacentHTML("beforeend", "<div class=\"modal-backdrop\" hidden><div class=\"modal-content\"></div></div>");
        const backdrop = doc.querySelector(".modal-backdrop");
        installDesktopWindow(tauri, doc);

        expect(backdrop.querySelectorAll(".topbar-window-band")).toHaveLength(1);
        backdrop.querySelector(".topbar-window-band").remove();
        await vi.waitFor(() => expect(backdrop.querySelectorAll(".topbar-window-band")).toHaveLength(1));
        backdrop.insertAdjacentHTML("beforeend", "<p>more</p>");
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(backdrop.querySelectorAll(".topbar-window-band")).toHaveLength(1);
    });

    it("leaves a dialog's backdrop as it is in a browser tab", async () => {
        const doc = pageOfItsOwn();
        doc.body.insertAdjacentHTML("beforeend", "<div class=\"modal-backdrop\"><div class=\"modal-content\"></div></div>");
        installDesktopWindow(null, doc);
        doc.body.insertAdjacentHTML("beforeend", "<div class=\"modal-backdrop\"><div class=\"modal-content\"></div></div>");
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(doc.querySelector(".topbar-window-band")).toBeNull();
    });

    it("swaps Maximize for Restore while the window is maximized", async () => {
        const {tauri, current, resized} = fakeShell({maximized: true});
        installDesktopWindow(tauri);
        const controls = document.querySelector("[data-window-controls]");
        const button = document.querySelector('[data-window-action="maximize"]');

        await vi.waitFor(() => expect(controls.classList.contains("is-maximized")).toBe(true));
        expect(button.getAttribute("aria-label")).toBe("Restore");

        current.isMaximized.mockResolvedValue(false);
        resized.forEach((handler) => handler());
        await vi.waitFor(() => expect(controls.classList.contains("is-maximized")).toBe(false));
        expect(button.getAttribute("data-tooltip")).toBe("Maximize");
    });

    it("sets the window's theme and follows a theme change without a navigation", async () => {
        const {tauri, current} = fakeShell();
        document.documentElement.style.colorScheme = "dark";
        installDesktopWindow(tauri);
        expect(current.setTheme).toHaveBeenLastCalledWith("dark");

        document.documentElement.style.colorScheme = "light";
        document.documentElement.setAttribute("data-theme", "light");
        await vi.waitFor(() => expect(current.setTheme).toHaveBeenLastCalledWith("light"));

        document.documentElement.setAttribute("data-theme", "auto");
        await vi.waitFor(() => expect(current.setTheme).toHaveBeenLastCalledWith(null));
        expect(current.setTheme).toHaveBeenCalledTimes(3);
    });
});

describe("windowTheme", () => {
    it("reads the theme's color-scheme, and follows the system for Auto", () => {
        document.documentElement.style.colorScheme = "dark";
        expect(windowTheme(document)).toBe("dark");

        document.documentElement.style.colorScheme = "light";
        expect(windowTheme(document)).toBe("light");

        document.documentElement.style.colorScheme = "dark";
        document.documentElement.setAttribute("data-theme", "auto");
        expect(windowTheme(document)).toBeNull();
    });
});
