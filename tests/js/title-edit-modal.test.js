import {afterEach, beforeAll, describe, expect, it, vi} from "vitest";
import {changedFields, closeTitleEditDialog, initTitleEditModal, openTitleEditDialog, resultLines} from "app/title-edit-modal";
import {holdCommitUntilChanged} from "app/dialog-commit";
import {getComboboxFromElement, initComboboxAuto} from "app/combobox";

const refreshDetail = vi.fn();

beforeAll(() => {
    // The wiring is delegated to the body, so one registration serves every test.
    initTitleEditModal({refreshDetail});
});

afterEach(() => {
    closeTitleEditDialog();
    document.body.innerHTML = "";
    refreshDetail.mockClear();
    vi.unstubAllGlobals();
    vi.useRealTimers();
});

/**
 * A choice as the view draws it, a combobox host.
 *
 * @param {string} key @param {string} value @param {Array<[string, string]>} options @param {boolean} [locked]
 */
function choice(key, value, options, locked = false) {
    const config = JSON.stringify({value, changeEvent: true, disabled: locked, options: options.map(([optionValue, label]) => ({value: optionValue, label}))});
    return `<div id="title-edit-field-${key}" data-title-edit-field="${key}" data-title-edit-kind="choice" data-initial="${value}" data-combo='${config}'></div>`;
}

/** The value a choice's combobox shows. @param {string} key */
const choiceValue = (key) => getComboboxFromElement(field(key))?.getValue();

/** The dialog as partials/title-edit-dialog.php renders it, trimmed to its hooks. */
function dialogHtml({tags = '<span class="badge badge--sm" data-title-edit-tag="3">anime</span>', readOnly = false} = {}) {
    const refused = readOnly ? " disabled" : "";
    return `<div id="title-tag-dialog-mount"><div class="modal-backdrop" data-title-edit-dialog data-media-title-id="42" data-connection-id="1" data-title-path="/tv/Show">
        <div class="modal-content" role="dialog">
            <button type="button" class="modal-close" data-title-edit-dialog-close>×</button>
            <form class="modal-form" hx-post="/ui/title/42/edit?connection_id=1" hx-swap="none" data-title-edit-form data-commit-when-changed>
                <input type="hidden" name="_csrf" value="token">
                <input type="hidden" name="changes" value="" data-title-edit-changes>
                <div class="modal-body">
                    <div class="title-edit-results" data-title-edit-results></div>
                    <div data-title-edit-row="monitored">
                        <input type="checkbox" role="switch" data-title-edit-field="monitored" data-title-edit-kind="toggle" data-initial="1" checked>
                        <div class="inline-status" data-title-edit-error="monitored"></div>
                    </div>
                    <div data-title-edit-row="qualityProfileId">
                        ${choice("qualityProfileId", "2", [["1", "Any"], ["2", "HD-1080p"], ["5", "Anime"]])}
                        <div class="inline-status" data-title-edit-error="qualityProfileId"></div>
                    </div>
                    <div data-title-edit-row="seriesType">
                        ${choice("seriesType", "standard", [["standard", "Standard"], ["anime", "Anime"]])}
                        <div class="inline-status" data-title-edit-error="seriesType"></div>
                    </div>
                    <div data-title-edit-row="seasonType">
                        ${choice("seasonType", "official", [["official", "Aired Order"], ["dvd", "DVD Order"]], true)}
                    </div>
                    <div data-title-edit-row="path"><button type="button" class="btn" data-title-edit-move${refused}>Move title</button></div>
                    <div data-title-edit-row="tags">
                        <div class="title-edit-tags" data-title-edit-tags-list>${tags}</div>
                        <button type="button" class="btn" data-title-edit-tags>Edit title tags</button>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn--danger" data-title-edit-delete${refused}>Delete title</button>
                    <div class="inline-status" role="alert" data-title-edit-status></div>
                    <button type="button" class="btn btn--ghost" data-title-edit-dialog-close>Cancel</button>
                    <button type="submit" class="btn btn--primary" disabled>Save</button>
                </div>
            </form>
        </div>
    </div></div><button type="button" id="opener">Title actions</button>`;
}

