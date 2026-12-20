/**
 * The File Naming settings page. It exports `wrapOptionsForPrefix`, which writes the prefix into
 * the examples of the Wrap menu, and the page initializer.
 *
 * The naming formats' Automatic and Copy Formats controls fill the form and persist nothing.
 */

import {requestJson} from "app/json-request";
import {calloutHtml} from "app/callout";
import {getCombobox} from "app/combobox";
import {beginDelayedButtonBusy} from "app/ctx-busy";
import {updateSaveButtonState} from "app/settings-defaults";

/**
 * The Wrap menu's options with another prefix in their examples.
 *
 * The page renders each description with the built-in prefix, as in "Writes [TBv1].", because the
 * settings search reads the description from the view, so the prefix a person set is written into
 * it here. Every other word of an option stays as the page rendered it.
 *
 * @param {import("app/combobox").ComboboxOption[]} options the options as the page rendered them
 * @param {string} builtIn the prefix the page rendered them with
 * @param {string} prefix
 * @returns {import("app/combobox").ComboboxOption[]}
 */
export function wrapOptionsForPrefix(options, builtIn, prefix) {
    return options.map((option) => option.description
        ? {...option, description: option.description.replaceAll(builtIn + "v1", prefix + "v1")}
        : option);
}

function wireWrapExamples() {
    const prefixInput = document.getElementById("version-tag-prefix");
    if (!(prefixInput instanceof HTMLInputElement)) {
        return;
    }
    const combo = getCombobox("version-tag-wrap");
    if (!combo) {
        return;
    }
    const options = combo.getOptions();
    const builtIn = prefixInput.dataset.defaultPrefix || "";
    // A prefix is 1 to 8 letters, so anything else, such as one that is half typed, shows the built-in prefix.
    const prefix = () => (/^[A-Za-z]{1,8}$/.test(prefixInput.value.trim()) ? prefixInput.value.trim() : builtIn);
    const draw = () => combo.setOptions(wrapOptionsForPrefix(options, builtIn, prefix()), String(combo.getValue()));
    if (prefix() !== builtIn) {
        draw();
    }
    prefixInput.addEventListener("input", draw);
}

/**
 * @param {'success'|'warning'|'danger'} tone
 * @param {string} message
 * @returns {string}
 */
function fallbackCallout(tone, message) {
    const icon = tone === "danger" ? "status-error" : (tone === "warning" ? "status-warning" : "status-success");
    return calloutHtml(message, {tone, icon, small: true});
}

/**
 * Marks a naming format as following its media manager, or as typed by a person, and tells
 * the form its source changed.
 *
 * @param {HTMLInputElement} checkbox
 * @param {HTMLInputElement} hidden
 * @param {boolean} automatic
 */
function setSource(checkbox, hidden, automatic) {
    checkbox.checked = automatic;
    hidden.value = automatic ? "automatic" : "manual";
    hidden.dispatchEvent(new Event("input", {bubbles: true}));
    hidden.dispatchEvent(new Event("change", {bubbles: true}));
}

/**
 * Whether an element is a naming format's field: a text box for a file format, or a one-line
 * input for a folder format.
 *
 * @param {Element|null} element
 * @returns {element is HTMLTextAreaElement|HTMLInputElement}
 */
function isFormatField(element) {
    return element instanceof HTMLTextAreaElement || element instanceof HTMLInputElement;
}

/**
 * The controls of one naming format: its field, its Automatic checkbox, and the hidden source
 * field the checkbox writes, or null when the page lacks one of them.
 *
 * @param {HTMLTextAreaElement|HTMLInputElement} textarea
 * @returns {{textarea: HTMLTextAreaElement|HTMLInputElement, checkbox: HTMLInputElement, hidden: HTMLInputElement}|null}
 */
function formatControls(textarea) {
    const checkbox = document.getElementById(textarea.id + "-automatic");
    const hidden = textarea.parentElement?.querySelector('input[type="hidden"]');
    if (!(checkbox instanceof HTMLInputElement) || !(hidden instanceof HTMLInputElement)) {
        return null;
    }
    return {textarea, checkbox, hidden};
}

