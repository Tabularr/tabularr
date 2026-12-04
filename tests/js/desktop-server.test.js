/**
 * The desktop window's overlay when its Server goes away.
 *
 * Mirrors: web/assets/js/app/desktop-server.js
 *
 * The shell watches the port and tells the window, and the page draws the power overlay
 * app/system-menu owns. A crash gets Start and Close, the tray's Stop gets a stopping state
 * first, and the tray's Restart gets the menu's own restart overlay.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

import {installDesktopServer, SERVER_EVENTS, servedByAnotherLaunch} from "app/desktop-server";
import {registerShortcut, resetShortcutsForTests, setShortcutBindings} from "app/shortcuts";
import {resetPowerOverlayForTests, showRestartOverlay} from "app/system-menu";

/** A shell whose listeners can be fired by name and whose invokes are recorded. */
function fakeShell(invokeImpl = () => Promise.resolve(null)) {
    const listeners = new Map();
    const invoke = vi.fn(invokeImpl);

    return {
        tauri: {
            core: {invoke},
            event: {
                listen: (name, handler) => {
                    listeners.set(name, [...(listeners.get(name) || []), handler]);
                    return Promise.resolve(() => {});
                },
            },
        },
        invoke,
        fire: (name, payload) => (listeners.get(name) || []).forEach((handler) => handler({payload})),
    };
}

const overlay = () => document.getElementById("power-overlay");
const title = () => overlay()?.querySelector(".power-overlay-title")?.textContent;
const detail = () => overlay()?.querySelector(".power-overlay-detail")?.textContent;
const buttons = () => [...(overlay()?.querySelectorAll(".power-overlay-actions button") || [])];
const button = (label) => buttons().find((candidate) => candidate.textContent === label);

let reloadSpy;
let realLocation;

beforeEach(() => {
    vi.useFakeTimers();
    document.body.innerHTML = "";
    resetPowerOverlayForTests();
    reloadSpy = vi.fn();
    // jsdom's location.reload is an own, non-configurable property, so the whole object is
    // swapped for one that keeps the address.
    realLocation = window.location;
    Object.defineProperty(window, "location", {
        configurable: true,
        value: {...realLocation, href: realLocation.href, reload: reloadSpy},
    });
    vi.stubGlobal("fetch", vi.fn(() => Promise.reject(new Error("refused"))));
});

afterEach(() => {
    resetPowerOverlayForTests();
    vi.useRealTimers();
    vi.unstubAllGlobals();
    Object.defineProperty(window, "location", {configurable: true, value: realLocation});
});

describe("installDesktopServer", () => {
    it("does nothing in a browser tab", () => {
        expect(installDesktopServer(null)).toBe(false);
        expect(installDesktopServer({})).toBe(false);
    });

    /** The event names are the shell's, and a rename on one side is silent on the other. */
    it("listens for the names the shell emits", async () => {
        const fs = await import("node:fs");
        const path = await import("node:path");
        const main = fs.readFileSync(path.resolve(__dirname, "../../desktop/src/main.rs"), "utf8");

        for (const name of [SERVER_EVENTS.gone, SERVER_EVENTS.back, SERVER_EVENTS.stopped, SERVER_EVENTS.restarting]) {
            expect(main).toContain(`"${name}"`);
        }
    });
});

