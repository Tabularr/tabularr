/**
 * Settings → Desktop: the knobs that live on this machine, not the Server.
 *
 * Mirrors: web/assets/js/app/desktop-settings.js
 *
 * The only settings page that saves through the shell rather than HTTP. Changes
 * remain local until Save is clicked. The rule the whole module turns on is that
 * WHAT COMES BACK IS WHAT IS RENDERED, never what was requested:
 * `start_at_logon` is the existence of a Startup shortcut, so a page that
 * echoed the click would show a check mark for a shortcut that failed to write.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/toast", () => ({toast: {error: vi.fn(), success: vi.fn(), info: vi.fn(), warning: vi.fn()}}));
vi.mock("app/settings-defaults", () => ({confirmDefaultsReset: vi.fn().mockResolvedValue(true)}));

/** @type {any} */ let desktopSettings;
/** @type {any} */ let toastModule;

/** The page as src/Web/Views/pages/settings/desktop.php renders it. */
const PAGE = `
<div class="settings-page" data-desktop-settings>
  <p class="settings-header-sub">Changes in the Default Apps and Your Apps sections apply at once. Changes in the Window and Title Bar sections wait for the Save button.</p>
  <button id="desktop-settings-reset" disabled>Reset defaults</button>
  <button id="desktop-settings-save" disabled>Save</button>
  <span id="desktop-settings-status"></span>
  <div class="settings-page-main" data-desktop-settings-main>
    <div class="callout callout--sm desktop-settings-browser-note">Open the desktop app to change these.</div>
    <div class="callout callout--sm" id="desktop-settings-machine-note"></div>
    <section class="settings-section" id="window">
      <div class="callout callout--sm" id="desktop-window-note"></div>
      <input type="checkbox" id="desktop-keep-in-tray" checked disabled>
      <input type="checkbox" id="desktop-still-running-notice" checked disabled>
      <div class="settings-row-key" data-service-label="Open the Window and Tray Icon When I Sign In">
        <strong>Start the Server When I Sign In</strong>
        <span class="settings-row-desc" data-service="Opens the window and tray icon.">Starts the Server.</span>
      </div>
      <input type="checkbox" id="desktop-start-at-logon" checked disabled>
    </section>
    <section class="settings-section" id="title-bar">
      <input type="radio" name="desktop-title-bar" value="app" checked disabled>
      <input type="radio" name="desktop-title-bar" value="system" disabled>
    </section>
  </div>
</div>`;

const SHELL = {keep_in_tray: true, still_running_notice: true, start_at_logon: false, title_bar: "app", manages_this_machine: true, shape: "desktop"};

const keepInTray = () => document.getElementById("desktop-keep-in-tray");
const stillRunningNotice = () => document.getElementById("desktop-still-running-notice");
const startAtLogon = () => document.getElementById("desktop-start-at-logon");
const windowSwitches = () => [keepInTray(), stillRunningNotice(), startAtLogon()];
const radios = () => [...document.querySelectorAll('input[type="radio"]')];
const sections = () => document.querySelector("[data-desktop-settings-main]");
const machineNote = () => document.getElementById("desktop-settings-machine-note");
const windowNote = () => document.getElementById("desktop-window-note");
const signInLabel = () => document.querySelector("[data-service-label] strong");
const signInDescription = () => document.querySelector("[data-service]");
const subtitle = () => document.querySelector(".settings-header-sub");
/** Nothing on the page is hidden for a shape or host reason. */
const hiddenElements = () => document.querySelectorAll("[hidden]");
const statusEl = () => document.getElementById("desktop-settings-status");
const resetButton = () => document.getElementById("desktop-settings-reset");
const saveButton = () => document.getElementById("desktop-settings-save");

/** A stand-in for `window.__TAURI__` whose invoke answers per command. */
function shell(answers) {
    const listeners = new Map();
    const invoke = vi.fn((command, args) => {
        const answer = answers[command];
        if (typeof answer === "function") {
            return Promise.resolve(answer(args));
        }
        return answer instanceof Error ? Promise.reject(answer) : Promise.resolve(answer);
    });
    return {
        tauri: {
            core: {invoke},
            event: {
                listen: (name, handler) => {
                    const existing = listeners.get(name) || [];
                    existing.push(handler);
                    listeners.set(name, existing);
                    return Promise.resolve(() => {});
                },
            },
        },
        invoke,
        listeners,
    };
}

