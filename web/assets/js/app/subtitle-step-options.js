/**
 * The run options of a step 2 panel: the right panel, its fields and the preset menu.
 *
 * The panel carries the fields its tasks declare and their values as a JSON block, and this
 * module draws them with the Task Picker's own field renderer, so an option reads the same
 * in both places. A change sets the option in `app/subtitle-step-table` and asks for step 2
 * again, because the preview and the router's refusals depend on it. A preset replaces every
 * option with its values. Save As stores every shown option as a new preset of the step's one
 * task and selects it.
 */

import {getCombobox, initComboboxAuto} from "app/combobox";
import {countText} from "app/count-formatter";
import {registerActions} from "app/actions";
import {csrfToken} from "app/csrf";
import {extractErrorMessage, isolate} from "app/core";
import {pushLayer} from "app/escape-layers";
import {requestJson} from "app/json-request";
import {clearResults} from "app/subtitle-diff";
import {requestStepRender, setOption, stepAction, stepOptions, usePreset} from "app/subtitle-step-table";
import {groupedFieldsHtml, isSwitchedOff, readFieldValue, refreshSwitchDependents, suggestedCatalogs} from "app/task-picker-fields";
import {toast} from "app/toast";
import {getTokenField, initTokenFieldsAuto} from "app/token-field";
import {prefetchValueCatalogs} from "app/value-catalogs";

/** The longest help a hover may carry, as `HelpIcon::MAX_HOVER_LENGTH` says. */
const MAX_HOVER_LENGTH = 100;

/** Whether the Options fold is open, which holds across the redraws of one step 2. */
let open = false;
/** Whether the panel's More Options fold is open, which holds across the redraws of one step 2. */
let moreOpen = false;
let fixTimer = 0;
let glowTimer = 0;
/** @type {HTMLElement | null} */
let glowingRow = null;
/** @type {Map<string, string|undefined>} */
const defaultValues = new Map();
/** @type {import("app/escape-layers").EscapeLayer | null} */
let nameLayer = null;
let saving = false;

/** Closes the fold, for a new step 2. */
export function resetOptions() {
    open = false;
    moreOpen = false;
    window.clearTimeout(glowTimer);
    glowingRow?.classList.remove("is-guided");
    glowingRow = null;
    defaultValues.clear();
}

/**
 * Shows or hides the options panel as the person left it. Step 2 calls it before a drawn step enters the
 * page as well, because the panel takes its width from the cues.
 *
 * @param {ParentNode} root
 */
export function openOptions(root) {
    const host = root.querySelector("[data-step-options]");
    if (!(host instanceof HTMLElement)) {
        return;
    }
    host.hidden = !open;
    host.closest("[data-step-layout]")?.toggleAttribute("data-options-open", open);
    root.querySelectorAll("[data-action=\"subtitles.diff-options\"]").forEach((button) => {
        button.setAttribute("aria-expanded", open ? "true" : "false");
    });
}

/**
 * Draws the fold's fields from the panel's schema block and opens or closes the fold. A
 * field being edited keeps its element, so the redraw its change asks for never takes the
 * caret away.
 *
 * @param {ParentNode} root
 */
