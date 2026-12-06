import {afterEach, beforeAll, describe, expect, it, vi} from "vitest";
import {installActionDelegation} from "app/actions";
import "app/title-tag-editor";
import {setEditorColor} from "app/title-tag-editor";
import {
    SYNC_INPUT_EVENT,
    applyConditions,
    cancelRename,
    closeStackedPreview,
    followRead,
    formState,
    initTitleTagSync,
} from "app/settings-title-tags-sync";

/**
 * The client state of the tag sync dialogs. The server renders both dialogs and plans every
 * change, so what the module owns is the hidden inputs behind the segmented controls, the
 * rows shown for one choice, the filter rows, and the stacked preview's Escape and Back.
 */

/** The settings dialog reduced to the rows the module touches. */
function renderDialog({mode = "automatic", schedule = "with_app", scope = "except", smartCase = true} = {}) {
    document.body.innerHTML = `
        <div id="ctx-dialog-anchor"><div class="modal-backdrop">
            <form id="ttag-sync-form">
                <input type="hidden" name="_csrf" value="token">
                <input type="hidden" name="mode" value="${mode}">
                <div class="segmented-control">
                    <button type="button" class="segmented-control__item" data-action="ttag-sync.segment" data-name="mode" data-value="off" aria-pressed="${mode === "off"}">Off</button>
                    <button type="button" class="segmented-control__item" data-action="ttag-sync.segment" data-name="mode" data-value="automatic" aria-pressed="${mode === "automatic"}">Automatic</button>
                </div>
                <input type="hidden" name="schedule" value="${schedule}">
                <div id="every" data-ttag-sync-when="schedule=own"></div>
                <input type="hidden" name="scope" value="${scope}">
                <div id="filters" data-ttag-sync-when="scope=except,only">
                    <div data-ttag-filter-rows data-next-index="4">
                        <div data-ttag-filter-row>
                            <input type="text" name="filters[3][value]" value="-">
                            <button type="button" data-action="ttag-editor.remove-filter">Remove</button>
                        </div>
                    </div>
                    <template data-ttag-filter-template><div data-ttag-filter-row><input type="text" name="filters[__index__][value]" value=""></div></template>
                    <button type="button" id="add" data-action="ttag-editor.add-filter">Filter</button>
                </div>
                <div class="ttag-sync-case">
                    <label class="switch"><input type="hidden" name="smart_case" value="0"><input type="checkbox" name="smart_case" value="1" ${smartCase ? "checked" : ""}></label>
                    <label class="ttag-sync-check"><input type="checkbox" name="keep_short_upper" value="1">Uppercase Abbreviations</label>
                </div>
                <label><input type="checkbox" name="reapply_existing" value="1">Reapply</label>
                <div data-ttag-sync-reapply-warning hidden>Changes existing tags.</div>
                <button type="button" data-ttag-sync-preview>Preview</button>
            </form>
            <div id="ttag-sync-preview-layer"></div>
        </div></div>`;

        return /** @type {HTMLFormElement} */ (document.getElementById("ttag-sync-form"));
}

beforeAll(() => {
    installActionDelegation();
    initTitleTagSync();
});

afterEach(() => {
    document.body.innerHTML = "";
});

