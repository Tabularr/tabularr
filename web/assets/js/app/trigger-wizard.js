/**
 * The trigger wizard of the Triggers page: what fires which task, the token the app sends,
 * then the setup the app needs.
 *
 * A new trigger opens on the kind picker of `app/kind-picker`, which chooses the source, and
 * an edit opens on step 1, whose Change Source reopens the picker. Step 1 picks the task and
 * presets, with New Preset and Edit Preset opening the shared preset editor of
 * `app/task-preset-dialog`, then names the trigger. Step 2 picks or mints the token, and its
 * Save stores the trigger. Step 3 builds the URL, header or command from the saved trigger's
 * id and name, so what the app receives always names a stored trigger. Closing with changes
 * no save has stored asks first.
 *
 * It is a module rather than HTMX markup, because the steps and the live URL and command
 * assembly are multi-step client state.
 */

import {requestJson} from "app/json-request";
import {extractErrorMessage, isolate, setParts} from "app/core";
import {closeModal, openModal, wireModalBackdropClose} from "app/settings-editor-core";
import {createComboBox, getCombobox} from "app/combobox";
import {taskKey as roleKey, taskKeyList} from "app/dom";
import {inlineStatusHtml, setInlineStatus} from "app/inline-status";
import {describeBy} from "app/option-reason";
import {copyTextToClipboard} from "app/clipboard";
import {openTaskPresetDialog} from "app/task-preset-dialog";
import {syncRemovesTracksNote} from "app/removes-tracks";
import {presetMenuOption} from "app/task-preset-menu";
import {createKindPicker} from "app/kind-picker";
import {toast} from "app/toast";
import {confirmDialog} from "app/confirm";
import {countNoun} from "app/count-formatter";
import {beginRecheck} from "app/recheck-button";
import {
    addPathMappingRow,
    createToken,
    readPathMappingRows,
    revealToken,
    setTokenRevealed,
    wireTokenReveals,
} from "app/settings-api-tokens";

/** The scope a trigger's token holds, and the only one a token minted here gets. */
export const TRIGGER_FIRE_SCOPE = "triggers:fire";

/** The stored source of a script, which both custom shapes save. */
const SCRIPT_SOURCE = "script";

// The URL and command builders.

/** @returns {string} the base path every trigger URL starts with, such as "/hooks" */
function readHooksBase() {
    const page = document.querySelector(".settings-page[data-hooks-base]");
    return (page instanceof HTMLElement && page.dataset.hooksBase) ? page.dataset.hooksBase : "/hooks";
}

/**
 * The address every trigger URL starts with, which the page names: Tabularr Address when it is set,
 * else the address this browser opened Tabularr at, as the server decides it for the webhook it adds.
 *
 * @returns {string}
 */
export function triggerUrlOrigin() {
    const page = document.querySelector(".settings-page[data-app-address]");
    const named = page instanceof HTMLElement ? String(page.dataset.appAddress || "").replace(/\/+$/, "") : "";
    return named !== "" ? named : window.location.origin;
}

/**
 * The footer lines of the check on the Set up step of a Sonarr, Radarr, or Lidarr trigger: one for
 * each connection, an error when it did not reach Tabularr, and then the answer's own line, which
 * says the fix once for every connection that missed, or that Tabularr cannot check when no
 * connection is set up.
 *
 * @param {{apps?: Array<{line: string, reached: boolean}>, line?: string}} answer
 * @returns {Array<{line: string, error: boolean}>}
 */
export function appCheckLines(answer) {
    const apps = Array.isArray(answer.apps) ? answer.apps : [];
    return withAnswerLine(apps.map((app) => ({line: String(app.line || ""), error: app.reached !== true})), answer);
}

/**
 * The footer lines of an add: one for each connection, an error for each that added nothing, and
 * then the answer's own line, which says the fix once for every connection that missed.
 *
 * @param {{apps?: Array<{line: string, added: boolean}>, line?: string}} answer
 * @returns {Array<{line: string, error: boolean}>}
 */
export function appAddLines(answer) {
    const apps = Array.isArray(answer.apps) ? answer.apps : [];
    return withAnswerLine(apps.map((app) => ({line: String(app.line || ""), error: app.added !== true})), answer);
}

/**
 * The lines with the answer's own line after them, as a plain line, when it has one.
 *
 * @param {Array<{line: string, error: boolean}>} lines
 * @param {{line?: string}} answer
 * @returns {Array<{line: string, error: boolean}>}
 */
function withAnswerLine(lines, answer) {
    const line = String(answer.line || "");
    return line === "" ? lines : [...lines, {line, error: false}];
}

/** The longest name segment a trigger URL carries, cut back to a whole word. */
const URL_NAME_MAX_LENGTH = 60;

/**
 * A trigger name as the last segment of its URL: lowercase letters and digits joined by
 * hyphens, with accents dropped. The segment is for the person reading the link, because
 * the route finds the trigger by its id alone.
 *
 * @param {string} name
 * @returns {string} "" when no letter or digit is left
 */
export function triggerUrlName(name) {
    const slug = String(name || "").normalize("NFKD").replace(/[̀-ͯ]/g, "").toLowerCase()
        .replace(/[^a-z0-9]+/g, "-").replace(/^-+|-+$/g, "");
    if (slug.length <= URL_NAME_MAX_LENGTH) {
        return slug;
    }
    const wordEnd = slug.slice(0, URL_NAME_MAX_LENGTH + 1).lastIndexOf("-");
    return (wordEnd > 0 ? slug.slice(0, wordEnd) : slug.slice(0, URL_NAME_MAX_LENGTH)).replace(/-+$/, "");
}

/**
 * Builds a trigger's URL, which every source calls.
 *
 * The URL names the trigger's uid, which a settings import keeps. A trigger passed with its
 * name gets {@see triggerUrlName} as the last segment, so the link says what it is for. The URL
 * never carries the token, which the hooks read only from the Authorization header.
 *
 * @param {string} origin
 * @param {string} hooksBase
 * @param {string|{uid: string, name?: string}} trigger the uid, or the uid and name
 * @returns {string} "" without a trigger uid
 */
export function buildTriggerUrl(origin, hooksBase, trigger) {
    const named = trigger !== null && typeof trigger === "object";
    const uid = String((named ? trigger.uid : trigger) ?? "").trim();
    if (uid === "") {
        return "";
    }
    const name = named ? triggerUrlName(trigger.name || "") : "";
    return (origin || "") + (hooksBase || "/hooks") + "/triggers/" + encodeURIComponent(uid)
        + (name === "" ? "" : "/" + name);
}

/**
 * Builds the `Authorization` header value.
 * @param {string} token
 * @returns {string} the bearer value, or ""
 */
export function buildWebhookHeaderValue(token) {
    const cleanToken = (token || "").trim();
    return cleanToken === "" ? "" : "Bearer " + cleanToken;
}

/** The environment variable the wizard offers for a Custom Command's path. */
export const DEFAULT_PATH_VARIABLE = "TABULARR_PATH";

/**
 * Which formats a source runs. A person runs the PowerShell Prompt format.
 *
 * @type {Record<string, boolean>}
 */
export const COMMAND_FORMAT_IS_FOR_SOURCE = {
    unix: true,
    windows: true,
    powershell: false,
};

/**
 * @param {string} format
 * @returns {boolean} whether a source runs this format
 */
export function isSourceCommandFormat(format) {
    return COMMAND_FORMAT_IS_FOR_SOURCE[(format || "").trim()] === true;
}

/**
 * @param {string} name
 * @returns {boolean} whether every shell takes the name for an environment variable
 */
export function isPathVariable(name) {
    return /^[A-Za-z_][A-Za-z0-9_]*$/.test(name || "");
}

/**
 * Quote a value as a PowerShell single-quoted string, where the only escape is a doubled
 * apostrophe and nothing else expands.
 * @param {string} value
 * @returns {string}
 */