/** Opens the dialog the way the menu does: a fetch into the mount, then the swap event. */
function openDialog(options = {}) {
    document.body.innerHTML = '<div id="title-tag-dialog-mount"></div><button type="button" id="opener">Title actions</button>';
    const handOff = vi.fn();
    const ajax = vi.fn((_method, _url, request) => {
        request.target.outerHTML = dialogHtml(options).replace(/<button type="button" id="opener">Title actions<\/button>$/, "");
        const mount = document.getElementById("title-tag-dialog-mount");
        // The page builds the comboboxes a swap brings at afterSwap.
        initComboboxAuto();
        mount.dispatchEvent(new CustomEvent("htmx:afterSwap", {bubbles: true}));
        return Promise.resolve();
    });
    vi.stubGlobal("htmx", {ajax});
    document.getElementById("opener").focus();
    openTitleEditDialog("42", 1, handOff);
    const form = document.querySelector("[data-title-edit-form]");
    holdCommitUntilChanged(form);
    return {ajax, handOff, form, dialog: document.querySelector("[data-title-edit-dialog]")};
}

/** @param {HTMLElement} control @param {string|boolean} value */
function edit(control, value) {
    if (typeof value === "boolean") {
        control.checked = value;
        control.dispatchEvent(new Event("change", {bubbles: true}));
        return;
    }
    // A pick in the choice's own list, as a click on its option makes it.
    getComboboxFromElement(control).open();
    control.querySelector(`.combobox-option[data-value="${value}"]`).click();
}

/** Answers the form's Save as htmx would, with the `titleEditSaved` trigger or a refusal. */
function answer(form, {status = 200, saved = null, body = ""} = {}) {
    const trigger = saved === null ? null : JSON.stringify({titleEditSaved: saved, titleTagsChanged: {media_title_ids: [42]}});
    form.dispatchEvent(new CustomEvent("htmx:beforeRequest", {bubbles: true, detail: {elt: form}}));
    form.dispatchEvent(new CustomEvent("htmx:afterRequest", {
        bubbles: true,
        detail: {elt: form, xhr: {status, responseText: body, getResponseHeader: (name) => (name === "HX-Trigger" ? trigger : null)}},
    }));
}

function saved(overrides = {}) {
    return {
        media_title_id: 42,
        connection_id: 1,
        connection_name: "Sonarr Main",
        accepted: true,
        kept_everything: true,
        refresh_settled: true,
        kept: [],
        refused: [],
        tag_changes: [],
        field_errors: [],
        ...overrides,
    };
}

const field = (key) => document.querySelector(`[data-title-edit-field="${key}"]`);
const changes = () => document.querySelector("[data-title-edit-changes]").value;
const save = () => document.querySelector("button[type='submit']");