describe("sync settings dialog", () => {
    it("selects custom sources from the pickers and None when the icon is cleared", () => {
        const settingsForm = renderDialog();
        for (const kind of ["color", "icon"]) {
            settingsForm.insertAdjacentHTML("beforeend", `
                <input type="hidden" name="${kind}" data-ttag-editor-${kind} value="">
                <input type="hidden" name="${kind}_source" value="random">
                <div class="segmented-control">
                    <button type="button" class="segmented-control__item" data-name="${kind}_source" data-value="none" aria-pressed="false">None</button>
                    <button type="button" class="segmented-control__item" data-name="${kind}_source" data-value="random" aria-pressed="true">Random</button>
                    <button type="button" class="segmented-control__item" data-name="${kind}_source" data-value="custom" aria-pressed="false">Custom</button>
                </div>`);
        }
        const heard = vi.fn();
        settingsForm.addEventListener(SYNC_INPUT_EVENT, heard);
        setEditorColor(settingsForm, "style-teal");
        expect(settingsForm.querySelector('input[name="color_source"]').value).toBe("custom");
        expect(settingsForm.querySelector('[data-name="color_source"][data-value="custom"]').getAttribute("aria-pressed")).toBe("true");
        expect(heard).toHaveBeenCalledTimes(1);
        const icon = settingsForm.querySelector('input[name="icon"]');
        icon.value = "fa-star";
        icon.dispatchEvent(new Event("input", {bubbles: true}));
        expect(settingsForm.querySelector('input[name="icon_source"]').value).toBe("custom");
        icon.value = "";
        icon.dispatchEvent(new Event("input", {bubbles: true}));
        expect(settingsForm.querySelector('input[name="icon_source"]').value).toBe("none");
        expect(heard).toHaveBeenCalledTimes(3);
    });

    it("clears the chosen color or icon when None, Random, or Follow Group is pressed, and keeps that choice", () => {
        const settingsForm = renderDialog();
        settingsForm.insertAdjacentHTML("beforeend", `
            <input type="hidden" name="color" data-ttag-editor-color value="style-teal">
            <button type="button" class="ttag-swatch is-selected" aria-pressed="true" data-color="style-teal"></button>
            <input type="hidden" name="icon" data-ttag-editor-icon value="fa-star">`);
        for (const [kind, custom] of [["color", "Color"], ["icon", "Icon"]]) {
            settingsForm.insertAdjacentHTML("beforeend", `
                <input type="hidden" name="${kind}_source" value="custom">
                <div class="segmented-control">
                    ${["none", "random", "group", "custom"].map((value) => `<button type="button" class="segmented-control__item" data-action="ttag-sync.segment" data-name="${kind}_source" data-value="${value}" aria-pressed="${value === "custom"}">${value === "custom" ? custom : value}</button>`).join("")}
                </div>`);
        }
        const color = /** @type {HTMLInputElement} */ (settingsForm.querySelector('input[name="color"]'));
        const icon = /** @type {HTMLInputElement} */ (settingsForm.querySelector('input[name="icon"]'));
        const source = (kind) => /** @type {HTMLInputElement} */ (settingsForm.querySelector(`input[name="${kind}_source"]`)).value;

        /** @type {HTMLElement} */ (settingsForm.querySelector('[data-name="color_source"][data-value="random"]')).click();
        /** @type {HTMLElement} */ (settingsForm.querySelector('[data-name="icon_source"][data-value="group"]')).click();

        expect([color.value, source("color")]).toEqual(["", "random"]);
        expect([icon.value, source("icon")]).toEqual(["", "group"]);
        expect(settingsForm.querySelector(".ttag-swatch.is-selected")).toBeNull();

        setEditorColor(settingsForm, "style-red");
        expect(source("color")).toBe("custom");
        /** @type {HTMLElement} */ (settingsForm.querySelector('[data-name="color_source"][data-value="none"]')).click();
        expect([color.value, source("color")]).toEqual(["", "none"]);
    });

    it("shows each row only while its choice holds, and Preview Changes Only while the mode is on", () => {
        const settingsForm = renderDialog({mode: "off", schedule: "own", scope: "all", smartCase: false});

        applyConditions(settingsForm);

        expect(document.getElementById("every")?.hidden).toBe(false);
        expect(document.getElementById("filters")?.hidden).toBe(true);
        expect(/** @type {HTMLButtonElement} */ (settingsForm.querySelector("[data-ttag-sync-preview]")).disabled).toBe(true);
    });

    it("dims Uppercase Abbreviations while Smart Case is off", () => {
        const settingsForm = renderDialog({smartCase: false});
        const smartCase = /** @type {HTMLInputElement} */ (settingsForm.querySelector('input[type="checkbox"][name="smart_case"]'));
        const abbreviations = /** @type {HTMLElement} */ (settingsForm.querySelector(".ttag-sync-check"));

        applyConditions(settingsForm);
        expect(abbreviations.classList.contains("is-inactive")).toBe(true);

        smartCase.click();
        expect(abbreviations.classList.contains("is-inactive")).toBe(false);
    });

    it("presses a segment into its hidden input and asks for a new summary", () => {
        const settingsForm = renderDialog({mode: "off"});
        const heard = vi.fn();
        settingsForm.addEventListener(SYNC_INPUT_EVENT, heard);

        /** @type {HTMLElement} */ (settingsForm.querySelector('[data-value="automatic"]')).click();

        expect(/** @type {HTMLInputElement} */ (settingsForm.querySelector('input[name="mode"]')).value).toBe("automatic");
        expect(settingsForm.querySelector('[data-value="automatic"]')?.getAttribute("aria-pressed")).toBe("true");
        expect(settingsForm.querySelector('[data-value="off"]')?.getAttribute("aria-pressed")).toBe("false");
        expect(/** @type {HTMLButtonElement} */ (settingsForm.querySelector("[data-ttag-sync-preview]")).disabled).toBe(false);
        expect(heard).toHaveBeenCalledTimes(1);
    });

    it("shows the warning only while reapply is selected and the mode is on", () => {
        const settingsForm = renderDialog({mode: "automatic"});
        const checkbox = /** @type {HTMLInputElement} */ (settingsForm.querySelector('input[name="reapply_existing"]'));
        const warning = /** @type {HTMLElement} */ (settingsForm.querySelector("[data-ttag-sync-reapply-warning]"));
        checkbox.click();
        expect(warning.hidden).toBe(false);
        /** @type {HTMLElement} */ (settingsForm.querySelector('[data-value="off"]')).click();
        expect(checkbox.disabled).toBe(true);
        expect(warning.hidden).toBe(true);
    });

    it("asks for a new summary when the shared filter row is added or removed", async () => {
        const settingsForm = renderDialog();
        const heard = vi.fn();
        settingsForm.addEventListener(SYNC_INPUT_EVENT, heard);

        /** @type {HTMLElement} */ (document.getElementById("add")).click();
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(settingsForm.querySelector('input[name="filters[4][value]"]')).not.toBeNull();
        /** @type {HTMLElement} */ (settingsForm.querySelector('[data-action="ttag-editor.remove-filter"]')).click();
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(settingsForm.querySelector('input[name="filters[3][value]"]')).toBeNull();
        expect(heard).toHaveBeenCalledTimes(2);
    });

    it("compares its values without the CSRF token", () => {
        const settingsForm = renderDialog();
        const before = formState(settingsForm);

        /** @type {HTMLInputElement} */ (settingsForm.querySelector('input[name="_csrf"]')).value = "other";
        expect(formState(settingsForm)).toBe(before);
        /** @type {HTMLInputElement} */ (settingsForm.querySelector('input[name="scope"]')).value = "all";
        expect(formState(settingsForm)).not.toBe(before);
    });
});

