import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from "vitest";
import {initKeyboardSettings} from "app/settings-keyboard";
import {registerShortcut} from "app/shortcuts";
import {installShippedShortcuts, KEYBOARD_SHORTCUTS} from "./support/keyboard-shortcuts-fixture.js";

/**
 * Settings → Keyboard: the capture popover, and the saved list taking effect in this tab.
 *
 * The server is absent. `fetch` answers the key check the way `/settings/keyboard/check`
 * does, and `htmx.ajax` records the save. The page renders once and the module binds once,
 * because it listens on `document`, so each test starts from a closed popover.
 */
describe("keyboard settings", () => {
    /** @param {Record<string, string[]>} bindings */
    function list(bindings) {
        return `
            <div id="keyboard-shortcuts" data-keyboard-bindings='${JSON.stringify(bindings)}'>
                <div class="settings-row keyboard-row" data-keyboard-command="search.focus" data-keyboard-label="Search">
                    <button type="button" data-keyboard-change>Change</button>
                </div>
            </div>`;
    }

    const popover = () => /** @type {HTMLElement} */ (document.getElementById("keyboard-capture"));
    const field = () => /** @type {HTMLElement} */ (document.querySelector("[data-keyboard-capture-field]"));
    const save = () => /** @type {HTMLButtonElement} */ (document.querySelector("[data-keyboard-capture-save]"));
    const change = () => /** @type {HTMLElement} */ (document.querySelector("[data-keyboard-change]"));
    const caps = () => Array.from(document.querySelectorAll("[data-keyboard-capture-keys] kbd")).map((kbd) => kbd.textContent);

    /** @param {Record<string, unknown>} answer */
    function answer(answer) {
        globalThis.fetch = vi.fn(async () => new Response(JSON.stringify({ok: true, ...answer}), {status: 200}));
    }

    /** @param {Partial<KeyboardEventInit>} init @param {EventTarget} [target] */
    function press(init, target) {
        const event = new KeyboardEvent("keydown", {bubbles: true, cancelable: true, ...init});
        (target || field()).dispatchEvent(event);
        return event;
    }

    /** Lets the check's fetch and its JSON body settle. */
    async function settle() {
        for (let i = 0; i < 5; i++) {
            await Promise.resolve();
        }
        await new Promise((resolve) => setTimeout(resolve, 0));
    }

    beforeAll(() => {
        document.body.innerHTML = `
            <div class="settings-page">
                <div class="settings-page-main">${list(KEYBOARD_SHORTCUTS)}</div>
                <div id="keyboard-capture" class="popover" hidden>
                    <p>Press the new key for <strong data-keyboard-capture-label></strong></p>
                    <div tabindex="0" data-keyboard-capture-field><span data-keyboard-capture-keys></span></div>
                    <div data-keyboard-capture-refusal></div>
                    <div data-keyboard-capture-warning></div>
                    <div data-keyboard-capture-moves></div>
                    <button type="button" data-keyboard-capture-unbind>Remove Key</button>
                    <button type="button" data-keyboard-capture-cancel>Cancel</button>
                    <button type="button" data-keyboard-capture-save disabled>Save</button>
                </div>
            </div>`;
        installShippedShortcuts();
        initKeyboardSettings();
    });

    beforeEach(() => {
        window.htmx = /** @type {any} */ ({ajax: vi.fn()});
    });

    afterEach(() => {
        if (!popover().hidden) {
            document.querySelector("[data-keyboard-capture-cancel]")?.dispatchEvent(new MouseEvent("click", {bubbles: true}));
        }
        vi.restoreAllMocks();
    });

    it("opens under Change with the command's name and the caret in the field", () => {
        change().click();

        expect(popover().hidden).toBe(false);
        expect(document.querySelector("[data-keyboard-capture-label]")?.textContent).toBe("Search");
        expect(document.activeElement).toBe(field());
        expect(save().disabled).toBe(true);
    });

    it("records the pressed key, shows its caps and names the command it moves from", async () => {
        answer({chord: "Ctrl+C", keys: ["Ctrl", "C"], refusal: null, warning: null, moves: "Ctrl+C runs Copy Files. Saving moves it to Search."});
        change().click();

        const event = press({key: "c", ctrlKey: true});
        await settle();

        expect(event.defaultPrevented).toBe(true);
        const url = String(vi.mocked(globalThis.fetch).mock.calls[0]?.[0]);
        expect(url).toContain("/settings/keyboard/check?");
        expect(new URLSearchParams(url.split("?")[1]).get("chord")).toBe("Ctrl+C");
        expect(new URLSearchParams(url.split("?")[1]).get("command")).toBe("search.focus");
        expect(caps()).toEqual(["Ctrl", "C"]);
        expect(document.querySelector("[data-keyboard-capture-moves]")?.textContent).toContain("moves it to Search");
        expect(save().disabled).toBe(false);
    });

    it("keeps the pressed key from every shortcut while recording", async () => {
        answer({chord: "/", keys: ["/"], refusal: null, warning: null, moves: null});
        const run = vi.fn(() => true);
        registerShortcut("search.focus", "keyboard-settings-test", {run, whileEditing: true, overSurfaces: true});
        change().click();

        press({key: "/"});
        await settle();

        expect(run).not.toHaveBeenCalled();
    });

    it("shows the pressed key before the server answers", () => {
        globalThis.fetch = vi.fn(() => new Promise(() => {}));
        change().click();

        press({key: "+", ctrlKey: true, shiftKey: true});

        expect(caps()).toEqual(["Ctrl", "+"]);
        expect(save().disabled).toBe(true);
    });

    it("leaves Save off for a refused key and says why", async () => {
        answer({chord: "Ctrl+W", keys: ["Ctrl", "W"], refusal: "A browser keeps Ctrl+W for Close Tab.", warning: null, moves: null});
        change().click();

        press({key: "w", ctrlKey: true});
        await settle();

        expect(save().disabled).toBe(true);
        expect(document.querySelector("[data-keyboard-capture-refusal]")?.textContent).toContain("Close Tab");
    });

    it("leaves Tab to move the focus", () => {
        globalThis.fetch = vi.fn();
        change().click();

        const event = press({key: "Tab"});

        expect(event.defaultPrevented).toBe(false);
        expect(globalThis.fetch).not.toHaveBeenCalled();
    });

    it("saves the checked key through the list endpoint and closes", async () => {
        answer({chord: "Ctrl+K", keys: ["Ctrl", "K"], refusal: null, warning: null, moves: null});
        change().click();
        press({key: "k", ctrlKey: true});
        await settle();

        save().click();

        const [method, url, context] = vi.mocked(window.htmx.ajax).mock.calls[0] || [];
        expect(method).toBe("POST");
        expect(url).toBe("/settings/keyboard/bindings");
        expect(context.target).toBe(document.getElementById("keyboard-shortcuts"));
        expect(context.values).toMatchObject({change: "assign", command: "search.focus", chord: "Ctrl+K"});
        expect(popover().hidden).toBe(true);
    });

    it("removes the key with Remove Key", () => {
        change().click();

        document.querySelector("[data-keyboard-capture-unbind]")?.dispatchEvent(new MouseEvent("click", {bubbles: true}));

        expect(vi.mocked(window.htmx.ajax).mock.calls[0]?.[2].values).toMatchObject({change: "unbind", command: "search.focus"});
    });

    it("closes on Escape and gives the focus back to Change", () => {
        change().click();

        press({key: "Escape"});

        expect(popover().hidden).toBe(true);
        expect(document.activeElement).toBe(change());
    });

    it("hands a swapped list's bindings to app/shortcuts at once", () => {
        const run = vi.fn(() => true);
        installShippedShortcuts();
        registerShortcut("search.focus", "keyboard-settings-test", {run});

        document.getElementById("keyboard-shortcuts")?.replaceWith(
            Object.assign(document.createElement("template"), {innerHTML: list({...KEYBOARD_SHORTCUTS, "search.focus": ["F2"]})}).content,
        );
        document.dispatchEvent(new Event("htmx:afterSettle"));
        press({key: "F2"}, document.body);

        expect(run).toHaveBeenCalledTimes(1);
    });
});