export function paintOptions(root) {
    const host = root.querySelector("[data-step-options]");
    if (!(host instanceof HTMLElement)) {
        return;
    }
    openOptions(root);
    const fields = host.querySelector("[data-step-options-fields]");
    const schema = host.querySelector("[data-step-options-schema]");
    if (!(fields instanceof HTMLElement) || !schema) {
        return;
    }
    if (fields.dataset.drawn !== "1") {
        const json = schema.textContent || "{}";
        void prefetchValueCatalogs(suggestedCatalogs(schemaFields(json)));
        fields.innerHTML = optionFieldsHtml(json, fields.closest(".sm-cv-fields") !== null);
        initTokenFieldsAuto(fields);
        initComboboxAuto();
        // A combobox reports a committed value through its API, not a change event.
        fields.querySelectorAll("[data-field-type=\"select\"][data-option-key]").forEach((control) => {
            getCombobox(control.id)?.subscribe(() => applyControl(control));
        });
        fields.querySelectorAll(".option-row").forEach((row) => {
            const description = row.querySelector(".option-row-desc")?.textContent?.trim() || "";
            if (description !== "" && description.length <= MAX_HOVER_LENGTH) {
                hoverHost(row)?.setAttribute("data-tooltip", description);
            }
        });
        // A redraw that replaces the fields keeps the fold as the person left it.
        fields.querySelectorAll("details[data-more]").forEach((fold) => {
            /** @type {HTMLDetailsElement} */ (fold).open = moreOpen;
            fold.addEventListener("toggle", () => {
                moreOpen = /** @type {HTMLDetailsElement} */ (fold).open;
            });
        });
        fields.dataset.drawn = "1";
    }
    refreshSwitchDependents(fields);
    if (defaultValues.size === 0) {
        fields.querySelectorAll("[data-option-key]").forEach((control) => {
            defaultValues.set(String(control.getAttribute("data-option-key")), JSON.stringify(readFieldValue(control)));
        });
    }
    refreshMoreOptions(fields);
}

/**
 * The element an option's hover sits on: the row, or the label alone where the control opens a
 * menu, because a combobox's menu is in the top layer, above every tooltip.
 *
 * @param {Element} row
 * @returns {Element | null}
 */
function hoverHost(row) {
    return row.querySelector(".combobox, .token-field, [data-combo]") ? row.querySelector(".option-row-label") : row;
}

/**
 * The closed fold shows how many of its options differ from the step's initial defaults. An
 * option its switch folds away is not counted, because the fold does not show it and its value
 * does nothing while the switch is off.
 */
function refreshMoreOptions(fields) {
    fields.querySelectorAll("[data-more]").forEach((fold) => {
        const meta = fold.querySelector("[data-more-meta]");
        if (!meta) {
            return;
        }
        const controls = Array.from(fold.querySelectorAll(".option-row [data-option-key]")).filter((control) => !isSwitchedOff(control));
        const changed = controls.filter((control) =>
            JSON.stringify(readFieldValue(control)) !== defaultValues.get(String(control.getAttribute("data-option-key")))).length;
        const total = controls.length;
        meta.textContent = countText(total, "option", "options");
        if (changed > 0) {
            const note = document.createElement("span");
            note.className = "option-fold-changed";
            note.textContent = changed + " changed";
            meta.append(", ", note);
        }
    });
}

/**
 * The fields of a schema block, drawn as the Task Picker draws a task's own options: under
 * their headings, with the folded ones in a closed fold, at the small row size. Ids are
 * renamed, so a label never names a Task Picker field that is also in the page. `flush`
 * drops the rows' side padding, for the Convert step, whose panel already insets them.
 *
 * @param {string} json
 * @param {boolean} [flush=false]
 * @returns {string}
 */
export function optionFieldsHtml(json, flush = false) {
    /** @type {{fields?: unknown, values?: unknown}} */
    let parsed = {};
    try {
        parsed = JSON.parse(json);
    } catch {
        return "";
    }
    const fields = Array.isArray(parsed.fields) ? parsed.fields : [];
    const values = typeof parsed.values === "object" && parsed.values !== null ? /** @type {Record<string, unknown>} */ (parsed.values) : {};
    const html = groupedFieldsHtml(/** @type {Record<string, unknown>[]} */ (fields), values, "More Options", {
        rowsClass: flush ? "option-rows--sm option-rows--flush" : "option-rows--sm",
    })
        .replaceAll("picker-opt-", "sm-step-opt-");

    return `<div class="sm-step-options-groups">${html}</div>`;
}

/**
 * The fields of a schema block, or none when it is not JSON.
 *
 * @param {string} json
 * @returns {Record<string, unknown>[]}
 */
