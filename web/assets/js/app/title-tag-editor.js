/**
 * The tag editor and the group dialog of the Title Tags page.
 *
 * The server renders both dialogs and saves them with HTMX. This module owns what cannot be
 * a partial: the open color grid with No Color and the shared color popover behind Custom color, the
 * shared icon picker behind the icon grid and More icons, the chip in the editor's header,
 * and the group dialog's filter rows.
 * Each dialog's form starts it with `data-on-mount`.
 */

import {registerActions} from "app/actions";
import {bindColorPopover, colorCssValue, markSelectedColor, renderColorPopoverBody} from "app/color-picker";
import {getComboboxFromElement, initComboboxAuto} from "app/combobox";
import {initIconPicker} from "app/icon-picker";
import {nameHtml} from "app/core";
import {buildTagChip} from "app/tag-chip";

/** The operators of each filter field, in the order the group dialog offers them. */
export const FILTER_OPERATORS = {
    name: [["is", "is"], ["contains", "contains"], ["starts_with", "starts with"], ["ends_with", "ends with"], ["matches", "matches"]],
    titles: [["more_than", "more than"], ["less_than", "less than"]],
};

/** @type {WeakMap<HTMLFormElement, {open: (trigger: HTMLElement) => void, close: () => void}>} */
const colorPickers = new WeakMap();

/**
 * The dialog form a control belongs to.
 *
 * @param {Element} element
 * @returns {HTMLFormElement | null}
 */
function formOf(element) {
    const form = element.closest("form");
    return form instanceof HTMLFormElement ? form : null;
}

/**
 * @param {HTMLFormElement} form
 * @param {string} selector
 * @returns {HTMLInputElement | null}
 */
function inputOf(form, selector) {
    const input = form.querySelector(selector);
    return input instanceof HTMLInputElement ? input : null;
}

/**
 * The group's mark in the list of groups: its icon in its color, else a square of its color, else
 * the dashed square, as the list draws it.
 *
 * @param {string} icon a FontAwesome glyph class, or "" for none
 * @param {string} color the resolved CSS color, or "" for none
 * @returns {HTMLElement}
 */
function groupMark(icon, color) {
    const mark = document.createElement(icon !== "" ? "i" : "span");
    if (icon !== "") {
        mark.className = "fa-solid " + icon + " section-nav-item__icon";
        if (color !== "") {
            mark.style.color = color;
        }
    } else {
        mark.className = color === "" ? "ttag-group-dot ttag-group-dot--none" : "ttag-group-dot";
        if (color !== "") {
            mark.style.setProperty("--ttag-group-color", color);
        }
    }
    mark.setAttribute("aria-hidden", "true");
    mark.dataset.ttagEditorPreviewMark = "";
    return mark;
}

/**
 * Redraws the group dialog's preview from the name, color and icon as they stand: the group's
 * item in the list of groups, and the chip of a tag that follows the group. A dialog without the
 * preview, such as the tag editor, is left alone.
 *
 * @param {HTMLFormElement} form
 * @returns {void}
 */
export function refreshGroupPreview(form) {
    const preview = form.querySelector("[data-ttag-editor-preview]");
    if (!(preview instanceof HTMLElement)) {
        return;
    }
    const name = inputOf(form, "[data-ttag-editor-group-name]")?.value.trim() || "";
    const color = inputOf(form, "[data-ttag-editor-color]")?.value || "";
    const icon = inputOf(form, "[data-ttag-editor-icon]")?.value.trim() || "";
    preview.querySelector("[data-ttag-editor-preview-mark]")?.replaceWith(groupMark(icon, colorCssValue(color)));
    const label = preview.querySelector("[data-ttag-editor-preview-name]");
    if (label instanceof HTMLElement) {
        // A name a person chose keeps its own direction, as the list of groups isolates it.
        label.innerHTML = name === "" ? "Group Name" : nameHtml(name);
        label.classList.toggle("ttag-editor-preview-unnamed", name === "");
    }
    const chip = preview.querySelector("[data-ttag-editor-preview-chip]");
    if (chip instanceof HTMLElement) {
        chip.replaceChildren(buildTagChip({label: chip.dataset.label || "", color, icon}));
    }
}

/**
 * Redraws the chip in the editor's header from the name, color and icon as they stand, and the
 * group dialog's preview, which follows the same changes.
 *
 * @param {HTMLFormElement} form
 * @returns {void}
 */
export function refreshEditorChip(form) {
    refreshGroupPreview(form);
    const holder = form.closest(".modal-content")?.querySelector("[data-ttag-editor-tag]");
    if (!(holder instanceof HTMLElement)) {
        return;
    }
    const label = inputOf(form, "[data-ttag-editor-label]")?.value.trim() || "";
    if (label === "") {
        holder.replaceChildren();
        return;
    }
    holder.replaceChildren(buildTagChip({
        label,
        color: inputOf(form, "[data-ttag-editor-color]")?.value || "",
        icon: inputOf(form, "[data-ttag-editor-icon]")?.value.trim() || "",
    }));
}

