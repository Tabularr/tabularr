import {describe, it, expect, beforeEach} from "vitest";
import {initReleaseInfoForm} from "app/release-info";
import {getComboboxFromElement} from "app/combobox";

describe("release form changes", () => {
    let form;
    beforeEach(() => {
        document.body.innerHTML = `<form>
            <input name="changed[]" data-changed-for="release_group" value="release_group" type="hidden" disabled>
            <input name="release_group" data-release-field="release_group" data-mixed="1" data-original="" placeholder="Mixed">
            <input name="reset[]" data-release-reset="release_group" value="release_group" type="checkbox">
            <input name="changed[]" data-changed-for="notes" value="notes" type="hidden" disabled>
            <textarea name="notes" data-release-field="notes" data-original="old">old</textarea>
            <input name="changed[]" data-changed-for="quality_name" value="quality_name" type="hidden" disabled>
            <div id="er-field-quality_name" data-release-field="quality_name" data-mixed="0" data-original="dvd" data-combo='${JSON.stringify({
                name: "quality_name",
                value: "dvd",
                options: [{value: "dvd", label: "DVD"}, {value: "webdl", label: "WEB", source: "webdl", resolution: "1080"}],
            })}'></div>
            <output data-release-derived="source">dvd</output>
            <output data-release-derived="resolution">480</output>
        </form>`;
        form = document.querySelector("form");
        initReleaseInfoForm(form);
    });

    it("preserves untouched mixed values when a reset is toggled back off", () => {
        const reset = form.querySelector("[data-release-reset]");
        reset.checked = true;
        reset.dispatchEvent(new Event("change"));
        reset.checked = false;
        reset.dispatchEvent(new Event("change"));
        expect(new FormData(form).getAll("changed[]")).toEqual([]);
        const group = form.elements.release_group;
        group.dispatchEvent(new Event("input"));
        expect(new FormData(form).getAll("changed[]")).toEqual(["release_group"]);
    });

    it("tracks textarea edits and stops submitting an edit reverted to its original value", () => {
        const notes = form.elements.notes;
        notes.value = "new";
        notes.dispatchEvent(new Event("input"));
        expect(new FormData(form).getAll("changed[]")).toEqual(["notes"]);
        notes.value = "old";
        notes.dispatchEvent(new Event("input"));
        expect(new FormData(form).getAll("changed[]")).toEqual([]);
    });

    it("updates quality components while sending only the quality change", () => {
        const quality = form.querySelector("#er-field-quality_name");
        getComboboxFromElement(quality).open();
        quality.querySelector('.combobox-option[data-value="webdl"]').click();
        expect(form.elements.quality_name.value).toBe("webdl");
        expect(form.querySelector('[data-release-derived="source"]').value).toBe("webdl");
        expect(form.querySelector('[data-release-derived="resolution"]').value).toBe("1080");
        expect(new FormData(form).getAll("changed[]")).toEqual(["quality_name"]);
        expect(new FormData(form).has("source")).toBe(false);
        expect(new FormData(form).has("resolution")).toBe(false);
    });

    it("keeps a reset quality out of the post and takes its pick back as unchanged", () => {
        const quality = form.querySelector("#er-field-quality_name");
        getComboboxFromElement(quality).open();
        quality.querySelector('.combobox-option[data-value="webdl"]').click();
        getComboboxFromElement(quality).open();
        quality.querySelector('.combobox-option[data-value="dvd"]').click();
        expect(new FormData(form).getAll("changed[]")).toEqual([]);
        expect(form.querySelector('[data-release-derived="resolution"]').value).toBe("Unknown");
    });

    it("keeps rejected edits pending after a server swap", () => {
        document.body.innerHTML = `<form><input type="hidden" name="changed[]" value="notes" data-changed-for="notes">
            <textarea name="notes" data-release-field="notes" data-original="retry">retry</textarea></form>`;
        form = document.querySelector("form");
        initReleaseInfoForm(form);
        form.elements.notes.dispatchEvent(new Event("input"));
        expect(new FormData(form).getAll("changed[]")).toEqual(["notes"]);
    });

    it("holds Save until a field changes or a reset is chosen", () => {
        form.insertAdjacentHTML("beforeend", '<button type="submit">Save</button>');
        initReleaseInfoForm(form);
        const save = form.querySelector("button[type=\"submit\"]");
        expect(save.disabled).toBe(true);

        form.elements.notes.value = "new";
        form.elements.notes.dispatchEvent(new Event("input", {bubbles: true}));
        expect(save.disabled).toBe(false);
        form.elements.notes.value = "old";
        form.elements.notes.dispatchEvent(new Event("input", {bubbles: true}));
        expect(save.disabled).toBe(true);

        const reset = form.querySelector("[data-release-reset]");
        reset.checked = true;
        reset.dispatchEvent(new Event("change", {bubbles: true}));
        expect(save.disabled).toBe(false);
    });

    it("leaves Retry update enabled, because it repeats a failed remote update", () => {
        form.dataset.releaseRetry = "1";
        form.insertAdjacentHTML("beforeend", '<button type="submit">Retry update</button>');
        initReleaseInfoForm(form);
        expect(form.querySelector("button[type=\"submit\"]").disabled).toBe(false);
    });
});
