/**
 * The Automatic toggle on a numeric setting.
 *
 * The markup in src/Web/Views/partials/_automatic-number-field.php carries two inputs
 * sharing one field name, a hidden one holding the auto sentinel and a number input, and
 * relies on one of them being enabled, because a disabled input is not submitted. This
 * module keeps that invariant as the checkbox changes.
 *
 * It enhances markup that is already correct rather than assembling it. Without this file
 * the page still posts a valid value for whichever mode it was rendered in and only the
 * switch between modes without a reload is lost. A settings form that posts nothing when a
 * script fails to load is a worse failure than one that cannot change a mode.
 *
 * It exports read and write helpers because two inputs sharing one name are invisible to
 * anything that maps a form to a name and a value, which is what settings-defaults.js does
 * for Reset, for the hover preview and for both dirty-state baselines. Left to that path it
 * records whichever input came last, which makes an unchanged field impossible to detect and
 * writes the sentinel into a number box that blanks it. The pair is therefore read and
 * written here, through {@link automaticFieldEffectiveValue} and
 * {@link applyAutomaticFieldValue}, and the rest of the settings JavaScript treats one of
 * these containers as one field.
 */

/**
 * The three elements of one field, or null when the markup is incomplete.
 *
 * @param {Element} field
 * @returns {{toggle: HTMLInputElement, sentinel: HTMLInputElement, number: HTMLInputElement}|null}
 */
function partsOf(field) {
    const toggle = field.querySelector("[data-automatic-toggle]");
    const sentinel = field.querySelector("[data-automatic-sentinel]");
    const number = field.querySelector("[data-automatic-number]");
    if (!toggle || !sentinel || !number) {
        return null;
    }
    return {toggle, sentinel, number};
}

/**
 * Returns the container this control belongs to, or null for an ordinary field.
 *
 * It is exported because the form-wide helpers in settings-defaults.js have to recognize such
 * a field and treat it as one field. Two inputs share the key's name here, and anything that
 * maps a name to a value over the raw controls records whichever came last.
 *
 * @param {Element} el
 * @returns {Element|null}
 */
export function automaticFieldOf(el) {
    return el.closest("[data-automatic-field]");
}

/**
 * Returns what this field would submit now, which is the sentinel while Automatic is on and
 * the number otherwise.
 *
 * It is the value the server receives, because a disabled input is not submitted.
 *
 * The sentinel string is read out of the markup rather than written here. PHP's
 * `SettingsRegistry::AUTO` is its one authority, and a copy in JavaScript is free to drift
 * into pinning the number that happened to be on screen.
 *
 * @param {Element} field
 * @returns {string}
 */
export function automaticFieldEffectiveValue(field) {
    const parts = partsOf(field);
    if (!parts) {
        return "";
    }
    return parts.toggle.checked ? parts.sentinel.value : parts.number.value;
}

/**
 * Puts this field into the mode `value` describes: the sentinel turns Automatic on and
 * anything else pins that number.
 *
 * The number input keeps its own value when Automatic is turned on, so turning it off again
 * lands on what was there rather than on a blank box.
 *
 * @param {Element} field
 * @param {string} value
 */
export function applyAutomaticFieldValue(field, value) {
    const parts = partsOf(field);
    if (!parts) {
        return;
    }

    const auto = value === parts.sentinel.value;
    parts.toggle.checked = auto;
    if (!auto) {
        // Assigned in the manual branch alone, because the browser sanitizes the sentinel
        // written to a number input to the empty string and the box would be blanked rather
        // than the mode switched.
        parts.number.value = value;
    }

    syncField(field);
}

/** Applies one field's toggle state to its two inputs. */
function syncField(field) {
    const parts = partsOf(field);
    if (!parts) {
        return;
    }
    const {toggle, sentinel, number} = parts;

    const auto = toggle.checked;

    // One of the two is submitted and the other never is.
    sentinel.disabled = !auto;
    number.disabled = auto;

    const resolved = field.querySelector("[data-automatic-resolved]");
    if (resolved) {
        // The derivation describes what Automatic would pick, and shown beside a pinned
        // number it reads as a description of that number.
        resolved.hidden = !auto;
    }
}

