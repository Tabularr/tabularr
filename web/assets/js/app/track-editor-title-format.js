// @ts-nocheck
/**
 * The title format of each Edit Tracks track, and the Custom format editor.
 *
 * A track's record keeps its format in `titleFormat` and how the format combines with the
 * original title in `titlePolicy`. A track with a format writes its title by combining the
 * policy, the original title and the rendered template. It recomputes when the format, the
 * policy, the language or any flag changes, whether or not its row is drawn.
 *
 * A hand edit of the title returns the row to no format and the leave policy, because an
 * explicit edit wins. That reset is guarded, so neither the recompute's own write nor a
 * batched restore or bulk write trips it. The title button's popover, in
 * `track-editor-title-panel.js`, picks both values through this module.
 *
 * Every title write goes through setTitle, so Undo, Reset, the modified badge and
 * collectPlan() keep working unchanged, and a computed title still leaves as a set operation
 * carrying its value.
 */
import {isolate} from "app/core";
import {watchDialogRemoval} from "app/dialog-removal";
import {requestJson} from "app/json-request";
import {batchEditorMutation, isBatching} from "app/track-editor-batch";
import {openMenu} from "app/menu-controller";
import {blankTitleReason, combineTitle, exampleTokenContext, renderTemplate, trackTokenContext} from "app/title-template";
import {createTitleTemplateInput} from "app/title-template-input";
import {toast} from "app/toast";
import {FIELD_CHANGED, FLAG_FIELDS, announceField, shownSupportedFiles, trackOfElement} from "app/track-editor-model";
import {trackSelection} from "app/track-editor-selected";
import {setTitle} from "app/track-editor-state";
import {drawnRow} from "app/track-editor-view";
import {iconClasses} from "app/icons";
import {toggleSwitchHtml} from "app/toggle-switch";

const CUSTOM = "__custom__";
const DEFAULT_CUSTOM_TEMPLATE = "{language_name} ({properties})";
// A row with no format adopts this when it is given a writing policy, so the change takes
// visible effect rather than leaving a row marked modified and unchanged.
const DEFAULT_POLICY_FORMAT = "{language_name}";
/** The ways a format combines with the original title, in the popover's order, by stored policy. */
const COMBINE_CHOICES = [
    {policy: "overwrite", label: "Replace"},
    {policy: "append", label: "Add After"},
    {policy: "prepend", label: "Add Before"},
    {policy: "keep_if_nonblank", label: "Only If Empty"},
    {policy: "clear", label: "Clear"},
];

let config = {tokens: [], premades: [], saved: [], languageNames: {}};
/** How deep the module's own title writes, which the recompute makes, are nested. */
let programmatic = 0;

// Config.

function readConfig() {
    const el = document.getElementById("et-title-format-config");
    if (!el) {
        return;
    }
    try {
        const parsed = JSON.parse(el.textContent || "{}");
        config = {
            tokens: Array.isArray(parsed.tokens) ? parsed.tokens : [],
            premades: Array.isArray(parsed.premades) ? parsed.premades : [],
            saved: Array.isArray(parsed.saved) ? parsed.saved : [],
            languageNames: parsed.languageNames && typeof parsed.languageNames === "object" ? parsed.languageNames : {},
        };
    } catch {
        // A malformed payload leaves the previous config in place.
    }
}

/**
 * Writes the config held in memory back into the modal's JSON script element, after a save or
 * a delete made here. readConfig() parses that element again on every settle, so leaving it
 * stale overwrites the fresh list of saved formats.
 */
function writeConfigScript() {
    const el = document.getElementById("et-title-format-config");
    if (el) {
        el.textContent = JSON.stringify(config);
    }
}

/** The name of a shipped or saved format, or "" for a template no format names. */
function formatName(template) {
    const format = [...config.premades, ...config.saved].find((entry) => entry.template === template);
    return format ? String(format.name || "") : "";
}

/**
 * What a row's title format does, for the title button's tooltip, such as "Language name,
 * Replace". It is "" for a row with no format and the leave policy.
 *
 * @param {string} policy @param {string} template @returns {string}
 */
function titleFormatSummary(policy, template) {
    const combine = COMBINE_CHOICES.find((choice) => choice.policy === policy)?.label || "";
    if (policy === "clear" || template === "") {
        return combine;
    }
    const name = formatName(template) || "Custom";
    return combine === "" ? name : `${name}, ${combine}`;
}