/**
 * Stores a color in the form and marks the swatch that holds it, if any. An empty color is no
 * color, which marks no swatch and hides No Color.
 *
 * @param {HTMLFormElement} form
 * @param {string} color a palette token, a hex value, a CSS color name, or "" for none
 * @returns {void}
 */
export function setEditorColor(form, color) {
    const input = inputOf(form, "[data-ttag-editor-color]");
    if (!input) {
        return;
    }
    input.value = color;
    markSelectedColor(form, color);
    const dot = form.querySelector("[data-ttag-editor-color-dot]");
    if (dot instanceof HTMLElement) {
        dot.style.setProperty("--ttag-swatch-color", colorCssValue(color) || "transparent");
    }
    const noColor = form.querySelector("[data-ttag-editor-no-color]");
    if (noColor instanceof HTMLElement) {
        noColor.hidden = color === "";
    }
    refreshEditorChip(form);
    input.dispatchEvent(new Event("input", {bubbles: true}));
}

/**
 * Clears the color or the icon a dialog holds, so its grid shows no selection and a save stores
 * none. The bulk appearance dialog calls it when an action leaves Choose, and the sync settings
 * when New Tag Color or New Tag Icon leaves Color or Icon.
 *
 * @param {HTMLFormElement} form
 * @param {"color" | "icon"} kind
 * @returns {void}
 */
export function clearEditorAppearance(form, kind) {
    const input = inputOf(form, `[data-ttag-editor-${kind}]`);
    if (!input || input.value === "") {
        return;
    }
    if (kind === "color") {
        setEditorColor(form, "");
        return;
    }
    input.value = "";
    refreshEditorChip(form);
    input.dispatchEvent(new Event("input", {bubbles: true}));
}

/**
 * Adds a filter row to the group dialog from its template, under the next free index.
 *
 * @param {HTMLFormElement} form
 * @returns {HTMLElement | null} the new row
 */
export function addFilterRow(form) {
    const rows = form.querySelector("[data-ttag-filter-rows]");
    const template = form.querySelector("template[data-ttag-filter-template]");
    if (!(rows instanceof HTMLElement) || !(template instanceof HTMLTemplateElement)) {
        return null;
    }
    const index = Number(rows.dataset.nextIndex || "0");
    rows.dataset.nextIndex = String(index + 1);
    const fragment = /** @type {DocumentFragment} */ (template.content.cloneNode(true));
    fragment.querySelectorAll("[name], [data-combo]").forEach(function (field) {
        ["name", "data-combo"].forEach(function (attribute) {
            const value = field.getAttribute(attribute);
            if (value !== null) {
                field.setAttribute(attribute, value.replaceAll("__index__", String(index)));
            }
        });
    });
    const row = fragment.querySelector("[data-ttag-filter-row]");
    rows.append(fragment);
    initComboboxAuto();
    return row instanceof HTMLElement ? row : null;
}

/**
 * Offers the operators of the field a filter row now names, keeping the chosen one where the
 * new field has it.
 *
 * @param {HTMLElement} row the filter row
 * @param {string} field `name` or `titles`
 * @returns {void}
 */
export function syncFilterOperators(row, field) {
    const holder = row.querySelector("[data-ttag-filter-operator]");
    const combo = getComboboxFromElement(holder?.querySelector(".combobox") ?? null);
    if (!combo) {
        return;
    }
    const choices = FILTER_OPERATORS[/** @type {"name" | "titles"} */ (field)] || FILTER_OPERATORS.name;
    const current = String(combo.getValue());
    const kept = choices.some(([value]) => value === current) ? current : choices[0][0];
    combo.setOptions(choices.map(([value, label]) => ({value, label})), kept);
}

/**
 * Starts one dialog: the color popover behind Custom color, and in the tag editor the icon
 * picker over the open icon grid.
 *
 * @param {HTMLFormElement} form
 * @returns {void}
 */
export function mountEditor(form) {
    initComboboxAuto();
    const group = form.querySelector('input[name="group_id"]');
    form.dataset.groupBefore = group instanceof HTMLInputElement ? group.value : "0";
    syncGroupAppearance(form);
    syncBulkAppearance(form);
    const colorInput = inputOf(form, "[data-ttag-editor-color]");
    const popover = form.querySelector("[data-ttag-editor-color-popover]");
    if (colorInput && popover instanceof HTMLElement) {
        popover.innerHTML = renderColorPopoverBody();
        colorPickers.set(form, bindColorPopover({
            popover,
            getValue: () => colorInput.value,
            onChange: (color) => setEditorColor(form, color),
        }));
    }

    const iconInput = inputOf(form, "[data-ttag-editor-icon]");
    const grid = form.querySelector("[data-ttag-editor-icon-grid]");
    const more = form.querySelector("[data-ttag-editor-icon-more]");
    if (iconInput && grid instanceof HTMLElement && more instanceof HTMLElement) {
        initIconPicker({
            trigger: more,
            valueInput: iconInput,
            profile: "font-awesome-solid",
            inlineQuickPickRoot: grid,
            groupResults: false,
            allowEmpty: true,
            onCommit: () => refreshEditorChip(form),
        });
    }
}