describe("a Server that went away on its own", () => {
    it("says it is not running and offers Start and Close", () => {
        const {tauri, fire} = fakeShell();
        installDesktopServer(tauri);

        fire(SERVER_EVENTS.gone);

        expect(overlay().classList.contains("is-visible")).toBe(true);
        expect(title()).toBe("Tabularr Server is not running");
        expect(buttons().map((candidate) => candidate.textContent)).toEqual(["Start", "Close"]);
        expect(document.activeElement).toBe(button("Start"));
    });

    it("closes the window through the shell", () => {
        const {tauri, fire, invoke} = fakeShell();
        installDesktopServer(tauri);
        fire(SERVER_EVENTS.gone);

        button("Close").click();

        expect(invoke).toHaveBeenCalledWith("close_this_window");
    });

    it("starts the Server through the shell and shows its progress", () => {
        const {tauri, fire, invoke} = fakeShell();
        installDesktopServer(tauri);
        fire(SERVER_EVENTS.gone);

        button("Start").click();
        expect(invoke).toHaveBeenCalledWith("start_server");
        expect(title()).toBe("Starting Tabularr Server");
        expect(buttons()).toHaveLength(0);

        fire(SERVER_EVENTS.starting, "Still starting. The first start after an update can take a minute.");
        expect(detail()).toBe("Still starting. The first start after an update can take a minute.");
    });

    it("says why a start gave up and offers Start again", () => {
        const {tauri, fire} = fakeShell();
        installDesktopServer(tauri);
        fire(SERVER_EVENTS.gone);
        button("Start").click();

        fire(SERVER_EVENTS.failed, "Tabularr did not start.\n\nWindows said:\nAccess is denied.");

        expect(title()).toBe("Tabularr Server did not start");
        expect(detail()).toContain("Access is denied.");
        expect(buttons().map((candidate) => candidate.textContent)).toEqual(["Start", "Close"]);
    });

    it("says why when the shell refuses the start", async () => {
        const {tauri, fire} = fakeShell((command) => (command === "start_server"
            ? Promise.reject(new Error("Command start_server not allowed by ACL"))
            : Promise.resolve(null)));
        installDesktopServer(tauri);
        fire(SERVER_EVENTS.gone);

        button("Start").click();
        await vi.waitFor(() => expect(title()).toBe("Tabularr Server did not start"));

        expect(detail()).toContain("not allowed by ACL");
    });

    /** The splash's own start reports reach every page of the window, and are not this page's. */
    it("ignores start reports it did not ask for", () => {
        const {tauri, fire} = fakeShell();
        installDesktopServer(tauri);

        fire(SERVER_EVENTS.failed, "Tabularr did not start.");
        expect(overlay()).toBeNull();

        fire(SERVER_EVENTS.gone);
        fire(SERVER_EVENTS.starting, "Starting Tabularr...");
        expect(title()).toBe("Tabularr Server is not running");
    });

    it("reloads once the shell says the Server is back", () => {
        const {tauri, fire} = fakeShell();
        installDesktopServer(tauri);
        fire(SERVER_EVENTS.gone);

        fire(SERVER_EVENTS.back);

        expect(reloadSpy).toHaveBeenCalledTimes(1);
    });

    it("does not reload a page with no overlay up", () => {
        const {tauri, fire} = fakeShell();
        installDesktopServer(tauri);

        fire(SERVER_EVENTS.back);

        expect(reloadSpy).not.toHaveBeenCalled();
    });

    /**
     * A reload over a Server that is not there lands on the webview's error page, which has no
     * overlay and no way back, so the keys that reload are held while the overlay is up.
     */
    it("holds the reload key while the overlay is up", async () => {
        const {installShortcuts} = await import("app/shortcuts");
        resetShortcutsForTests();
        installShortcuts({"page.reload": ["F5"]});
        const windowReload = vi.fn(() => true);
        registerShortcut("page.reload", "desktop-history", {whileEditing: true, overSurfaces: true, run: windowReload});
        const {tauri, fire} = fakeShell();
        installDesktopServer(tauri);
        fire(SERVER_EVENTS.gone);

        const press = new KeyboardEvent("keydown", {key: "F5", bubbles: true, cancelable: true});
        document.body.dispatchEvent(press);

        expect(press.defaultPrevented).toBe(true);
        expect(windowReload).not.toHaveBeenCalled();

        // With the overlay gone the window's own reload is reached again.
        resetPowerOverlayForTests();
        document.body.dispatchEvent(new KeyboardEvent("keydown", {key: "F5", bubbles: true, cancelable: true}));
        expect(windowReload).toHaveBeenCalledTimes(1);
        setShortcutBindings({});
        resetShortcutsForTests();
    });
});

