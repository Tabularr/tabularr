import {initSettingsDirectoryPickers} from "app/settings-directory-picker";

function render(value = "", defaultDirectory = "") {
    document.body.innerHTML = `
        <div class="control-join settings-directory-control" data-directory-control>
            <div class="control-affix" title="${defaultDirectory}">
                <input type="text" name="trash_dir" value="${value}">
            </div>
            <button type="button" data-directory-picker hidden>Choose</button>
        </div>`;
}

function pickerHtml(parent = "D:/Old") {
    return `
        <div data-folder-picker data-multi="0" data-target="" data-picker-id=""
             data-scope="server" data-select-current="1">
            <div data-fp-level>
                <div data-fp-breadcrumb><span class="is-current">Data</span></div>
                <div data-fp-rows data-parent-path="${parent}">
                    <div data-fp-folder data-path="D:/New" data-name="New">
                        <button type="button" data-fp-checkbox>Choose</button>
                        <button type="button" data-fp-enter>Open New</button>
                    </div>
                </div>
            </div>
            <div data-fp-footer>
                <span data-fp-count></span>
                <button type="button" data-fp-select-all hidden>Select All</button>
                <button type="button" data-fp-select-current>Choose This Folder</button>
            </div>
        </div>`;
}

function escape() {
    return new KeyboardEvent("keydown", {key: "Escape", bubbles: true, cancelable: true});
}

async function openBrowserPicker() {
    initSettingsDirectoryPickers(null);
    document.querySelector("[data-directory-picker]").click();
    await vi.waitFor(() => expect(document.querySelector("[data-fp-select-current]")).not.toBeNull());

    return document.querySelector(".settings-directory-picker-layer");
}