describe("sync settings focus", () => {
    it("opens with focus on the chosen mode", () => {
        const form = renderDialog({mode: "automatic"});
        form.dataset.onMount = "ttag-sync.mount-dialog";
        document.body.insertAdjacentHTML("afterbegin", '<button id="gear">Settings</button>');
        document.getElementById("gear").focus();

        document.getElementById("ctx-dialog-anchor").dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true}));

        expect(document.activeElement?.textContent).toBe("Automatic");
    });
});

describe("stacked preview", () => {
    /** Counts the presses a page-level listener in either phase still hears. */
    function watchDocumentEscape() {
        let heard = 0;
        const listener = (/** @type {KeyboardEvent} */ event) => {
            if (event.key === "Escape") {
                heard += 1;
            }
        };
        document.addEventListener("keydown", listener, true);
        document.addEventListener("keydown", listener);
        return {
            heard: () => heard,
            stop: () => {
                document.removeEventListener("keydown", listener, true);
                document.removeEventListener("keydown", listener);
            },
        };
    }

    it("closes on Escape before the page dismisses the dialog under it", () => {
        renderDialog();
        const layer = /** @type {HTMLElement} */ (document.getElementById("ttag-sync-preview-layer"));
        layer.innerHTML = '<div class="modal-backdrop ttag-sync-preview-backdrop"><form id="ttag-preview-form" data-on-mount="ttag-sync.mount-preview">'
            + '<div class="modal-body"></div><button type="button" id="back">Back</button></form></div>';
        layer.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true}));
        const watcher = watchDocumentEscape();
        /** @type {HTMLElement} */ (document.getElementById("back")).focus();

        document.activeElement?.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true, cancelable: true}));
        watcher.stop();

        expect(layer.childElementCount).toBe(0);
        expect(watcher.heard()).toBe(0);
        expect(document.getElementById("ttag-sync-form")).not.toBeNull();
        expect(closeStackedPreview()).toBe(false);
    });

    it("leaves Escape to the page when no preview is stacked", () => {
        renderDialog();
        const watcher = watchDocumentEscape();

        document.getElementById("ttag-sync-form")?.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true, cancelable: true}));
        watcher.stop();

        expect(watcher.heard()).toBe(2);
    });

    it("opens a row's name field and closes it again without posting", () => {
        document.body.innerHTML = `
            <form id="ttag-preview-form"><table><tr data-ttag-preview-row>
                <td><span data-ttag-preview-chip>Cutoff Met</span>
                    <input type="hidden" name="choices[ab][key]" value="1" disabled data-ttag-preview-rename-key>
                    <input type="text" data-ttag-preview-rename name="choices[ab][label]" value="Cutoff Met" hidden disabled></td>
                <td><button type="button" data-action="ttag-sync.rename">Rename</button></td>
            </tr></table></form>`;
        const field = /** @type {HTMLInputElement} */ (document.querySelector("[data-ttag-preview-rename]"));
        const key = /** @type {HTMLInputElement} */ (document.querySelector("[data-ttag-preview-rename-key]"));

        /** @type {HTMLElement} */ (document.querySelector('[data-action="ttag-sync.rename"]')).click();
        expect(field.hidden).toBe(false);
        expect(key.disabled).toBe(false);
        expect(/** @type {HTMLElement} */ (document.querySelector("[data-ttag-preview-chip]")).hidden).toBe(true);

        field.value = "Cutoff";
        const escape = new KeyboardEvent("keydown", {key: "Escape", bubbles: true, cancelable: true});
        field.dispatchEvent(escape);
        expect(field.hidden).toBe(true);
        expect(field.value).toBe("Cutoff Met");
        expect(key.disabled).toBe(true);
        cancelRename(field);
        expect(field.disabled).toBe(true);
    });

    it("turns Enter in a name field into its change rather than a submit", () => {
        document.body.innerHTML = '<form id="ttag-preview-form"><input type="text" data-ttag-preview-rename value="x"></form>';
        const field = /** @type {HTMLInputElement} */ (document.querySelector("input"));
        const changed = vi.fn();
        field.addEventListener("change", changed);
        const enter = new KeyboardEvent("keydown", {key: "Enter", bubbles: true, cancelable: true});

        field.dispatchEvent(enter);

        expect(enter.defaultPrevented).toBe(true);
        expect(changed).toHaveBeenCalledTimes(1);
    });
});

