/**
 * Turns an option off with its reason, and on again.
 *
 * The line under the option and the control's `data-option-reason` come from
 * `App\Web\Presenters\OptionReason`. The line shows only while the option is off, and it
 * describes the control only then, because a referenced element is read out even when hidden.
 */

/**
 * @param {HTMLInputElement} control the option's checkbox
 * @param {boolean} off
 */
export function setOptionOff(control, off) {
    control.disabled = off;
    control.closest("label")?.classList.toggle("is-disabled", off);
    const id = control.dataset.optionReason || "";
    const line = id === "" ? null : document.getElementById(id);
    if (!line) {
        return;
    }
    line.hidden = !off;
    describeBy(control, id, off);
}

/**
 * Adds or removes one id of a control's `aria-describedby`, keeping the others.
 *
 * @param {Element} control
 * @param {string} id
 * @param {boolean} on
 */
export function describeBy(control, id, on) {
    const ids = (control.getAttribute("aria-describedby") || "")
        .split(/\s+/)
        .filter((part) => part !== "" && part !== id);
    if (on) {
        ids.push(id);
    }
    if (ids.length === 0) {
        control.removeAttribute("aria-describedby");
    } else {
        control.setAttribute("aria-describedby", ids.join(" "));
    }
}