beforeEach(async () => {
    vi.resetModules();
    document.body.innerHTML = PAGE;
    vi.useFakeTimers();
    toastModule = await import("app/toast");
    desktopSettings = await import("app/desktop-settings");
});

afterEach(() => {
    vi.useRealTimers();
    vi.clearAllMocks();
});

describe("deciding whether to wire anything", () => {
    it("does nothing on a page that is not the desktop settings page", () => {
        document.body.innerHTML = '<div class="settings-page"></div>';
        const {tauri, invoke} = shell({get_shell_settings: SHELL});

        expect(desktopSettings.installDesktopSettings(tauri)).toBe(false);
        expect(invoke).not.toHaveBeenCalled();
    });

    /**
     * The page's own marker identifies it. Two ids that happen to match, a half-swapped
     * page, another page reusing them, are not it, and wiring them would talk to the
     * machine on a page that never asked to.
     */
    it("is the page marker that identifies the page, not the ids on it", () => {
        document.body.innerHTML = `
          <div class="settings-page">
            <input type="checkbox" id="desktop-keep-in-tray">
            <input type="checkbox" id="desktop-start-at-logon">
          </div>`;
        const {tauri, invoke} = shell({get_shell_settings: SHELL});

        expect(desktopSettings.installDesktopSettings(tauri)).toBe(false);
        expect(invoke).not.toHaveBeenCalled();
    });

    /**
     * A browser tab cannot know any machine's values, so it keeps the server's markup:
     * every section shown, every control disabled at its default, and the callout that
     * says where the settings are changed.
     */
    it("leaves a browser tab exactly as the server rendered it", () => {
        expect(desktopSettings.installDesktopSettings(null)).toBe(false);

        expect(hiddenElements()).toHaveLength(0);
        expect([...windowSwitches(), ...radios()].every((input) => input.disabled)).toBe(true);
        expect(windowSwitches().every((input) => input.checked)).toBe(true);
        expect(document.querySelector(".desktop-settings-browser-note").textContent).toContain("desktop app");
        expect(machineNote().innerHTML).toBe("");
        expect(windowNote().innerHTML).toBe("");
    });

    it("treats a shell with no usable bridge as a browser", () => {
        expect(desktopSettings.installDesktopSettings({})).toBe(false);
        expect(desktopSettings.installDesktopSettings({core: {}})).toBe(false);
        expect(desktopSettings.installDesktopSettings({core: {invoke: "not a function"}})).toBe(false);
        expect(sections().hasAttribute("data-loaded")).toBe(false);
    });

    it("refuses a page whose toggles are missing", () => {
        keepInTray().remove();
        const {tauri, invoke} = shell({get_shell_settings: SHELL});

        expect(desktopSettings.installDesktopSettings(tauri)).toBe(false);
        expect(invoke).not.toHaveBeenCalled();
    });

    /** The shell keeps the sections invisible until they hold this machine's values. */
    it("marks the sections loaded once the shell answers, and hides nothing", async () => {
        const {tauri} = shell({get_shell_settings: SHELL});

        expect(desktopSettings.installDesktopSettings(tauri)).toBe(true);
        expect(sections().hasAttribute("data-loaded")).toBe(false);

        await vi.waitFor(() => expect(sections().hasAttribute("data-loaded")).toBe(true));
        expect(hiddenElements()).toHaveLength(0);
    });

    it("can be pointed at a document other than the live one", async () => {
        const other = document.implementation.createHTMLDocument("");
        other.body.innerHTML = PAGE;
        const {tauri} = shell({get_shell_settings: SHELL});

        expect(desktopSettings.installDesktopSettings(tauri, other)).toBe(true);

        const otherSections = other.querySelector("[data-desktop-settings-main]");
        await vi.waitFor(() => expect(otherSections.hasAttribute("data-loaded")).toBe(true));
        expect(sections().hasAttribute("data-loaded")).toBe(false);
    });
});

