/**
 * Tests for your-apps.js: Settings → Desktop → Your Apps, the programs on this computer a
 * Default Apps rule can name.
 *
 * Mirrors: web/assets/js/app/your-apps.js
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/confirm", () => ({confirmAsk: vi.fn()}));

import {installActionDelegation} from "app/actions";
import {confirmAsk} from "app/confirm";
import {installDesktopShell, resetDesktopShellForTests} from "app/desktop-shell";
import {installYourApps, suggestedAppName} from "app/your-apps";

/** The frame `section-your-apps.php` renders, before the desktop app fills it. */
const FRAME = `<header>
    <div class="inline-status" data-your-apps-status></div>
    <button type="button" id="your-apps-add" data-action="your-apps.add" disabled>Add App…</button>
</header>
<div class="card" data-your-apps>
    <div role="list" aria-label="Your apps" data-your-apps-list></div>
    <div class="empty-state" data-your-apps-empty><span>Each computer names its own apps in Tabularr Desktop.</span></div>
</div>`;

/** A rule on the Default Apps card above, naming `name` through "One of Your Apps". */
function ruleNaming(name) {
    const rule = {id: "r1", group: "video", title: "Video", kind: "user_app", browser: "preview", app: name, isLast: false, opensNothing: false};
    return `<div id="opening-rules-settings"><div data-rule-item data-opening-rule='${JSON.stringify(rule)}'></div></div>`;
}

/** @type {{name: string, program: string, missing: boolean}[]} */
let apps = [];
/** @type {Array<[string, any]>} */
let calls = [];
/** @type {string | null} */
let picked = null;
/** @type {Record<string, (event: any) => void>} */
let listeners = {};

function fakeShell() {
    return {
        core: {
            invoke: (command, args) => {
                calls.push([command, args]);
                switch (command) {
                    case "list_user_apps":
                        return Promise.resolve(apps.map((app) => ({...app})));
                    case "pick_user_app_program":
                        return Promise.resolve(picked);
                    case "add_user_app":
                        apps = [...apps.filter((app) => app.name !== args.name), {name: args.name, program: args.program, missing: false}];
                        return Promise.resolve(null);
                    case "remove_user_app":
                        apps = apps.filter((app) => app.name !== args.name);
                        return Promise.resolve(null);
                    default:
                        return Promise.resolve(null);
                }
            },
        },
        event: {
            listen: (event, handler) => {
                listeners[event] = handler;
                return Promise.resolve(() => {});
            },
        },
    };
}

/** Puts the frame on the page and fills it, as main.js does once the shell is known. */
async function mount(extra = "") {
    document.body.innerHTML = extra + FRAME;
    installYourApps();
    await new Promise((resolve) => setTimeout(resolve, 0));
}

function rows() {
    return [...document.querySelectorAll("[data-your-app]")].map((row) => row.getAttribute("data-your-app"));
}

beforeAll(() => {
    installActionDelegation();
});

beforeEach(() => {
    apps = [];
    calls = [];
    picked = null;
    listeners = {};
    vi.mocked(confirmAsk).mockReset();
    resetDesktopShellForTests();
});

afterEach(() => {
    resetDesktopShellForTests();
    document.body.innerHTML = "";
});

describe("suggestedAppName()", () => {
    it("offers the program's file name without its extension", () => {
        expect(suggestedAppName("C:\\Program Files\\VideoLAN\\VLC\\vlc.exe")).toBe("Vlc");
        expect(suggestedAppName("/usr/bin/mousepad")).toBe("Mousepad");
        expect(suggestedAppName("/Applications/IINA.app")).toBe("IINA");
        expect(suggestedAppName("C:\\Tools\\MediaInfo.exe")).toBe("MediaInfo");
        expect(suggestedAppName("/usr/bin/AC\\DC.sh")).toBe("AC\\DC");
    });
});

describe("Your Apps in a browser tab", () => {
    it("leaves the frame alone, with Add App disabled", async () => {
        await mount();
        expect(installYourApps()).toBe(false);

        expect(document.getElementById("your-apps-add")?.hasAttribute("disabled")).toBe(true);
        expect(document.querySelector("[data-your-apps-empty]")?.textContent).toContain("Each computer names its own apps");
        expect(rows()).toEqual([]);
    });
});