/**
 * Wires one naming format: the checkbox writes its source, and typing into it turns
 * Automatic off.
 *
 * @param {HTMLTextAreaElement|HTMLInputElement} textarea
 */
function wireOneFormat(textarea) {
    const controls = formatControls(textarea);
    if (!controls) {
        return;
    }
    const {checkbox, hidden} = controls;

    resizeLayoutTextarea(textarea);

    checkbox.addEventListener("change", function () {
        setSource(checkbox, hidden, checkbox.checked);
    });

    textarea.addEventListener("input", function () {
        resizeLayoutTextarea(textarea);
        if (textarea.dataset.layoutFilling === "1" || !checkbox.checked) {
            return;
        }
        setSource(checkbox, hidden, false);
    });
}

/**
 * Expands a naming format's text box to its wrapped content without leaving an internal
 * scrollbar. A one-line input keeps its height.
 *
 * @param {HTMLTextAreaElement|HTMLInputElement} textarea
 */
function resizeLayoutTextarea(textarea) {
    if (!(textarea instanceof HTMLTextAreaElement)) {
        return;
    }
    textarea.style.height = "auto";
    if (textarea.scrollHeight > 0) {
        textarea.style.height = String(textarea.scrollHeight) + "px";
    }
}

/**
 * Copies every naming format of one media manager into the form and marks each Automatic. Nothing
 * is saved until Save. The earlier result goes away at the click, so the line never speaks for a
 * copy that is still under way.
 *
 * @param {'sonarr'|'radarr'} type
 * @param {HTMLElement|null} status
 */
async function pullFormats(type, status) {
    status?.replaceChildren();
    const response = await requestJson("/settings/task-config/pull-filename-layout", {form: {type: type}});

    if (!response.ok) {
        if (status) {
            status.innerHTML = fallbackCallout("danger", response.message);
        }
        return;
    }
    const data = response.data;
    if (!data || typeof data !== "object") {
        if (status) {
            status.innerHTML = fallbackCallout("danger", "Unexpected response.");
        }
        return;
    }
    if (status && typeof data.calloutHtml === "string") {
        status.innerHTML = data.calloutHtml;
    } else if (status && typeof data.message === "string") {
        status.innerHTML = fallbackCallout(data?.ok ? "success" : "danger", data.message);
    }
    if (!data?.ok || !data.formats || typeof data.formats !== "object") {
        return;
    }

    /** @type {HTMLFormElement|null} */
    let form = null;
    document.querySelectorAll('[data-naming-format="' + type + '"]').forEach(function (element) {
        if (!isFormatField(element)) {
            return;
        }
        const value = data.formats[element.dataset.namingFormatField || ""];
        const controls = formatControls(element);
        if (typeof value !== "string" || !controls) {
            return;
        }
        element.dataset.layoutFilling = "1";
        element.value = value;
        element.dispatchEvent(new Event("input", {bubbles: true}));
        delete element.dataset.layoutFilling;
        setSource(controls.checkbox, controls.hidden, true);
        form = element.closest("form");
    });

    if (form instanceof HTMLFormElement) {
        updateSaveButtonState(form);
    }
}

function wireNamingFormats() {
    document.querySelectorAll("[data-naming-format]").forEach(function (element) {
        if (isFormatField(element)) {
            wireOneFormat(element);
        }
    });
    document.querySelectorAll("[data-layout-pull]").forEach(function (button) {
        if (!(button instanceof HTMLButtonElement)) {
            return;
        }
        const type = button.dataset.layoutPull === "radarr" ? "radarr" : "sonarr";
        button.addEventListener("click", function () {
            // A service that does not answer keeps the request open for up to half a minute.
            const endBusy = beginDelayedButtonBusy(button);
            void pullFormats(type, document.getElementById(type + "-layout-pull-status")).finally(endBusy);
        });
    });
}

function scrollHashTarget() {
    const raw = window.location.hash;
    if (raw.length < 2) {
        return;
    }
    const el = document.getElementById(raw.slice(1));
    if (el instanceof HTMLElement) {
        el.scrollIntoView({block: "start"});
    }
}

export function initVersionTagSettings() {
    wireWrapExamples();
    wireNamingFormats();
    scrollHashTarget();
}
