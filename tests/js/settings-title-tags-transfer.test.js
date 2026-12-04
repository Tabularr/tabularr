/**
 * The Export and Import dialogs of the Title Tags page.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/clipboard", () => ({copyText: vi.fn()}));

/** @type {any} */ let combobox;
/** @type {any} */ let clipboard;
/** @type {any} */ let transfer;

const TAGS = [
    {id: 7, label: "Anime", color: "", icon: "", archived: false},
    {id: 8, label: "Kids", color: "", icon: "", archived: false},
    {id: 9, label: "Retired", color: "", icon: "", archived: true},
];

const EXPORT_MODAL = `
<div id="ttag-export-modal" class="modal-backdrop" hidden>
  <div id="ttag-export-scope"></div>
  <div class="field" id="ttag-export-tags-field" hidden><div id="ttag-export-tags"></div></div>
  <textarea id="ttag-export-json"></textarea>
  <button type="button" id="ttag-export-copy"></button>
  <button type="button" id="ttag-export-download"></button>
  <div class="inline-status" data-ttag-message></div>
</div>
<button data-ttag-export>Export</button>`;

const IMPORT_MODAL = `
<div id="ttag-import-modal" class="modal-backdrop" data-most-bytes="2097152" hidden>
  <form id="ttag-import-form" data-ttag-modal-form>
    <button type="button" id="ttag-import-choose-file">Load from file…</button>
    <span class="field-help" id="ttag-import-file-name"></span>
    <input type="file" id="ttag-import-file" hidden>
    <textarea id="ttag-import-json" name="config_json"></textarea>
    <div class="inline-status" data-ttag-message></div>
  </form>
</div>
<button data-ttag-import>Import</button>`;

async function load() {
    vi.resetModules();
    document.body.replaceWith(document.createElement("body"));
    combobox = await import("app/combobox");
    clipboard = await import("app/clipboard");
    transfer = await import("app/settings-title-tags-transfer");
}

/**
 * A fetch that answers the options route with the tags and every export with `exportBody`,
 * or with the answers `exportAnswers` hands back one at a time.
 */
function stubFetch(exportBody, exportOk) {
    global.fetch = vi.fn((url) => {
        if (String(url).startsWith("/ui/tags/options")) {
            return Promise.resolve({ok: true, json: () => Promise.resolve({tags: TAGS, columns: [], styles: []})});
        }
        return Promise.resolve({ok: exportOk !== false, json: () => Promise.resolve(JSON.parse(exportBody))});
    });
}

function exportCalls() {
    return global.fetch.mock.calls.map((call) => call[0]).filter((url) => String(url).startsWith("/ui/tags/export"));
}

function page(html) {
    document.body.innerHTML = html;
    if (document.getElementById("ttag-export-scope")) {
        combobox.createComboBox({
            container: document.getElementById("ttag-export-scope"),
            options: [{value: "all", label: "Everything"}, {value: "selected", label: "Only the tags I pick"}],
            selectedValue: "all",
            registryId: "ttag-export-scope",
            name: "scope",
        });
    }
    transfer.initTitleTagTransfer();
}

async function offeredTags(hostId) {
    const input = document.querySelector(`#${hostId} .token-field-text`);
    input.value = "";
    input.focus();
    input.dispatchEvent(new Event("input", {bubbles: true}));
    // A field already focused asks its library again after a pause.
    await new Promise((resolve) => setTimeout(resolve, 250));
    const panel = document.querySelector(`#${hostId} .token-field-menu`);

    return panel && !panel.hidden ? Array.from(panel.querySelectorAll("[role='option'] .menu-item-label"), (item) => item.textContent) : [];
}

async function pickTag(hostId, label) {
    const input = document.querySelector(`#${hostId} .token-field-text`);
    input.value = label;
    input.focus();
    input.dispatchEvent(new Event("input", {bubbles: true}));
    await new Promise((resolve) => setTimeout(resolve, 250));
    const row = Array.from(document.querySelectorAll(`#${hostId} .token-field-menu [role='option']`))
        .find((option) => option.querySelector(".menu-item-label")?.textContent === label);
    row.dispatchEvent(new MouseEvent("mousedown", {bubbles: true, cancelable: true}));
}

beforeEach(async () => {
    await load();
    stubFetch('{"tags":[]}');
});

afterEach(() => {
    vi.clearAllMocks();
});