describe("Your Apps in the desktop app", () => {
    beforeEach(() => {
        installDesktopShell(fakeShell());
    });

    it("lists each app with its program and enables Add App", async () => {
        apps = [{name: "Notepad", program: "C:\\Windows\\notepad.exe", missing: false}];
        await mount();

        await vi.waitFor(() => expect(rows()).toEqual(["Notepad"]));
        expect(document.querySelector("[data-your-app='Notepad']")?.textContent).toContain("C:\\Windows\\notepad.exe");
        expect(document.getElementById("your-apps-add")?.hasAttribute("disabled")).toBe(false);
        expect(document.querySelector("[data-your-apps-empty]")?.hasAttribute("hidden")).toBe(true);
    });

    it("says plainly when an app's program is no longer on this computer", async () => {
        apps = [{name: "VLC", program: "C:\\Gone\\vlc.exe", missing: true}];
        await mount();

        await vi.waitFor(() => expect(rows()).toEqual(["VLC"]));
        expect(document.querySelector("[data-your-app='VLC'] .inline-status--warning")?.textContent)
            .toContain("This program is no longer on this computer.");
    });

    it("says how to start when no app is named yet", async () => {
        await mount();

        await vi.waitFor(() => expect(document.querySelector("[data-your-apps-empty]")?.textContent)
            .toContain("No apps are named on this computer yet."));
        expect(document.querySelector("[data-your-apps-empty]")?.hasAttribute("hidden")).toBe(false);
    });

    it("adds an app: picks the program, then names it, refusing a name already used", async () => {
        apps = [{name: "Notepad", program: "C:\\Windows\\notepad.exe", missing: false}];
        picked = "C:\\Tools\\mpv.exe";
        vi.mocked(confirmAsk).mockImplementation(async (options) => {
            await expect(options.task.submit("r", {inputValue: "Notepad"})).resolves.toEqual({
                ok: false,
                error: "An app named \u2068Notepad\u2069 is already on this computer. Use its Change Program instead.",
            });
            await expect(options.task.submit("r", {inputValue: "  "})).resolves.toEqual({ok: false, error: "An app needs a name."});
            await expect(options.task.submit("r", {inputValue: " MPV "})).resolves.toEqual({ok: true});
            return {confirmed: true, choice: "ok", checkboxChecked: false, toggles: {}, inputValue: " MPV "};
        });
        await mount();

        document.getElementById("your-apps-add")?.click();

        await vi.waitFor(() => expect(rows()).toEqual(["Notepad", "MPV"]));
        const options = vi.mocked(confirmAsk).mock.calls[0][0];
        expect(options.title).toBe("Add App");
        expect(options.detail).toBe("C:\\Tools\\mpv.exe");
        expect(options.input).toEqual({label: "App Name", value: "Mpv"});
        expect(calls).toContainEqual(["add_user_app", {name: "MPV", program: "C:\\Tools\\mpv.exe"}]);
        expect(document.querySelector("[data-your-apps-status]")?.textContent).toContain("Added MPV.");
    });

    it("asks nothing when the file dialog is canceled", async () => {
        picked = null;
        await mount();

        document.getElementById("your-apps-add")?.click();
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(confirmAsk).not.toHaveBeenCalled();
        expect(calls.map(([command]) => command)).not.toContain("add_user_app");
    });

    it("changes an app's program under the same name, so every rule naming it keeps it", async () => {
        apps = [{name: "VLC", program: "C:\\Old\\vlc.exe", missing: true}];
        picked = "C:\\New\\vlc.exe";
        await mount();
        await vi.waitFor(() => expect(rows()).toEqual(["VLC"]));

        /** @type {HTMLElement} */ (document.querySelector("[data-your-app='VLC'] [data-action='your-apps.change']")).click();

        await vi.waitFor(() => expect(calls).toContainEqual(["add_user_app", {name: "VLC", program: "C:\\New\\vlc.exe"}]));
        await vi.waitFor(() => expect(document.querySelector("[data-your-app='VLC'] .inline-status--warning")).toBeNull());
    });

    it("removes an app no rule names without asking", async () => {
        apps = [{name: "VLC", program: "C:\\vlc.exe", missing: false}];
        await mount();
        await vi.waitFor(() => expect(rows()).toEqual(["VLC"]));

        /** @type {HTMLElement} */ (document.querySelector("[data-your-app='VLC'] [data-action='your-apps.remove']")).click();

        await vi.waitFor(() => expect(rows()).toEqual([]));
        expect(confirmAsk).not.toHaveBeenCalled();
        expect(calls).toContainEqual(["remove_user_app", {name: "VLC"}]);
    });

    it("asks first when a rule names the app, and keeps it on Cancel", async () => {
        apps = [{name: "VLC", program: "C:\\vlc.exe", missing: false}];
        vi.mocked(confirmAsk).mockResolvedValue({confirmed: false, choice: "cancel", checkboxChecked: false, toggles: {}, inputValue: ""});
        await mount(ruleNaming("VLC"));
        await vi.waitFor(() => expect(rows()).toEqual(["VLC"]));

        /** @type {HTMLElement} */ (document.querySelector("[data-your-app='VLC'] [data-action='your-apps.remove']")).click();

        await vi.waitFor(() => expect(confirmAsk).toHaveBeenCalled());
        expect(vi.mocked(confirmAsk).mock.calls[0][0].message).toBe(
            "1 rule opens files with \u2068VLC\u2069. On this computer those files open with the browser choice instead, until an app named \u2068VLC\u2069 is added again.",
        );
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(calls.map(([command]) => command)).not.toContain("remove_user_app");
        expect(rows()).toEqual(["VLC"]);
    });

    it("says in the list's place that the apps could not be read, and reads them again on Try Again", async () => {
        let broken = true;
        resetDesktopShellForTests();
        const working = fakeShell();
        installDesktopShell({...working, core: {invoke: (command, args) => (broken && command === "list_user_apps"
            ? Promise.reject(new Error("settings file locked"))
            : working.core.invoke(command, args))}});
        apps = [{name: "VLC", program: "C:\\vlc.exe", missing: false}];
        await mount();

        await vi.waitFor(() => expect(document.querySelector("[data-your-apps-list] [role='alert']")?.textContent)
            .toContain("This computer's apps could not be read. settings file locked"));

        broken = false;
        /** @type {HTMLElement} */ (document.querySelector("[data-action='your-apps.retry']")).click();

        await vi.waitFor(() => expect(rows()).toEqual(["VLC"]));
    });

    it("redraws when another window adds an app", async () => {
        await mount();

        listeners["user-apps-changed"]({payload: [{name: "MPV", program: "/usr/bin/mpv", missing: false}]});

        expect(rows()).toEqual(["MPV"]);
    });
});
