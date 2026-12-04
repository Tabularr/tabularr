/**
 * Dirty tracking for a settings form. It enables Save on an input or a change, disables it
 * after a successful HTMX save, and keeps the Reset button's state in step.
 *
 * `data-settings-form-mode` on the `<form>` picks one of two modes.
 *
 * The standard mode, which needs no attribute, listens across the form for input, change and
 * focusout and calls recompute(), which checks Save against `_savedBaseline` and Reset
 * against `data-defaults`. htmx:afterRequest refreshes `_savedBaseline` on a successful form
 * save, so Save disables and Reset is evaluated again. Every settings page form uses it. The
 * Security page's Save button lives outside the form and associates with `form="…"`, and
 * settingsSaveButton() resolves either shape.
 *
 * The fields mode, `data-settings-form-mode="fields"`, marks the form dirty from the page's
 * own scalar controls alone, which come from `data-defaults`, so an input inside a modal that
 * the form also encloses is left out. htmx:afterRequest refreshes `_savedBaseline` on any
 * successful request rather than on the form's own. No page uses it at present.
 *
 * `data-settings-form-post="changed"` on the `<form>` makes a save leave out every setting
 * named in `data-defaults` whose value equals `_savedBaseline`, unless a Reset loaded it, in
 * either mode. The pages that save through SettingsSaveController::saveScalarPage() carry
 * it, because that save writes the keys a request carries and no others. The Security page
 * does not, because its save validates its policy fields as one unit and needs all of them.
 */

import {registerActions} from "app/actions";
import {calloutHtml} from "app/callout";
import {isOwnHtmxRequest} from "app/htmx-origin";
import {
    markFormSaved,
    omitUnchangedFields,
    refreshSavedBaseline,
    settingsFormHasUnsavedWork,
    settingsSaveButton,
    trackableFields,
    updateResetButtonState,
    updateSaveButtonState,
    writeRowChoice,
} from "app/settings-defaults";

export const SETTINGS_SAVE_SETTLE_DELAY_MS = 50;

/**
 * The switch a settings page draws for a boolean, which is a checkbox with a hidden input
 * beside it holding the `1` or `0` the form actually posts.
 *
 * A checkbox posts nothing when it is unchecked, so the hidden field is what makes "off"
 * reach the server as a value rather than as an absence, and this keeps the two in step.
 *
 * @param {HTMLElement} element The checkbox.
 * @returns {boolean} Whether it is now checked.
 */
function mirrorToggleIntoHiddenField(element) {
    const on = element instanceof HTMLInputElement && element.checked;
    const hidden = element.previousElementSibling;
    if (hidden instanceof HTMLInputElement) {
        // An inverted switch is on while its setting is off.
        hidden.value = on !== (element.dataset.inverted === "1") ? "1" : "0";
    }

    return on;
}

/**
 * Whether `target` is a switch whose hidden sibling carries its value, which is a checkbox
 * with no name of its own directly after a hidden input inside `label.switch`.
 *
 * @param {EventTarget|null} target
 * @returns {target is HTMLInputElement}
 */
function isMirroredSwitch(target) {
    if (!(target instanceof HTMLInputElement) || target.type !== "checkbox" || target.name !== "") {
        return false;
    }
    const hidden = target.previousElementSibling;

    return hidden instanceof HTMLInputElement && hidden.type === "hidden" && target.closest("label.switch") !== null;
}

/**
 * Mirrors a switch into its hidden field before any other listener hears the change.
 *
 * A form that saves on `change`, such as the memory widget's auto-release form, reads its
 * fields in a listener on the form itself. That listener runs before the action delegation
 * on the document, so without this the request carries the value the switch had before the
 * flip. A capture listener on the document runs ahead of both. Called once, from main.js.
 */
export function installToggleMirror() {
    document.addEventListener("change", (event) => {
        if (isMirroredSwitch(event.target)) {
            mirrorToggleIntoHiddenField(event.target);
        }
    }, true);
}

/**
 * Writes the Enabled or Disabled caption drawn beside a switch, when the row draws one.
 *
 * The caption is rendered from the setting at page load and is a second copy of the state
 * from then on, so every path that moves a switch comes through here. A row that draws no
 * caption is the ordinary case for a switch inside a modal, and finding none is not a
 * failure.
 *
 * @param {Element|null|undefined} row The element holding both the switch and the caption.
 * @param {boolean} on
 */
