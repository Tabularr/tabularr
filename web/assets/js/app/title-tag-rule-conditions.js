import {createMediaSuggest, normalizeRule} from "app/condition-catalog";
import {createConditionRows} from "app/condition-rows";
import {postForm} from "app/csrf";
import {escapeHtml, optionNameHtml} from "app/core";
import {setModalMessageEl} from "app/settings-editor-core";

/** @type {Array<*>} */
let ruleBuffer = [];
/** @type {Array<*>} */
let catalog = [];
/** @type {Record<string, Array<*>>} */
let lookupData = {};
let jsonView = false;
let bound = false;
/** The last count the result bar shows, or "" before the first and after the preview clears. */
let counted = "";

/** What the result bar says before Preview Matches has counted. */
const RESULT_PROMPT = `${optionNameHtml("Preview Matches")} counts the titles this rule tags, and saves nothing.`;

/** Where a change alters what Preview Matches counts: the sentence and the conditions. */
const COUNTED_PARTS = ".ttag-rule-sentence, #ttag-rule-conditions-builder, #ttag-rule-conditions";

const suggest = createMediaSuggest({
    getCatalog: () => catalog,
    getLookupData: () => lookupData,
});

const conditionRows = createConditionRows({
    containerId: "ttag-rule-conditions-rows",
    getCatalog: () => catalog,
    getLookupData: () => lookupData,
    getRules: () => ruleBuffer,
    setRules: (rules) => {
        ruleBuffer = rules;
        syncTextarea();
        markChanged();
    },
    onChange: () => {
        syncTextarea();
        markChanged();
    },
    features: {connector: true, drag: true, fieldPopulation: false},
    suggest,
});

/**
 * Reads the vocabulary the server authored when the modal opens, so an island refresh cannot
 * leave the builder holding stale lookup data.
 */
function readVocabulary() {
    const node = document.getElementById("ttag-filter-vocabulary");
    try {
        const payload = JSON.parse(node?.textContent || "{}");
        catalog = Array.isArray(payload.catalog) ? payload.catalog : [];
        lookupData = payload.lookupData && typeof payload.lookupData === "object"
            ? payload.lookupData
            : {};
    } catch {
        catalog = [];
        lookupData = {};
    }
}

/** @returns {HTMLTextAreaElement|null} */
function textarea() {
    const node = document.getElementById("ttag-rule-conditions");
    return node instanceof HTMLTextAreaElement ? node : null;
}

/** @param {boolean} [pretty=false] */
function syncTextarea(pretty = false) {
    const node = textarea();
    if (node) {
        node.value = JSON.stringify(ruleBuffer, null, pretty ? 4 : 0);
    }
}

/** @param {string} html what the result bar under the conditions says, with its names marked */
function showResult(html) {
    const summary = document.getElementById("ttag-rule-result-summary");
    if (summary) {
        summary.innerHTML = html;
    }
}

/** Says that the count in the result bar is from before the rule changed, once there is one. */
function markChanged() {
    if (counted !== "") {
        showResult(`${escapeHtml(counted)} before the last change. Press ${optionNameHtml("Preview Matches")} to count again.`);
    }
}

/** @param {string} message @param {string} [state=""] */
function showMessage(message, state = "") {
    const modal = document.getElementById("ttag-rule-modal");
    setModalMessageEl(modal?.querySelector("[data-ttag-message]") || null, message, state);
}

/**
 * Shows the dry run under the conditions, with its counts and the titles that match, or clears
 * it when there is none.
 * @param {Element|null} preview the `.ttag-preview` the server rendered
 */
export function showPreview(preview) {
    if (preview === null) {
        counted = "";
        showResult(RESULT_PROMPT);
    }
    const slot = document.getElementById("ttag-rule-preview");
    if (!slot) {
        return;
    }
    slot.replaceChildren(...(preview ? [document.importNode(preview, true)] : []));
    if (slot.parentElement) {
        slot.parentElement.hidden = preview === null;
    }
}

/** @param {string} message */
function showError(message) {
    showMessage(message, message ? "error" : "");
}

/** @param {boolean} enabled */
function setJsonView(enabled) {
    jsonView = enabled;
    const builder = document.getElementById("ttag-rule-conditions-builder");
    const input = textarea();
    const toggle = document.getElementById("ttag-rule-json-toggle");
    if (builder instanceof HTMLElement) {
        builder.hidden = enabled;
    }
    if (input) {
        input.hidden = !enabled;
    }
    if (toggle instanceof HTMLButtonElement) {
        toggle.textContent = enabled ? "Use Condition Builder" : "Edit as JSON";
        toggle.setAttribute("aria-pressed", enabled ? "true" : "false");
    }
}