// Row helpers.

/** The title button of a track's drawn row, or null while it is not drawn. */
function titleButton(track) {
    return drawnRow(track)?.querySelector(".et-title-format") ?? null;
}

/** The title field of a track's drawn row, or null while it is not drawn. */
function titleField(track) {
    return drawnRow(track)?.querySelector('[data-field="title"]') ?? null;
}

/** How a track's format combines with its original title, which is "leave" by default. */
function rowTitlePolicy(track) {
    return track.titlePolicy || "leave";
}

/** The active template of a track, or "" for none. */
function activeTemplate(track) {
    return track.titleFormat || "";
}

/** Recomputes and writes a formatted row's title. A row with no format is left alone. */
function recompute(row) {
    const tpl = activeTemplate(row);
    if (!tpl) {
        return;
    }
    batchEditorMutation(() => {
        const original = row.originalTitle;
        const text = renderTemplate(tpl, trackTokenContext(row, config.languageNames));
        programmatic++;
        try {
            setTitle(row, combineTitle(rowTitlePolicy(row), original, text));
        } finally {
            programmatic--;
        }
    });
}

/** Restores a row's original title. */
function restoreOriginalTitle(row) {
    programmatic++;
    try {
        setTitle(row, row.originalTitle);
    } finally {
        programmatic--;
    }
}

/**
 * Blanks a row's title, which is the clear policy's whole effect.
 *
 * It is guarded as {@see restoreOriginalTitle} is, because this is the module's own write
 * rather than a hand edit and is not read as one. The caller drops the row's format.
 */
function blankTitle(row) {
    programmatic++;
    try {
        setTitle(row, "");
    } finally {
        programmatic--;
    }
}

/**
 * Sets a row's policy and format without recomputing, for an Undo, a Reset or the action
 * bar, whose caller writes the title itself.
 *
 * @param {import("app/track-editor-model").TrackRecord} row @param {string} policy @param {string} template
 */
function applyRowTitleControls(row, policy, template) {
    row.titlePolicy = policy || "leave";
    row.titleFormat = template || "";
}

/** Returns a row to no format and the leave policy, which a hand edit of its title does. */
function resetToManual(row) {
    if (activeTemplate(row) === "" && rowTitlePolicy(row) === "leave") {
        return;
    }
    applyRowTitleControls(row, "leave", "");
}

/**
 * Promotes a row's policy to a writing one where it is still neutral.
 *
 * The leave policy resolves to the original title, so a freshly picked format renders
 * nothing. Picking a format is an intent to write, so a neutral row becomes overwrite. An
 * explicit append, prepend or keep-if-set is left alone.
 *
 * The clear policy is promoted with it, because it resolves to the empty string whatever the
 * template renders, so leaving it in place lands the picked format on a blank title and reads
 * as broken. Picking a format is the newer intent.
 */
function ensureWritingPolicy(row) {
    const current = rowTitlePolicy(row);
    if (current === "leave" || current === "clear") {
        row.titlePolicy = "overwrite";
    }
}

/**
 * Warns, through a toast pinned by the row's title, where a chosen format renders to nothing
 * because its tokens are empty, so a blank title field is explained rather than looking
 * broken. It fires on an explicit format pick alone and never on the per-keystroke recompute.
 */
function notifyIfBlank(row, template) {
    const reason = blankTitleReason(template, trackTokenContext(row, config.languageNames), config.tokens);
    const anchor = titleField(row);
    if (reason && anchor instanceof HTMLElement) {
        toast.warning(reason, {anchor});
    }
}

/**
 * Runs one edit the title popovers make to a row as one Undo step.
 *
 * The popovers live on the body, outside the editor, so no gesture inside it arms a step.
 * The track announces the edit before it, which arms one, and a change of its title format
 * after it, which commits the step and refreshes the modified marks even where the title
 * itself did not move.
 *
 * @param {import("app/track-editor-model").TrackRecord} row @param {() => void} mutate
 */
function editRowTitle(row, mutate) {
    document.dispatchEvent(new CustomEvent("edit-tracks:before-edit", {detail: {track: row}}));
    mutate();
    announceField(row, "titleFormat", "change");
}

