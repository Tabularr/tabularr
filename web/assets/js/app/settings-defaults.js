/**
 * Previews settings defaults on hover and loads them after confirmation.
 * Reset compares controls with `data-defaults`. Save compares them with `_savedBaseline`.
 */

import {registerActions} from "app/actions";
import {confirmDialog} from "app/confirm";
import {getComboboxFromElement} from "app/combobox";
import {inlineStatusHtml} from "app/inline-status";
import {
    applyAutomaticFieldValue,
    automaticFieldEffectiveValue,
    automaticFieldOf,
} from "app/settings-automatic";
import {getTokenField} from "app/token-field";

// --- Module-private helpers ---

/**
 * The token field whose hidden input this is, or null. A token field draws its values from
 * its own list, so a value written to the hidden input alone would change what posts and
 * leave the tokens showing the old list.
 *
 * @param {Element} el
 */
function tokenFieldOfHidden(el) {
    const host = el instanceof HTMLInputElement && el.type === "hidden" ? el.closest("[data-token-field]") : null;
    return host && host.id ? {host: /** @type {HTMLElement} */ (host), field: getTokenField(host.id)} : null;
}

/**
 * Writes a comma string into a token field as its values.
 * @param {{field: import("app/token-field").TokenField | null}} token
 * @param {string} value
 */
function setTokenFieldValue(token, value) {
    token.field?.setValues(value.split(",").map(function (part) { return part.trim(); }));
}

/**
 * Returns every named control in the form, one entry per logical field.
 *
 * An Automatic field contributes one entry rather than two. Its markup carries a hidden
 * sentinel input and a number input sharing the key's name with one of them enabled, so a
 * map from a name to a value built over the raw controls keeps whichever came last and every
 * comparison against it reports a difference that is not there, which leaves Save and Reset
 * permanently enabled on the pages that have such a field. The first control in DOM order
 * represents the field, and the partial writes the sentinel first, so that is the input that
 * carries the name in both modes.
 *
 * A toggle switch is represented by its hidden input, which carries the name. The sibling
 * checkbox is visual and has no name. A radio group is represented by its first radio, and
 * its value is the checked one's.
 *
 * @param {HTMLFormElement} form
 * @returns {Element[]}
 */
function logicalFields(form) {
    /** @type {Element[]} */
    const out = [];
    /** @type {Element[]} */
    const seenAutomatic = [];
    /** @type {string[]} */
    const seenRadioGroups = [];

    form.querySelectorAll("input[name], select[name], textarea[name]").forEach(function (el) {
        if (el.closest("[data-settings-form-exclude]") !== null) {
            return;
        }
        if (isRadio(el)) {
            if (seenRadioGroups.indexOf(el.name) !== -1) {
                return;
            }
            seenRadioGroups.push(el.name);
        }
        const auto = automaticFieldOf(el);
        if (auto !== null) {
            if (seenAutomatic.indexOf(auto) !== -1) {
                return;
            }
            seenAutomatic.push(auto);
        }
        out.push(el);
    });

    return out;
}

/**
 * Iterates the named form controls, one call per logical field.
 *
 * @param {HTMLFormElement} form
 * @param {(el: Element) => void} fn
 */
function namedFields(form, fn) {
    logicalFields(form).forEach(fn);
}

/**
 * Takes a string snapshot of a form field.
 * @param {Element} el
 * @returns {string}
 */
function snapshotField(el) {
    const auto = automaticFieldOf(el);
    if (auto !== null) {
        // The value that would be submitted, which is the sentinel or the number and never
        // both. See settings-automatic.js.
        return automaticFieldEffectiveValue(auto);
    }
    if (isToggleHidden(el)) {
        const cb = /** @type {HTMLInputElement|null} */ (el.nextElementSibling);
        return cb && cb.checked !== isInverted(cb) ? "1" : "0";
    }
    if (isRadio(el)) {
        const checked = radioGroup(el).find(function (radio) { return radio.checked; });
        return checked ? checked.value : "";
    }
    if (el instanceof HTMLSelectElement) {
        return el.options[el.selectedIndex] ? el.options[el.selectedIndex].value : "";
    }
    return /** @type {HTMLInputElement|HTMLTextAreaElement} */ (el).value;
}

