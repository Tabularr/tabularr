// @vitest-environment jsdom
import {readFileSync} from "node:fs";
import {resolve} from "node:path";
import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

// The shell evaluates this file in a page that loads none of the app's modules, such as the claim
// page. It is one function in parentheses, so it is a value here.
const install = (0, eval)(readFileSync(resolve("desktop/src/server_overlay.js"), "utf8"));

/** A shell whose listeners can be fired by name and whose invokes are recorded. */
function fakeShell(invokeImpl = () => Promise.resolve(null)) {
    const listeners = new Map();
    const targets = [];
    const invoke = vi.fn(invokeImpl);

    return {
        tauri: {
            core: {invoke},
            event: {
                listen: (name, handler, options) => {
                    listeners.set(name, handler);
                    targets.push(options.target);
                    return Promise.resolve(() => {});
                },
            },
        },
        invoke,
        listeners,
        targets,
        fire: (name, payload) => listeners.get(name)({payload}),
    };
}

const overlay = () => document.getElementById("shell-server-overlay");
const texts = () => [...overlay().querySelectorAll("p")].map((line) => line.textContent);
const button = (label) => [...overlay().querySelectorAll("button")].find((found) => found.textContent === label);

const DOWN = [
    "Tabularr Server is not running",
    "Start it here, or close this window. This page comes back once the server answers.",
];

let realLocation;
let replaceSpy;

beforeEach(() => {
    delete window.tabularrServerOverlay;
    document.body.innerHTML = "<main><form method=\"post\"><input name=\"code\"><button>Claim</button></form></main>";
    replaceSpy = vi.fn();
    realLocation = window.location;
    Object.defineProperty(window, "location", {
        configurable: true,
        value: {pathname: "/claim", search: "?next=%2F", hash: "#code", replace: replaceSpy},
    });
});

afterEach(() => {
    Object.defineProperty(window, "location", {configurable: true, value: realLocation});
});

describe("the overlay the shell brings to a page with no scripts", () => {
    it("covers the page and takes its keys when the Server goes", () => {
        const shell = fakeShell();
        install(shell.tauri, "main", false);
        expect(overlay()).toBeNull();

        shell.fire("shell://server-gone");

        expect(texts()).toEqual(DOWN);
        expect(document.querySelector("main").inert).toBe(true);
        expect(document.activeElement).toBe(button("Start"));
    });

    it("listens for its own window's events", () => {
        const shell = fakeShell();
        install(shell.tauri, "win-2", false);

        expect(new Set(shell.targets)).toEqual(new Set(["win-2"]));
    });

    it("is up at once on a page that loaded after the Server went", () => {
        install(fakeShell().tauri, "main", true);

        expect(texts()).toEqual(DOWN);
    });

    it("leaves a page that draws its own alone", () => {
        document.body.innerHTML += "<div data-window-controls></div>";
        const shell = fakeShell();
        install(shell.tauri, "main", true);

        expect(overlay()).toBeNull();
        expect(shell.listeners.size).toBe(0);
    });

    it("does nothing in a page without the shell, and listens once", () => {
        expect(() => install(undefined, "main", true)).not.toThrow();
        expect(overlay()).toBeNull();

        const shell = fakeShell();
        install(shell.tauri, "main", false);
        const heard = shell.targets.length;
        install(shell.tauri, "main", false);
        expect(shell.targets.length).toBe(heard);
    });

    it("starts the Server and says how that goes", () => {
        const shell = fakeShell();
        install(shell.tauri, "main", true);

        button("Start").click();
        expect(shell.invoke).toHaveBeenCalledWith("start_server");
        expect(texts()).toEqual(["Starting Tabularr Server", "This page comes back once it answers."]);
        expect(button("Start")).toBeUndefined();

        shell.fire("shell://starting", "Still starting.");
        expect(texts()[1]).toBe("Still starting.");

        // The watcher repeats that the Server is gone, which says nothing new.
        shell.fire("shell://server-gone");
        expect(texts()[0]).toBe("Starting Tabularr Server");

        shell.fire("shell://failed", "Port 7676 is already in use.");
        expect(texts()).toEqual(["Tabularr Server did not start", "Port 7676 is already in use."]);
        expect(button("Start")).toBeDefined();
    });

    it("says why when the shell refuses the start", async () => {
        const shell = fakeShell(() => Promise.reject(new Error("not allowed")));
        install(shell.tauri, "main", true);

        button("Start").click();
        await Promise.resolve();
        await Promise.resolve();

        expect(texts()).toEqual(["Tabularr Server did not start", "Error: not allowed"]);
    });

    it("closes the window", () => {
        const shell = fakeShell();
        install(shell.tauri, "main", true);

        button("Close").click();

        expect(shell.invoke).toHaveBeenCalledWith("close_this_window");
    });

    it("asks for the page again with a plain GET once the Server is back", () => {
        const shell = fakeShell();
        install(shell.tauri, "main", false);

        shell.fire("shell://server-back");
        expect(replaceSpy).not.toHaveBeenCalled();

        shell.fire("shell://server-gone");
        shell.fire("shell://server-back");
        expect(replaceSpy).toHaveBeenCalledWith("/claim?next=%2F");
    });

    it("offers a start when a restart does not come back", () => {
        vi.useFakeTimers();
        const shell = fakeShell();
        install(shell.tauri, "main", false);

        shell.fire("shell://server-restarting");
        vi.advanceTimersByTime(119000);
        expect(texts()[0]).toBe("Restarting Tabularr");
        vi.advanceTimersByTime(2000);
        expect(texts()).toEqual(DOWN);
        expect(button("Start")).toBeDefined();
        vi.useRealTimers();
    });

    it("follows the tray's stop and another window's restart", () => {
        const shell = fakeShell();
        install(shell.tauri, "main", false);

        shell.fire("shell://server-restarting");
        expect(texts()[0]).toBe("Restarting Tabularr");
        expect(button("Start")).toBeUndefined();

        shell.fire("shell://server-stopped");
        expect(texts()).toEqual(DOWN);
    });
});
