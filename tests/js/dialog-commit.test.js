import {afterEach, describe, expect, it} from "vitest";
import {
    formSnapshot,
    gateCommit,
    gateFormCommit,
    holdCommitUntilChanged,
    refreshCommit,
    releaseCommit,
} from "app/dialog-commit";

/** Lets the observer's microtask and the gate's one-tick timer run. */
async function settle() {
    await Promise.resolve();
    await new Promise((resolve) => setTimeout(resolve, 0));
}

function mountDialog(formAttributes = "") {
    document.body.innerHTML = `<div class="modal-content">
        <form id="edit-form"${formAttributes}>
            <input name="name" value="Movies">
            <textarea name="rules" data-commit-json>[1,2]</textarea>
            <div id="rows"></div>
        </form>
        <div class="modal-footer">
            <button type="button" id="cancel">Cancel</button>
            <button type="submit" form="edit-form" id="save">Save</button>
        </div>
    </div>`;
    return {
        form: /** @type {HTMLFormElement} */ (document.getElementById("edit-form")),
        save: /** @type {HTMLButtonElement} */ (document.getElementById("save")),
    };
}

/**
 * @param {HTMLInputElement|HTMLTextAreaElement} field
 * @param {string} value
 */
function type(field, value) {
    field.value = value;
    field.dispatchEvent(new Event("input", {bubbles: true}));
}

afterEach(() => {
    document.body.innerHTML = "";
});

describe("a dialog that edits a record", () => {
    it("holds the commit until a field differs from what the dialog opened with", async () => {
        const {form, save} = mountDialog();
        holdCommitUntilChanged(form);
        expect(save.disabled).toBe(true);

        type(form.elements.namedItem("name"), "Films");
        await settle();
        expect(save.disabled).toBe(false);

        type(form.elements.namedItem("name"), "Movies");
        await settle();
        expect(save.disabled).toBe(true);
    });

    it("reads a row added to the form as a change", async () => {
        const {form, save} = mountDialog();
        holdCommitUntilChanged(form);

        const row = document.createElement("input");
        row.name = "remote[]";
        row.value = "/data";
        document.getElementById("rows")?.append(row);
        await settle();

        expect(save.disabled).toBe(false);
    });

    it("does not count the same JSON shown indented as a change", async () => {
        const {form, save} = mountDialog();
        holdCommitUntilChanged(form);

        type(form.elements.namedItem("rules"), "[\n    1,\n    2\n]");
        await settle();
        expect(save.disabled).toBe(true);

        type(form.elements.namedItem("rules"), "[1,3]");
        await settle();
        expect(save.disabled).toBe(false);
    });

    it("leaves a button marked busy to the save that marked it", async () => {
        const {form, save} = mountDialog();
        holdCommitUntilChanged(form);
        save.setAttribute("aria-busy", "true");

        type(form.elements.namedItem("name"), "Films");
        await settle();

        expect(save.disabled).toBe(true);
    });
});

describe("a dialog that creates a record", () => {
    it("keeps the commit enabled, and undoes the hold an earlier edit took", async () => {
        const {form, save} = mountDialog();
        holdCommitUntilChanged(form);
        expect(save.disabled).toBe(true);

        releaseCommit(form);
        expect(save.disabled).toBe(false);

        type(form.elements.namedItem("name"), "Movies");
        await settle();
        expect(save.disabled).toBe(false);
    });

    it("is chosen by gateFormCommit from whether the dialog edits", () => {
        const {form, save} = mountDialog();
        gateFormCommit(form, true);
        expect(save.disabled).toBe(true);
        gateFormCommit(form, false);
        expect(save.disabled).toBe(false);
        expect(() => gateFormCommit(null, true)).not.toThrow();
    });
});

describe("a form the server renders for an edit", () => {
    it("is held one tick after its swap settles, and a later settle keeps the first baseline", async () => {
        const {form, save} = mountDialog(" data-commit-when-changed");
        document.dispatchEvent(new CustomEvent("htmx:afterSettle"));
        await settle();
        expect(save.disabled).toBe(true);

        type(form.elements.namedItem("name"), "Films");
        document.dispatchEvent(new CustomEvent("htmx:afterSettle"));
        await settle();
        expect(save.disabled).toBe(false);
    });
});

describe("a gate on a question of the dialog's own", () => {
    it("reads the question again on a click inside the dialog and when asked", async () => {
        const {save} = mountDialog();
        const scope = /** @type {HTMLElement} */ (document.querySelector(".modal-content"));
        let dirty = false;
        gateCommit(scope, () => [save], () => dirty);
        expect(save.disabled).toBe(true);

        dirty = true;
        document.getElementById("cancel")?.dispatchEvent(new MouseEvent("click", {bubbles: true}));
        await settle();
        expect(save.disabled).toBe(false);

        dirty = false;
        refreshCommit(scope);
        expect(save.disabled).toBe(true);
    });
});

describe("formSnapshot", () => {
    it("lists every posted value in order and leaves a disabled field out", () => {
        const {form} = mountDialog();
        const extra = document.createElement("input");
        extra.name = "locked";
        extra.value = "x";
        extra.disabled = true;
        form.append(extra);

        expect(JSON.parse(formSnapshot(form))).toEqual([["name", "Movies"], ["rules", "[1,2]"]]);
    });
});