/**
 * Returns a row's title, its format and its policy to how the modal opened them, as one Undo
 * step. The title is written as the module's own write, so it is not read as a hand edit.
 *
 * @param {import("app/track-editor-model").TrackRecord} row
 */
function revertRowTitle(row) {
    editRowTitle(row, () => {
        applyRowTitleControls(row, row.originalTitlePolicy, row.originalTitleFormat);
        restoreOriginalTitle(row);
    });
}

/**
 * Picks a row's format, as the title popover's list does. "" is no format, which also returns
 * the policy to leave and the title to its original. The Custom sentinel opens the editor.
 *
 * @param {import("app/track-editor-model").TrackRecord} row @param {string} value
 */
function pickRowFormat(row, value) {
    if (value === CUSTOM) {
        openPopover({row, anchor: titleButton(row)});
        return;
    }
    if (value === activeTemplate(row) && (value !== "" || rowTitlePolicy(row) === "leave")) {
        return;
    }
    editRowTitle(row, () => {
        if (value === "") {
            applyRowTitleControls(row, "leave", "");
            restoreOriginalTitle(row);
            return;
        }
        row.titleFormat = value;
        ensureWritingPolicy(row);
        recompute(row);
        notifyIfBlank(row, value);
    });
}

/**
 * Picks how a row's format combines with its original title.
 *
 * A row with a format recomputes. A row with no format given a writing policy otherwise shows
 * no title change although it reads as modified, so it adopts a default format, which makes
 * the policy take visible effect. The clear policy is the one writing policy that renders
 * nothing, because it blanks the title outright, so it drops the format instead. Adopting one
 * for it would leave the row advertising a template it never used.
 *
 * @param {import("app/track-editor-model").TrackRecord} row @param {string} policy
 */
function pickRowPolicy(row, policy) {
    if (policy === rowTitlePolicy(row)) {
        return;
    }
    editRowTitle(row, () => {
        row.titlePolicy = policy;
        if (policy === "clear") {
            row.titleFormat = "";
            blankTitle(row);
            return;
        }
        if (!activeTemplate(row) && policy !== "leave") {
            row.titleFormat = DEFAULT_POLICY_FORMAT;
        }
        recompute(row);
    });
}

// The custom-format popover.

let popover = null;
let popoverEditor = null;
let popoverRow = null;
let popoverScrollHandler = null;
/** The bulk apply callback, or null where the popover was opened from a row. */
let popoverOnApply = null;
/** The element the open popover is positioned against, so a scroll can place it again. */
let popoverAnchorEl = null;
/** @type {import("app/menu-controller").MenuHandle|null} */
let popoverEscapeLayer = null;
/** Watches the dialog anchor so the body-level popover cannot outlive its modal. */
let popoverDialogObserver = null;

/** True while the popover's preview uses the sample context rather than a track. */
let previewUsesExample = false;

/**
 * The row the popover previews against. It is the invoking row where the popover was opened
 * from one, otherwise the first selected track, otherwise the first track in the modal.
 */
function previewAnchor() {
    if (popoverRow) {
        return popoverRow;
    }
    const tracks = shownSupportedFiles().flatMap((file) => file.tracks);
    const selected = trackSelection().ids;
    return tracks.find((track) => selected.has(track.rowId)) ?? tracks[0] ?? null;
}

/** The token context for the popover's preview and the chip picker's examples. */
function previewContext() {
    if (previewUsesExample) {
        return exampleTokenContext();
    }
    const anchor = previewAnchor();
    return anchor ? trackTokenContext(anchor, config.languageNames) : {};
}

function updatePopoverPreview() {
    if (!popover) {
        return;
    }
    const out = popover.querySelector(".et-format-panel-out");
    const label = popover.querySelector("[data-pop-preview-label]");
    const toggle = popover.querySelector("[data-pop-preview-toggle]");
    if (label instanceof HTMLElement) {
        label.textContent = previewUsesExample ? "Preview (example):" : "Preview (track data):";
    }
    if (toggle instanceof HTMLInputElement && toggle.parentElement instanceof HTMLElement) {
        toggle.checked = previewUsesExample;
        toggle.parentElement.dataset.tooltip = previewUsesExample
            ? "Showing sample values. Switch back to this track's data."
            : "Showing this track's data. Switch to sample values.";
    }
    if (out instanceof HTMLElement) {
        const rendered = renderTemplate(popoverEditor.getValue(), previewContext());
        out.textContent = rendered || "—";
    }
    syncPopoverDelete();
    syncPopoverName();
}

