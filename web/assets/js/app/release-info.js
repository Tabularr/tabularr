/**
 * Tracks release edits and preserves untouched values across modal swaps. Save waits for a
 * changed field or a reset, and Retry Update, which repeats a failed remote update, does not.
 * Quality is a combobox, whose host carries the field's data and whose hidden input posts
 * `quality_name`, and each of its options names the source and resolution it sets.
 */

import {getComboboxFromElement, initComboboxAuto} from "app/combobox";

/** @param {HTMLFormElement} form */
export function initReleaseInfoForm(form) {
    const controls = new Map();
    const submit = form.querySelector('button[type="submit"]');
    const retry = form.dataset.releaseRetry === "1";
    const syncCommit = () => {
        if (submit instanceof HTMLButtonElement) {
            submit.disabled = !retry && form.querySelector('input[name="changed[]"]:not(:disabled), input[name="reset[]"]:checked') === null;
        }
    };
    initComboboxAuto();
    form.querySelectorAll("[data-release-field]").forEach((el) => {
        const combo = el instanceof HTMLDivElement ? getComboboxFromElement(el) : null;
        if (combo) {
            trackCombobox(form, el, combo, controls);
            return;
        }
        if (!(el instanceof HTMLInputElement || el instanceof HTMLTextAreaElement)) {
            return;
        }
        const field = el.dataset.releaseField || "";
        const changed = form.querySelector('[data-changed-for="' + field + '"]');
        const reset = form.querySelector('[data-release-reset="' + field + '"]');
        const pending = changed instanceof HTMLInputElement && !changed.disabled;
        const mixed = el.dataset.mixed === "1";
        const original = el.dataset.original ?? "";
        const checkbox = el instanceof HTMLInputElement && el.type === "checkbox";
        let touched = false;
        const current = () => checkbox ? (el.checked ? "1" : "0") : el.value;
        const sync = (edited = false) => {
            touched ||= edited;
            const resetting = reset instanceof HTMLInputElement && reset.checked;
            const dirty = !resetting && (pending || (touched && (mixed || current() !== original)));
            el.disabled = resetting;
            if (changed instanceof HTMLInputElement) {
                changed.disabled = !dirty;
            }
            if (checkbox && dirty) {
                el.removeAttribute("data-effective-state");
                el.indeterminate = false;
                el.setAttribute("aria-checked", el.checked ? "true" : "false");
            }
        };
        controls.set(field, {el, sync});
        el.addEventListener(checkbox ? "change" : "input", () => {
            sync(true);
            if (checkbox && el.checked && (field === "proper" || field === "repack")) {
                const other = controls.get(field === "proper" ? "repack" : "proper");
                if (other && other.el instanceof HTMLInputElement && !other.el.disabled) {
                    other.el.checked = false;
                    other.sync(true);
                }
            }
        });
        if (reset instanceof HTMLInputElement) {
            reset.addEventListener("change", () => sync());
            if (reset.checked) {
                sync();
            }
        }
    });
    // Registered after the fields' own listeners, so it reads the state they leave.
    form.addEventListener("input", syncCommit);
    form.addEventListener("change", syncCommit);
    syncCommit();
}

/**
 * Tracks the Quality combobox as the loop above tracks a field: a pick marks it changed unless
 * it returns to the original, a reset disables it and keeps its value out of the post, and the
 * source and resolution beside it follow the picked quality.
 *
 * @param {HTMLFormElement} form
 * @param {HTMLElement} host
 * @param {import("app/combobox").ComboboxApi} combo
 * @param {Map<string, {el: Element, sync: (edited?: boolean) => void}>} controls
 */
function trackCombobox(form, host, combo, controls) {
    const field = host.dataset.releaseField || "";
    const changed = form.querySelector('[data-changed-for="' + field + '"]');
    const reset = form.querySelector('[data-release-reset="' + field + '"]');
    const pending = changed instanceof HTMLInputElement && !changed.disabled;
    const mixed = host.dataset.mixed === "1";
    const original = host.dataset.original ?? "";
    const posted = host.querySelector('input[type="hidden"][name]');
    let touched = false;
    const sync = (edited = false) => {
        touched ||= edited;
        const resetting = reset instanceof HTMLInputElement && reset.checked;
        const dirty = !resetting && (pending || (touched && (mixed || String(combo.getValue()) !== original)));
        combo.setDisabled(resetting);
        if (posted instanceof HTMLInputElement) {
            posted.disabled = resetting;
        }
        if (changed instanceof HTMLInputElement) {
            changed.disabled = !dirty;
        }
    };
    controls.set(field, {el: host, sync});
    combo.subscribe((value) => {
        sync(true);
        const option = /** @type {Record<string, unknown> | undefined} */ (combo.getOptions().find((each) => each.value === value));
        for (const name of ["source", "resolution"]) {
            const derived = form.querySelector('[data-release-derived="' + name + '"]');
            if (derived instanceof HTMLOutputElement) {
                derived.value = String(option?.[name] || "") || "Unknown";
            }
        }
        // The pick changes the form, as the select's change did, so Save follows it.
        form.dispatchEvent(new Event("change"));
    });
    if (reset instanceof HTMLInputElement) {
        reset.addEventListener("change", () => sync());
        if (reset.checked) {
            sync();
        }
    }
}