describe("export", () => {
    /** The dialog shows the file it hands over, indented, since the route answers compact JSON. */
    it("shows the whole configuration, indented to be read", async () => {
        page(EXPORT_MODAL);

        document.querySelector("[data-ttag-export]").click();

        await vi.waitFor(() => expect(document.getElementById("ttag-export-json").value).toBe('{\n  "tags": []\n}'));
        expect(exportCalls()).toEqual(["/ui/tags/export"]);
    });

    it("offers archived tags, because the file is a record", async () => {
        page(EXPORT_MODAL);
        document.querySelector("[data-ttag-export]").click();
        await vi.waitFor(() => expect(document.querySelector("#ttag-export-tags .token-field-text")).not.toBeNull());

        expect(await offeredTags("ttag-export-tags")).toEqual(["Anime", "Kids", "Retired"]);
    });

    it("exports one tag when a row's menu asks", async () => {
        page(EXPORT_MODAL);

        await transfer.openExportDialog([7]);

        expect(document.getElementById("ttag-export-tags-field").hidden).toBe(false);
        expect(exportCalls()).toEqual(["/ui/tags/export?tag_ids=7"]);
    });

    it("refuses a scoped export with no tag picked", async () => {
        page(EXPORT_MODAL);
        document.querySelector("[data-ttag-export]").click();
        await vi.waitFor(() => expect(document.getElementById("ttag-export-json").value).not.toBe(""));

        combobox.getCombobox("ttag-export-scope").setValue("selected");

        await vi.waitFor(() => expect(document.querySelector("[data-ttag-message]").textContent).toBe("Pick at least one tag."));
        expect(exportCalls()).toHaveLength(1);
        expect(document.getElementById("ttag-export-json").value).toBe("");
    });

    /** Download saves the server's own file rather than the text box. */
    it("downloads through the route with the scope on show", async () => {
        const realLocation = window.location;
        Object.defineProperty(window, "location", {configurable: true, value: {href: ""}});
        try {
            page(EXPORT_MODAL);
            await transfer.openExportDialog([]);

            document.getElementById("ttag-export-download").click();
            expect(window.location.href).toBe("/ui/tags/export?download=1");

            combobox.getCombobox("ttag-export-scope").setValue("selected");
            await pickTag("ttag-export-tags", "Anime");
            document.getElementById("ttag-export-download").click();
            expect(window.location.href).toBe("/ui/tags/export?tag_ids=7&download=1");
        } finally {
            Object.defineProperty(window, "location", {configurable: true, value: realLocation});
        }
    });

    it("says when the clipboard refused the copy", async () => {
        page(EXPORT_MODAL);
        clipboard.copyText.mockResolvedValue(false);
        await transfer.openExportDialog([]);

        document.getElementById("ttag-export-copy").click();

        await vi.waitFor(() => expect(document.querySelector("[data-ttag-message]").textContent)
            .toBe("Could not copy. Select the text and copy it by hand."));
    });

    it("shows the route's reason when it refuses the export", async () => {
        stubFetch(JSON.stringify({ok: false, error: "Export is disabled."}), false);
        page(EXPORT_MODAL);

        await transfer.openExportDialog([]);

        expect(document.querySelector("[data-ttag-message]").textContent).toBe("Export is disabled.");
        expect(document.getElementById("ttag-export-json").value).toBe("");
    });

    /** Answers come back out of order, and only the latest scope's may fill the dialog. */
    it("shows the answer for the tags now picked, whichever request answers last", async () => {
        const pending = [];
        global.fetch = vi.fn((url) => {
            if (String(url).startsWith("/ui/tags/options")) {
                return Promise.resolve({ok: true, json: () => Promise.resolve({tags: TAGS, columns: [], styles: []})});
            }
            return new Promise((resolve) => pending.push((body) => resolve({ok: true, json: () => Promise.resolve(JSON.parse(body))})));
        });
        page(EXPORT_MODAL);
        void transfer.openExportDialog([7]);
        await vi.waitFor(() => expect(pending).toHaveLength(1));

        await pickTag("ttag-export-tags", "Kids");
        await vi.waitFor(() => expect(pending).toHaveLength(2));
        pending[1]('{"tags":[{"id":7},{"id":8}]}');
        await new Promise((resolve) => setTimeout(resolve, 0));
        pending[0]('{"tags":[{"id":7}]}');
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(JSON.parse(document.getElementById("ttag-export-json").value).tags).toEqual([{id: 7}, {id: 8}]);
        expect(exportCalls().at(-1)).toBe("/ui/tags/export?tag_ids=7%2C8");
    });
});

