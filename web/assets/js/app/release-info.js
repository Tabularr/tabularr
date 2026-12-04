/**
 * Tracks release edits and preserves untouched values across modal swaps. Save waits for a
 * changed field or a reset, and Retry Update, which repeats a failed remote update, does not.
 */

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
    form.querySelectorAll("[data-release-field]").forEach((el) => {
        if (!(el instanceof HTMLInputElement || el instanceof HTMLSelectElement || el instanceof HTMLTextAreaElement)) {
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
        el.addEventListener(checkbox || el instanceof HTMLSelectElement ? "change" : "input", () => {
            sync(true);
            if (field === "quality_name" && el instanceof HTMLSelectElement) {
                const option = el.selectedOptions[0];
                for (const name of ["source", "resolution"]) {
                    const derived = form.querySelector('[data-release-derived="' + name + '"]');
                    if (derived instanceof HTMLOutputElement) {
                        derived.value = option?.dataset[name] || "Unknown";
                    }
                }
            }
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