describe("reading the machine's state", () => {
    it("draws both toggles from what the shell reported", async () => {
        const {tauri} = shell({get_shell_settings: SHELL});

        desktopSettings.installDesktopSettings(tauri);
        await vi.waitFor(() => expect(sections().hasAttribute("data-loaded")).toBe(true));

        expect(keepInTray().checked).toBe(true);
        expect(startAtLogon().checked).toBe(false);
    });

    /** Only a literal true is on; anything else is off, never truthy-ish. */
    it("reads anything that is not exactly true as off", async () => {
        const {tauri} = shell({get_shell_settings: {
            keep_in_tray: "yes", start_at_logon: 1, manages_this_machine: true, shape: "desktop",
        }});

        desktopSettings.installDesktopSettings(tauri);
        await vi.waitFor(() => expect(sections().hasAttribute("data-loaded")).toBe(true));

        expect(keepInTray().checked).toBe(false);
        expect(startAtLogon().checked).toBe(false);
    });

    /**
     * A developer's window (--port=N) manages nothing on this machine. Every control
     * stays disabled, and a callout at the top of the page says why.
     */
    it("disables every control for a window that manages no installation, and says why", async () => {
        const {tauri} = shell({get_shell_settings: {...SHELL, manages_this_machine: false}, shell_info: {platform: "windows"}});

        desktopSettings.installDesktopSettings(tauri);
        await vi.waitFor(() => expect(sections().hasAttribute("data-loaded")).toBe(true));

        expect([...windowSwitches(), ...radios()].every((input) => input.disabled)).toBe(true);
        expect(machineNote().classList.contains("callout")).toBe(true);
        expect(machineNote().textContent).toContain("started with --port");
        expect(windowNote().innerHTML).toBe("");
        expect(subtitle().textContent).toBe("Changes in the Default Apps and Your Apps sections apply at once. Changes in the Window and Title Bar sections wait for the Save button.");
        expect(hiddenElements()).toHaveLength(0);
    });

    /**
     * The two closing switches have no effect on a service install: the close path checks
     * whether this process owns the Server before it reads any preference. The Server starts
     * with Windows, so the sign-in switch opens the window and the tray icon there instead,
     * and says so.
     */
    it("keeps only the sign-in switch on a Windows service install, in its words, and says how to make the rest apply", async () => {
        const {tauri} = shell({get_shell_settings: {...SHELL, shape: "service"}, shell_info: {platform: "windows"}});

        desktopSettings.installDesktopSettings(tauri);
        await vi.waitFor(() => expect(windowNote().textContent).not.toBe(""));

        expect(keepInTray().disabled).toBe(true);
        expect(stillRunningNotice().disabled).toBe(true);
        expect(startAtLogon().disabled).toBe(false);
        expect(signInLabel().textContent).toBe("Open the Window and Tray Icon When I Sign In");
        expect(signInDescription().textContent).toBe("Opens the window and tray icon.");
        expect(radios().every((input) => !input.disabled)).toBe(true);
        expect(windowNote().classList.contains("callout")).toBe(true);
        expect(windowNote().textContent).toContain("The first two settings do not apply");
        expect(windowNote().textContent).toContain("runs as a Windows service");
        expect(windowNote().textContent).toContain("keeps running when the window closes");
        expect(windowNote().textContent).toContain("Running Setup again and choosing In My Windows Account");
        expect(machineNote().innerHTML).toBe("");
        expect(subtitle().textContent).toBe("Changes in the Default Apps and Your Apps sections apply at once. Changes in the Window and Title Bar sections wait for the Save button.");
        expect(hiddenElements()).toHaveLength(0);
    });

    /** Linux has no Desktop shape, so its callout names no Setup choice. */
    it("names a system service, and no Setup choice, on another OS", async () => {
        const {tauri} = shell({get_shell_settings: {...SHELL, shape: "service"}, shell_info: {platform: "freebsd"}});

        desktopSettings.installDesktopSettings(tauri);
        await vi.waitFor(() => expect(windowNote().textContent).not.toBe(""));

        expect(windowNote().textContent).toContain("runs as a system service");
        expect(windowNote().textContent).not.toContain("Setup");
        expect(windowSwitches().every((input) => input.disabled)).toBe(true);
        expect(signInLabel().textContent).toBe("Start the Server When I Sign In");
    });

    /** A Windows service opens no window at sign-in until the user asks, so Reset turns it off. */
    it("resets a Windows service's sign-in switch to off and leaves the closing switches", async () => {
        const {tauri} = shell({
            get_shell_settings: {...SHELL, shape: "service", keep_in_tray: false, start_at_logon: true},
            shell_info: {platform: "windows"},
        });
        desktopSettings.installDesktopSettings(tauri);
        await vi.waitFor(() => expect(sections().hasAttribute("data-loaded")).toBe(true));

        expect(resetButton().disabled).toBe(false);
        resetButton().click();
        await vi.waitFor(() => expect(startAtLogon().checked).toBe(false));

        expect(keepInTray().checked).toBe(false);
        expect(saveButton().disabled).toBe(false);
    });

    /**
     * The Linux window's switches are about its own tray icon, so they apply wherever it shows
     * one, though the Server is a system service.
     */
    it("enables the Window switches in a Linux window with a tray icon, in the Linux words", async () => {
        document.getElementById("desktop-keep-in-tray").insertAdjacentHTML(
            "beforebegin",
            '<div data-linux-label="Keep in the Tray When I Close the Window"><strong id="linux-label">Keep Running When I Close the Window</strong>'
                + '<span id="linux-desc" data-linux="Closing the last window leaves Tabularr in the tray.">Closing the last window leaves the Server running.</span></div>',
        );
        const {tauri} = shell({get_shell_settings: {...SHELL, shape: "service", tray: true}, shell_info: {platform: "linux"}});

        desktopSettings.installDesktopSettings(tauri);
        await vi.waitFor(() => expect(sections().hasAttribute("data-loaded")).toBe(true));

        expect(windowSwitches().every((input) => !input.disabled)).toBe(true);
        expect(windowNote().innerHTML).toBe("");
        expect(document.getElementById("linux-label").textContent).toBe("Keep in the Tray When I Close the Window");
        expect(document.getElementById("linux-desc").textContent).toBe("Closing the last window leaves Tabularr in the tray.");
    });

    /**
     * A Mac app stays in the Dock when its last window closes, so only the sign-in switch applies
     * in the macOS window, in the macOS words.
     */
    it("enables only the sign-in switch in the macOS window, in the macOS words", async () => {
        document.getElementById("desktop-start-at-logon").insertAdjacentHTML(
            "beforebegin",
            '<div data-macos-label="Open in the Menu Bar When I Sign In"><strong id="mac-label">Start the Server When I Sign In</strong>'
                + '<span id="mac-desc" data-macos="Tabularr opens in the menu bar when you sign in.">The Server starts in the background.</span></div>',
        );
        for (const id of ["desktop-keep-in-tray", "desktop-still-running-notice"]) {
            const input = document.getElementById(id);
            const row = document.createElement("div");
            row.className = "settings-row";
            row.innerHTML = '<div class="settings-row-key"><strong>Label</strong></div><div class="settings-row-value"></div>';
            input.replaceWith(row);
            row.querySelector(".settings-row-value").append(input);
        }
        const {tauri} = shell({get_shell_settings: {...SHELL, shape: "desktop", tray: true}, shell_info: {platform: "macos"}});

        desktopSettings.installDesktopSettings(tauri);
        await vi.waitFor(() => expect(sections().hasAttribute("data-loaded")).toBe(true));

        expect(keepInTray().disabled).toBe(true);
        expect(document.getElementById("desktop-still-running-notice").disabled).toBe(true);
        expect(startAtLogon().disabled).toBe(false);
        expect(document.getElementById("mac-label").textContent).toBe("Open in the Menu Bar When I Sign In");
        expect(document.getElementById("mac-desc").textContent).toBe("Tabularr opens in the menu bar when you sign in.");
        const badges = [...document.querySelectorAll("[data-macos-only]")].map((badge) => badge.textContent);
        expect(badges).toEqual(["Windows and Linux only", "Windows and Linux only"]);
        // The name and its chip are the parts of one line, set apart by the gap every line of parts uses.
        const line = document.querySelector("[data-macos-only]")?.parentElement?.parentElement;
        expect(line?.className).toBe("parts parts--inline");
        expect(line?.firstElementChild?.textContent).toBe("Label");
    });

    /** A Mac window always keeps the system's title bar, so the choice shows System, disabled. */
    it("shows the title bar as System and disabled in the macOS window", async () => {
        const {tauri} = shell({get_shell_settings: {...SHELL, shape: "desktop", title_bar: "app"}, shell_info: {platform: "macos"}});

        desktopSettings.installDesktopSettings(tauri);
        await vi.waitFor(() => expect(sections().hasAttribute("data-loaded")).toBe(true));

        const app = document.querySelector('input[name="desktop-title-bar"][value="app"]');
        const system = document.querySelector('input[name="desktop-title-bar"][value="system"]');
        expect(system.checked).toBe(true);
        expect(app.checked).toBe(false);
        expect(app.disabled && system.disabled).toBe(true);
    });

    /** The stored choice is the window's own on Windows and Linux, and no edit of this Mac's. */
    it("has nothing to save or reset on a Mac whose stored title bar is the app's", async () => {
        const {tauri} = shell({get_shell_settings: {...SHELL, start_at_logon: true, shape: "desktop", title_bar: "app"}, shell_info: {platform: "macos"}});

        desktopSettings.installDesktopSettings(tauri);
        await vi.waitFor(() => expect(sections().hasAttribute("data-loaded")).toBe(true));

        expect(saveButton().disabled).toBe(true);
        expect(resetButton().disabled).toBe(true);
        const leaving = new Event("beforeunload", {cancelable: true});
        window.dispatchEvent(leaving);
        expect(leaving.defaultPrevented).toBe(false);
    });

    /** The disabled title bar carries the same tag as the two disabled switches. */
    it("tags the title bar Windows and Linux only in the macOS window", async () => {
        const group = document.createElement("div");
        group.id = "desktop-title-bar";
        const row = document.createElement("div");
        row.className = "settings-row";
        row.innerHTML = '<div class="settings-row-key"><strong id="title-bar-label">Title Bar</strong></div><div class="settings-row-value"></div>';
        document.querySelectorAll('input[name="desktop-title-bar"]').forEach((input) => group.append(input));
        row.querySelector(".settings-row-value").append(group);
        document.getElementById("title-bar").append(row);
        const {tauri} = shell({get_shell_settings: {...SHELL, shape: "desktop"}, shell_info: {platform: "macos"}});

        desktopSettings.installDesktopSettings(tauri);
        await vi.waitFor(() => expect(sections().hasAttribute("data-loaded")).toBe(true));

        expect(document.querySelector("#title-bar-label [data-macos-only]")?.textContent).toBe("Windows and Linux only");
    });

    /** Without a tray host, staying in the tray would hide the app, so the switches stay off. */
    it("says why the switches do not apply on a Linux desktop with no tray", async () => {
        const {tauri} = shell({get_shell_settings: {...SHELL, shape: "service", tray: false}, shell_info: {platform: "linux"}});

        desktopSettings.installDesktopSettings(tauri);
        await vi.waitFor(() => expect(windowNote().textContent).not.toBe(""));

        expect(windowNote().textContent).toContain("shows no tray icon");
        expect(windowNote().textContent).not.toContain("Setup");
        expect(windowSwitches().every((input) => input.disabled)).toBe(true);
    });

    /** The first open turns the autostart entry on, so a reset turns it back on on Linux. */
    it("resets the Linux window to starting in the tray at sign-in", async () => {
        const {tauri} = shell({
            get_shell_settings: {...SHELL, shape: "service", tray: true, keep_in_tray: false, start_at_logon: false},
            shell_info: {platform: "linux"},
        });

        desktopSettings.installDesktopSettings(tauri);
        await vi.waitFor(() => expect(sections().hasAttribute("data-loaded")).toBe(true));
        resetButton().click();
        await vi.waitFor(() => expect(keepInTray().checked).toBe(true));

        expect(startAtLogon().checked).toBe(true);
    });

    it("says so when nothing is installed to act on", async () => {
        const {tauri} = shell({get_shell_settings: {...SHELL, shape: "none"}, shell_info: {platform: "windows"}});

        desktopSettings.installDesktopSettings(tauri);
        await vi.waitFor(() => expect(windowNote().textContent).not.toBe(""));

        expect(windowSwitches().every((input) => input.disabled)).toBe(true);
        expect(windowNote().textContent).toContain("no installed Tabularr Server was found");
        expect(hiddenElements()).toHaveLength(0);
    });

    it("enables the Window switches with no callout for a session-owned server", async () => {
        const {tauri} = shell({get_shell_settings: SHELL, shell_info: {platform: "windows"}});

        desktopSettings.installDesktopSettings(tauri);
        await vi.waitFor(() => expect(sections().hasAttribute("data-loaded")).toBe(true));

        expect([...windowSwitches(), ...radios()].every((input) => !input.disabled)).toBe(true);
        expect(windowNote().innerHTML).toBe("");
        expect(machineNote().innerHTML).toBe("");
    });

    /** A machine that moves to the Desktop shape loses the callout and gets its switches back. */
    it("clears the Window callout when the shape changes to Desktop", async () => {
        const {tauri, listeners} = shell({get_shell_settings: {...SHELL, shape: "service"}, shell_info: {platform: "windows"}});
        desktopSettings.installDesktopSettings(tauri);
        await vi.waitFor(() => expect(windowNote().textContent).not.toBe(""));

        expect(signInLabel().textContent).toBe("Open the Window and Tray Icon When I Sign In");

        for (const handler of listeners.get("shell-settings-changed") || []) {
            handler({payload: SHELL});
        }

        expect(windowNote().innerHTML).toBe("");
        expect(windowSwitches().every((input) => !input.disabled)).toBe(true);
        expect(signInLabel().textContent).toBe("Start the Server When I Sign In");
        expect(signInDescription().textContent).toBe("Starts the Server.");
    });

    /** The tray's check item tells the page, which shows the new state with nothing to save. */
    it("shows a change made from the tray without leaving an edit to save", async () => {
        const {tauri, listeners} = shell({get_shell_settings: SHELL, shell_info: {platform: "windows"}});
        desktopSettings.installDesktopSettings(tauri);
        await vi.waitFor(() => expect(sections().hasAttribute("data-loaded")).toBe(true));
        expect(startAtLogon().checked).toBe(false);

        for (const handler of listeners.get("shell-settings-changed") || []) {
            handler({payload: {...SHELL, start_at_logon: true}});
        }

        expect(startAtLogon().checked).toBe(true);
        expect(saveButton().disabled).toBe(true);
    });

    it("reports a shell that could not be read at all", async () => {
        const {tauri} = shell({get_shell_settings: new Error("bridge closed")});

        desktopSettings.installDesktopSettings(tauri);

        await vi.waitFor(() => expect(machineNote().textContent).toContain("could not read this computer's settings"));
        expect(machineNote().classList.contains("callout--danger")).toBe(true);
        expect(machineNote().classList.contains("desktop-settings-note")).toBe(true);
        expect(sections().hasAttribute("data-loaded")).toBe(true);
        expect(windowSwitches().every((input) => input.disabled)).toBe(true);
    });

    it("reads the machine again on Try Again, and takes the note away", async () => {
        let broken = true;
        const {tauri} = shell({get_shell_settings: () => {
            if (broken) {
                throw new Error("bridge closed");
            }
            return SHELL;
        }});
        tauri.core.invoke = vi.fn((command) => new Promise((resolve, reject) => {
            if (command === "get_shell_settings" && broken) {
                reject(new Error("bridge closed"));
                return;
            }
            resolve(command === "get_shell_settings" ? SHELL : null);
        }));
        desktopSettings.installDesktopSettings(tauri);
        await vi.waitFor(() => expect(machineNote().querySelector("button")?.textContent).toBe("Try Again"));

        broken = false;
        machineNote().querySelector("button").click();

        await vi.waitFor(() => expect(windowSwitches().every((input) => !input.disabled)).toBe(true));
        expect(machineNote().textContent).toBe("");
    });
});