describe("settings-directory-picker", () => {
    it("uses the outside-libraries scope through the server picker even in the desktop shell", async () => {
        render();
        document.querySelector('[data-directory-picker]').dataset.directoryScope = 'outside-libraries';
        const invoke = vi.fn();
        initSettingsDirectoryPickers({core: {invoke}});
        document.querySelector('[data-directory-picker]').click();
        await vi.waitFor(() => expect(globalThis.fetch).toHaveBeenCalledTimes(1));
        expect(globalThis.fetch.mock.calls[0][0]).toContain('scope=outside-libraries');
        expect(invoke).not.toHaveBeenCalled();
    });
    beforeEach(() => {
        render();
        vi.stubGlobal("fetch", vi.fn(() => Promise.resolve({
            ok: true,
            status: 200,
            text: () => Promise.resolve(pickerHtml()),
        })));
    });

    afterEach(() => {
        document.body.innerHTML = "";
        vi.unstubAllGlobals();
        delete window.matchMedia;
    });

    it("opens the shared server picker in a browser tab", async () => {
        render("D:/Old", "C:/Default");
        const input = document.querySelector("input");
        const onInput = vi.fn();
        const onChange = vi.fn();
        input.addEventListener("input", onInput);
        input.addEventListener("change", onChange);

        expect(initSettingsDirectoryPickers(null)).toBe(true);
        const button = document.querySelector("[data-directory-picker]");
        expect(button.hidden).toBe(false);
        expect(document.querySelector(".control-join").classList.contains("has-end")).toBe(true);

        button.click();
        await vi.waitFor(() => expect(globalThis.fetch).toHaveBeenCalledTimes(1));
        const url = globalThis.fetch.mock.calls[0][0];
        expect(url).toContain("scope=server");
        expect(url).toContain("initial=D%3A%2FOld");
        expect(url).toContain("select_current=1");

        await vi.waitFor(() => expect(document.querySelector("[data-fp-select-current]")).not.toBeNull());
        document.querySelector("[data-fp-select-current]").click();

        expect(input.value).toBe("D:/Old");
        expect(onInput).toHaveBeenCalledTimes(1);
        expect(onChange).toHaveBeenCalledTimes(1);
        expect(document.querySelector(".settings-directory-picker-layer").hidden).toBe(true);
    });

    it("uses the resolved default as the browser starting directory for a blank field", async () => {
        render("", "C:/Data/backups");
        initSettingsDirectoryPickers(null);

        document.querySelector("[data-directory-picker]").click();

        await vi.waitFor(() => expect(globalThis.fetch).toHaveBeenCalledTimes(1));
        expect(globalThis.fetch.mock.calls[0][0]).toContain("initial=C%3A%2FData%2Fbackups");
        expect(document.querySelector("input").value).toBe("");
    });

    it("opens above a modal dialog that holds the trigger, and at popover height elsewhere", async () => {
        const layer = await openBrowserPicker();
        expect(layer.style.zIndex).toBe("var(--z-popover)");

        document.body.innerHTML = "";
        render();
        document.body.innerHTML = `<div role="dialog" aria-modal="true">${document.body.innerHTML}</div>`;
        const modalLayer = await openBrowserPicker();

        expect(modalLayer.style.zIndex).toBe("calc(var(--z-modal) + 1)");
    });

    it("draws the anchored form as a flush popover under the dialog header", async () => {
        const layer = await openBrowserPicker();

        expect([...layer.classList]).toEqual(expect.arrayContaining(["popover", "popover--flush", "popover--fixed"]));
        expect(layer.classList.contains("modal-backdrop")).toBe(false);
        expect(layer.querySelector("[data-settings-directory-dialog]").classList.contains("modal-content")).toBe(false);
        expect(layer.querySelector(".modal-header .modal-title").textContent).toBe("Choose a Directory");

        layer.querySelector(".modal-close").click();

        expect(layer.hidden).toBe(true);
        expect(document.querySelector("[data-directory-picker]").getAttribute("aria-expanded")).toBe("false");
    });

    it("uses a modal presentation at the narrow breakpoint", () => {
        window.matchMedia = vi.fn(() => ({matches: true}));
        initSettingsDirectoryPickers(null);

        document.querySelector("[data-directory-picker]").click();

        const layer = document.querySelector(".settings-directory-picker-layer");
        expect(layer.classList.contains("modal-backdrop")).toBe(true);
        expect(layer.classList.contains("popover")).toBe(false);
        expect(layer.querySelector("[data-settings-directory-dialog]").classList.contains("modal-content")).toBe(true);
    });

    it("starts the desktop chooser at the configured directory and reports the selection as an edit", async () => {
        render("D:/Old", "C:/Default");
        const invoke = vi.fn().mockResolvedValue("D:\\Media Trash");
        const input = document.querySelector("input");
        const onInput = vi.fn();
        const onChange = vi.fn();
        input.addEventListener("input", onInput);
        input.addEventListener("change", onChange);

        expect(initSettingsDirectoryPickers({core: {invoke}})).toBe(true);
        const button = document.querySelector("[data-directory-picker]");
        button.click();

        await vi.waitFor(() => expect(invoke).toHaveBeenCalledWith("pick_directory", {
            initialDirectory: "D:/Old",
        }));
        await vi.waitFor(() => expect(input.value).toBe("D:\\Media Trash"));
        expect(onInput).toHaveBeenCalledTimes(1);
        expect(onChange).toHaveBeenCalledTimes(1);
        expect(button.disabled).toBe(false);
    });

    it("wires each button once when initialization repeats", () => {
        const invoke = vi.fn().mockResolvedValue(null);
        const tauri = {core: {invoke}};

        expect(initSettingsDirectoryPickers(tauri)).toBe(true);
        expect(initSettingsDirectoryPickers(tauri)).toBe(false);
        document.querySelector("[data-directory-picker]").click();

        expect(invoke).toHaveBeenCalledTimes(1);
    });
    it("asks for the library-path scope a trigger names, and keeps the desktop chooser for it", async () => {
        document.querySelector("[data-directory-picker]").dataset.directoryScope = "library-path";
        initSettingsDirectoryPickers(null);
        document.querySelector("[data-directory-picker]").click();

        await vi.waitFor(() => expect(globalThis.fetch).toHaveBeenCalledTimes(1));
        expect(globalThis.fetch.mock.calls[0][0]).toContain("scope=library-path");

        render();
        document.querySelector("[data-directory-picker]").dataset.directoryScope = "library-path";
        const invoke = vi.fn().mockResolvedValue(null);
        initSettingsDirectoryPickers({core: {invoke}});
        document.querySelector("[data-directory-picker]").click();

        await vi.waitFor(() => expect(invoke).toHaveBeenCalledWith("pick_directory", {initialDirectory: null}));
    });

    it("opens below the trigger with the two right edges in line, as a menu does", async () => {
        const width = vi.spyOn(HTMLElement.prototype, "offsetWidth", "get").mockImplementation(function () {
            return this.classList.contains("settings-directory-picker-layer") ? 360 : 0;
        });
        vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function () {
            return this.matches("[data-directory-picker]")
                ? /** @type {DOMRect} */ ({left: 600, right: 640, top: 100, bottom: 132, width: 40, height: 32})
                : /** @type {DOMRect} */ ({left: 0, right: 0, top: 0, bottom: 0, width: 0, height: 0});
        });

        try {
            const layer = await openBrowserPicker();

            expect(layer.style.left).toBe(`${640 - 360}px`);
            expect(layer.style.top).toBe(`${132 + 4}px`);
        } finally {
            vi.restoreAllMocks();
            width.mockRestore();
        }
    });

    it("leaves the picker open when a surface opened inside it takes Escape", async () => {
        const layer = await openBrowserPicker();
        const inner = layer.querySelector("[data-fp-enter]");
        // Stands in for a combobox menu opened in the picker body, which is a layer above it.
        const {pushLayer} = await import("app/escape-layers");
        const dismissInner = vi.fn();
        const innerLayer = pushLayer({element: inner, dismiss: () => {
            dismissInner();
            innerLayer.release();
        }});

        inner.dispatchEvent(escape());

        expect(dismissInner).toHaveBeenCalledTimes(1);
        expect(layer.hidden).toBe(false);
    });

    it("closes the picker alone and leaves the surface around it standing", async () => {
        const layer = await openBrowserPicker();
        // Stands in for the page-wide Escape fallthrough in global-events.js, which listens
        // on `document` and registers after this module does.
        const fallthrough = vi.fn();
        document.addEventListener("keydown", fallthrough);

        try {
            layer.querySelector(".modal-close").dispatchEvent(escape());

            expect(layer.hidden).toBe(true);
            expect(fallthrough).not.toHaveBeenCalled();

            // A closed picker owns nothing, so the next press goes where it was going.
            document.body.dispatchEvent(escape());
            expect(fallthrough).toHaveBeenCalledTimes(1);
        } finally {
            document.removeEventListener("keydown", fallthrough);
        }
    });
});