/**
 * @param {Element} el
 * @returns {boolean}
 */
function isToggleHidden(el) {
    return el instanceof HTMLInputElement
        && el.type === "hidden"
        && el.parentElement !== null
        && el.parentElement.classList.contains("switch");
}

/**
 * Whether a switch is on while its setting is off, as `ToggleSwitch::setting()` draws one whose
 * name says the opposite of its key. Its hidden field still holds the stored value.
 *
 * @param {HTMLInputElement|null} cb
 * @returns {boolean}
 */
function isInverted(cb) {
    return cb !== null && cb.dataset.inverted === "1";
}

/**
 * @param {Element} el
 * @returns {HTMLInputElement|null}
 */
function toggleCheckbox(el) {
    if (!isToggleHidden(el)) {
        return null;
    }
    const cb = /** @type {HTMLInputElement|null} */ (el.nextElementSibling);
    return (cb && cb.type === "checkbox") ? cb : null;
}

/**
 * @param {Element} el
 * @returns {el is HTMLInputElement}
 */
function isRadio(el) {
    return el instanceof HTMLInputElement && el.type === "radio";
}

/**
 * Every radio in the form that shares this radio's name.
 * @param {HTMLInputElement} radio
 * @returns {HTMLInputElement[]}
 */
function radioGroup(radio) {
    const form = radio.form;
    if (!form) {
        return [radio];
    }
    return Array.from(form.querySelectorAll("input[type=radio]")).filter(function (other) {
        return other instanceof HTMLInputElement && other.name === radio.name;
    }).map(function (other) { return /** @type {HTMLInputElement} */ (other); });
}

/**
 * Checks the radio of this group whose value is `value`, and returns the one now checked.
 * @param {HTMLInputElement} radio Any radio of the group.
 * @param {string} value
 * @returns {HTMLInputElement|null}
 */
function checkRadioValue(radio, value) {
    const match = radioGroup(radio).find(function (other) { return other.value === value; }) || null;
    if (match) {
        match.checked = true;
        writeRowChoice(match);
    }
    return match;
}

/**
 * Writes a checked radio's value onto its settings row as `data-choice`, so text in the row
 * that describes each choice can follow it in CSS.
 *
 * @param {Element} radio
 */
export function writeRowChoice(radio) {
    const row = radio.closest(".settings-row");
    if (row instanceof HTMLElement && radio instanceof HTMLInputElement && radio.checked) {
        row.dataset.choice = radio.value;
    }
}

/**
 * Applies the baseline values to every field in the form.
 * @param {HTMLFormElement} form
 * @param {Object<string,string>} defaults
 * @param {boolean} highlight
 * @param {boolean} fireEvents
 */
