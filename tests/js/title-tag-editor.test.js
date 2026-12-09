import {afterEach, describe, expect, it, vi} from "vitest";
import {addFilterRow, mountEditor, refreshEditorChip, refreshGroupPreview, setEditorColor, syncFilterOperators} from "app/title-tag-editor";
import {getComboboxFromElement, initComboboxAuto} from "app/combobox";
import {installActionDelegation} from "app/actions";

installActionDelegation();

/**
 * The tag editor and group dialog module. The server renders both dialogs, so what the module
 * owns is the color and chip state and the filter rows the group dialog adds.
 */
describe("title tag editor", () => {
    afterEach(() => {
        document.body.innerHTML = "";
    });

    /** The tag editor's header and form, reduced to what the module reads. */
    function renderEditor() {
        document.body.innerHTML = `
            <div class="modal-content">
                <h2><span data-ttag-editor-tag></span>Edit tag</h2>
                <form>
                    <input type="text" data-ttag-editor-label value="Keep forever">
                    <input type="hidden" data-ttag-editor-color value="style-red">
                    <input type="hidden" data-ttag-editor-icon value="fa-star">
                    <button type="button" class="ttag-swatch is-selected" aria-pressed="true" data-color="style-red"></button>
                    <button type="button" class="ttag-swatch" aria-pressed="false" data-color="style-teal"></button>
                    <span data-ttag-editor-color-dot></span>
                </form>
            </div>`;
        return /** @type {HTMLFormElement} */ (document.querySelector("form"));
    }

    it("stores a palette color, marks its swatch and repaints the chip", () => {
        const form = renderEditor();

        setEditorColor(form, "style-teal");

        expect(/** @type {HTMLInputElement} */ (form.querySelector("[data-ttag-editor-color]")).value).toBe("style-teal");
        expect([...form.querySelectorAll(".ttag-swatch.is-selected")].map((s) => s.getAttribute("data-color"))).toEqual(["style-teal"]);
        expect(form.querySelector("[data-color='style-red']")?.getAttribute("aria-pressed")).toBe("false");
        expect(/** @type {HTMLElement} */ (form.querySelector("[data-ttag-editor-color-dot]")).style.getPropertyValue("--ttag-swatch-color")).toBe("var(--style-teal)");
        const chip = document.querySelector("[data-ttag-editor-tag] .title-tag-chip");
        expect(chip?.textContent).toContain("Keep forever");
        expect(chip?.querySelector("i.fa-star")).not.toBeNull();
    });

    it("shows No Color only while a color is chosen, and clears the color with it", () => {
        const form = renderEditor();
        form.insertAdjacentHTML("beforeend", '<button type="button" data-ttag-editor-no-color data-action="ttag-editor.no-color">No Color</button>');
        const noColor = /** @type {HTMLButtonElement} */ (form.querySelector("[data-ttag-editor-no-color]"));

        noColor.click();

        expect(/** @type {HTMLInputElement} */ (form.querySelector("[data-ttag-editor-color]")).value).toBe("");
        expect(form.querySelector(".ttag-swatch.is-selected")).toBeNull();
        expect(noColor.hidden).toBe(true);
        expect(document.querySelector("[data-ttag-editor-tag] .title-tag-chip")?.textContent).toContain("Keep forever");

        setEditorColor(form, "style-teal");
        expect(noColor.hidden).toBe(false);
    });

    it("clears a bulk color or icon when its action leaves Choose", () => {
        document.body.innerHTML = `
            <form>
                <input type="hidden" name="color" data-ttag-editor-color value="style-red">
                <input type="hidden" name="icon" data-ttag-editor-icon value="fa-star">
                <input type="hidden" name="color_action" value="keep" data-action-change="ttag-editor.bulk-appearance">
                <input type="hidden" name="icon_action" value="clear" data-action-change="ttag-editor.bulk-appearance">
                <div data-ttag-bulk-appearance-picker="color"><button type="button" class="ttag-swatch is-selected" data-color="style-red"></button></div>
                <div data-ttag-bulk-appearance-picker="icon"></div>
            </form>`;
        const form = /** @type {HTMLFormElement} */ (document.querySelector("form"));

        form.querySelector('input[name="color_action"]')?.dispatchEvent(new Event("change", {bubbles: true}));

        expect(/** @type {HTMLInputElement} */ (form.querySelector('input[name="color"]')).value).toBe("");
        expect(/** @type {HTMLInputElement} */ (form.querySelector('input[name="icon"]')).value).toBe("");
        expect(form.querySelector(".ttag-swatch.is-selected")).toBeNull();
    });

    /** New Group… carries the tag's unsaved fields to the group dialog, with the group it had. */
    it("opens the group dialog from New Group with the tag's fields", () => {
        document.body.innerHTML = `
            <form>
                <input type="hidden" name="_csrf" value="token">
                <input type="hidden" name="id" value="4">
                <input type="text" name="label" value="Remux">
                <input type="text" name="description" value="Not saved yet">
                <input type="hidden" name="group_id" value="2" data-action-change="ttag-editor.group">
            </form>`;
        const form = /** @type {HTMLFormElement} */ (document.querySelector("form"));
        const group = /** @type {HTMLInputElement} */ (form.querySelector('input[name="group_id"]'));
        mountEditor(form);
        /** @type {any} */ (window).htmx = {ajax: vi.fn()};

        group.value = "new";
        group.dispatchEvent(new Event("change", {bubbles: true}));

        const ajax = /** @type {any} */ (window).htmx.ajax;
        expect(ajax).toHaveBeenCalledTimes(1);
        const [method, url, into] = ajax.mock.calls[0];
        expect([method, into]).toEqual(["GET", {target: "#ctx-dialog-anchor", swap: "innerHTML"}]);
        expect(Object.fromEntries(new URL(url, "http://x").searchParams)).toEqual({
            "return[id]": "4",
            "return[label]": "Remux",
            "return[description]": "Not saved yet",
            "return[group_id]": "2",
        });
        delete (/** @type {any} */ (window)).htmx;
    });

    it("marks the fixed white for each way of writing it", () => {
        const form = renderEditor();
        form.insertAdjacentHTML("beforeend", '<button type="button" class="ttag-swatch" data-color="#ffffff"></button>');

        for (const color of ["#ffffff", "#FFF", "white"]) {
            setEditorColor(form, color);
            expect([...form.querySelectorAll(".ttag-swatch.is-selected")].map((s) => s.getAttribute("data-color"))).toEqual(["#ffffff"]);
        }
    });

    it("marks no swatch for a hex value", () => {
        const form = renderEditor();

        setEditorColor(form, "#1aa3c2");

        expect(form.querySelectorAll(".ttag-swatch.is-selected")).toHaveLength(0);
        expect(/** @type {HTMLElement} */ (form.querySelector("[data-ttag-editor-color-dot]")).style.getPropertyValue("--ttag-swatch-color")).toBe("#1aa3c2");
    });

    it("shows a chip only while the trimmed name has text", () => {
        const form = renderEditor();
        const input = /** @type {HTMLInputElement} */ (form.querySelector("[data-ttag-editor-label]"));
        const holder = document.querySelector("[data-ttag-editor-tag]");

        for (const label of ["", "  "]) {
            input.value = label;
            refreshEditorChip(form);
            expect(holder?.innerHTML).toBe("");
        }

        input.value = "  Keep forever  ";
        refreshEditorChip(form);
        expect(holder?.querySelector(".title-tag-chip")?.textContent).toBe("Keep forever");
        expect(holder?.querySelector("i.fa-star")).not.toBeNull();

        for (const label of ["  ", ""]) {
            input.value = label;
            refreshEditorChip(form);
            expect(holder?.innerHTML).toBe("");
            setEditorColor(form, "style-teal");
            expect(holder?.innerHTML).toBe("");
            input.value = "Keep forever";
            refreshEditorChip(form);
        }
    });

    /** The group dialog's filter rows and their template. */
    function renderGroup() {
        const combo = (name, value, options) => JSON.stringify({name, value, options}).replaceAll("\"", "&quot;");
        document.body.innerHTML = `
            <form>
                <div data-ttag-filter-rows data-next-index="1"></div>
                <template data-ttag-filter-template>
                    <div data-ttag-filter-row>
                        <div data-combo="${combo("filters[__index__][field]", "name", [{value: "name", label: "Name"}, {value: "titles", label: "Titles"}])}"></div>
                        <div data-combo="${combo("filters[__index__][operator]", "starts_with", [{value: "is", label: "is"}, {value: "starts_with", label: "starts with"}])}" data-ttag-filter-operator></div>
                        <input type="text" name="filters[__index__][value]">
                    </div>
                </template>
            </form>`;
        return /** @type {HTMLFormElement} */ (document.querySelector("form"));
    }

    it("adds a filter row under the next index and builds its comboboxes", () => {
        const form = renderGroup();

        const row = addFilterRow(form);

        expect(row?.querySelector("input[type='text'][name='filters[1][value]']")).not.toBeNull();
        expect(row?.querySelector("input[type='hidden'][name='filters[1][field]']")).not.toBeNull();
        expect(row?.querySelector("input[type='hidden'][name='filters[1][operator]']")).not.toBeNull();
        expect(/** @type {HTMLElement} */ (form.querySelector("[data-ttag-filter-rows]")).dataset.nextIndex).toBe("2");
        expect(addFilterRow(form)?.querySelector("[name='filters[2][value]']")).not.toBeNull();
    });

    it("offers inheritance only while a group is selected and clears it when leaving", () => {
        const form = renderEditor();
        const group = document.createElement("div");
        group.dataset.actionChange = "ttag-editor.group";
        group.dataset.combo = JSON.stringify({name: "group_id", value: "0", options: [
            {value: "0", label: "None"}, {value: "1", label: "Shows"},
        ]});
        form.append(group);
        for (const kind of ["color", "icon"]) {
            const picker = document.createElement("div");
            picker.dataset.ttagAppearanceChoice = kind;
            const label = document.createElement("label");
            label.innerHTML = `<input type="checkbox" name="follow_group_${kind}" value="1" data-action-change="ttag-editor.follow-group">Follow group ${kind}`;
            form.append(picker, label);
        }
        mountEditor(form);
        const combo = getComboboxFromElement(group.querySelector(".combobox"));
        const color = form.querySelector('input[name="follow_group_color"]');
        const icon = form.querySelector('input[name="follow_group_icon"]');
        expect(color.disabled).toBe(true);
        expect(icon.disabled).toBe(true);
        expect(color.parentElement.hidden).toBe(true);
        combo.setValue("1");
        expect(color.disabled).toBe(false);
        expect(icon.parentElement.hidden).toBe(false);
        color.click();
        icon.click();
        expect(color.checked).toBe(true);
        expect(icon.checked).toBe(true);
        expect(color.parentElement.previousElementSibling.inert).toBe(true);
        combo.setValue("0");
        expect(color.checked).toBe(false);
        expect(icon.checked).toBe(false);
        expect(color.disabled).toBe(true);
        expect(icon.parentElement.hidden).toBe(true);
        expect(color.parentElement.previousElementSibling.inert).toBe(false);
        expect(new FormData(form).has("follow_group_color")).toBe(false);
    });

    it("offers the operators of the chosen field and keeps one the field has", () => {
        const form = renderGroup();
        const row = /** @type {HTMLElement} */ (addFilterRow(form));
        initComboboxAuto();
        const operator = getComboboxFromElement(row.querySelector("[data-ttag-filter-operator] .combobox"));

        syncFilterOperators(row, "titles");
        expect(operator?.getValue()).toBe("more_than");
        expect(/** @type {HTMLInputElement} */ (row.querySelector("[name='filters[1][operator]']")).value).toBe("more_than");

        syncFilterOperators(row, "name");
        expect(operator?.getValue()).toBe("is");
    });

    it("opens the editor only through the tag button", () => {
        document.body.innerHTML = `
            <section id="ttag-pane"><table><tbody>
                <tr data-tag-id="4"><td><input type="checkbox" data-ttag-select></td>
                    <td><button type="button" class="ttag-tag-open">Kids</button></td><td class="count">9</td></tr>
            </tbody></table></section>`;
        let opened = 0;
        document.querySelector(".ttag-tag-open")?.addEventListener("click", () => {
            opened++;
        });
        const cell = /** @type {HTMLElement} */ (document.querySelector(".count"));
        const box = /** @type {HTMLElement} */ (document.querySelector("[data-ttag-select]"));

        cell.dispatchEvent(new MouseEvent("click", {bubbles: true}));
        box.dispatchEvent(new MouseEvent("click", {bubbles: true}));
        cell.dispatchEvent(new MouseEvent("click", {bubbles: true, ctrlKey: true}));
        cell.dispatchEvent(new MouseEvent("click", {bubbles: true, shiftKey: true}));

        expect(opened).toBe(0);
        document.querySelector(".ttag-tag-open")?.dispatchEvent(new MouseEvent("click", {bubbles: true}));
        expect(opened).toBe(1);
    });

    it("closes an open color popover on Escape before the dialog hears it", () => {
        const form = renderEditor();
        form.insertAdjacentHTML("beforeend", '<button type="button" id="custom" data-action="ttag-editor.custom-color">Custom</button>'
            + '<div class="color-popover" data-ttag-editor-color-popover hidden></div>');
        mountEditor(form);
        const trigger = /** @type {HTMLElement} */ (document.getElementById("custom"));
        trigger.click();
        const popover = /** @type {HTMLElement} */ (document.querySelector("[data-ttag-editor-color-popover]"));
        expect(popover.hidden).toBe(false);
        // The dialog's own listeners, in both phases, are the competition.
        let reachedDialog = 0;
        const onKeydown = () => {
            reachedDialog += 1;
        };
        document.addEventListener("keydown", onKeydown, true);
        document.addEventListener("keydown", onKeydown);
        /** @type {HTMLInputElement} */ (popover.querySelector(".color-hex-input")).focus();

        document.activeElement?.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));
        document.removeEventListener("keydown", onKeydown, true);
        document.removeEventListener("keydown", onKeydown);

        expect(popover.hidden).toBe(true);
        expect(reachedDialog).toBe(0);
        expect(document.activeElement).toBe(trigger);
    });

    /**
     * The group dialog's preview, reduced to what the module reads: the name, the color and the
     * icon, the group's item in the list of groups, and the chip of a tag that follows the group.
     */
    function renderGroupDialog() {
        document.body.innerHTML = `
            <div class="modal-content ttag-group-editor">
                <form>
                    <input type="text" data-ttag-editor-group-name data-action-input="ttag-editor.label" value="">
                    <input type="hidden" data-ttag-editor-color value="">
                    <input type="hidden" data-ttag-editor-icon value="">
                    <div data-ttag-editor-preview>
                        <span class="ttag-editor-preview-nav"><span class="section-nav-item ttag-nav-item"><span class="ttag-group-dot ttag-group-dot--none" aria-hidden="true" data-ttag-editor-preview-mark></span><span class="ttag-nav-label ttag-editor-preview-unnamed" data-ttag-editor-preview-name>Group Name</span><span class="ttag-nav-count">0</span></span></span>
                        <span class="ttag-editor-preview-tag" data-ttag-editor-preview-chip data-label="Example Tag"></span>
                    </div>
                </form>
            </div>`;
        return /** @type {HTMLFormElement} */ (document.querySelector("form"));
    }

    it("redraws the group preview as the name, the color and the icon change", () => {
        const form = renderGroupDialog();
        const name = /** @type {HTMLInputElement} */ (form.querySelector("[data-ttag-editor-group-name]"));
        const label = () => /** @type {HTMLElement} */ (form.querySelector("[data-ttag-editor-preview-name]"));
        const mark = () => /** @type {HTMLElement} */ (form.querySelector("[data-ttag-editor-preview-mark]"));
        const chip = () => form.querySelector("[data-ttag-editor-preview-chip] .title-tag-chip");

        name.value = "  Release Groups ";
        name.dispatchEvent(new Event("input", {bubbles: true}));
        expect(label().innerHTML).toBe("<bdi>Release Groups</bdi>");
        expect(label().classList.contains("ttag-editor-preview-unnamed")).toBe(false);

        setEditorColor(form, "style-teal");
        expect(mark().className).toBe("ttag-group-dot");
        expect(mark().style.getPropertyValue("--ttag-group-color")).toBe("var(--style-teal)");
        expect(chip()?.textContent).toBe("Example Tag");
        expect(/** @type {HTMLElement} */ (chip()).style.getPropertyValue("--title-tag-color")).toBe("var(--style-teal)");

        /** @type {HTMLInputElement} */ (form.querySelector("[data-ttag-editor-icon]")).value = "fa-star";
        refreshGroupPreview(form);
        expect(mark().tagName).toBe("I");
        expect(mark().className).toBe("fa-solid fa-star section-nav-item__icon");
        expect(mark().style.color).toBe("var(--style-teal)");
        expect(chip()?.querySelector("i.fa-star")).not.toBeNull();

        setEditorColor(form, "");
        name.value = "";
        name.dispatchEvent(new Event("input", {bubbles: true}));
        expect(mark().style.color).toBe("");
        expect(label().textContent).toBe("Group Name");
        expect(label().classList.contains("ttag-editor-preview-unnamed")).toBe(true);
        expect(form.querySelectorAll("[data-ttag-editor-preview-mark]")).toHaveLength(1);
    });

    it("draws the dashed square for a group with neither a color nor an icon", () => {
        const form = renderGroupDialog();
        setEditorColor(form, "style-red");
        setEditorColor(form, "");

        expect(/** @type {HTMLElement} */ (form.querySelector("[data-ttag-editor-preview-mark]")).className).toBe("ttag-group-dot ttag-group-dot--none");
    });
});