/** The saved format matching the popover's current template, where there is one. */
function savedFormatForCurrentTemplate() {
    const template = popoverEditor ? popoverEditor.getValue().trim() : "";
    return template === "" ? null : (config.saved.find((format) => format.template === template) || null);
}

/** Shows the delete button only while the current template is a saved format. */
function syncPopoverDelete() {
    const button = popover ? popover.querySelector("[data-pop-delete]") : null;
    if (!(button instanceof HTMLElement)) {
        return;
    }
    const saved = savedFormatForCurrentTemplate();
    button.hidden = !saved;
    if (saved) {
        const label = `Delete the saved format “${isolate(saved.name)}”`;
        button.dataset.tooltip = label;
        button.setAttribute("aria-label", label);
    }
}

/**
 * Fills the name input from the matching saved format. It leaves a typed name alone, so a
 * rename in progress is not overwritten by the preview.
 */
function syncPopoverName() {
    const nameInput = popover ? popover.querySelector("[data-pop-name]") : null;
    if (!(nameInput instanceof HTMLInputElement) || nameInput.dataset.userEdited === "1") {
        return;
    }
    const saved = savedFormatForCurrentTemplate();
    nameInput.value = saved ? saved.name : "";
}

function buildPopover() {
    const el = document.createElement("div");
    el.className = "popover popover--fixed et-format-panel";
    el.hidden = true;
    el.innerHTML = `
        <div class="et-format-panel-editor"></div>
        <div class="et-format-panel-preview">
            <span class="et-format-panel-preview-label" data-pop-preview-label>Preview (track data):</span>
            ${toggleSwitchHtml({
                attributes: {"data-pop-preview-toggle": true, "aria-label": "Use example data in the preview"},
                small: true,
                label: {"data-tooltip": "Showing this track's data. Switch to sample values."},
            })}
            <span class="et-format-panel-out"></span>
        </div>
        <div class="et-format-panel-actions">
            <input type="text" class="control control--sm et-input et-format-panel-name" data-pop-name placeholder="Format name" spellcheck="false" autocomplete="off">
            <button type="button" class="btn btn--ghost btn--sm" data-pop-save>Save as Format</button>
            <button type="button" class="btn btn--danger btn--sm" data-pop-delete hidden>
                <i class="${iconClasses("delete-item")}" aria-hidden="true"></i>
            </button>
            <span class="et-format-panel-spacer"></span>
            <button type="button" class="btn btn--ghost btn--sm" data-pop-close>Close</button>
            <button type="button" class="btn btn--primary btn--sm" data-pop-apply>Apply to Row</button>
        </div>`;
    document.body.appendChild(el);
    popoverEditor = createTitleTemplateInput(el.querySelector(".et-format-panel-editor"), {
        catalog: config.tokens,
        exampleContext: () => previewContext(),
        onChange: updatePopoverPreview,
        ariaLabel: "Custom title format",
    });
    el.querySelector("[data-pop-apply]").addEventListener("click", applyPopover);
    el.querySelector("[data-pop-save]").addEventListener("click", () => void savePopoverFormat());
    el.querySelector("[data-pop-delete]").addEventListener("click", () => void deletePopoverFormat());
    el.querySelector("[data-pop-close]").addEventListener("click", closePopover);
    el.querySelector("[data-pop-preview-toggle]").addEventListener("change", (e) => {
        previewUsesExample = /** @type {HTMLInputElement} */ (e.currentTarget).checked;
        updatePopoverPreview();
    });
    // Enter in the name input saves rather than submitting the surrounding form.
    const nameInput = el.querySelector("[data-pop-name]");
    nameInput.addEventListener("keydown", (e) => {
        if (e.key === "Enter") {
            e.preventDefault();
            void savePopoverFormat();
        }
    });
    nameInput.addEventListener("input", () => {
        nameInput.dataset.userEdited = "1";
    });
    return el;
}