function applyDefaults(form, defaults, highlight, fireEvents) {
    namedFields(form, function (el) {
        /** @type {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} */
        const field = /** @type {*} */ (el);
        const name = field.name;
        if (!(name in defaults)) {
            return;
        }

        const defVal = defaults[name];
        const row = el.closest(".settings-row");
        let changed = false;
        const autoField = automaticFieldOf(el);
        const token = tokenFieldOfHidden(el);

        if (autoField !== null) {
            // Both of the field's inputs are set from this one default, in the mode it
            // describes. The generic path below writes it onto each control, which puts the
            // sentinel into a number box, where the browser sanitizes it to "" and leaves
            // Automatic switched off.
            changed = (automaticFieldEffectiveValue(autoField) !== defVal);
            applyAutomaticFieldValue(autoField, defVal);
        } else if (isToggleHidden(el)) {
            const cb = toggleCheckbox(el);
            const isChecked = (defVal === "1") !== isInverted(cb);
            const oldChecked = cb ? cb.checked : false;
            changed = (oldChecked !== isChecked);
            field.value = defVal === "1" ? "1" : "0";
            if (cb) {
                cb.checked = isChecked;
                if (fireEvents) {
                    cb.dispatchEvent(new Event("change", {bubbles: true}));
                }
            }
            if (row) {
                const label = row.querySelector(".switch-label");
                if (label) {
                    const cur = label.textContent.trim();
                    label.textContent = (cur === "Enabled" || cur === "Disabled")
                        ? (isChecked ? "Enabled" : "Disabled")
                        : (isChecked ? "Yes" : "No");
                }
            }
        } else if (isRadio(el)) {
            changed = (snapshotField(el) !== defVal);
            const checked = checkRadioValue(el, defVal);
            if (checked && fireEvents) {
                checked.dispatchEvent(new Event("change", {bubbles: true}));
            }
        } else if (el instanceof HTMLSelectElement) {
            const curVal = el.options[el.selectedIndex] ? el.options[el.selectedIndex].value : "";
            changed = (curVal !== defVal);
            for (let i = 0; i < el.options.length; i++) {
                if (el.options[i].value === defVal) {
                    el.selectedIndex = i;
                    break;
                }
            }
        } else if (token) {
            changed = (field.value !== defVal);
            setTokenFieldValue(token, defVal);
        } else {
            const container = el.closest("[data-combo]");
            const combo = container ? getComboboxFromElement(container) : null;
            // `field` is the combobox's hidden input, which the component keeps in step with
            // every commit, so it is the one comparison that reads the same way for a single
            // and a multi-select. `combo.getValue()` returns an array in multi-select mode
            // and never equals the string default, which marks every such row as changed.
            changed = (field.value !== defVal);
            if (combo) {
                combo.setValue(defVal, true);
            } else {
                field.value = defVal;
            }
        }

        let ctrl = /** @type {HTMLElement} */ (el);
        if (autoField !== null) {
            // The container rather than either input, because which one is visible depends on
            // the mode this default put the field into.
            ctrl = /** @type {HTMLElement} */ (autoField);
        } else if (isToggleHidden(el)) {
            ctrl = /** @type {HTMLElement} */ (el.parentElement);
        } else if (isRadio(el)) {
            ctrl = /** @type {HTMLElement} */ (el.closest("[role=radiogroup]") || el);
        } else if (token) {
            ctrl = token.host;
        } else if (el.closest(".combobox[data-combobox]")) {
            const comboEl = /** @type {HTMLElement} */ (el.closest(".combobox[data-combobox]"));
            ctrl = /** @type {HTMLElement} */ (comboEl.querySelector(".combobox-input") || el);
        }

        if (highlight && changed) {
            ctrl.classList.add("is-changed");
        } else {
            ctrl.classList.remove("is-changed");
        }
    });
    markChangedRows(form);
}

/**
 * Marks each settings row that holds a changed control, for the bar in its gutter.
 * @param {HTMLFormElement} form
 */
function markChangedRows(form) {
    form.querySelectorAll(".settings-row").forEach(function (row) {
        row.classList.toggle("has-changed", row.querySelector(".is-changed") !== null);
    });
}

/**
 * Restores the field values stashed earlier.
 * @param {HTMLFormElement} form
 * @param {Object<string,string>} originals
 */
function restoreFieldValues(form, originals) {
    namedFields(form, function (el) {
        /** @type {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} */
        const field = /** @type {*} */ (el);
        const name = field.name;
        if (!(name in originals)) {
            return;
        }
        const orig = originals[name];
        const autoField = automaticFieldOf(el);
        const token = tokenFieldOfHidden(el);

        if (autoField !== null) {
            // The mode is restored as well as the number. Without it, moving the pointer off
            // the Reset button leaves the sentinel input holding the resolved number and
            // still enabled, so a field showing Automatic saves as a pinned value after
            // nothing but a hover.
            applyAutomaticFieldValue(autoField, orig);
        } else if (isToggleHidden(el)) {
            const cb = toggleCheckbox(el);
            const isChecked = (orig === "1") !== isInverted(cb);
            const row = el.closest(".settings-row");
            field.value = orig === "1" ? "1" : "0";
            if (cb) {
                cb.checked = isChecked;
            }
            if (row) {
                const label = row.querySelector(".switch-label");
                if (label) {
                    const cur = label.textContent.trim();
                    label.textContent = (cur === "Enabled" || cur === "Disabled")
                        ? (isChecked ? "Enabled" : "Disabled")
                        : (isChecked ? "Yes" : "No");
                }
            }
        } else if (isRadio(el)) {
            checkRadioValue(el, orig);
        } else if (el instanceof HTMLSelectElement) {
            for (let i = 0; i < el.options.length; i++) {
                if (el.options[i].value === orig) {
                    el.selectedIndex = i;
                    break;
                }
            }
        } else if (token) {
            setTokenFieldValue(token, orig);
        } else {
            const container = el.closest("[data-combo]");
            const combo = container ? getComboboxFromElement(container) : null;
            if (combo) {
                combo.setValue(orig, true);
            } else {
                field.value = orig;
            }
        }
    });
}