function schemaFields(json) {
    try {
        const parsed = JSON.parse(json);
        return Array.isArray(parsed?.fields) ? parsed.fields : [];
    } catch {
        return [];
    }
}

/**
 * Sets the option of the field a change event comes from.
 *
 * @param {Event} event
 */
function changeOption(event) {
    const target = event.target;
    // A token field reports through its hidden input. Its text input changes on the way to a
    // token, before the token exists. A combobox reports through its API.
    if (!(target instanceof Element) || target.classList.contains("token-field-text") || target.closest("[data-combo]")) {
        return;
    }
    const control = target.closest("#subtitle-manager [data-step-options-fields] [data-option-key]");
    if (control) {
        applyControl(control);
    }
}

/**
 * Runs a change that shows or hides options, then scrolls the panel so the row of the option
 * the person changed stays where it was on screen, rather than where the options around it
 * would push it.
 *
 * @param {Element} control
 * @param {() => void} change
 */
export function keepInPlace(control, change) {
    const row = control.closest(".option-row");
    const panel = control.closest("[data-step-options]");
    const before = row?.getBoundingClientRect().top ?? 0;
    change();
    if (row && panel) {
        panel.scrollTop += row.getBoundingClientRect().top - before;
    }
}

/**
 * Sets the option one field holds and asks for step 2 again.
 *
 * @param {Element} control
 */
function applyControl(control) {
    const key = String(control.getAttribute("data-option-key") || "");
    setOption(key, readFieldValue(control));
    if (key === "convert_to_mkv") {
        // The option set by hand is for every video, not only for those the question named.
        setOption("convert_only_needed", undefined);
    }
    const fields = control.closest("[data-step-options-fields]");
    if (fields instanceof HTMLElement) {
        keepInPlace(control, () => refreshSwitchDependents(fields));
        refreshMoreOptions(fields);
    }
    clearResults();
    if (stepAction() === "fix" || stepAction() === "cover") {
        window.clearTimeout(fixTimer);
        fixTimer = window.setTimeout(requestStepRender, 350);
    } else {
        requestStepRender();
    }
}

document.addEventListener("change", changeOption);

/**
 * Shows the name field of Save As in place of its button, or the button again.
 *
 * @param {Element} element any element inside the Save As group
 * @param {boolean} naming
 */
function showSaveName(element, naming) {
    const group = element.closest("[data-save-task]");
    const field = group?.querySelector("[data-save-name]");
    const button = group?.querySelector("[data-action=\"subtitles.preset-save-as\"]");
    const input = group?.querySelector("[data-preset-name]");
    if (!(field instanceof HTMLElement) || !(button instanceof HTMLElement) || !(input instanceof HTMLInputElement)) {
        return;
    }
    field.hidden = !naming;
    button.hidden = naming;
    nameLayer?.release();
    nameLayer = null;
    if (naming) {
        input.value = "";
        input.focus();
        nameLayer = pushLayer({element: field, dismiss: () => showSaveName(field, false), returnFocus: button});
    } else if (group?.contains(document.activeElement) && document.activeElement !== button) {
        button.focus();
    }
}

/**
 * Every option the panel shows, with the values the user set over the drawn ones.
 *
 * @param {Element} element any element inside step 2
 * @returns {Record<string, unknown>}
 */
function shownValues(element) {
    const block = element.closest("#subtitle-manager")?.querySelector("[data-step-options-schema]");
    /** @type {Record<string, unknown>} */
    let drawn = {};
    try {
        const parsed = JSON.parse(block?.textContent || "{}");
        drawn = parsed && typeof parsed.values === "object" && parsed.values !== null ? parsed.values : {};
    } catch {
        drawn = {};
    }
    return {...drawn, ...stepOptions()};
}

/**
 * Stores the shown options as a new preset of the step's task, then selects it.
 *
 * @param {Element} element any element inside the Save As group
 */