function positionPopover(anchor) {
    const bounds = anchor.getBoundingClientRect();
    const width = popover.offsetWidth || 430;
    const left = Math.max(8, Math.min(bounds.left, window.innerWidth - width - 8));
    let top = bounds.bottom + 6;
    if (top + popover.offsetHeight > window.innerHeight - 8) {
        top = Math.max(8, bounds.top - popover.offsetHeight - 6);
    }
    popover.style.left = `${Math.round(left)}px`;
    popover.style.top = `${Math.round(top)}px`;
}

function openPopover({row = null, seed = null, anchor = null, onApply = null} = {}) {
    popoverRow = row;
    popoverOnApply = typeof onApply === "function" ? onApply : null;
    previewUsesExample = false;
    popover = popover || buildPopover();
    // The popover is one element on the body, so it is attached again where the modal's DOM
    // was rendered out from under it.
    if (!document.body.contains(popover)) {
        document.body.appendChild(popover);
    }
    const current = seed !== null ? seed : (activeTemplate(row) || DEFAULT_CUSTOM_TEMPLATE);
    popoverEditor.setValue(current);
    const applyBtn = popover.querySelector("[data-pop-apply]");
    if (applyBtn instanceof HTMLElement) {
        const canApply = Boolean(row || popoverOnApply);
        applyBtn.hidden = !canApply;
        applyBtn.textContent = row ? "Apply to Row" : "Apply to Selected";
    }
    const nameInput = popover.querySelector("[data-pop-name]");
    if (nameInput instanceof HTMLInputElement) {
        nameInput.dataset.userEdited = "";
        nameInput.value = "";
    }
    updatePopoverPreview();
    popover.hidden = false;
    const anchorEl = anchor || (row ? titleButton(row) : null);
    if (anchorEl) {
        positionPopover(anchorEl);
    }
    popoverAnchorEl = anchorEl instanceof HTMLElement ? anchorEl : null;
    // The menu controller closes any other open menu and closes the editor on a click outside
    // it and its anchor. Escape leaves the format editor for its anchor, and the Edit Tracks
    // dialog and every unsaved edit in it stay. Its token menu nests in it and closes first.
    popoverEscapeLayer = openMenu({
        element: popover,
        anchor: popoverAnchorEl,
        dismiss: closePopover,
        returnFocus: () => popoverAnchorEl,
    });
    popoverEditor.focus();
    if (popoverScrollHandler) {
        window.removeEventListener("scroll", popoverScrollHandler, true);
    }
    // It follows the anchor rather than closing on it. The popover is positioned fixed, so a
    // scroll of the modal's body otherwise strands it, and closing on the scroll throws a
    // half-written template away for a stray wheel tick. It closes once the anchor has left
    // the document.
    popoverScrollHandler = (event) => {
        if (event.target instanceof Node && popover.contains(event.target)) {
            return;
        }
        if (popoverAnchorEl && popoverAnchorEl.isConnected) {
            positionPopover(popoverAnchorEl);
            return;
        }
        closePopover();
    };
    window.addEventListener("scroll", popoverScrollHandler, true);
    // Closes the popover once the dialog owning its anchor has gone.
    //
    // Cancel and the close control route through a dismiss guard that removes the modal a promise
    // tick after the click that asked for it, so no click handler sees the removal and the
    // popover, which lives on document.body, is left on screen with nothing behind it.
    popoverDialogObserver = watchDialogRemoval(() => popoverAnchorEl, closePopover, popoverDialogObserver);
}

function closePopover() {
    popoverEscapeLayer?.release();
    popoverEscapeLayer = null;
    if (popover) {
        popover.hidden = true;
    }
    popoverRow = null;
    popoverOnApply = null;
    popoverAnchorEl = null;
    if (popoverDialogObserver) {
        popoverDialogObserver.disconnect();
        popoverDialogObserver = null;
    }
    if (popoverScrollHandler) {
        window.removeEventListener("scroll", popoverScrollHandler, true);
        popoverScrollHandler = null;
    }
}

function applyPopover() {
    const template = popoverEditor ? popoverEditor.getValue().trim() : "";
    if (popoverRow) {
        applyTemplateToRow(popoverRow, template);
        closePopover();
        return;
    }
    if (popoverOnApply) {
        popoverOnApply(template);
        closePopover();
    }
}

/** Gives a row the Custom editor's template as its format, as one Undo step. */
function applyTemplateToRow(row, template) {
    editRowTitle(row, () => {
        row.titleFormat = template;
        ensureWritingPolicy(row);
        recompute(row);
        notifyIfBlank(row, template);
    });
}

