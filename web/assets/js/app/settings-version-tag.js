/**
 * The version-tag settings page. It exports `wrapOptionsForPrefix`, which builds the
 * wrap-dropdown labels that follow the prefix, and the page initializer.
 *
 * The filename-layout Automatic and Pull controls fill the form and persist nothing.
 */

import {requestJson} from "app/json-request";
import {calloutHtml} from "app/callout";
import {getCombobox} from "app/combobox";
import {updateSaveButtonState} from "app/settings-defaults";

/**
 * The wrap-dropdown options. The labels are fixed and ignore the prefix.
 *
 * The labels stay in step with `VersionTagWrap::label()`.
 *
 * @param {string} prefix
 * @returns {Array<{value: string, label: string}>}
 */
export function wrapOptionsForPrefix(prefix) {
    void prefix;
    return [
        {value: "automatic", label: "Automatic"},
        {value: "brackets", label: "Brackets"},
        {value: "parens", label: "Parentheses"},
        {value: "dotted", label: "Dotted"},
        {value: "space", label: "Space"},
    ];
}

/**
 * @returns {string}
 */
function currentPrefix() {
    const el = /** @type {HTMLInputElement|null} */ (document.getElementById("version-tag-prefix"));
    if (!el) {
        return "MB";
    }
    const raw = el.value.trim();
    const fallback = el.dataset.defaultPrefix || "MB";
    if (!/^[A-Za-z]{1,8}$/.test(raw)) {
        return fallback;
    }
    return raw;
}

function wireWrapLabels() {
    const prefixInput = document.getElementById("version-tag-prefix");
    if (!(prefixInput instanceof HTMLInputElement)) {
        return;
    }
    prefixInput.addEventListener("input", function () {
        const combo = getCombobox("version-tag-wrap");
        if (!combo) {
            return;
        }
        combo.setOptions(wrapOptionsForPrefix(currentPrefix()), String(combo.getValue()));
    });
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
 * @param {'sonarr'|'radarr'} type
 */
function wireOneLayout(type) {
    const textareaId = type === "radarr" ? "radarr-movie-layout" : "sonarr-episode-layout";
    const textarea = document.getElementById(textareaId);
    const checkbox = /** @type {HTMLInputElement|null} */ (document.getElementById(type + "-layout-automatic"));
    const hidden = /** @type {HTMLInputElement|null} */ (document.querySelector('input[name="library.' + type + '_layout_source"]'));
    const button = document.querySelector('[data-layout-pull="' + type + '"]');
    const status = document.getElementById(type + "-layout-pull-status");
    if (!(textarea instanceof HTMLTextAreaElement) || !checkbox || !hidden) {
        return;
    }

    resizeLayoutTextarea(textarea);

    checkbox.addEventListener("change", function () {
        hidden.value = checkbox.checked ? "automatic" : "manual";
        hidden.dispatchEvent(new Event("input", {bubbles: true}));
        hidden.dispatchEvent(new Event("change", {bubbles: true}));
    });

    textarea.addEventListener("input", function () {
        resizeLayoutTextarea(textarea);
        if (textarea.dataset.layoutFilling === "1") {
            return;
        }
        if (!checkbox.checked) {
            return;
        }
        checkbox.checked = false;
        hidden.value = "manual";
        hidden.dispatchEvent(new Event("input", {bubbles: true}));
        hidden.dispatchEvent(new Event("change", {bubbles: true}));
    });

    if (!(button instanceof HTMLButtonElement)) {
        return;
    }
    button.addEventListener("click", function () {
        void pullLayout(type, textarea, checkbox, hidden, status);
    });
}

/**
 * Expands a filename layout to its wrapped content without leaving an internal scrollbar.
 *
 * @param {HTMLTextAreaElement} textarea
 */
function resizeLayoutTextarea(textarea) {
    textarea.style.height = "auto";
    if (textarea.scrollHeight > 0) {
        textarea.style.height = String(textarea.scrollHeight) + "px";
    }
}

/**
 * @param {'sonarr'|'radarr'} type
 * @param {HTMLTextAreaElement} textarea
 * @param {HTMLInputElement} checkbox
 * @param {HTMLInputElement} hidden
 * @param {HTMLElement|null} status
 */
async function pullLayout(type, textarea, checkbox, hidden, status) {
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
    if (!data?.ok || typeof data.layout !== "string") {
        return;
    }

    textarea.dataset.layoutFilling = "1";
    textarea.value = data.layout;
    textarea.dispatchEvent(new Event("input", {bubbles: true}));
    delete textarea.dataset.layoutFilling;

    checkbox.checked = true;
    hidden.value = "automatic";
    hidden.dispatchEvent(new Event("input", {bubbles: true}));
    hidden.dispatchEvent(new Event("change", {bubbles: true}));

    const form = textarea.closest("form");
    if (form instanceof HTMLFormElement) {
        updateSaveButtonState(form);
    }
}

function wireFilenameLayouts() {
    wireOneLayout("sonarr");
    wireOneLayout("radarr");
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
    wireWrapLabels();
    wireFilenameLayouts();
    scrollHashTarget();
}