/**
 * Wires the note that says what Automatic resolved to, beside a choice field.
 *
 * The numeric fields above carry their derivation inside a three-part container. A combobox
 * whose list holds an Automatic entry, such as the timezone picker, has no such container.
 * Naming the resolved value inside the option's label puts a sentence in a list of about 440
 * bare zone ids and repeats it on the closed control, in the narrowest column on the page.
 *
 * The note sits beside the control, as the unit suffixes on this page do, and shows only
 * while Automatic is selected, because a resolved value printed next to a zone pinned by
 * hand reads as a description of that zone.
 *
 * The sentinel string comes off the element's `data-automatic-value` rather than from a
 * literal here, for the reason {@link automaticFieldEffectiveValue} gives:
 * `SettingsRegistry::AUTO` is its one authority.
 *
 * @param {ParentNode} [root]
 */
export function initAutomaticResolvedLabels(root = document) {
    root.querySelectorAll("[data-automatic-resolved-for]").forEach((label) => {
        const name = label.getAttribute("data-automatic-resolved-for") || "";
        const sentinel = label.getAttribute("data-automatic-value") || "";
        if (name === "") {
            return;
        }
        const control = document.querySelector("[name=\"" + CSS.escape(name) + "\"]");
        if (!(control instanceof HTMLInputElement || control instanceof HTMLSelectElement)) {
            return;
        }

        const sync = () => {
            /** @type {HTMLElement} */ (label).hidden = control.value !== sentinel;
        };
        // The combobox commits through this hidden input and fires `change` on it.
        control.addEventListener("change", sync);
        sync();
    });
}

/**
 * Wires a row that shows only while a choice field resolves to one value.
 *
 * The row names the field in `data-resolved-choice-for` and the value it shows for in
 * `data-resolved-choice-shows`. Automatic counts as the value it resolves to on this host,
 * which the server writes into `data-automatic-resolves-to`, so the Windows Path Limit
 * shows under Automatic on a Windows host and stays hidden under it elsewhere.
 *
 * The row is hidden rather than removed, so its input still posts the stored value.
 *
 * @param {ParentNode} [root]
 */
export function initResolvedChoiceRows(root = document) {
    root.querySelectorAll("[data-resolved-choice-for]").forEach((row) => {
        const name = row.getAttribute("data-resolved-choice-for") || "";
        const shows = row.getAttribute("data-resolved-choice-shows") || "";
        const sentinel = row.getAttribute("data-automatic-value") || "";
        const resolvesTo = row.getAttribute("data-automatic-resolves-to") || "";
        if (name === "") {
            return;
        }
        const control = document.querySelector("[name=\"" + CSS.escape(name) + "\"]");
        if (!(control instanceof HTMLInputElement || control instanceof HTMLSelectElement)) {
            return;
        }

        const sync = () => {
            const effective = sentinel !== "" && control.value === sentinel ? resolvesTo : control.value;
            /** @type {HTMLElement} */ (row).hidden = effective !== shows;
        };
        control.addEventListener("change", sync);
        sync();
    });
}

export function initAutomaticSettingFields(root = document) {
    const fields = root.querySelectorAll("[data-automatic-field]");
    fields.forEach((field) => {
        const toggle = field.querySelector("[data-automatic-toggle]");
        if (!toggle || toggle.dataset.automaticBound === "1") {
            return;
        }
        toggle.dataset.automaticBound = "1";

        toggle.addEventListener("change", () => {
            syncField(field);
            if (!toggle.checked) {
                // Turning Automatic off pins the value in effect, so the box is focused and
                // editable. The server prefilled the number with the resolved value.
                const number = field.querySelector("[data-automatic-number]");
                if (number) {
                    number.focus();
                    number.select();
                }
            }
        });

        // Assert the rendered state again on load, because a browser restoring form state
        // after a back or forward navigation hands back a checkbox whose `checked` no longer
        // matches the `disabled` attributes the server wrote.
        syncField(field);
    });
}