describe("editing and saving", () => {
    async function installed(answers) {
        const {tauri, invoke} = shell(answers);
        desktopSettings.installDesktopSettings(tauri);
        await vi.waitFor(() => expect(sections().hasAttribute("data-loaded")).toBe(true));
        invoke.mockClear();
        return invoke;
    }

    it("keeps edits local until Save is clicked", async () => {
        const invoke = await installed({
            get_shell_settings: SHELL,
            set_shell_settings: (args) => ({...SHELL, ...args}),
        });

        startAtLogon().checked = true;
        startAtLogon().dispatchEvent(new Event("change"));

        expect(invoke).not.toHaveBeenCalled();
        expect(saveButton().disabled).toBe(false);
    });

    /**
     * Leaving with unsaved edits asks first, as every other settings page does. The
     * shared guard in settings-form.js looks only at settings forms, and this page has none.
     */
    describe("leaving the page", () => {
        const leave = () => {
            const event = new Event("beforeunload", {cancelable: true});
            window.dispatchEvent(event);
            return event.defaultPrevented;
        };

        it("warns while an edit is unsaved, and not before it", async () => {
            await installed({get_shell_settings: SHELL});

            expect(leave()).toBe(false);
            startAtLogon().checked = true;
            startAtLogon().dispatchEvent(new Event("change"));
            expect(leave()).toBe(true);
        });

        it("stops warning once the edit is saved", async () => {
            const invoke = await installed({
                get_shell_settings: SHELL,
                set_shell_settings: (args) => ({...SHELL, ...args}),
            });

            startAtLogon().checked = true;
            startAtLogon().dispatchEvent(new Event("change"));
            saveButton().click();
            await vi.waitFor(() => expect(invoke).toHaveBeenCalledWith("set_shell_settings", expect.anything()));
            await vi.waitFor(() => expect(saveButton().disabled).toBe(true));

            expect(leave()).toBe(false);
        });

        it("stops warning once the edit is undone by hand", async () => {
            await installed({get_shell_settings: SHELL});

            startAtLogon().checked = true;
            startAtLogon().dispatchEvent(new Event("change"));
            startAtLogon().checked = false;
            startAtLogon().dispatchEvent(new Event("change"));

            expect(leave()).toBe(false);
        });

        it("does not warn for a window that manages nothing, where Save is off", async () => {
            await installed({get_shell_settings: {...SHELL, manages_this_machine: false}});

            startAtLogon().checked = true;
            startAtLogon().dispatchEvent(new Event("change"));

            expect(leave()).toBe(false);
        });

        it("stays quiet once its page has left the document", async () => {
            await installed({get_shell_settings: SHELL});
            startAtLogon().checked = true;
            startAtLogon().dispatchEvent(new Event("change"));

            document.body.innerHTML = "";

            expect(leave()).toBe(false);
        });
    });

    /** The three values are one machine-local record, so Save always sends all three. */
    it("sends the complete state when Save is clicked", async () => {
        const invoke = await installed({
            get_shell_settings: SHELL,
            set_shell_settings: (args) => ({...SHELL, ...args}),
        });

        startAtLogon().checked = true;
        startAtLogon().dispatchEvent(new Event("change"));
        saveButton().click();
        await vi.waitFor(() => expect(invoke).toHaveBeenCalledWith("set_shell_settings", expect.anything()));

        expect(invoke).toHaveBeenCalledWith("set_shell_settings", {keepInTray: true, stillRunningNotice: true, startAtLogon: true, titleBar: "app"});
        expect(saveButton().disabled).toBe(true);
    });

    /**
     * `start_at_logon` is the existence of a Startup shortcut, so the honest
     * answer to "did that work" is to look again. A page that echoed the click
     * would show a check mark for a shortcut that failed to write.
     */
    it("renders what came back, not what was clicked", async () => {
        const invoke = await installed({
            get_shell_settings: SHELL,
            // The shortcut could not be written: the shell reports it still off.
            set_shell_settings: {...SHELL, start_at_logon: false},
        });

        startAtLogon().checked = true;
        startAtLogon().dispatchEvent(new Event("change"));
        saveButton().click();
        await vi.waitFor(() => expect(invoke).toHaveBeenCalledWith("set_shell_settings", expect.anything()));

        expect(startAtLogon().checked).toBe(false);
    });

    it("confirms a write, and lets the note fade again", async () => {
        await installed({
            get_shell_settings: SHELL,
            set_shell_settings: (args) => ({...SHELL, ...args}),
        });

        keepInTray().checked = false;
        keepInTray().dispatchEvent(new Event("change"));
        saveButton().click();
        await vi.waitFor(() => expect(statusEl().textContent).toBe("Saved"));

        vi.advanceTimersByTime(2500);
        expect(statusEl().textContent).toBe("");
    });

    /** A later note must not be wiped by an earlier one's expiry. */
    it("does not clear a newer note when an older one times out", async () => {
        const invoke = await installed({
            get_shell_settings: SHELL,
            set_shell_settings: (args) => ({...SHELL, ...args}),
        });

        keepInTray().checked = false;
        keepInTray().dispatchEvent(new Event("change"));
        saveButton().click();
        await vi.waitFor(() => expect(statusEl().textContent).toBe("Saved"));
        vi.advanceTimersByTime(2400);
        statusEl().textContent = "Something newer";

        vi.advanceTimersByTime(200);

        expect(statusEl().textContent).toBe("Something newer");
        expect(invoke).toHaveBeenCalled();
    });

    /**
     * A refused write must not leave the page claiming the new state, so the
     * shell is re-read rather than the check mark left where the user put it.
     */
    it("re-reads the machine after a refused write instead of keeping the check mark", async () => {
        const invoke = await installed({
            get_shell_settings: SHELL,
            set_shell_settings: new Error("access denied"),
        });

        startAtLogon().checked = true;
        startAtLogon().dispatchEvent(new Event("change"));
        saveButton().click();
        await vi.waitFor(() => expect(toastModule.toast.error).toHaveBeenCalled());

        expect(invoke).toHaveBeenCalledWith("get_shell_settings");
        expect(startAtLogon().checked).toBe(false);
        expect(toastModule.toast.error.mock.calls[0][0]).toContain("That could not be changed.");
    });

    it("does not claim a save that was refused", async () => {
        await installed({get_shell_settings: SHELL, set_shell_settings: new Error("access denied")});

        keepInTray().checked = false;
        keepInTray().dispatchEvent(new Event("change"));
        saveButton().click();
        await vi.waitFor(() => expect(toastModule.toast.error).toHaveBeenCalled());

        expect(statusEl().textContent).toBe("");
    });

    it("Reset defaults changes the controls without saving them", async () => {
        const invoke = await installed({
            get_shell_settings: SHELL,
            set_shell_settings: (args) => ({...SHELL, ...args}),
        });

        expect(startAtLogon().checked).toBe(false);
        expect(resetButton().disabled).toBe(false);
        resetButton().click();
        await Promise.resolve();

        expect(startAtLogon().checked).toBe(true);
        expect(keepInTray().checked).toBe(true);
        expect(invoke).not.toHaveBeenCalled();
        expect(saveButton().disabled).toBe(false);
    });

    it("keeps the Desktop controls when reset confirmation is canceled", async () => {
        const confirm = await import("app/settings-defaults");
        vi.mocked(confirm.confirmDefaultsReset).mockResolvedValueOnce(false);
        await installed({get_shell_settings: SHELL});

        resetButton().click();
        await Promise.resolve();

        expect(startAtLogon().checked).toBe(false);
        expect(resetButton().disabled).toBe(false);
    });

    it("Reset defaults never enables Desktop startup for a service install", async () => {
        // The title bar choice differs from DEFAULTS here, so resetting changes something
        // and Save is expected to light up, proving the reset ran, even though startAtLogon
        // (a Window switch, which a service install never manages) must stay off.
        const invoke = await installed({
            get_shell_settings: {...SHELL, shape: "service", title_bar: "system"},
            set_shell_settings: (args) => ({...SHELL, shape: "service", ...args}),
        });

        resetButton().click();
        await Promise.resolve();

        expect(startAtLogon().checked).toBe(false);
        expect(invoke).not.toHaveBeenCalled();
        expect(saveButton().disabled).toBe(false);
    });

    /**
     * The notification's own button writes the key in another process, and the shell tells
     * the page. A page that kept the old check mark would save the notification back on.
     */
    it("round-trips the still-running notification and follows a change from the shell", async () => {
        const {tauri, invoke, listeners} = shell({
            get_shell_settings: SHELL,
            set_shell_settings: (args) => ({...SHELL, still_running_notice: args.stillRunningNotice}),
        });
        desktopSettings.installDesktopSettings(tauri);
        await vi.waitFor(() => expect(stillRunningNotice().checked).toBe(true));

        for (const handler of listeners.get("shell-settings-changed") || []) {
            handler({payload: {...SHELL, still_running_notice: false}});
        }
        expect(stillRunningNotice().checked).toBe(false);
        expect(saveButton().disabled).toBe(true);

        stillRunningNotice().checked = true;
        stillRunningNotice().dispatchEvent(new Event("change"));
        expect(saveButton().disabled).toBe(false);
        saveButton().click();

        await vi.waitFor(() => expect(invoke).toHaveBeenCalledWith(
            "set_shell_settings",
            {keepInTray: true, stillRunningNotice: true, startAtLogon: false, titleBar: "app"},
        ));
        expect(stillRunningNotice().checked).toBe(true);
    });

    it("round-trips the title bar and renders what the shell stored", async () => {
        const invoke = await installed({
            get_shell_settings: SHELL,
            set_shell_settings: (args) => ({...SHELL, title_bar: args.titleBar}),
        });
        const app = document.querySelector('input[name="desktop-title-bar"][value="app"]');
        const system = document.querySelector('input[name="desktop-title-bar"][value="system"]');
        await vi.waitFor(() => expect(app.checked).toBe(true));
        expect(saveButton().disabled).toBe(true);

        system.checked = true;
        app.checked = false;
        system.dispatchEvent(new Event("change"));
        expect(saveButton().disabled).toBe(false);
        saveButton().click();

        await vi.waitFor(() => expect(invoke).toHaveBeenCalledWith(
            "set_shell_settings",
            {keepInTray: true, stillRunningNotice: true, startAtLogon: false, titleBar: "system"},
        ));
        expect(system.checked).toBe(true);
        expect(saveButton().disabled).toBe(true);
    });

    it("resets the title bar to the app's own", async () => {
        await installed({get_shell_settings: {...SHELL, title_bar: "system"}});
        await vi.waitFor(() => expect(document.querySelector('input[name="desktop-title-bar"][value="system"]').checked).toBe(true));

        resetButton().click();
        await Promise.resolve();

        expect(document.querySelector('input[name="desktop-title-bar"][value="app"]').checked).toBe(true);
    });
});