function writeToggleCaption(row, on) {
    const caption = row?.querySelector(".switch-label");
    if (caption) {
        caption.textContent = on ? "Enabled" : "Disabled";
    }
}

/**
 * Sets the switch of the field named `name` and brings its caption with it.
 *
 * It is how the two Media Table switches below reach each other: they are on separate
 * rows, so neither can find the other by walking its own.
 *
 * @param {string} name The `name` of the hidden field.
 * @param {boolean} on
 * @param {boolean} notify Whether to fire the checkbox's own change event afterwards.
 */
function setToggleByFieldName(name, on, notify) {
    const hidden = document.querySelector(`input[name='${name}']`);
    if (!(hidden instanceof HTMLInputElement) || hidden.value === (on ? "1" : "0")) {
        return;
    }
    hidden.value = on ? "1" : "0";

    const checkbox = hidden.nextElementSibling;
    if (!(checkbox instanceof HTMLInputElement) || checkbox.type !== "checkbox") {
        return;
    }
    checkbox.checked = on !== (checkbox.dataset.inverted === "1");

    writeToggleCaption(hidden.closest(".settings-row"), checkbox.checked);
    if (notify) {
        checkbox.dispatchEvent(new Event("change", {bubbles: true}));
    }
}

/**
 * Mirrors a switch into its hidden field and writes its own caption.
 *
 * @param {HTMLElement} element The checkbox.
 * @returns {boolean} Whether it is now checked.
 */
function applyToggle(element) {
    const on = mirrorToggleIntoHiddenField(element);
    writeToggleCaption(element.closest(".settings-row-value"), on);

    return on;
}

registerActions({
    // One action for every switch a settings page draws. The caption goes with the switch
    // whenever the row has one, so a page cannot draw a caption and leave it behind.
    "settings.toggle": (element) => void applyToggle(element),
    // A radio of a settings row's choice, whose row carries the chosen value for the text
    // that describes it.
    "settings.choice": (element) => writeRowChoice(element),
    // The Media Table page's two file-checking switches, which imply each other: the
    // auto-scan acts on what the check finds, so turning the check off takes the auto-scan
    // with it, and turning the auto-scan on turns the check back on.
    "settings.check-file": (element) => {
        if (!applyToggle(element)) {
            setToggleByFieldName("ui.check_file_auto_scan", false, false);
        }
    },
    "settings.check-file-auto-scan": (element) => {
        if (applyToggle(element)) {
            setToggleByFieldName("ui.check_file", true, true);
        }
    },
});

/**
 * Applies the dirty state once HTMX's submit-button restoration has finished.
 *
 * That restoration can finish after both afterRequest and afterSettle, and a restored button
 * would otherwise overwrite the state.
 *
 * @param {() => void} callback
 */
export function settleSettingsSaveState(callback) {
    setTimeout(callback, SETTINGS_SAVE_SETTLE_DELAY_MS);
}

/**
 * Says whether a settings save succeeded.
 *
 * HTMX treats a validation fragment from a settings endpoint as a successful HTTP response,
 * so it can swap the inline message into the page, and that error is told from a completed
 * save here before a baseline advances.
 *
 * @param {any} detail
 * @returns {boolean}
 */
export function settingsSaveSucceeded(detail) {
    if (!detail?.successful) {
        return false;
    }

    const target = detail.target;
    if (target instanceof Element) {
        return !target.matches(".inline-status--error")
            && target.querySelector(".inline-status--error") === null;
    }

    const responseText = detail.xhr?.responseText;
    return typeof responseText !== "string"
        || !responseText.includes("inline-status--error");
}

/**
 * Says whether this request is the form's own save.
 *
 * HTMX can report the clicked submit button as `detail.elt` although the request
 * configuration comes from the form around it, so the endpoint is matched as well, without
 * letting an unrelated inline HTMX control inside the form count as a page save.
 *
 * @param {HTMLFormElement} form
 * @param {Event} event  the htmx:beforeRequest or htmx:afterRequest event
 * @returns {boolean}
 */