/** @param {string} serialized @returns {Array<*>} */
function parseRules(serialized) {
    const parsed = JSON.parse(serialized);
    if (!Array.isArray(parsed)) {
        throw new TypeError("Filter conditions must be a JSON array.");
    }
    if (parsed.some((rule) => rule && typeof rule === "object"
        && Object.prototype.hasOwnProperty.call(rule, "compare_to"))) {
        throw new TypeError("A rule cannot compare two fields. Field comparisons work only in the filter presets of the Media Table.");
    }
    return parsed.map(normalizeRule);
}

/** Seeds and renders the condition editor, just before its modal opens. */
export function openTitleTagRuleConditions(serialized) {
    readVocabulary();
    showError("");
    try {
        ruleBuffer = parseRules(serialized);
        setJsonView(false);
        syncTextarea();
        conditionRows.render();
    } catch (error) {
        const input = textarea();
        if (input) {
            input.value = serialized;
        }
        setJsonView(true);
        showError(error instanceof Error ? error.message : "Filter conditions are not valid JSON.");
    }
}

/** Moves between the row editor and the source JSON editor. */
export function toggleTitleTagRuleConditionView() {
    if (!jsonView) {
        syncTextarea(true);
        setJsonView(true);
        showError("");
        return true;
    }

    try {
        ruleBuffer = parseRules(textarea()?.value || "");
        syncTextarea();
        setJsonView(false);
        showError("");
        conditionRows.render();
        return true;
    } catch (error) {
        showError(error instanceof Error ? error.message : "Filter conditions are not valid JSON.");
        return false;
    }
}

/** Validates an edit made in the JSON view, before htmx serializes the source textarea. */
export function validateTitleTagRuleConditions() {
    if (!jsonView) {
        const rows = document.getElementById("ttag-rule-conditions-rows");
        if (rows && !conditionRows.flushPendingText(rows)) {
            return false;
        }
        syncTextarea();
        return true;
    }
    try {
        ruleBuffer = parseRules(textarea()?.value || "");
        syncTextarea();
        showError("");
        return true;
    } catch (error) {
        showError(error instanceof Error ? error.message : "Filter conditions are not valid JSON.");
        return false;
    }
}

/** Previews the unsaved buffer, saving nothing and queueing no rule. */
export async function previewTitleTagRuleMatches() {
    if (!validateTitleTagRuleConditions()) {
        return false;
    }

    const form = document.getElementById("ttag-rule-form");
    if (!(form instanceof HTMLFormElement)) {
        showError("The rule form is unavailable.");
        return false;
    }

    const formData = new FormData(form);
    const body = new URLSearchParams();
    body.set("conditions_json", textarea()?.value || "[]");
    body.set("file_match_mode", String(formData.get("file_match_mode") || "any_file"));
    body.set("file_extensions", String(formData.get("file_extensions") || ""));

    const button = document.getElementById("ttag-rule-preview-matches");
    if (button instanceof HTMLButtonElement) {
        button.disabled = true;
    }
    const shown = document.getElementById("ttag-rule-result-summary")?.innerHTML || RESULT_PROMPT;
    showMessage("");
    showResult("Checking matches...");

    try {
        const response = await postForm("/ui/tags/rules/preview", body, {Accept: "text/html"});
        const html = await response.text();
        const doc = new DOMParser().parseFromString(html, "text/html");
        if (!response.ok) {
            const error = doc.querySelector(".alert-error")?.textContent?.trim() || "Preview failed.";
            showResult(shown);
            showError(error);
            return false;
        }

        // The count stands in the result bar, and the footer keeps its line for what goes wrong.
        counted = doc.querySelector(".ttag-preview-head strong")?.textContent?.trim() || "Preview complete.";
        showResult(escapeHtml(counted));
        showPreview(doc.querySelector(".ttag-preview"));
        return true;
    } catch {
        showResult(shown);
        showError("Preview failed.");
        return false;
    } finally {
        if (button instanceof HTMLButtonElement) {
            button.disabled = false;
        }
    }
}

/** Binds the modal's lasting controls once, during page initialization. */
export function bindTitleTagRuleConditions() {
    if (bound) {
        return;
    }
    bound = true;
    document.getElementById("ttag-rule-json-toggle")?.addEventListener("click", toggleTitleTagRuleConditionView);
    document.getElementById("ttag-rule-preview-matches")?.addEventListener("click", () => {
        void previewTitleTagRuleMatches();
    });
    // The page swaps the form's parts, so the change is read where it bubbles to.
    for (const type of ["change", "input"]) {
        document.addEventListener(type, (event) => {
            const target = event.target;
            if (target instanceof Element && target.closest("#ttag-rule-form") && target.closest(COUNTED_PARTS)) {
                markChanged();
            }
        });
    }
    document.getElementById("ttag-rule-form")?.addEventListener("submit", (event) => {
        if (!validateTitleTagRuleConditions()) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);
}