describe("the Edit title dialog", () => {
    it("loads the dialog of one title in one connection into the detail panel's dialog mount", () => {
        const {ajax} = openDialog();

        expect(ajax).toHaveBeenCalledWith("GET", "/partials/title/42/edit?connection_id=1", {
            target: expect.any(HTMLElement),
            swap: "innerHTML",
        });
        expect(document.querySelector("[data-title-edit-dialog]")).not.toBeNull();
        expect(document.activeElement).toBe(field("monitored"));
    });

    it("posts only the fields that differ from what the dialog rendered with", () => {
        openDialog();

        edit(field("qualityProfileId"), "5");
        edit(field("monitored"), false);
        expect(JSON.parse(changes())).toEqual({qualityProfileId: "5", monitored: false});

        edit(field("qualityProfileId"), "2");
        expect(JSON.parse(changes())).toEqual({monitored: false});

        edit(field("monitored"), true);
        expect(changes()).toBe("");
    });

    it("never posts a locked field", () => {
        const {dialog} = openDialog();
        getComboboxFromElement(field("seasonType")).setValue("dvd", true);

        expect(changedFields(dialog)).toEqual({});
    });

    it("holds Save until a field changes, and holds it again once the change is undone", async () => {
        vi.useFakeTimers();
        openDialog();
        expect(save().disabled).toBe(true);

        edit(field("seriesType"), "anime");
        await vi.runAllTimersAsync();
        expect(save().disabled).toBe(false);

        edit(field("seriesType"), "standard");
        await vi.runAllTimersAsync();
        expect(save().disabled).toBe(true);
    });

    it("closes and refreshes the detail panel when the app kept every field", () => {
        const {form} = openDialog();
        edit(field("monitored"), false);

        answer(form, {saved: saved({kept: ["monitored"]})});

        expect(document.querySelector("[data-title-edit-dialog]")).toBeNull();
        expect(refreshDetail).toHaveBeenCalledTimes(1);
        expect(document.activeElement).toBe(document.getElementById("opener"));
    });

    it("stays open on the saved state with a line for a field the app did not keep and a tag its rule added", async () => {
        vi.useFakeTimers();
        const {form} = openDialog();
        edit(field("seriesType"), "anime");
        edit(field("qualityProfileId"), "5");

        answer(form, {saved: saved({
            kept_everything: false,
            kept: ["seriesType"],
            refused: [{key: "qualityProfileId", label: "Quality Profile", value: "2", value_label: "HD-1080p"}],
            tag_changes: [{id: "7", label: "anime-series", change: "added", rules: ["Anime titles"]}],
        })});
        await vi.runAllTimersAsync();

        const lines = Array.from(document.querySelectorAll("[data-title-edit-results] .inline-status"), (line) => line.textContent);
        expect(lines).toEqual([
            "Sonarr Main kept Quality Profile as HD-1080p.",
            "Sonarr Main added the tag anime-series. Rule Anime titles adds it to titles it matches.",
        ]);
        expect(choiceValue("qualityProfileId")).toBe("2");
        expect(field("seriesType").dataset.initial).toBe("anime");
        expect(changes()).toBe("");
        expect(save().disabled).toBe(true);
        expect(Array.from(document.querySelectorAll("[data-title-edit-tag]"), (tag) => tag.textContent)).toEqual(["anime", "anime-series"]);
        expect(document.querySelector(".modal-footer [data-title-edit-dialog-close]").textContent).toBe("Close");
        expect(refreshDetail).toHaveBeenCalledTimes(1);
    });

    it("shows the value the app holds for a field it changed while the dialog was open", () => {
        const {form} = openDialog();
        edit(field("seriesType"), "anime");

        answer(form, {saved: saved({
            kept_everything: false,
            kept: ["seriesType"],
            tag_changes: [{id: "7", label: "anime-series", change: "added", rules: []}],
            values: {monitored: false, qualityProfileId: "1", seriesType: "anime", seasonType: "dvd"},
        })});

        expect(field("monitored").checked).toBe(false);
        expect(field("monitored").dataset.initial).toBe("0");
        expect(choiceValue("qualityProfileId")).toBe("1");
        expect(field("qualityProfileId").dataset.initial).toBe("1");
        expect(choiceValue("seasonType")).toBe("dvd");
        expect(changes()).toBe("");
    });

    it("focuses the first choice's field when no toggle leads", () => {
        document.body.innerHTML = '<div id="title-tag-dialog-mount"></div><button type="button" id="opener">Title actions</button>';
        vi.stubGlobal("htmx", {ajax: vi.fn((_method, _url, request) => {
            request.target.outerHTML = dialogHtml().replace(/<div data-title-edit-row="monitored">[\s\S]*?<\/div>\s*<\/div>/, "").replace(/<button type="button" id="opener">Title actions<\/button>$/, "");
            initComboboxAuto();
            document.getElementById("title-tag-dialog-mount").dispatchEvent(new CustomEvent("htmx:afterSwap", {bubbles: true}));
            return Promise.resolve();
        })});
        openTitleEditDialog("42", 1, vi.fn());

        expect(document.activeElement).toBe(field("qualityProfileId").querySelector(".combobox-input"));
    });

    it("keeps a choice's value when the app holds one it does not offer", () => {
        const {form} = openDialog();
        edit(field("seriesType"), "anime");

        answer(form, {saved: saved({
            kept_everything: false,
            kept: ["seriesType"],
            tag_changes: [{id: "7", label: "anime-series", change: "added", rules: []}],
            values: {qualityProfileId: "99", seriesType: "anime"},
        })});

        expect(choiceValue("qualityProfileId")).toBe("2");
        expect(changes()).toBe("");
    });

    it("shows a removed tag as gone and says No tags once none is left", () => {
        const {form} = openDialog();
        edit(field("seriesType"), "anime");

        answer(form, {saved: saved({
            kept_everything: false,
            kept: ["seriesType"],
            tag_changes: [{id: "3", label: "anime", change: "removed", rules: []}],
        })});

        expect(document.querySelector("[data-title-edit-results]").textContent).toBe("Sonarr Main removed the tag anime.");
        expect(document.querySelector("[data-title-edit-tags-list]").textContent).toBe("No tags");
    });

    it("stays open and says so when the app was still refreshing the title", () => {
        const {form} = openDialog();
        edit(field("seriesType"), "anime");

        answer(form, {saved: saved({kept: ["seriesType"], refresh_settled: false})});

        expect(document.querySelector("[data-title-edit-dialog]")).not.toBeNull();
        expect(document.querySelector("[data-title-edit-results]").textContent)
            .toBe("Sonarr Main is still refreshing this title, so its values can still change.");
    });

    it("puts each field error under its row, keeps the person's values, and writes nothing here", () => {
        const {form} = openDialog();
        edit(field("qualityProfileId"), "5");

        answer(form, {saved: saved({
            accepted: false,
            kept_everything: false,
            field_errors: {qualityProfileId: ["Quality Profile does not exist"], "": ["Series is being refreshed."]},
        })});

        expect(document.querySelector('[data-title-edit-error="qualityProfileId"]').textContent).toBe("Quality Profile does not exist");
        expect(document.querySelector("[data-title-edit-status]").textContent).toBe("Series is being refreshed.");
        expect(choiceValue("qualityProfileId")).toBe("5");
        expect(JSON.parse(changes())).toEqual({qualityProfileId: "5"});
        expect(refreshDetail).not.toHaveBeenCalled();
    });

    it("leaves a dialog opened since alone when an earlier Save answers after its dialog closed", () => {
        const {form} = openDialog();
        edit(field("monitored"), false);
        form.dispatchEvent(new CustomEvent("htmx:beforeRequest", {bubbles: true, detail: {elt: form}}));
        document.querySelector(".modal-close").click();
        openDialog();

        // htmx dispatches the answer of a removed form on an ancestor still in the page.
        document.getElementById("title-tag-dialog-mount").dispatchEvent(new CustomEvent("htmx:afterRequest", {
            bubbles: true,
            detail: {elt: form, xhr: {status: 200, getResponseHeader: () => JSON.stringify({titleEditSaved: saved({kept: ["monitored"]})})}},
        }));

        expect(document.querySelector("[data-title-edit-dialog]")).not.toBeNull();
        expect(refreshDetail).toHaveBeenCalledTimes(1);
    });

    it("says in the footer why the server refused a Save, and clears it on the next one", () => {
        const {form} = openDialog();
        edit(field("monitored"), false);

        answer(form, {status: 422, body: '<div class="empty-state"><p>Sonarr Main did not answer series 5.</p></div>'});
        expect(document.querySelector("[data-title-edit-status]").textContent).toBe("Sonarr Main did not answer series 5.");
        expect(document.querySelector("[data-title-edit-dialog]")).not.toBeNull();

        form.dispatchEvent(new CustomEvent("htmx:beforeRequest", {bubbles: true, detail: {elt: form}}));
        expect(document.querySelector("[data-title-edit-status]").textContent).toBe("");
    });

    it.each([
        ["[data-title-edit-tags]", "edit-tags"],
        ["[data-title-edit-move]", "move-title"],
        ["[data-title-edit-delete]", "delete-title"],
    ])("closes and hands the title to its dialog from %s", (selector, action) => {
        const {handOff} = openDialog();

        document.querySelector(selector).click();

        expect(document.querySelector("[data-title-edit-dialog]")).toBeNull();
        expect(handOff).toHaveBeenCalledExactlyOnceWith(action);
    });

    it("keeps Move title and Delete title from handing off while they are refused", () => {
        const {handOff} = openDialog({readOnly: true});

        document.querySelector("[data-title-edit-move]").click();
        document.querySelector("[data-title-edit-delete]").click();

        expect(handOff).not.toHaveBeenCalled();
        expect(document.querySelector("[data-title-edit-dialog]")).not.toBeNull();
    });

    it("closes on Escape and gives focus back to the menu", () => {
        openDialog();

        document.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));

        expect(document.querySelector("[data-title-edit-dialog]")).toBeNull();
        expect(document.activeElement).toBe(document.getElementById("opener"));
    });

    it("closes on a press and a click on the backdrop, and not on a click that began inside", () => {
        const {dialog} = openDialog();

        field("monitored").dispatchEvent(new MouseEvent("mousedown", {bubbles: true}));
        dialog.dispatchEvent(new MouseEvent("click", {bubbles: true}));
        expect(document.querySelector("[data-title-edit-dialog]")).not.toBeNull();

        dialog.dispatchEvent(new MouseEvent("mousedown", {bubbles: true}));
        dialog.dispatchEvent(new MouseEvent("click", {bubbles: true}));
        expect(document.querySelector("[data-title-edit-dialog]")).toBeNull();
    });
});

describe("the result lines of a Save", () => {
    it("names every rule that holds a removed tag", () => {
        expect(resultLines(saved({
            tag_changes: [{id: "7", label: "4k", change: "removed", rules: ["UHD", "Remux", "Atmos"]}],
        }))).toEqual([{
            message: "Sonarr Main removed the tag 4k. Rules UHD, Remux, and Atmos remove it from titles they do not match.",
            tone: "",
        }]);
    });

    it("has no line for a Save the app kept in full", () => {
        expect(resultLines(saved())).toEqual([]);
    });
});