function psQuote(value) {
    return "'" + String(value === null || value === undefined ? "" : value).replace(/'/g, "''") + "'";
}

/**
 * @param {string} url
 * @param {string} token
 * @param {string} pathExpression the PowerShell expression that yields the path
 * @returns {string}
 */
function powerShellRequest(url, token, pathExpression) {
    return "Invoke-RestMethod -Method Post -Uri " + psQuote(url)
        + " -Headers @{ Authorization = " + psQuote("Bearer " + token) + " }"
        + " -Body @{ 'targetPaths[]' = " + pathExpression + " } -ErrorAction Stop";
}

/**
 * Builds the one-line command that fires a trigger for one path.
 *
 * The command's text is the same for every path and holds no placeholder. It reads the path
 * when it runs, from the environment variable or from the prompt, so a path is data whatever
 * it holds. The path goes in the body, out of the access log.
 *
 * @param {string} origin
 * @param {string} hooksBase
 * @param {string|{uid: string, name?: string}} trigger the uid, or the uid and name
 * @param {string} [token]
 * @param {string} [pathVariable] the environment variable the source puts the path in
 * @param {"unix"|"windows"|"powershell"} [format]
 * @returns {string} "" without a trigger uid, or with a name no shell takes for a variable
 */
export function buildShellCommand(origin, hooksBase, trigger, token, pathVariable = DEFAULT_PATH_VARIABLE, format = "unix") {
    const url = buildTriggerUrl(origin, hooksBase, trigger);
    if (url === "" || !isPathVariable(pathVariable)) {
        return "";
    }
    const cleanToken = (token || "").trim() || "<your token>";

    if (format === "powershell") {
        return powerShellRequest(url, cleanToken, "(Read-Host 'Path')");
    }
    if (format === "windows") {
        // No `$` and no `%`, so the text reads the same in cmd, PowerShell, and no shell at all.
        return 'powershell.exe -NoProfile -NonInteractive -Command "'
            + powerShellRequest(url, cleanToken, "[Environment]::GetEnvironmentVariable(" + psQuote(pathVariable) + ")") + '"';
    }
    return "sh -c '" + 'curl -fsS -X POST "' + url + '"'
        + ' -H "Authorization: Bearer ' + cleanToken + '"'
        + ' --data-urlencode "targetPaths[]=$' + pathVariable + '"' + "'";
}

/**
 * The source a wizard choice stores. Both custom shapes are scripts.
 * @param {string} arr the Source field's value
 * @returns {string}
 */
export function storedSource(arr) {
    return arr === "custom-webhook" || arr === "custom-command" ? SCRIPT_SOURCE : arr;
}

/**
 * The Source field's value for a stored source. A script opens as Custom Webhook, the one
 * shape that needs no path variable.
 * @param {string} source
 * @returns {string}
 */
export function sourceChoice(source) {
    return source === SCRIPT_SOURCE ? "custom-webhook" : source;
}

// The wizard's state.

/**
 * @typedef {{id: number, uid: string, name: string, source: string, taskKey: string, presetIds: string[], tokenId: string}} TriggerFields
 */

/**
 * `tokenId` is what step 2 picks. `token` is the plaintext step 3 writes into a header or a
 * command, fetched when step 3 opens, except for a token minted here, whose mint response
 * carries it. `generation` is bumped whenever the token in question changes, so a reveal
 * that lands late is dropped. `triggerId` is the stored trigger, 0 until the first save,
 * `triggerUid` the uid its URL names, and `triggerName` the name that save stored. `picking` is the picker page showing, "" while a
 * step shows. `changingFrom` is the source an edit had when Change Source opened the picker,
 * which Back on the kinds page keeps. `suggestedName` is the name the wizard last wrote,
 * which it may replace while the field still holds it. `baseline` is {@see wizardSnapshot}
 * as the wizard opened or last saved, and `mintedLabels` the tokens minted since then.
 */
const wizard = {
    /** @type {number} */ step: 1,
    /** @type {string} */ tokenId: "",
    /** @type {string} */ token: "",
    /** @type {number} */ generation: 0,
    /** @type {boolean} */ tokenFailed: false,
    /** @type {number} */ triggerId: 0,
    /** @type {string} */ triggerUid: "",
    /** @type {string} */ triggerName: "",
    /** @type {boolean} */ saving: false,
    /** @type {boolean} */ editing: false,
    /** @type {""|"kinds"|"services"} */ picking: "",
    /** @type {string} */ changingFrom: "",
    /** @type {string} */ suggestedName: "",
    /** @type {string} */ baseline: "",
    /** @type {string[]} */ mintedLabels: [],
    /** @type {boolean} */ confirmingClose: false,
    /** @type {string} */ appCheckedFor: "",
    /** @type {number} */ appRequest: 0,
    /** @type {""|"check"|"add"} */ appRetry: "",
};

/** @type {() => void} */
let onSaved = () => {};

/** @type {import('app/kind-picker').KindPicker|null} */
let kindPicker = null;

/** The header's trigger badge as the view renders it, put back while a source is chosen. */
let wizardMarkHtml = "";

/** @returns {HTMLInputElement|null} the hidden input holding the chosen source */
function sourceInput() {
    const input = document.getElementById("wizard-source");
    return input instanceof HTMLInputElement ? input : null;
}

/** @returns {string} the chosen source, such as "sonarr" or "custom-command" */
function sourceValue() {
    return sourceInput()?.value || "";
}

/**
 * Every source the page offers, with a media manager's flag, the event names a task trigger
 * checks, the rename event a library scan trigger checks besides them, and the optional
 * missing-file event.
 * @returns {Array<{value: string, label: string, servarrWebhook?: boolean, eventNames?: string[], renameEvent?: string, missingFileEvent?: string}>}
 */
function sourceOptions() {
    try {
        const parsed = JSON.parse(sourceInput()?.dataset.sources || "[]");
        return Array.isArray(parsed) ? parsed : [];
    } catch {
        return [];
    }
}

/** @param {string} value */
function setSource(value) {
    const input = sourceInput();
    if (input) {
        input.value = value;
    }
    updateSourceFields();
}

/** Credential-bearing copy buttons, which have nothing to copy when a reveal fails. */
const CREDENTIAL_COPY_BUTTON_IDS = [
    "wizard-password-copy",
    "wizard-bazarr-password-copy",
    "wizard-custom-header-value-copy",
    "wizard-shell-command-copy",
];

/** @param {boolean} disabled */
function setCredentialCopyDisabled(disabled) {
    CREDENTIAL_COPY_BUTTON_IDS.forEach(function (id) {
        const btn = document.getElementById(id);
        if (!(btn instanceof HTMLButtonElement)) {
            return;
        }
        btn.disabled = disabled;
        btn.dataset.tooltip = disabled ? "The token could not be read" : "Copy to clipboard";
    });
}

/** @returns {HTMLElement|null} */
function wizardModal() {
    return document.getElementById("webhook-setup-modal");
}

/**
 * @param {HTMLElement|null} el
 * @param {string} text
 * @param {boolean} isError
 */
function setStatus(el, text, isError) {
    setInlineStatus(el, text, {tone: isError ? "error" : ""});
}

/**
 * @param {string} id
 * @param {boolean} hidden
 */
function toggleHidden(id, hidden) {
    const el = document.getElementById(id);
    if (el) {
        el.hidden = hidden;
    }
}

/**
 * @param {string} id
 * @param {string} text
 */
function setText(id, text) {
    const el = document.getElementById(id);
    if (el instanceof HTMLTextAreaElement) {
        el.value = text;
        return;
    }
    if (el) {
        el.textContent = text;
    }
}

/**
 * Shows the picker or the step `wizard.step` names, the tabs and the footer buttons. The
 * picker pages show no tabs. Back undoes the last choice: a step returns to the one before,
 * step 1 of a new trigger to the picker, and a picker page to the page before it. An edit's
 * step 1 offers Change Source instead.
 */
function renderWizardStep() {
    const modal = wizardModal();
    if (!modal) {
        return;
    }
    const picking = wizard.picking !== "";
    modal.querySelectorAll(".wizard-step").forEach(function (el) {
        const stepEl = /** @type {HTMLElement} */ (el);
        stepEl.hidden = picking || Number(stepEl.dataset.step) !== wizard.step;
    });
    toggleHidden("wizard-progress", picking);
    modal.querySelectorAll(".step-progress-step").forEach(function (el) {
        el.classList.toggle("is-active", Number(/** @type {HTMLElement} */ (el).dataset.step) === wizard.step);
        el.classList.toggle("is-done", Number(/** @type {HTMLElement} */ (el).dataset.step) < wizard.step);
    });
    const firstStepBack = !wizard.editing && kindPicker !== null;
    toggleHidden("wizard-back", picking
        ? wizard.picking === "kinds" && wizard.changingFrom === ""
        : wizard.step === 1 && !firstStepBack);
    toggleHidden("wizard-change-source", picking || wizard.step !== 1 || !wizard.editing || kindPicker === null);
    toggleHidden("wizard-cancel", !picking);
    toggleHidden("wizard-next", picking || wizard.step !== 1);
    toggleHidden("wizard-save", picking || wizard.step !== 2);
    toggleHidden("wizard-done", picking || wizard.step !== 3);
    // Leaving the Set up step drops its answer, so coming back asks the apps again.
    if (picking || wizard.step !== 3) {
        wizard.appCheckedFor = "";
        clearAppStatus();
    }
}

/**
 * Writes the dialog's title, the line under it and the mark beside it.
 * @param {string} title
 * @param {string|Array<string>} subtitle the line under the title, or its parts, or "" to hide it
 * @param {HTMLElement|null} tile the chosen source's tile, whose logo the mark copies, or null
 *   for the trigger badge
 */
function showWizardHeader(title, subtitle, tile) {
    setText("webhook-setup-title", title);
    const line = document.getElementById("webhook-setup-subtitle");
    if (line) {
        setParts(line, Array.isArray(subtitle) ? subtitle : [subtitle]);
        line.hidden = (Array.isArray(subtitle) ? subtitle.join("") : subtitle) === "";
    }
    const mark = document.getElementById("webhook-setup-mark");
    if (!mark) {
        return;
    }
    const logo = tile?.querySelector(".kind-picker-logo") || null;
    if (logo) {
        const copy = /** @type {HTMLElement} */ (logo.cloneNode(true));
        copy.classList.add("kind-picker-logo--head");
        mark.replaceChildren(copy);
    } else {
        mark.innerHTML = wizardMarkHtml;
    }
}

/** Writes the header for the steps of the chosen source, with its logo and its kind. */
function showSourceHeader() {
    const choice = kindPicker?.choiceFor(sourceValue()) || null;
    if (!choice) {
        showWizardHeader(wizard.editing ? "Edit Trigger" : "Add Trigger", "", null);
        return;
    }
    if (wizard.editing) {
        showWizardHeader("Edit Trigger", [choice.label, choice.kindLabel], choice.tile);
        return;
    }
    showWizardHeader("Add " + choice.label + " Trigger", choice.kindLabel, choice.tile);
}

/**
 * Follows the kind picker's pages: "Add Trigger" on the kinds and the kind's own title on
 * its sources. An edit keeps "Edit Trigger" and says a new source is being chosen.
 * @param {import('app/kind-picker').KindPickerPage} page
 */
function followKindPickerPage(page) {
    if (page.page === "done") {
        return;
    }
    wizard.picking = page.page;
    if (wizard.editing) {
        showWizardHeader("Edit Trigger", "Choose the new source.", null);
    } else {
        showWizardHeader(page.page === "kinds" ? "Add Trigger" : page.title, "", null);
    }
    setStatus(document.getElementById("wizard-save-status"), "", false);
    renderWizardStep();
}

/**
 * Opens step 1 on the source the kind picker chose.
 * @param {import('app/kind-picker').KindPickerChoice} choice
 */
function chooseSource(choice) {
    wizard.picking = "";
    wizard.changingFrom = "";
    wizard.step = 1;
    setSource(choice.service);
    followSuggestedName();
    showSourceHeader();
    setStatus(document.getElementById("wizard-step1-status"), "", false);
    renderWizardStep();
    focusStepOne();
}

/** Focuses step 1's first field, the task. */
function focusStepOne() {
    document.getElementById("wizard-task-input")?.focus();
}

/** Opens the kinds page on an edit's step 1, keeping the source until another is chosen. */
function changeSource() {
    wizard.changingFrom = sourceValue();
    kindPicker?.open();
}

/** Leaves the picker an edit opened, back on step 1 with the source it had. */
function keepSource() {
    kindPicker?.close();
    wizard.picking = "";
    wizard.changingFrom = "";
    showSourceHeader();
    renderWizardStep();
    focusStepOne();
}

/**
 * The full option list a combo container was published with, parsed again from its
 * `data-combo`, which the container keeps after the combobox mounts.
 * @param {HTMLElement|null} container
 * @returns {Array<{value: string, label: string, name?: string, taskKey?: string}>}
 */
function readComboOptions(container) {
    if (!container) {
        return [];
    }
    try {
        const cfg = JSON.parse(container.getAttribute("data-combo") || "{}");
        return Array.isArray(cfg.options) ? cfg.options : [];
    } catch {
        return [];
    }
}

/**
 * @param {string} containerId
 * @param {string} value
 * @returns {string} the label of the option holding `value`, or ""
 */
function selectedLabel(containerId, value) {
    const opt = readComboOptions(document.getElementById(containerId)).find((o) => o.value === value);
    return opt ? opt.label : "";
}

/**
 * The name the wizard offers for a trigger: the source and the task, numbered from 2 when
 * another trigger holds it, because names are unique ignoring case.
 * @param {string} sourceLabel
 * @param {string} taskLabel
 * @param {Set<string>} taken the other triggers' names in lowercase
 * @returns {string} "" without a task
 */
export function suggestTriggerName(sourceLabel, taskLabel, taken) {
    if (taskLabel === "") {
        return "";
    }
    const base = sourceLabel === "" ? taskLabel : sourceLabel + ": " + taskLabel;
    let name = base;
    for (let number = 2; taken.has(name.toLowerCase()); number += 1) {
        name = base + " " + number;
    }
    return name;
}

/**
 * Whether a stored name is one the wizard offers for this source and task, with or without
 * its number, so an edit renames such a trigger when its task changes, as the dialog says the
 * name follows the source and the task until a person types one.
 * @param {string} name
 * @param {string} sourceLabel
 * @param {string} taskLabel
 * @returns {boolean}
 */
export function isSuggestedTriggerName(name, sourceLabel, taskLabel) {
    const base = suggestTriggerName(sourceLabel, taskLabel, new Set());
    if (base === "") {
        return false;
    }
    const trimmed = name.trim();
    if (trimmed === base) {
        return true;
    }
    const number = trimmed.startsWith(base + " ") ? trimmed.slice(base.length + 1) : "";
    return /^[1-9][0-9]*$/.test(number) && Number(number) >= 2;
}

/**
 * The other triggers' names in lowercase, read from the list the page shows. The trigger
 * this wizard edits or already saved is left out, because it may keep its own name.
 * @returns {Set<string>}
 */
function takenTriggerNames() {
    const names = new Set();
    document.querySelectorAll(".triggers-row[data-trigger-name]").forEach(function (row) {
        const data = /** @type {HTMLElement} */ (row).dataset;
        if (Number(data.triggerId) !== wizard.triggerId) {
            names.add((data.triggerName || "").trim().toLowerCase());
        }
    });
    return names;
}

/** Writes the suggested name while the field is empty or still holds the last suggestion. */
function followSuggestedName() {
    const input = nameInput();
    if (!input) {
        return;
    }
    const current = input.value.trim();
    if (current !== "" && current !== wizard.suggestedName) {
        return;
    }
    const sourceLabel = sourceOptions().find((option) => option.value === sourceValue())?.label || "";
    const name = suggestTriggerName(sourceLabel, selectedLabel("wizard-task", selectedTaskKey()), takenTriggerNames());
    input.value = name;
    wizard.suggestedName = name;
}

/** @returns {string} the chosen task's key, or "" */
function selectedTaskKey() {
    return String(getCombobox("wizard-task")?.getValue() || "");
}

/** @returns {string[]} the chosen preset ids in their order, without Task Defaults */
function selectedPresetIds() {
    const value = getCombobox("wizard-preset")?.getValue() ?? [];
    return (Array.isArray(value) ? value : [String(value || "")]).filter((id) => id !== "" && id !== "0");
}

/**
 * Rebuilds the Preset field for a task. Edit Tracks takes several presets in order, and
 * every other task at most one, with Task Defaults first.
 * @param {string} taskKey
 * @param {string[]} values the ids to keep selected, where the task's presets hold them
 */
function setPresetComboMode(taskKey, values) {
    const container = document.getElementById("wizard-preset");
    if (!container) {
        return;
    }
    const allOptions = readComboOptions(container);
    const defaultsOption = allOptions.find((opt) => opt.value === "") || {value: "", label: "Task Defaults"};
    const matching = allOptions.filter((opt) => opt.value !== "" && taskKey !== "" && opt.taskKey === taskKey);
    const allowed = new Set(matching.map((opt) => String(opt.value)));
    const kept = values.filter((value) => allowed.has(String(value)));
    const multiSelect = taskKey !== "" && taskKey === roleKey("editTracks");

    getCombobox("wizard-preset")?.destroy();
    container.replaceChildren();
    const combo = createComboBox({
        container,
        options: multiSelect ? matching : [defaultsOption, ...matching],
        selectedValue: multiSelect ? kept : (kept[0] || ""),
        multiSelect,
        placeholder: multiSelect ? "Task Defaults" : "",
        registryId: "wizard-preset",
    });
    combo.subscribe(syncPresetButtons);

    // The field stays visible so a reader learns presets exist, and New Preset makes one.
    combo.setDisabled(matching.length === 0);
    const none = matching.length === 0 && taskKey !== "";
    document.getElementById("wizard-preset-none")?.toggleAttribute("hidden", !none);
    const input = document.getElementById("wizard-preset-input");
    if (input) {
        describeBy(input, "wizard-preset-none", none);
    }
    syncPresetButtons();
}

/** New Preset needs a task, and Edit Preset exactly one chosen preset. */
function syncPresetButtons() {
    const container = document.getElementById("wizard-preset");
    syncRemovesTracksNote(document.getElementById("wizard-removes-tracks"), container ? readComboOptions(container) : [], selectedPresetIds());
    const newButton = document.getElementById("wizard-preset-new");
    const editButton = document.getElementById("wizard-preset-edit");
    if (newButton instanceof HTMLButtonElement) {
        newButton.disabled = selectedTaskKey() === "";
    }
    if (editButton instanceof HTMLButtonElement) {
        editButton.disabled = selectedTaskKey() === "" || selectedPresetIds().length !== 1;
    }
}

/**
 * Writes a saved preset into the Preset field's published option list under the name the
 * server holds, and rebuilds the field with `values` chosen.
 * @param {string} taskKey
 * @param {number} presetId
 * @param {string[]} values
 * @returns {Promise<void>}
 */
async function publishSavedPreset(taskKey, presetId, values) {
    const container = document.getElementById("wizard-preset");
    const response = await requestJson("/ui/tasks/presets?task_key=" + encodeURIComponent(taskKey));
    const preset = response.ok && Array.isArray(response.data?.data?.presets)
        ? response.data.data.presets.find((/** @type {{id: number}} */ item) => Number(item.id) === presetId)
        : null;
    if (!container || !preset) {
        toast.error(response.message || "The saved preset could not be shown here. Reopen the wizard to choose it.");
        return;
    }
    let cfg;
    try {
        cfg = JSON.parse(container.getAttribute("data-combo") || "{}");
    } catch {
        cfg = {};
    }
    const option = {...presetMenuOption(preset), taskKey};
    const options = Array.isArray(cfg.options) ? cfg.options : [];
    const index = options.findIndex((/** @type {{value: string}} */ item) => String(item.value) === option.value);
    if (index === -1) {
        options.push(option);
    } else {
        options[index] = option;
    }
    container.setAttribute("data-combo", JSON.stringify({...cfg, options}));
    setPresetComboMode(taskKey, values);
}

/** Opens the preset editor for a new preset of the chosen task and chooses what it saves. */
export async function newWizardPreset() {
    const taskKey = selectedTaskKey();
    if (taskKey === "") {
        return;
    }
    const savedId = await openTaskPresetDialog(taskKey);
    if (savedId === undefined) {
        return;
    }
    // Edit Tracks applies several presets in order, so a new one joins the end.
    const values = taskKey === roleKey("editTracks") ? [...selectedPresetIds(), String(savedId)] : [String(savedId)];
    await publishSavedPreset(taskKey, savedId, values);
}

/** Opens the preset editor for the one chosen preset and keeps it chosen under its new name. */
export async function editWizardPreset() {
    const taskKey = selectedTaskKey();
    const ids = selectedPresetIds();
    if (taskKey === "" || ids.length !== 1) {
        return;
    }
    const savedId = await openTaskPresetDialog(taskKey, ids[0]);
    if (savedId === undefined) {
        return;
    }
    await publishSavedPreset(taskKey, savedId, [String(savedId)]);
}

/** @returns {"unix"|"windows"|"powershell"} the chosen command format */
function commandFormat() {
    return /** @type {"unix"|"windows"|"powershell"} */ (String(getCombobox("wizard-command-format")?.getValue() || "unix"));
}

/** @returns {string} the environment variable a Custom Command reads the path from, as typed */
function pathVariableValue() {
    const input = document.getElementById("wizard-path-variable");
    return input instanceof HTMLInputElement ? input.value.trim() : "";
}

/** @returns {boolean} whether the setup takes a path variable, which a prompt command does not */
function needsPathVariable() {
    return sourceValue() === "custom-command" && isSourceCommandFormat(commandFormat());
}

/** Shows only the fields that apply to the chosen source and command format. */
function updateSourceFields() {
    toggleHidden("wizard-command-format-row", sourceValue() !== "custom-command");
    toggleHidden("wizard-path-variable-row", !needsPathVariable());
}

/**
 * Says the chosen task and presets in a step 3 summary line.
 * @param {string} taskElId
 * @param {string} presetElId
 */
function renderResultSummary(taskElId, presetElId) {
    const taskValue = selectedTaskKey();
    setText(taskElId, selectedLabel("wizard-task", taskValue) || taskValue || "(no task)");
    const names = selectedPresetIds().map((id) => "“" + (selectedLabel("wizard-preset", id) || id) + "”");
    setText(presetElId, names.length === 0
        ? " with the task's default options"
        : " with " + countNoun(names.length, "preset", "presets") + " " + names.join(", "));
}

/**
 * The events the trigger's webhook checks: the ones the chosen media manager's reader names,
 * and its rename event only when the trigger starts a library scan, because a rename moves a
 * file the library already holds, which a task has no reason to process again.
 * @param {{eventNames?: string[], renameEvent?: string} | undefined} sourceOption
 * @returns {string[]}
 */
function webhookEventNames(sourceOption) {
    const names = sourceOption?.eventNames || [];
    const scans = taskKeyList("scanFamily").includes(selectedTaskKey());
    return scans && sourceOption?.renameEvent ? [...names, sourceOption.renameEvent] : names;
}

/**
 * Shows the event names the trigger's webhook checks.
 * @param {string[]} eventNames
 */
function renderWebhookEvents(eventNames) {
    const row = document.getElementById("wizard-webhook-events");
    if (!row) {
        return;
    }
    row.replaceChildren(document.createTextNode("Enable "));
    eventNames.forEach((name, index) => {
        if (index > 0) {
            row.append(document.createTextNode(index < eventNames.length - 1 ? ", " : eventNames.length > 2 ? ", and " : " and "));
        }
        const label = document.createElement("span");
        label.className = "option-name";
        label.textContent = name;
        row.append(label);
    });
    row.append(document.createTextNode("."));
}

/**
 * Names the optional missing-file event in the note under the setup steps, or hides the note
 * for a source that sends none.
 * @param {string} eventName
 * @param {string} appLabel
 */
function renderMissingFileNote(eventName, appLabel) {
    toggleHidden("wizard-missing-file-note", eventName === "");
    setText("wizard-missing-file-event", eventName);
    document.querySelectorAll(".wizard-missing-file-app").forEach((el) => {
        el.textContent = appLabel;
    });
}

/**
 * Renders the command masked, with the token swapped for dots. `data-secret` keeps the real
 * command for the copy button.
 * @param {string} command
 * @param {string} token
 */
function renderShellCommand(command, token) {
    const code = document.getElementById("wizard-shell-command");
    if (!(code instanceof HTMLElement)) {
        return;
    }
    const box = code.closest(".api-token-reveal");
    const revealBtn = box ? box.querySelector(".js-token-reveal") : null;
    const cleanToken = (token || "").trim();
    const isSecret = command !== "" && cleanToken !== "";
    const shown = command || "(save the trigger first)";

    code.dataset.secret = shown;
    code.dataset.mask = isSecret ? shown.replace(cleanToken, "•".repeat(12)) : shown;
    if (revealBtn instanceof HTMLElement) {
        revealBtn.hidden = !isSecret;
    }
    if (box instanceof HTMLElement) {
        setTokenRevealed(box, false);
    }
}

/**
 * Renders one secret value masked. A `Bearer` value keeps its scheme visible.
 * @param {string} id
 * @param {string} value
 */
function renderSecretValue(id, value) {
    const code = document.getElementById(id);
    if (!(code instanceof HTMLElement)) {
        return;
    }
    const box = code.closest(".api-token-reveal");
    const revealBtn = box ? box.querySelector(".js-token-reveal") : null;
    const isSecret = value.trim() !== "";
    const shown = value || "(pick a token)";

    code.dataset.secret = shown;
    code.dataset.mask = isSecret ? "•".repeat(12) : shown;
    if (/^Bearer\s+\S/.test(value)) {
        code.dataset.mask = value.replace(/^(Bearer\s+)(\S+)$/, (_m, scheme) => scheme + "•".repeat(12));
    }
    if (revealBtn instanceof HTMLElement) {
        revealBtn.hidden = !isSecret;
    }
    if (box instanceof HTMLElement) {
        setTokenRevealed(box, false);
    }
}

/** Builds step 3 from the saved trigger, the chosen source and the token. */
async function renderWizardResult() {
    // Every block is hidden first, so no default instructions flash while the token loads.
    ["wizard-webhook-block", "wizard-bazarr-webhook-block", "wizard-custom-webhook-block", "wizard-shell-block"]
        .forEach(function (id) { toggleHidden(id, true); });

    // The page holds no token, so step 3 asks for the chosen one. A response for a token
    // the wizard has moved on from is dropped.
    if (wizard.token === "" && !wizard.tokenFailed) {
        const generation = wizard.generation;
        const tokenId = wizard.tokenId;
        const fetched = await revealToken(tokenId);
        if (wizard.generation !== generation || wizard.tokenId !== tokenId) {
            return;
        }
        wizard.token = fetched;
        wizard.tokenFailed = fetched === "";
    }

    toggleHidden("wizard-token-error", !wizard.tokenFailed);
    setCredentialCopyDisabled(wizard.tokenFailed);

    const arrValue = sourceValue();
    const origin = triggerUrlOrigin();
    const hooksBase = readHooksBase();

    const shell = arrValue === "custom-command";
    const bazarrWebhook = arrValue === "bazarr";
    const customWebhook = arrValue === "custom-webhook";
    const sourceOption = sourceOptions().find((option) => option.value === arrValue);
    const servarrWebhook = sourceOption?.servarrWebhook === true;
    toggleHidden("wizard-webhook-block", !servarrWebhook);
    toggleHidden("wizard-bazarr-webhook-block", !bazarrWebhook);
    toggleHidden("wizard-custom-webhook-block", !customWebhook);
    toggleHidden("wizard-shell-block", !shell);

    const trigger = {uid: wizard.triggerUid, name: wizard.triggerName};
    const url = buildTriggerUrl(origin, hooksBase, trigger) || "(save the trigger first)";

    if (shell) {
        const forSource = needsPathVariable();
        const variable = forSource ? pathVariableValue() : DEFAULT_PATH_VARIABLE;
        renderShellCommand(buildShellCommand(origin, hooksBase, trigger, wizard.token, variable, commandFormat()), wizard.token);
        document.querySelectorAll(".wizard-shell-path-variable").forEach((el) => {
            el.textContent = variable;
        });

        // One block shows a command the source runs or one a person runs, and the step text,
        // the hint, and the closing note follow that split.
        toggleHidden("wizard-shell-intro-source", !forSource);
        toggleHidden("wizard-shell-intro-prompt", forSource);
        toggleHidden("wizard-shell-paste-into-source", !forSource);
        toggleHidden("wizard-shell-paste-into-prompt", forSource);
        toggleHidden("wizard-shell-variable-hint", !forSource);
        toggleHidden("wizard-shell-save-step", !forSource);
        toggleHidden("wizard-shell-prompt-step", forSource);
        toggleHidden("wizard-shell-source-note", !forSource);
        renderResultSummary("wizard-shell-summary-task", "wizard-shell-summary-preset");
        return;
    }

    if (bazarrWebhook) {
        setText("wizard-bazarr-url", url);
        renderSecretValue("wizard-bazarr-password", wizard.token);
        renderResultSummary("wizard-bazarr-summary-task", "wizard-bazarr-summary-preset");
        return;
    }

    if (customWebhook) {
        setText("wizard-custom-url", url);
        renderSecretValue("wizard-custom-header-value", buildWebhookHeaderValue(wizard.token));
        renderResultSummary("wizard-custom-summary-task", "wizard-custom-summary-preset");
        return;
    }

    setText("wizard-url", url);
    // The webhook form's Username and Password send Basic credentials, which the trigger
    // accepts under the username `token`. A header sits behind the form's advanced settings.
    renderSecretValue("wizard-password", wizard.token);
    setText("wizard-app-name", sourceOption?.label || "");
    renderWebhookEvents(webhookEventNames(sourceOption));
    renderMissingFileNote(sourceOption?.missingFileEvent || "", sourceOption?.label || "");
    renderResultSummary("wizard-summary-task", "wizard-summary-preset");
    showAppPanel(storedSource(arrValue));
    // The check asks the apps once for each saved trigger, and again after each save or on Check Again.
    const checkFor = String(wizard.triggerId) + ":" + storedSource(arrValue);
    if (wizard.triggerId > 0 && wizard.appCheckedFor !== checkFor) {
        wizard.appCheckedFor = checkFor;
        void checkApps();
    }
}

/**
 * Shows the Add panel of the trigger's app and hides the others, with no connection marked as added.
 * @param {string} source
 */
function showAppPanel(source) {
    showAppSteps();
    document.querySelectorAll("[data-wizard-app-source]").forEach((panel) => {
        const element = /** @type {HTMLElement} */ (panel);
        element.hidden = element.dataset.wizardAppSource !== source;
    });
    document.querySelectorAll("[data-wizard-app-added]").forEach((mark) => {
        /** @type {HTMLElement} */ (mark).hidden = true;
    });
}

/** Shows the button, the divider, and the steps, with no confirmation of an earlier add. */
function showAppSteps() {
    const manual = document.getElementById("wizard-webhook-manual");
    const added = document.getElementById("wizard-webhook-added");
    if (manual) {
        manual.hidden = false;
    }
    if (added) {
        added.hidden = true;
    }
}

/**
 * Shows the confirmation in place of the step's button, divider, and steps, with the line the
 * add answered for each connection, and leaves the footer empty, so Done is all that is left.
 * @param {string} label the app, such as "Sonarr"
 * @param {string[]} lines
 * @returns {boolean} whether the step has a confirmation to show
 */
function showAppAdded(label, lines) {
    const manual = document.getElementById("wizard-webhook-manual");
    const added = document.getElementById("wizard-webhook-added");
    const list = document.getElementById("wizard-webhook-added-lines");
    if (!manual || !added || !list) {
        return false;
    }
    setText("wizard-webhook-added-title", `Webhook Added to ${label}`);
    list.replaceChildren(...lines.map((line) => {
        const paragraph = document.createElement("p");
        paragraph.textContent = line;
        return paragraph;
    }));
    manual.hidden = true;
    added.hidden = false;
    showAppStatus([], "");
    return true;
}

/** @returns {HTMLElement|null} the shown Add panel */
function shownAppPanel() {
    const panel = document.querySelector("[data-wizard-app-source]:not([hidden])");
    return panel instanceof HTMLElement ? panel : null;
}

/**
 * Marks each connection that holds the trigger's webhook as added.
 * @param {Array<{id: string, added: boolean}>} apps
 */
function markAppsAdded(apps) {
    const panel = shownAppPanel();
    apps.forEach((app) => {
        const mark = panel?.querySelector(`[data-wizard-app-added="${CSS.escape(String(app.id))}"]`);
        if (mark instanceof HTMLElement && app.added) {
            mark.hidden = false;
        }
    });
}

/**
 * Writes the footer lines beside Done, and offers Check Again or Try Again.
 * @param {Array<{line: string, error: boolean, busy?: boolean}>} lines
 * @param {""|"check"|"add"} retry
 */
function showAppStatus(lines, retry) {
    const status = document.getElementById("wizard-app-status");
    if (status) {
        status.innerHTML = lines.filter((entry) => entry.line !== "")
            .map((entry) => inlineStatusHtml(entry.line, {tone: entry.error ? "error" : "", busy: entry.busy === true, small: true, role: entry.error ? "alert" : ""}))
            .join("");
        status.hidden = status.innerHTML === "";
    }
    wizard.appRetry = retry;
    const button = document.getElementById("wizard-app-retry");
    if (button) {
        button.hidden = retry === "";
        const label = button.querySelector("[data-wizard-app-retry-label]");
        if (label) {
            label.textContent = retry === "add" ? "Try Again" : "Check Again";
        }
    }
}

/** Empties the footer lines and drops an answer still on its way. */
function clearAppStatus() {
    wizard.appRequest += 1;
    showAppStatus([], "");
}

/** @returns {string} the app the trigger's source names, such as "Sonarr" */
function appLabel() {
    return sourceOptions().find((option) => option.value === sourceValue())?.label || "Sonarr, Radarr, or Lidarr";
}

/**
 * Asks each connection of the trigger's app whether it reaches Tabularr at the address the URL
 * starts with, and shows the answer beside Done.
 * @returns {Promise<void>}
 */
async function checkApps() {
    const request = ++wizard.appRequest;
    showAppStatus([{line: `Checking whether ${appLabel()} reaches Tabularr…`, error: false, busy: true}], "");
    const response = await requestJson(
        "/ui/settings/triggers/" + encodeURIComponent(String(wizard.triggerId)) + "/app-webhook/check",
        {json: {}},
    );
    if (request !== wizard.appRequest) {
        return;
    }
    if (!response.ok || !response.data?.ok) {
        showAppStatus([{line: String(extractErrorMessage(response.data, response.message || "The check could not be made.")), error: true}], "check");
        return;
    }
    const answer = response.data.data || {};
    const lines = appCheckLines(answer);
    markAppsAdded(Array.isArray(answer.apps) ? answer.apps : []);
    showAppStatus(lines, lines.some((entry) => entry.error) ? "check" : "");
}

/**
 * Adds the trigger's webhook to the checked connections of the shown panel, and shows the answer
 * beside Done.
 * @returns {Promise<void>}
 */
async function addToApps() {
    const panel = shownAppPanel();
    const button = panel?.querySelector("[data-wizard-app-add]");
    if (!(button instanceof HTMLButtonElement)) {
        return;
    }
    const boxes = Array.from(panel?.querySelectorAll("input[data-wizard-app-connection]") || []);
    const connections = boxes.length > 0
        ? boxes.filter((box) => /** @type {HTMLInputElement} */ (box).checked).map((box) => /** @type {HTMLInputElement} */ (box).value)
        : String(button.dataset.wizardAppConnections || "").split(" ").filter((id) => id !== "");
    const request = ++wizard.appRequest;
    button.disabled = true;
    showAppStatus([{line: `Adding the webhook to ${button.dataset.wizardAppLabel || appLabel()}…`, error: false, busy: true}], "");
    const response = await requestJson(
        "/ui/settings/triggers/" + encodeURIComponent(String(wizard.triggerId)) + "/app-webhook",
        {json: {connections}},
    );
    button.disabled = false;
    if (request !== wizard.appRequest) {
        return;
    }
    if (!response.ok || !response.data?.ok) {
        showAppStatus([{line: String(extractErrorMessage(response.data, response.message || "The webhook could not be added.")), error: true}], "add");
        return;
    }
    const answer = response.data.data ?? {};
    const apps = Array.isArray(answer.apps) ? answer.apps : [];
    const lines = appAddLines(answer);
    // Every chosen connection took the webhook and reached Tabularr, so nothing is left to set up.
    const complete = apps.length > 0 && apps.every((app) => app.added === true) && String(answer.line || "") === "";
    if (complete && showAppAdded(button.dataset.wizardAppLabel || appLabel(), lines.map((entry) => entry.line))) {
        return;
    }
    markAppsAdded(apps);
    showAppStatus(lines, lines.some((entry) => entry.error) ? "add" : "");
}

/** @returns {HTMLInputElement|null} */
function nameInput() {
    const input = document.getElementById("wizard-name");
    return input instanceof HTMLInputElement ? input : null;
}

/**
 * Opens the wizard for a new trigger on the kind picker, or on step 1 of an existing one.
 * @param {TriggerFields} [trigger]
 */
export function openTriggerWizard(trigger) {
    const modal = wizardModal();
    if (!modal) {
        return;
    }
    wizard.step = 1;
    wizard.triggerId = trigger ? trigger.id : 0;
    wizard.triggerUid = trigger ? trigger.uid : "";
    wizard.triggerName = trigger ? trigger.name : "";
    wizard.saving = false;
    wizard.editing = trigger !== undefined;
    wizard.picking = "";
    wizard.changingFrom = "";
    wizard.suggestedName = "";
    wizard.mintedLabels = [];
    wizard.appCheckedFor = "";
    clearAppStatus();
    // A reopen is a new setup, so a reveal still in flight belongs to nothing.
    wizard.generation += 1;
    wizard.token = "";
    wizard.tokenFailed = false;
    toggleHidden("wizard-token-error", true);
    setCredentialCopyDisabled(false);

    const tokenCombo = getCombobox("wizard-token-select");
    const tokenOptions = readComboOptions(document.getElementById("wizard-token-select"));
    if (tokenCombo && trigger && tokenOptions.some((option) => option.value === trigger.tokenId)) {
        tokenCombo.setValue(trigger.tokenId, true);
    }
    wizard.tokenId = tokenCombo ? String(tokenCombo.getValue()) : "";
    tokenCombo?.setDisabled(!hasTokenChoice());

    setCreateTokenOpen(!hasTokenChoice());
    const tokenLabel = document.getElementById("wizard-new-token-label");
    if (tokenLabel instanceof HTMLInputElement) {
        tokenLabel.value = "";
    }
    setStatus(document.getElementById("wizard-token-status"), "", false);
    setStatus(document.getElementById("wizard-create-status"), "", false);
    setStatus(document.getElementById("wizard-save-status"), "", false);
    // The rows are appended nodes, so nothing else resets them before the next mint.
    document.getElementById("wizard-path-mappings")?.replaceChildren();

    const input = nameInput();
    if (input) {
        input.value = trigger ? trigger.name : "";
    }
    getCombobox("wizard-command-format")?.setValue("unix", true);
    getCombobox("wizard-task")?.setValue(trigger ? trigger.taskKey : "", true);
    const variable = document.getElementById("wizard-path-variable");
    if (variable instanceof HTMLInputElement) {
        variable.value = DEFAULT_PATH_VARIABLE;
    }
    setStatus(document.getElementById("wizard-step1-status"), "", false);
    setSource(trigger ? sourceChoice(trigger.source) : "");
    openModal(modal);
    setPresetComboMode(trigger ? trigger.taskKey : "", trigger ? trigger.presetIds : []);
    // A stored name the wizard gave follows a change of the task, and one a person typed stays.
    if (trigger) {
        const sourceLabel = sourceOptions().find((option) => option.value === sourceValue())?.label || "";
        wizard.suggestedName = isSuggestedTriggerName(trigger.name, sourceLabel, selectedLabel("wizard-task", trigger.taskKey)) ? trigger.name : "";
    }
    wizard.baseline = wizardSnapshot();
    if (kindPicker && !trigger) {
        kindPicker.open();
        return;
    }
    kindPicker?.close();
    showSourceHeader();
    renderWizardStep();
    focusStepOne();
}

/**
 * Everything the wizard would save or mint, as one string to compare. The source counts only
 * on an edit, because choosing it for a new trigger is one click to redo.
 * @returns {string}
 */
function wizardSnapshot() {
    const tokenLabel = document.getElementById("wizard-new-token-label");
    const createRow = document.getElementById("wizard-create-token-row");
    return JSON.stringify([
        nameInput()?.value.trim() || "",
        wizard.editing ? sourceValue() : "",
        selectedTaskKey(),
        selectedPresetIds(),
        String(getCombobox("wizard-command-format")?.getValue() || ""),
        pathVariableValue(),
        wizard.tokenId,
        tokenLabel instanceof HTMLInputElement ? tokenLabel.value.trim() : "",
        createRow ? readPathMappingRows(createRow) : [],
    ]);
}

function closeWizard() {
    // Closing ends the session a pending reveal belongs to.
    wizard.generation += 1;
    const modal = wizardModal();
    if (modal) {
        closeModal(modal);
    }
}

/**
 * Closes the wizard, first asking when it holds changes no save has stored. A token minted
 * since then is already stored, so the question says it stays.
 * @returns {Promise<void>}
 */
export async function requestCloseWizard() {
    if (wizard.confirmingClose) {
        return;
    }
    if (wizardSnapshot() === wizard.baseline) {
        closeWizard();
        return;
    }
    const minted = wizard.mintedLabels.map((label) => '"' + label + '"').join(", ");
    const kept = minted === "" ? ""
        : (wizard.mintedLabels.length === 1 ? " The token " + minted + " you created stays" : " The tokens " + minted + " you created stay")
            + " in API Tokens on the Security page.";
    wizard.confirmingClose = true;
    const discard = await confirmDialog({
        title: "Discard Changes",
        message: "Closing discards the trigger's unsaved changes." + kept,
        variant: "warning",
        okLabel: "Discard",
    });
    wizard.confirmingClose = false;
    if (discard) {
        closeWizard();
    }
}

/** @returns {boolean} whether step 1 holds a source, a task, any path variable, and a free name */
function validateStepOne() {
    const statusEl = document.getElementById("wizard-step1-status");
    const name = nameInput()?.value.trim() || "";
    const arrValue = sourceValue().trim();
    let message = "";
    if (arrValue === "") {
        message = "Pick the source that fires the trigger.";
    } else if (selectedTaskKey() === "") {
        message = "Pick the task to run.";
    } else if (needsPathVariable() && !isPathVariable(pathVariableValue())) {
        message = "Enter a path variable of letters, digits, and underscores. It cannot start with a digit.";
    } else if (name === "") {
        message = "Name the trigger.";
    } else if (takenTriggerNames().has(name.toLowerCase())) {
        // The repository refuses it too, but only at Save on step 2.
        message = 'A trigger named "' + name + '" already exists.';
    }
    setStatus(statusEl, message, message !== "");
    return message === "";
}

/** Moves from step 1 to step 2. Step 2 moves on through {@see saveTrigger}. */
function wizardNext() {
    if (wizard.step === 1 && validateStepOne()) {
        wizard.step = 2;
        renderWizardStep();
        return;
    }
    if (wizard.step === 2) {
        void saveTrigger();
    }
}

/** Undoes the last choice, as {@see renderWizardStep} describes. */
function wizardBack() {
    if (wizard.picking !== "") {
        if (!kindPicker?.back() && wizard.changingFrom !== "") {
            keepSource();
        }
        return;
    }
    if (wizard.step > 1) {
        wizard.step -= 1;
        renderWizardStep();
        return;
    }
    if (!wizard.editing) {
        kindPicker?.back();
    }
}

/**
 * Stores the trigger, creating it or updating the one this setup already saved, then shows
 * step 3 for it.
 * @returns {Promise<boolean>} whether the trigger was saved
 */
export async function saveTrigger() {
    const statusEl = document.getElementById("wizard-save-status");
    if (wizard.saving || !validateStepOne()) {
        return false;
    }
    if (wizard.tokenId.trim() === "" || isCreateTokenOpen()) {
        const message = !isCreateTokenOpen()
            ? "Pick an existing token or create one."
            : (hasTokenChoice() ? "Create the token first, or use an existing one." : "Create the token first.");
        setStatus(statusEl, message, true);
        return false;
    }
    const arrValue = sourceValue();
    const body = {
        name: nameInput()?.value.trim() || "",
        source: storedSource(arrValue),
        task_key: selectedTaskKey(),
        preset_ids: selectedPresetIds().map(Number),
        token_id: Number(wizard.tokenId),
    };
    const url = wizard.triggerId > 0
        ? "/ui/settings/triggers/" + encodeURIComponent(String(wizard.triggerId))
        : "/ui/settings/triggers";

    wizard.saving = true;
    setStatus(statusEl, "Saving…", false);
    const response = await requestJson(url, {json: body});
    wizard.saving = false;
    const json = response.data;
    if (!response.ok || !json?.ok) {
        setStatus(statusEl, String(extractErrorMessage(json, response.message || "The trigger could not be saved.")), true);
        return false;
    }
    wizard.triggerId = Number(json.data?.id || wizard.triggerId);
    wizard.triggerUid = String(json.data?.uid || wizard.triggerUid);
    wizard.triggerName = body.name;
    wizard.baseline = wizardSnapshot();
    wizard.mintedLabels = [];
    // A save can rename the trigger, which names its webhook, so the apps are asked again.
    wizard.appCheckedFor = "";
    setStatus(statusEl, "", false);
    onSaved();
    wizard.step = 3;
    renderWizardStep();
    void renderWizardResult();
    return true;
}

/**
 * Jumps to a progress step. Back is always allowed, and forward goes through Next and Save
 * so their checks still apply.
 * @param {number} targetStep
 */
function wizardGoToStep(targetStep) {
    if (wizard.picking !== "" || targetStep === wizard.step) {
        return;
    }
    if (targetStep < wizard.step) {
        wizard.step = targetStep;
        renderWizardStep();
        return;
    }
    if (wizard.step === 1) {
        wizardNext();
    }
    if (targetStep === 3 && wizard.step === 2) {
        void saveTrigger();
    }
}

/** @returns {boolean} whether the Token field offers a token to pick */
function hasTokenChoice() {
    return readComboOptions(document.getElementById("wizard-token-select")).length > 0;
}

/**
 * Opens or closes the Create Token panel, which takes the Token row's place while it is open.
 * Use Existing Token closes it again, and shows only while a token can be picked, so a wizard
 * with none keeps the panel open. The note saying no token may fire shows only while that is so.
 * @param {boolean} open
 */
function setCreateTokenOpen(open) {
    const choice = hasTokenChoice();
    toggleHidden("wizard-no-token-note", choice);
    toggleHidden("wizard-token-row", open);
    toggleHidden("wizard-create-token-row", !open);
    toggleHidden("wizard-use-existing-token", !choice);
    document.getElementById("wizard-create-token-toggle")?.setAttribute("aria-expanded", open ? "true" : "false");
}

/** Whether the Create Token panel holds step 2, so the Token row is out of sight. */
function isCreateTokenOpen() {
    return document.getElementById("wizard-create-token-row")?.hidden === false;
}

/**
 * Mints a token that may fire triggers and chooses it in the Token field. The panel then
 * closes and clears, because its label and path mappings belong to the minted token.
 */
async function wizardCreateToken() {
    const input = /** @type {HTMLInputElement|null} */ (document.getElementById("wizard-new-token-label"));
    const statusEl = document.getElementById("wizard-create-status");
    const label = input ? input.value.trim() : "";
    if (label === "") {
        setStatus(statusEl, "Enter a label first.", true);
        return;
    }
    setStatus(statusEl, "Creating…", false);

    // The token gets the one scope a trigger needs, so a leaked URL and token start nothing
    // else. Path mappings can only be set at mint time, so the panel offers them here.
    const mappingsRoot = document.getElementById("wizard-create-token-row");
    const result = await createToken(label, [TRIGGER_FIRE_SCOPE], mappingsRoot ? readPathMappingRows(mappingsRoot) : []);
    if (!result.ok) {
        setStatus(statusEl, result.error, true);
        return;
    }

    wizard.generation += 1;
    wizard.tokenId = result.id;
    // The mint response is the one time a plaintext arrives unasked.
    wizard.token = result.token;
    wizard.tokenFailed = false;

    const combo = getCombobox("wizard-token-select");
    const container = document.getElementById("wizard-token-select");
    if (combo && container) {
        let cfg;
        try {
            cfg = JSON.parse(container.getAttribute("data-combo") || "{}");
        } catch {
            cfg = {};
        }
        const newOptions = [...readComboOptions(container), {value: result.id, label: result.label + " (New)"}];
        container.setAttribute("data-combo", JSON.stringify({...cfg, options: newOptions, value: result.id}));
        combo.setOptions(newOptions, result.id);
        combo.setDisabled(false);
    }
    wizard.mintedLabels.push(result.label);
    setStatus(statusEl, "", false);
    if (input) {
        input.value = "";
    }
    document.getElementById("wizard-path-mappings")?.replaceChildren();
    setCreateTokenOpen(false);
    setStatus(document.getElementById("wizard-token-status"), 'Created "' + result.label + '" and chose it.', false);
}

/**
 * Saves the saved trigger's URL and token in the webhook of the Bazarr connection the button names.
 * When that webhook calls another address, the server answers it and writes nothing, so this asks
 * whether to replace it and writes again only on Replace.
 *
 * @param {HTMLButtonElement} button
 * @returns {Promise<void>}
 */
async function setSubtitleManagerWebhook(button) {
    const status = document.getElementById("wizard-bazarr-set-status");
    const name = button.dataset.wizardSetName || "";
    // The URL sits in a textarea, whose text node keeps the placeholder it was drawn with.
    const field = document.getElementById("wizard-bazarr-url");
    const url = (field instanceof HTMLTextAreaElement ? field.value : field?.textContent ?? "").trim();
    if (wizard.triggerId <= 0) {
        setStatus(status, "Save the trigger first.", true);
        return;
    }
    const send = async (/** @type {boolean} */ replace) => requestJson(
        "/ui/settings/triggers/" + encodeURIComponent(String(wizard.triggerId)) + "/subtitle-manager-webhook",
        {json: {connection: button.dataset.wizardSetSubtitleWebhook || "", url, replace}},
    );
    button.disabled = true;
    setStatus(status, "Saving in " + name + "…", false);
    let response = await send(false);
    if (response.ok && response.data?.ok && response.data.data?.written === false) {
        const replace = await confirmDialog({
            title: `Replace the webhook address in ${isolate(name)}?`,
            message: `The webhook of ${isolate(name)} calls ${String(response.data.data.current || "")} now. Setting this trigger makes it call Tabularr instead, so that address stops hearing from ${isolate(name)}.`,
            variant: "warning",
            okLabel: "Replace",
        });
        if (!replace) {
            button.disabled = false;
            setStatus(status, "Nothing changed in " + name + ".", false);
            return;
        }
        response = await send(true);
    }
    button.disabled = false;
    if (!response.ok || !response.data?.ok) {
        setStatus(status, String(extractErrorMessage(response.data, response.message || "The webhook could not be saved.")), true);
        return;
    }
    setStatus(status, String(response.data.data?.message || ""), false);
}

/**
 * Wires a copy button to the text of a code element, preferring the unmasked value.
 * @param {string} btnId
 * @param {string} codeId
 */
function wireCopy(btnId, codeId) {
    const btn = document.getElementById(btnId);
    if (!(btn instanceof HTMLButtonElement)) {
        return;
    }
    btn.addEventListener("click", function () {
        const codeEl = document.getElementById(codeId);
        const text = codeEl instanceof HTMLTextAreaElement
            ? codeEl.value
            : codeEl ? (codeEl.dataset.secret || codeEl.textContent || "") : "";
        copyTextToClipboard(btn, text);
    });
}

/**
 * @param {string} id
 * @param {string} event
 * @param {(event: Event) => void} handler
 */
function on(id, event, handler) {
    document.getElementById(id)?.addEventListener(event, handler);
}

/**
 * Wires the whole wizard once: open and close, the steps, the preset buttons, the token
 * pick and mint, and the copy buttons.
 * @param {{onSaved?: () => void}} [options] `onSaved` runs after every save
 */
export function initTriggerWizard(options = {}) {
    const modal = wizardModal();
    if (!modal) {
        return;
    }
    onSaved = options.onSaved || (() => {});

    wizardMarkHtml = document.getElementById("webhook-setup-mark")?.innerHTML || "";
    const pickerRoot = document.getElementById("wizard-kind-picker");
    kindPicker = pickerRoot ? createKindPicker(pickerRoot, {onChoose: chooseSource, onPage: followKindPickerPage}) : null;

    on("webhook-setup-open", "click", () => openTriggerWizard());
    ["webhook-setup-close", "wizard-done", "wizard-cancel"].forEach((id) => on(id, "click", () => void requestCloseWizard()));
    wireModalBackdropClose(modal, () => void requestCloseWizard());

    on("wizard-next", "click", wizardNext);
    on("wizard-save", "click", () => void saveTrigger());
    on("wizard-back", "click", wizardBack);
    on("wizard-change-source", "click", changeSource);
    on("wizard-create-token-btn", "click", () => void wizardCreateToken());
    on("wizard-create-token-toggle", "click", function () {
        setCreateTokenOpen(true);
        document.getElementById("wizard-new-token-label")?.focus();
    });
    on("wizard-use-existing-token", "click", function () {
        setCreateTokenOpen(false);
        document.getElementById("wizard-token-select-input")?.focus();
    });
    on("wizard-preset-new", "click", () => void newWizardPreset());
    on("wizard-preset-edit", "click", () => void editWizardPreset());
    getCombobox("wizard-task")?.subscribe(function (value) {
        setPresetComboMode(String(value || ""), selectedPresetIds());
        followSuggestedName();
    });
    getCombobox("wizard-command-format")?.subscribe(updateSourceFields);

    modal.querySelectorAll(".step-progress-step").forEach(function (el) {
        const stepEl = /** @type {HTMLElement} */ (el);
        const targetStep = Number(stepEl.dataset.step);
        stepEl.addEventListener("click", () => wizardGoToStep(targetStep));
        stepEl.addEventListener("keydown", function (event) {
            const key = /** @type {KeyboardEvent} */ (event).key;
            if (key === "Enter" || key === " ") {
                event.preventDefault();
                wizardGoToStep(targetStep);
            }
        });
    });

    getCombobox("wizard-token-select")?.subscribe(function (value) {
        const next = String(value);
        // Only a change drops the plaintext. A mint reselects the same id and keeps it.
        if (next !== wizard.tokenId) {
            wizard.generation += 1;
            wizard.token = "";
            wizard.tokenFailed = false;
            setStatus(document.getElementById("wizard-token-status"), "", false);
        }
        wizard.tokenId = next;
        if (wizard.step === 3) {
            void renderWizardResult();
        }
    });

    on("wizard-add-mapping", "click", () => addPathMappingRow("wizard-path-mappings"));

    wireTokenReveals();
    wireCopy("wizard-shell-command-copy", "wizard-shell-command");
    wireCopy("wizard-url-copy", "wizard-url");
    wireCopy("wizard-password-copy", "wizard-password");
    wireCopy("wizard-bazarr-url-copy", "wizard-bazarr-url");
    wireCopy("wizard-bazarr-password-copy", "wizard-bazarr-password");
    document.querySelectorAll("[data-wizard-app-add]").forEach((button) => {
        button.addEventListener("click", () => void addToApps());
    });
    on("wizard-app-retry", "click", (event) => {
        const button = event.currentTarget instanceof HTMLButtonElement ? event.currentTarget : null;
        const finish = button ? beginRecheck(button) : () => Promise.resolve();
        void (wizard.appRetry === "add" ? addToApps() : checkApps()).finally(() => finish());
    });
    document.querySelectorAll("[data-wizard-set-subtitle-webhook]").forEach((button) => {
        button.addEventListener("click", () => {
            void setSubtitleManagerWebhook(/** @type {HTMLButtonElement} */ (button));
        });
    });
    wireCopy("wizard-custom-url-copy", "wizard-custom-url");
    wireCopy("wizard-custom-header-value-copy", "wizard-custom-header-value");
}