describe("the tray's Stop and Restart", () => {
    it("says the Server is stopping, then that it is not running", async () => {
        const {tauri, fire} = fakeShell();
        installDesktopServer(tauri);

        fire(SERVER_EVENTS.stopped);
        expect(title()).toBe("Stopping Tabularr Server");
        expect(buttons()).toHaveLength(0);

        // Two refused polls in a row are what the overlay calls stopped.
        await vi.advanceTimersByTimeAsync(1000);
        await vi.advanceTimersByTimeAsync(1000);

        expect(title()).toBe("Tabularr Server is not running");
        expect(buttons().map((candidate) => candidate.textContent)).toEqual(["Start", "Close"]);
    });

    it("shows the restart overlay for a restart", () => {
        const {tauri, fire} = fakeShell();
        installDesktopServer(tauri);

        fire(SERVER_EVENTS.restarting);

        expect(title()).toBe("Restarting Tabularr");
        expect(buttons()).toHaveLength(0);
    });

    /** The watcher sees the port close during a restart too, and the restart keeps its words. */
    it("keeps an overlay that is already up when the watcher reports the Server gone", () => {
        const {tauri, fire} = fakeShell();
        installDesktopServer(tauri);
        showRestartOverlay();

        fire(SERVER_EVENTS.gone);

        expect(title()).toBe("Restarting Tabularr");
    });

    /**
     * A Restart asked for in another window reaches this one as the same event, so this window
     * shows the restart rather than a not-running overlay with Start over it.
     */
    it("shows the restart overlay for a sibling window's own restart", () => {
        const {tauri, fire} = fakeShell();
        tauri.window = {getCurrentWindow: () => ({label: "main"})};
        installDesktopServer(tauri);

        fire(SERVER_EVENTS.restarting, {from: "win-2"});

        expect(title()).toBe("Restarting Tabularr");
        expect(buttons()).toHaveLength(0);
    });

    /** The window that asked for the restart hears its own broadcast, and already shows it. */
    it("ignores its own restart broadcast", () => {
        const {tauri, fire} = fakeShell();
        tauri.window = {getCurrentWindow: () => ({label: "main"})};
        installDesktopServer(tauri);

        fire(SERVER_EVENTS.restarting, {from: "main"});

        expect(overlay()).toBeNull();
    });

    /**
     * Any program that took the port can answer the health request, and a page it serves in
     * the window holds the shell's commands. Only the shell's own check reloads the page.
     */
    it("reloads after a restart only when the shell says the Server is back", async () => {
        vi.stubGlobal("fetch", vi.fn(() => Promise.resolve(new Response(
            JSON.stringify({service: "tabularr", launch: "stand-in"}),
            {status: 200, headers: {"Content-Type": "application/json"}},
        ))));
        document.body.dataset.launchId = "old";
        const {tauri, fire} = fakeShell();
        installDesktopServer(tauri);

        fire(SERVER_EVENTS.restarting);
        await vi.advanceTimersByTimeAsync(10000);

        expect(fetch).not.toHaveBeenCalled();
        expect(reloadSpy).not.toHaveBeenCalled();

        fire(SERVER_EVENTS.back);
        expect(reloadSpy).toHaveBeenCalledTimes(1);
        delete document.body.dataset.launchId;
    });

    it("says it is still waiting when the shell never reports the Server back", async () => {
        const {tauri, fire} = fakeShell();
        installDesktopServer(tauri);

        fire(SERVER_EVENTS.restarting);
        await vi.advanceTimersByTimeAsync(120000);

        expect(title()).toBe("Still waiting for Tabularr");
        expect(reloadSpy).not.toHaveBeenCalled();
    });

    it("turns a not-running overlay into the restart overlay when a restart is announced late", () => {
        const {tauri, fire} = fakeShell();
        installDesktopServer(tauri);
        fire(SERVER_EVENTS.gone);

        fire(SERVER_EVENTS.restarting);

        expect(title()).toBe("Restarting Tabularr");
        expect(buttons()).toHaveLength(0);
    });
});

/**
 * A package upgrade restarts the Server under an open Linux window, often faster than the gap
 * the watcher can see. The shell reports the new launch, and a page the old one served reloads.
 */
describe("a Server that comes back as a new launch", () => {
    it("reloads a page the old launch served", () => {
        const {tauri, fire} = fakeShell();
        document.body.dataset.launchId = "old";
        installDesktopServer(tauri);

        fire(SERVER_EVENTS.relaunched, "new");

        expect(reloadSpy).toHaveBeenCalledTimes(1);
    });

    it("leaves a page the new launch served", () => {
        const {tauri, fire} = fakeShell();
        document.body.dataset.launchId = "new";
        installDesktopServer(tauri);

        fire(SERVER_EVENTS.relaunched, "new");

        expect(reloadSpy).not.toHaveBeenCalled();
    });

    /** The not-running overlay reloads by itself once the Server is back. */
    it("leaves the reload to an overlay that is already up", () => {
        const {tauri, fire} = fakeShell();
        document.body.dataset.launchId = "old";
        installDesktopServer(tauri);
        fire(SERVER_EVENTS.gone);

        fire(SERVER_EVENTS.relaunched, "new");

        expect(reloadSpy).not.toHaveBeenCalled();
    });

    it("reloads for nothing an unsupervised Server says", () => {
        expect(servedByAnotherLaunch("new", "old")).toBe(true);
        expect(servedByAnotherLaunch("", "old")).toBe(false);
        expect(servedByAnotherLaunch("new", "")).toBe(false);
        expect(servedByAnotherLaunch(null, "old")).toBe(false);
    });
});