/**
 * Parses a JSON dataset string, returning null when it does not parse.
 * @param {string} raw
 * @returns {Object<string,string>|null}
 */
function parseJson(raw) {
    try {
        return JSON.parse(raw);
    } catch {
        return null;
    }
}

/**
 * Builds the map from a name to a value over every named field in the form.
 * @param {HTMLFormElement} form
 * @returns {Object<string,string>}
 */
function snapshotFormObj(form) {
    /** @type {Object<string,string>} */
    const map = {};
    namedFields(form, function (el) {
        /** @type {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} */
        const field = /** @type {*} */ (el);
        map[field.name] = snapshotField(el);
    });
    return map;
}

/**
 * Says whether every named field's value equals its baseline entry.
 *
 * @param {HTMLFormElement} form
 * @param {Object<string,string>} baseline
 * @returns {boolean}
 */
function fieldsMatchBaseline(form, baseline) {
    const all = logicalFields(form);
    for (let i = 0; i < all.length; i++) {
        const el = all[i];
        /** @type {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} */
        const field = /** @type {*} */ (el);
        if (!(field.name in baseline)) {
            continue;
        }
        if (snapshotField(el) !== baseline[field.name]) {
            return false;
        }
    }
    return true;
}

/**
 * Reports whether the form differs from its last saved values.
 * @param {HTMLFormElement} form
 * @returns {boolean}
 */
export function settingsFormHasUnsavedWork(form) {
    return Boolean(form._savedBaseline) && !fieldsMatchBaseline(form, form._savedBaseline);
}

/**
 * Returns the elements a form listens to in order to notice one of its settings changing.
 *
 * There is one entry per logical field, restricted to the names the page declares in
 * `data-defaults`, so a form that also encloses unrelated controls, as the Libraries page
 * does around its library list and its action bar, tracks the settings alone. A toggle switch
 * contributes its visible checkbox too, because the input carrying the name is hidden and
 * fires no event of its own.
 *
 * @param {HTMLFormElement} form
 * @returns {Element[]}
 */
export function trackableFields(form) {
    const defaults = form.dataset.defaults ? parseJson(form.dataset.defaults) : null;

    /** @type {Element[]} */
    const out = [];
    logicalFields(form).forEach(function (el) {
        /** @type {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} */
        const field = /** @type {*} */ (el);
        if (defaults !== null && !(field.name in defaults)) {
            return;
        }
        if (isRadio(el)) {
            radioGroup(el).forEach(function (radio) { out.push(radio); });
            return;
        }
        out.push(el);
        const cb = toggleCheckbox(el);
        if (cb) {
            out.push(cb);
        }
    });

    return out;
}

/**
 * Returns the page-level Save button belonging to `form`.
 *
 * Most settings pages nest the action bar inside the form, so a descendant lookup finds it.
 * The Security page cannot, because the API Tokens card sits below the form and outside it,
 * so the bar stays outside and the button associates itself with `form="…"`. That is a real
 * form association rather than a DOM descendant one, and looking downward alone leaves that
 * page with a button that is always enabled.
 *
 * @param {HTMLFormElement} form
 * @returns {HTMLButtonElement|null}
 */
export function settingsSaveButton(form) {
    if (!form) {
        return null;
    }
    /** @type {HTMLButtonElement|null} */
    const inside = form.querySelector("#settings-save-btn");
    if (inside) {
        return inside;
    }
    return form.id
        ? /** @type {HTMLButtonElement|null} */ (
            document.querySelector("#settings-save-btn[form=\"" + form.id + "\"]")
        )
        : null;
}