function isFormSaveRequest(form, event) {
    // app/htmx-origin owns the question of which element issued the request, and the
    // endpoint match below is this form's own allowance for the submit-button case.
    if (isOwnHtmxRequest(form, event)) {
        return true;
    }

    // htmx:configRequest carries the path on `detail` itself, and the later events carry it
    // on `detail.requestConfig`.
    const detail = /** @type {CustomEvent} */ (event)?.detail;
    const path = detail?.requestConfig?.path ?? detail?.path;
    return typeof path === "string" && path === form.getAttribute("hx-post");
}

/**
 * Leaves the unchanged fields out of the form's own save requests when the form carries
 * `data-settings-form-post="changed"`.
 *
 * The returned function hands over the snapshot the latest save was built from, once, or null
 * when the form does not opt in or no save has been built since.
 *
 * @param {HTMLFormElement} form
 * @returns {() => Object<string,string>|null}
 */
function bindChangedFieldsPost(form) {
    /** @type {Object<string,string>|null} */
    let sent = null;
    if (form.dataset.settingsFormPost === "changed") {
        form.addEventListener("htmx:configRequest", function (e) {
            const parameters = /** @type {CustomEvent} */ (e).detail?.parameters;
            if (parameters && isFormSaveRequest(form, e)) {
                sent = omitUnchangedFields(form, parameters);
            }
        });
    }

    return function takeSentSnapshot() {
        const taken = sent;
        sent = null;
        return taken;
    };
}

/**
 * The row under the page header that holds a refused save's message, made on first use.
 *
 * A success fits beside Save, and a refusal often takes a sentence of reasons. The row spans
 * the header and sits in its flow, so the header grows by the message rather than the message
 * covering the page.
 *
 * @param {HTMLFormElement} form
 * @param {boolean} create whether to make the row when the header has none yet
 * @returns {HTMLElement|null}
 */
export function saveErrorRow(form, create) {
    const header = form.querySelector(".settings-action-bar");
    if (!(header instanceof HTMLElement)) {
        return null;
    }
    const existing = header.querySelector(":scope > .settings-save-error");
    if (existing instanceof HTMLElement || !create) {
        return existing instanceof HTMLElement ? existing : null;
    }
    header.insertAdjacentHTML("beforeend", calloutHtml("", {tone: "danger", extra: "settings-save-error", attributes: {role: "alert"}}));

    return /** @type {HTMLElement|null} */ (header.querySelector(":scope > .settings-save-error"));
}

/**
 * Swaps a refused save's message into the error row, and empties the row on a save that went
 * through.
 *
 * The status beside Save is emptied for a refusal, so the page shows one answer at a time.
 *
 * @param {HTMLFormElement} form
 */
function bindSaveErrorRow(form) {
    form.addEventListener("htmx:beforeSwap", function (e) {
        const detail = /** @type {CustomEvent} */ (e).detail;
        if (!detail || !isFormSaveRequest(form, e)) {
            return;
        }
        const responseText = detail.xhr?.responseText;
        const refused = typeof responseText === "string" && responseText.includes("inline-status--error");
        const row = saveErrorRow(form, refused);
        if (!row) {
            return;
        }
        if (!refused) {
            row.innerHTML = "";
            return;
        }
        const status = detail.target;
        if (status instanceof HTMLElement && status !== row) {
            status.innerHTML = "";
        }
        detail.target = row;
    });
}

/** One document-level listener per page load, no matter how often init runs. */
let saveStatusFadeBound = false;
let leaveGuardBound = false;

/** Warns before a page navigation discards edits to a settings form. */
function bindSettingsLeaveGuard() {
    if (leaveGuardBound) {
        return;
    }
    leaveGuardBound = true;
    window.addEventListener("beforeunload", function (event) {
        const forms = document.querySelectorAll('form.js-settings-form:not([data-settings-form-mode="fields"])');
        for (const form of forms) {
            if (form instanceof HTMLFormElement && settingsFormHasUnsavedWork(form)) {
                event.preventDefault();
                event.returnValue = "";
                return;
            }
        }
    });
}

/**
 * Clears faded confirmations beneath the Save button.
 * Errors remain until the next edit or save.
 * @returns {void}
 */