async function savePreset(element) {
    const group = element.closest("[data-save-task]");
    const input = group?.querySelector("[data-preset-name]");
    if (!(group instanceof HTMLElement) || !(input instanceof HTMLInputElement)) {
        return;
    }
    const name = input.value.trim();
    if (name === "") {
        toast.warning("Enter a preset name.", {anchor: input});
        return;
    }
    // A second Enter or click while the first request runs would create the name twice.
    if (saving) {
        return;
    }
    const options = shownValues(group);
    saving = true;
    const response = await requestJson("/ui/tasks/presets/create", {
        json: {task_key: String(group.dataset.saveTask || ""), preset_name: name, options, _csrf: csrfToken()},
    }).finally(() => {
        saving = false;
    });
    const json = response.data;
    if (!response.ok || !json?.ok) {
        toast.error(extractErrorMessage(json, "Failed to create preset."), {anchor: input});
        return;
    }
    toast.success(`Preset “${isolate(name)}” created.`);
    showSaveName(group, false);
    usePreset(String(json.data?.preset_id ?? ""), options);
    clearResults();
    requestStepRender();
}

document.addEventListener("keydown", (event) => {
    const target = event.target;
    if (event.key === "Enter" && !event.isComposing && target instanceof HTMLInputElement && target.matches("[data-save-task] [data-preset-name]")) {
        event.preventDefault();
        void savePreset(target);
    }
});

registerActions({
    "subtitles.preset-save-as": (element) => showSaveName(element, true),
    "subtitles.preset-save-cancel": (element) => showSaveName(element, false),
    "subtitles.preset-save-confirm": (element) => {
        void savePreset(element);
    },
    "subtitles.diff-options": (element) => {
        open = !open;
        const root = element.closest("#subtitle-manager");
        if (root instanceof HTMLElement) {
            paintOptions(root);
        }
    },
    "subtitles.step-preset": (element) => {
        const input = element instanceof HTMLSelectElement ? element : element.querySelector('input[name="subtitle_step_preset"]');
        if (!(input instanceof HTMLInputElement || input instanceof HTMLSelectElement) || input.value === "custom") {
            return;
        }
        /** @type {Record<string, unknown>} */
        let values = {};
        try {
            if (element instanceof HTMLSelectElement) {
                const option = element.selectedOptions[0];
                values = option?.dataset.options ? JSON.parse(option.dataset.options) : {};
            } else {
                const presets = JSON.parse(element.dataset.presetValues || "{}");
                values = presets[input.value] || {};
            }
        } catch {
            values = {};
        }
        usePreset(input.value, values);
        clearResults();
        requestStepRender();
    },
    "subtitles.fix-option": (element) => {
        const root = element.closest("#subtitle-manager");
        const key = String(element.getAttribute("data-option") || "");
        open = true;
        if (root instanceof HTMLElement) {
            paintOptions(root);
        }
        const control = root?.querySelector(`[data-step-options-fields] [data-option-key="${CSS.escape(key)}"]`);
        if (control instanceof HTMLElement) {
            const row = /** @type {HTMLElement | null} */ (control.closest(".option-row"));
            const fold = control.closest("details[data-more]");
            if (fold instanceof HTMLDetailsElement) {
                fold.open = true;
            }
            window.clearTimeout(glowTimer);
            glowingRow?.classList.remove("is-guided");
            if (row) {
                row.classList.add("is-guided");
                glowingRow = row;
                glowTimer = window.setTimeout(() => {
                    row.classList.remove("is-guided");
                    if (glowingRow === row) {
                        glowingRow = null;
                    }
                }, 3200);
            }
            row?.scrollIntoView?.({block: "center"});
            const tokenField = control.id !== "" ? getTokenField(control.id) : null;
            if (tokenField) {
                tokenField.focus();
            } else {
                control.focus();
            }
        }
    },
});