// --- Exports (called from inline HTML handlers) ---

/**
 * @param {HTMLButtonElement} btn
 */
export function previewDefaults(btn) {
    const form = btn.closest("form");
    if (!form || !form.dataset.defaults) {
        return;
    }

    const defaults = parseJson(form.dataset.defaults);
    if (!defaults) {
        return;
    }

    /** @type {Object<string,string>} */
    const originals = {};
    namedFields(form, function (el) {
        /** @type {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} */
        const field = /** @type {*} */ (el);
        originals[field.name] = snapshotField(el);
    });
    form.dataset.originalValues = JSON.stringify(originals);

    form.dataset.previewing = "1";
    applyDefaults(form, defaults, /* highlight */ true, /* fireEvents */ false);
    delete form.dataset.previewing;
}

/**
 * @param {HTMLButtonElement} btn
 */
export function restoreDefaults(btn) {
    const form = btn.closest("form");
    if (!form) {
        return;
    }

    /** @type {Object<string,string>} */
    let originals;
    try {
        originals = JSON.parse(form.dataset.originalValues || "{}");
    } catch {
        return;
    }
    restoreFieldValues(form, originals);
    delete form.dataset.originalValues;

    form.querySelectorAll(".is-changed").forEach(function (r) {
        r.classList.remove("is-changed");
    });
    markChangedRows(form);
}

/**
 * @param {HTMLButtonElement} btn
 */
export function commitDefaults(btn) {
    const form = btn.closest("form");
    if (!form || !form.dataset.defaults) {
        return;
    }

    const defaults = parseJson(form.dataset.defaults);
    if (!defaults) {
        return;
    }

    applyDefaults(form, defaults, /* highlight */ false, /* fireEvents */ true);
    delete form.dataset.originalValues;
    // Reset restores the whole page, so the next save sends every field it loaded, including
    // one that already showed its default. See omitUnchangedFields().
    form._resetFieldNames = Object.keys(defaults);

    updateResetButtonState(form);
    updateSaveButtonState(form);

    const saveBtn = settingsSaveButton(form);
    if (saveBtn) {
        saveBtn.classList.add("settings-save-btn--pulse");
    }

    const status = form.querySelector("#settings-save-status");
    if (status) {
        status.innerHTML = inlineStatusHtml("The default values are filled in, and <span class=\"option-name\">Save</span> keeps them.", {icon: "status-info", markup: true});
    }

    form.dispatchEvent(new Event("input", {bubbles: true}));
}

/** @returns {Promise<boolean>} Whether to load the default values. */
export function confirmDefaultsReset() {
    return confirmDialog({
        title: "Reset Defaults",
        message: "This loads the default values for this page. Save to apply them.",
        variant: "warning",
        okLabel: "Reset Defaults",
    });
}

/** @param {HTMLButtonElement} btn The reset button. */
export async function requestDefaultsReset(btn) {
    const form = btn.closest("form");
    if (form?.dataset.originalValues) {
        restoreDefaults(btn);
    }
    if (await confirmDefaultsReset()) {
        commitDefaults(btn);
    }
}

/**
 * Reset enabled when any field differs from its canonical default.
 * @param {HTMLFormElement} form
 */
export function updateResetButtonState(form) {
    if (!form || !form.dataset.defaults) {
        return;
    }
    /** @type {HTMLButtonElement|null} */
    const resetBtn = form.querySelector("#settings-reset-btn");
    if (!resetBtn) {
        return;
    }

    const defaults = parseJson(form.dataset.defaults);
    if (!defaults) {
        return;
    }
    resetBtn.disabled = fieldsMatchBaseline(form, defaults);
}

/**
 * Save enabled when any field differs from the last-saved values.
 * Compares current field values against form._savedBaseline
 * (a live object set by refreshSavedBaseline during init and
 * after every successful HTMX save).
 *
 * @param {HTMLFormElement} form
 */
export function updateSaveButtonState(form) {
    if (!form) {
        return;
    }
    /** @type {Object<string,string>|undefined} */
    const baseline = form._savedBaseline;
    if (!baseline) {
        return;
    }
    const saveBtn = settingsSaveButton(form);
    if (!saveBtn) {
        return;
    }

    saveBtn.disabled = fieldsMatchBaseline(form, baseline);
}