/** Persists the popover's template as a named format. */
async function savePopoverFormat() {
    const nameInput = popover ? popover.querySelector("[data-pop-name]") : null;
    const name = nameInput instanceof HTMLInputElement ? nameInput.value.trim() : "";
    const template = popoverEditor ? popoverEditor.getValue().trim() : "";
    if (name === "" || template === "") {
        return;
    }
    const response = await requestJson("/partials/ctx-dialog/edit-tracks/title-formats", {json: {name, template}});
    if (!response.ok) {
        toast.error(response.message);
        return; // leave the popover open on a network error
    }
    const data = response.data;
    if (!data || data?.ok !== true) {
        return;
    }
    config.saved = Array.isArray(data.formats) ? data.formats : config.saved;
    writeConfigScript();
    // Select the newly named format on the invoking row, or apply it in bulk.
    if (popoverRow) {
        applyTemplateToRow(popoverRow, template);
    } else if (popoverOnApply) {
        popoverOnApply(template);
    }
    closePopover();
}

/** Deletes the saved format matching the popover's template. */
async function deletePopoverFormat() {
    const saved = savedFormatForCurrentTemplate();
    if (!saved) {
        return;
    }
    const response = await requestJson(`/partials/ctx-dialog/edit-tracks/title-formats/${encodeURIComponent(saved.id)}`, {method: "DELETE"});
    if (!response.ok) {
        toast.error(response.message);
        return; // leave the popover open on a network error
    }
    const data = response.data;
    if (!data || data?.ok !== true) {
        return;
    }
    config.saved = Array.isArray(data.formats) ? data.formats : config.saved;
    writeConfigScript();
    // A row that had the deleted format selected keeps its template and its title, and the
    // template reads as an unnamed custom one from then on.
    syncPopoverDelete();
}

/**
 * Opens the popover for a bulk Custom pick, under `anchor`. Apply writes the template through
 * `onApply` rather than onto one row.
 *
 * @param {{seed?: string, anchor?: Element|null, onApply?: ((template: string) => void)|null}} [options]
 */
function openCustomFormat({seed = "", anchor = null, onApply = null} = {}) {
    openPopover({
        row: null,
        seed,
        anchor,
        onApply,
    });
}

// The delegated wiring, which survives an HTMX swap.

function install() {
    // The revert button returns a changed title to its source text and format.
    document.body.addEventListener("click", (e) => {
        const button = e.target instanceof Element ? e.target.closest("#edit-tracks-root .et-title-revert") : null;
        const row = button ? trackOfElement(button) : null;
        if (row) {
            revertRowTitle(row);
            titleField(row)?.focus();
        }
    });

    // A flag or a language change on a formatted track renders its title again, and a hand
    // edit of the title returns the track to no format and the leave policy. The recompute's
    // own write, and a batched restore or bulk write, are not hand edits.
    document.addEventListener(FIELD_CHANGED, (e) => {
        const {track, field, kind} = /** @type {CustomEvent} */ (e).detail || {};
        if (!track) {
            return;
        }
        if ((FLAG_FIELDS.includes(field) || (field === "language" && kind === "input")) && activeTemplate(track)) {
            recompute(track);
        } else if (field === "title" && kind === "input" && programmatic === 0 && !isBatching()) {
            resetToManual(track);
        }
    });

    document.addEventListener("htmx:afterSettle", () => setTimeout(() => {
        // A dialog rendered again leaves the popover pointing at a detached row.
        if (popover && !popover.hidden && popoverAnchorEl && !popoverAnchorEl.isConnected) {
            closePopover();
        }
        readConfig();
    }, 0));
}

install();

/** Reads the current modal's title-format config again and returns it, for the action bar. */
function getTitleFormatConfig() {
    readConfig();
    return config;
}

export {
    COMBINE_CHOICES,
    CUSTOM,
    activeTemplate,
    applyRowTitleControls,
    combineTitle,
    getTitleFormatConfig,
    openCustomFormat,
    pickRowFormat,
    pickRowPolicy,
    readConfig,
    recompute,
    renderTemplate,
    revertRowTitle,
    rowTitlePolicy,
    titleFormatSummary,
    trackTokenContext,
};