describe("Read Tags Now", () => {
    afterEach(() => {
        document.body.innerHTML = "";
    });

    function renderReading() {
        document.body.innerHTML = `
            <form id="ttag-sync-form">
                <div id="ttag-sync-names"><p data-ttag-read-job="41" data-ttag-read-failed="Tabularr could not read the tags of Radarr." aria-busy="true">Tabularr is reading the tags of Radarr now.</p></div>
            </form>`;
        const asked = vi.fn();
        document.getElementById("ttag-sync-form").addEventListener(SYNC_INPUT_EVENT, asked);

        return asked;
    }

    it("asks for the dialog's live parts again once the run it started ended", () => {
        const asked = renderReading();

        followRead(JSON.stringify({task_job_id: 40, status: "completed"}));
        followRead(JSON.stringify({task_job_id: 41, status: "running"}));
        expect(asked).not.toHaveBeenCalled();

        followRead(JSON.stringify({task_job_id: 41, status: "completed"}));
        expect(asked).toHaveBeenCalledTimes(1);
    });

    it("says the read failed in place of its waiting line", () => {
        const asked = renderReading();

        followRead(JSON.stringify({task_job_id: 41, status: "failed"}));

        expect(asked).not.toHaveBeenCalled();
        expect(document.getElementById("ttag-sync-names").textContent.trim()).toBe("Tabularr could not read the tags of Radarr.");
        expect(document.querySelector("[data-ttag-read-job]")).toBeNull();
    });

    it("asks for the dialog's live parts again when live updates open while it waits", () => {
        const asked = renderReading();

        document.body.dispatchEvent(new CustomEvent("live-updates-opened", {bubbles: true}));

        expect(asked).toHaveBeenCalledTimes(1);
    });

    it("asks nothing when live updates open and no read waits", () => {
        const asked = renderReading();
        document.querySelector("[data-ttag-read-job]").remove();

        document.body.dispatchEvent(new CustomEvent("live-updates-opened", {bubbles: true}));

        expect(asked).not.toHaveBeenCalled();
    });
});