/**
 * Take a snapshot of current form values and store it as the
 * saved baseline directly on the form element. Called by
 * settings-form.js during init and after every successful HTMX
 * save. No JSON is involved, because the baseline is a live plain object.
 *
 * @param {HTMLFormElement} form
 */
export function refreshSavedBaseline(form) {
    if (!form) {
        return;
    }
    form._savedBaseline = snapshotFormObj(form);
}

/**
 * Records a successful save of the form, whose values were `sent` when the request was built.
 *
 * The baseline becomes `sent` rather than the fields' values now, so an edit made while the
 * request was in flight still counts as unsaved. With no snapshot, the fields' current values
 * become the baseline. A Reset the save carried is no longer pending.
 *
 * @param {HTMLFormElement} form
 * @param {Object<string,string>|null} sent
 */
export function markFormSaved(form, sent) {
    form._savedBaseline = sent || snapshotFormObj(form);
    delete form._resetFieldNames;
}

/**
 * Removes from a save request every setting whose value equals `_savedBaseline`, and returns
 * the snapshot of every field the request was built from.
 *
 * A save therefore writes only what was edited on this page since it loaded or last saved,
 * and a key changed elsewhere in the meantime keeps its newer value. A setting is a name in
 * `data-defaults`, or a field that carries `data-settings-post-changed`, such as an order on the
 * Metadata page that Reset does not load, so `_csrf` and any other field always go. A setting
 * loaded by Reset since the last save is always sent. The server writes the keys a request
 * carries and no others, as SettingsSaveController::saveFieldsForPage() states.
 *
 * @param {HTMLFormElement} form
 * @param {Object<string, unknown>} parameters HTMX's `detail.parameters`, edited in place.
 * @returns {Object<string,string>}
 */
export function omitUnchangedFields(form, parameters) {
    const sent = snapshotFormObj(form);
    const settings = form.dataset.defaults ? parseJson(form.dataset.defaults) : null;
    /** @type {Object<string,string>} */
    const baseline = form._savedBaseline || {};
    /** @type {string[]} */
    const resetNames = form._resetFieldNames || [];
    const postedWhenChanged = new Set(Array.from(
        form.querySelectorAll("[data-settings-post-changed][name]"),
        (el) => /** @type {HTMLInputElement} */ (el).name,
    ));

    Object.keys(sent).forEach(function (name) {
        const setting = (settings !== null && name in settings) || postedWhenChanged.has(name);
        const unchanged = setting && name in baseline && sent[name] === baseline[name];
        if (unchanged && resetNames.indexOf(name) === -1) {
            delete parameters[name];
        }
    });

    return sent;
}

/**
 * Adds to the saved baseline each field the form did not have when the baseline was taken, with
 * the value it has now, which is the stored one because the server just drew it. A section that
 * swaps in rows after the page loaded, such as the Custom Metadata Provider for Plex rows once the Tabularr Metadata Provider
 * is on, calls it, so a change to such a row lights up Save and the other unsaved changes stay.
 *
 * @param {HTMLFormElement} form
 */
export function adoptNewFields(form) {
    if (!form || !form._savedBaseline) {
        return;
    }
    const baseline = form._savedBaseline;
    namedFields(form, function (el) {
        const name = /** @type {HTMLInputElement} */ (el).name;
        if (!(name in baseline)) {
            baseline[name] = snapshotField(el);
        }
    });
}

/**
 * Build a {name: snapshotField(el)} map for every named field

 * in the form. Public helper exported for settings-form.js.
 *
 * @param {HTMLFormElement} form
 * @returns {Object<string,string>}
 */
export function snapshotFormJson(form) {
    return snapshotFormObj(form);
}

// The reset button on every settings page. The pointer entering it previews the defaults and
// leaving restores what was there, so the two are a pair and a control that registered only
// the first would leave the form showing values nobody chose.
registerActions({
    "settings.preview-defaults": (element) => previewDefaults(element),
    "settings.restore-defaults": (element) => restoreDefaults(element),
    "settings.commit-defaults": (element) => void requestDefaultsReset(element),
});