describe("import", () => {
    function pick(file) {
        const picker = document.getElementById("ttag-import-file");
        Object.defineProperty(picker, "files", {configurable: true, value: [file]});
        picker.dispatchEvent(new Event("change", {bubbles: true}));
        return picker;
    }

    it("opens with the last paste and file name cleared", () => {
        page(IMPORT_MODAL);
        document.getElementById("ttag-import-json").value = '{"tags":[]}';
        document.getElementById("ttag-import-file-name").textContent = "Loaded old.json.";

        document.querySelector("[data-ttag-import]").click();

        expect(document.getElementById("ttag-import-json").value).toBe("");
        expect(document.getElementById("ttag-import-file-name").textContent).toBe("");
        expect(document.getElementById("ttag-import-modal").hidden).toBe(false);
    });

    it("reaches the hidden file input through the visible button", () => {
        page(IMPORT_MODAL);
        const click = vi.spyOn(document.getElementById("ttag-import-file"), "click").mockImplementation(() => {});

        document.getElementById("ttag-import-choose-file").click();

        expect(click).toHaveBeenCalled();
    });

    it("loads the chosen file into the paste box once, and names it", async () => {
        page(IMPORT_MODAL);
        document.querySelector("[data-ttag-import]").click();
        document.querySelector("[data-ttag-import]").click();
        const text = vi.fn(() => Promise.resolve('{"tags":[{"id":7}]}'));

        pick({name: "tags.json", text: text});

        await vi.waitFor(() => expect(document.getElementById("ttag-import-json").value).toBe('{"tags":[{"id":7}]}'));
        expect(document.getElementById("ttag-import-file-name").textContent).toBe("Loaded tags.json.");
        expect(text).toHaveBeenCalledTimes(1);
    });

    it("names a file it could not read and leaves the paste box alone", async () => {
        page(IMPORT_MODAL);
        document.getElementById("ttag-import-json").value = "typed by hand";

        pick({name: "locked.json", text: () => Promise.reject(new Error("EACCES"))});

        await vi.waitFor(() => expect(document.getElementById("ttag-import-file-name").textContent).toBe("Could not read locked.json."));
        expect(document.getElementById("ttag-import-json").value).toBe("typed by hand");
    });

    /** A box of tens of megabytes stops the tab, so a file past the limit is refused by its size. */
    it("refuses a file past the limit by its name and size and never reads it", () => {
        page(IMPORT_MODAL);
        document.getElementById("ttag-import-json").value = "typed by hand";
        const text = vi.fn(() => Promise.resolve("{}"));

        pick({name: "huge.json", size: 25 * 1024 * 1024, text: text});

        expect(text).not.toHaveBeenCalled();
        expect(document.querySelector("#ttag-import-modal [data-ttag-message]").textContent)
            .toBe("huge.json is 25.00 MB, and a tag configuration takes at most 2.00 MB.");
        expect(document.getElementById("ttag-import-json").value).toBe("typed by hand");
        expect(document.getElementById("ttag-import-file-name").textContent).toBe("");
    });

    it("refuses a pasted text past the limit before anything is sent", () => {
        page(IMPORT_MODAL);
        document.getElementById("ttag-import-modal").dataset.mostBytes = "10";
        document.getElementById("ttag-import-json").value = '{"tags":[1,2,3]}';
        const request = new CustomEvent("htmx:beforeRequest", {bubbles: true, cancelable: true});

        document.getElementById("ttag-import-form").dispatchEvent(request);

        expect(request.defaultPrevented).toBe(true);
        expect(document.querySelector("#ttag-import-modal [data-ttag-message]").textContent)
            .toBe("The text in the box is 16 B, and a tag configuration takes at most 10 B.");
    });

    it("sends a pasted text inside the limit", () => {
        page(IMPORT_MODAL);
        document.getElementById("ttag-import-json").value = '{"tags":[]}';
        const request = new CustomEvent("htmx:beforeRequest", {bubbles: true, cancelable: true});

        document.getElementById("ttag-import-form").dispatchEvent(request);

        expect(request.defaultPrevented).toBe(false);
    });

    /** A file input fires no change for the same file again, so its value is cleared after each read. */
    it("clears the picker after a read, so the same file can be chosen again", async () => {
        page(IMPORT_MODAL);
        const picker = document.getElementById("ttag-import-file");
        const writes = [];
        let raw = "";
        Object.defineProperty(picker, "value", {configurable: true, get: () => raw, set: (next) => { raw = next; writes.push(next); }});

        pick({name: "locked.json", text: () => Promise.reject(new Error("EACCES"))});

        await vi.waitFor(() => expect(writes).toContain(""));
    });
});