function bindSaveStatusFade() {
    if (saveStatusFadeBound) {
        return;
    }
    saveStatusFadeBound = true;

    document.addEventListener("animationend", function (event) {
        const target = event.target;
        if (!(target instanceof Element) || event.animationName !== "inline-status-fade") {
            return;
        }
        const host = target.parentElement;
        if (host?.matches(".settings-action-bar-actions > .settings-save-status")) {
            host.innerHTML = "";
        }
    });
}

/**
 * Wires every settings form on the page. Calling it on a page with none is safe.
 */
export function initSettingsForms() {
    bindSaveStatusFade();
    bindSettingsLeaveGuard();
    document.querySelectorAll("form.js-settings-form").forEach(function (el) {
        wireSettingsForm(/** @type {HTMLFormElement} */ (el));
    });
}

/**
 * @param {HTMLFormElement} form
 */
function wireSettingsForm(form) {
    const saveBtn = settingsSaveButton(form);
    if (!saveBtn) {
        return;
    }

    if (form.dataset.settingsFormMode === "fields") {
        wireFieldsMode(form, saveBtn);
    } else {
        wireStandardMode(form, saveBtn);
    }
}

/**
 * Wires the standard mode: listeners across the form and the two-baseline button state.
 * @param {HTMLFormElement} form
 * @param {HTMLButtonElement} saveBtn
 */
function wireStandardMode(form, saveBtn) {
    function recompute() {
        updateSaveButtonState(form);   // vs _savedBaseline
        updateResetButtonState(form);  // vs data-defaults
    }

    form.addEventListener("input", recompute);
    form.addEventListener("change", recompute);
    form.addEventListener("focusout", recompute);
    const takeSentSnapshot = bindChangedFieldsPost(form);
    bindSaveErrorRow(form);

    form.addEventListener("htmx:beforeRequest", function (e) {
        if (isFormSaveRequest(form, e)) {
            saveBtn.disabled = true;
        }
    });

    form.addEventListener("htmx:afterRequest", function (e) {
        const ce = /** @type {CustomEvent} */ (e);
        if (!isFormSaveRequest(form, e)) {
            return;
        }
        const sent = takeSentSnapshot();
        if (!settingsSaveSucceeded(ce.detail)) {
            settleSettingsSaveState(recompute);
            return;
        }
        markFormSaved(form, sent);   // advance baseline to what was just saved
        // HTMX restores the submit button's state after its response events.
        settleSettingsSaveState(recompute);
    });

    // Seed the saved baseline from the DOM values, which are what the server rendered and
    // therefore the persisted state.
    refreshSavedBaseline(form);
    recompute();
    saveBtn.disabled = true;
}

/**
 * Wires the fields mode, which listens per control rather than across the form and refreshes
 * the baseline on any successful request, because the library list inside this form saves
 * through its own endpoints.
 *
 * The controls are derived from the page's own `data-defaults` names rather than picked by
 * hand. A hand-picked pair goes stale as the page grows, and editing a field that was added
 * afterwards leaves Save disabled, so the change cannot be saved.
 *
 * @param {HTMLFormElement} form
 * @param {HTMLButtonElement} saveBtn
 */
function wireFieldsMode(form, saveBtn) {
    function recompute() {
        updateSaveButtonState(form);   // vs _savedBaseline
        updateResetButtonState(form);  // vs data-defaults
    }

    trackableFields(form).forEach(function (el) {
        el.addEventListener("input", recompute);
        el.addEventListener("change", recompute);
    });
    const takeSentSnapshot = bindChangedFieldsPost(form);
    bindSaveErrorRow(form);

    form.addEventListener("htmx:beforeRequest", function (e) {
        if (isFormSaveRequest(form, e)) {
            saveBtn.disabled = true;
        }
    });

    form.addEventListener("htmx:afterRequest", function (e) {
        const ce = /** @type {CustomEvent} */ (e);
        const ownSave = isFormSaveRequest(form, e);
        const sent = ownSave ? takeSentSnapshot() : null;
        if (!settingsSaveSucceeded(ce.detail)) {
            settleSettingsSaveState(recompute);
            return;
        }
        if (ownSave) {
            markFormSaved(form, sent);
        } else {
            refreshSavedBaseline(form);
        }
        settleSettingsSaveState(function () {
            saveBtn.disabled = true;
            updateResetButtonState(form);
        });
    });

    refreshSavedBaseline(form);
    recompute();
    saveBtn.disabled = true;
}