/**
 * Shows a bulk picker only when its field is set to Choose, and clears the choice of a picker it
 * hides, so Choose shows no selection until a person picks one.
 *
 * @param {HTMLFormElement} form
 * @returns {void}
 */
function syncBulkAppearance(form) {
    form.querySelectorAll("[data-ttag-bulk-appearance-picker]").forEach((picker) => {
        if (!(picker instanceof HTMLElement)) {
            return;
        }
        const kind = picker.dataset.ttagBulkAppearancePicker;
        const action = form.querySelector(`input[name="${kind}_action"]`);
        picker.hidden = !(action instanceof HTMLInputElement) || action.value !== "set";
        if (picker.hidden && (kind === "color" || kind === "icon")) {
            clearEditorAppearance(form, kind);
        }
    });
}

/**
 * Offers inheritance for grouped tags and disables each picker while its value follows the group.
 *
 * @param {HTMLFormElement} form
 * @returns {void}
 */
function syncGroupAppearance(form) {
    const group = form.querySelector('input[name="group_id"]');
    const grouped = group instanceof HTMLInputElement && Number(group.value) > 0;
    form.querySelectorAll('input[name="follow_group_color"], input[name="follow_group_icon"]').forEach((checkbox) => {
        if (!(checkbox instanceof HTMLInputElement)) {
            return;
        }
        const label = checkbox.closest("label");
        checkbox.disabled = !grouped;
        if (!grouped) {
            checkbox.checked = false;
        }
        if (label) {
            label.hidden = !grouped;
        }
        const choice = label?.previousElementSibling;
        if (choice instanceof HTMLElement) {
            choice.inert = checkbox.checked;
        }
    });
}

/**
 * Opens the group dialog from the tag editor's New Group…, carrying the editor's unsaved fields
 * so saving the group, or Back to Tag, reopens the editor with them. The group the tag had
 * before goes back with them.
 *
 * @param {HTMLFormElement} form
 * @returns {void}
 */
function openNewGroup(form) {
    const htmx = /** @type {any} */ (window).htmx;
    if (!htmx || typeof htmx.ajax !== "function") {
        return;
    }
    const params = new URLSearchParams();
    for (const [key, value] of new FormData(form)) {
        if (key !== "_csrf" && typeof value === "string") {
            params.append("return[" + key + "]", key === "group_id" ? (form.dataset.groupBefore || "0") : value);
        }
    }
    htmx.ajax("GET", "/partials/tags/group-editor?" + params.toString(), {target: "#ctx-dialog-anchor", swap: "innerHTML"});
}

registerActions({
    "ttag-editor.group": function (element) {
        const form = formOf(element);
        if (!form) {
            return;
        }
        const group = form.querySelector('input[name="group_id"]');
        if (group instanceof HTMLInputElement && group.value === "new") {
            openNewGroup(form);
            return;
        }
        form.dataset.groupBefore = group instanceof HTMLInputElement ? group.value : "0";
        syncGroupAppearance(form);
    },
    "ttag-editor.mount": function (element) {
        if (element instanceof HTMLFormElement) {
            mountEditor(element);
        }
    },
    "ttag-editor.color": function (element) {
        const form = formOf(element);
        if (form) {
            setEditorColor(form, element.dataset.color || "");
        }
    },
    "ttag-editor.no-color": function (element) {
        const form = formOf(element);
        if (form) {
            setEditorColor(form, "");
        }
    },
    "ttag-editor.custom-color": function (element) {
        const form = formOf(element);
        const picker = form ? colorPickers.get(form) : undefined;
        const popover = form?.querySelector("[data-ttag-editor-color-popover]");
        if (!picker || !(popover instanceof HTMLElement)) {
            return;
        }
        if (popover.hidden) {
            picker.open(element);
        } else {
            picker.close();
        }
    },
    "ttag-editor.label": function (element) {
        const form = formOf(element);
        if (form) {
            refreshEditorChip(form);
        }
    },
    "ttag-editor.follow-group": function (element) {
        const form = formOf(element);
        if (form) {
            syncGroupAppearance(form);
        }
    },
    "ttag-editor.bulk-appearance": function (element) {
        const form = formOf(element);
        if (form) {
            syncBulkAppearance(form);
        }
    },
    "ttag-editor.add-filter": function (element) {
        const form = formOf(element);
        const row = form ? addFilterRow(form) : null;
        const value = row?.querySelector("input[name$='[value]']");
        if (value instanceof HTMLInputElement) {
            value.focus();
        }
    },
    "ttag-editor.remove-filter": function (element) {
        element.closest("[data-ttag-filter-row]")?.remove();
    },
    "ttag-editor.filter-field": function (element, event) {
        const row = element.closest("[data-ttag-filter-row]");
        if (row instanceof HTMLElement && event.target instanceof HTMLInputElement) {
            syncFilterOperators(row, event.target.value);
        }
    },
});
