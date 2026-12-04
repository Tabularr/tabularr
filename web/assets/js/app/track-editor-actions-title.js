/**
 * The Title popover of the Edit Tracks action bar.
 *
 * It takes text or a format, and how the new title combines with each track's current one,
 * then lists each selected track's old and new title. Set Titles writes them, Clear Titles
 * blanks them and Revert Titles returns them to how the modal opened them.
 * track-editor-actions.js opens the popover and hands it an ActionHost, which names the
 * tracks to write to and runs a write as one Undo step.
 */
import {createComboBox} from "app/combobox";
import {escapeHtml} from "app/core";
import {countText} from "app/count-formatter";
import {combineTitle, renderTemplate, trackTokenContext} from "app/title-template";
import {announceField} from "app/track-editor-model";
import {readField, setTitle} from "app/track-editor-state";
import {
    COMBINE_CHOICES,
    CUSTOM,
    activeTemplate,
    applyRowTitleControls,
    getTitleFormatConfig,
    openCustomFormat,
    rowTitlePolicy,
} from "app/track-editor-title-format";

/** @typedef {import("app/track-editor-actions").ActionHost} ActionHost */
/** @typedef {{mode: "text"|"format", text: string, template: string, policy: string}} TitleDraft */
/** @typedef {import("app/track-editor-model").TrackRecord} TrackRecord */

/** The result list shows this many tracks and counts the rest. */
const RESULT_ROWS = 6;

/** The template Custom starts from when the popover holds none. */
const DEFAULT_CUSTOM_TEMPLATE = "{language_name} ({properties})";

/** The ways a set title combines with the current one. Clear is a button of its own. */
const TITLE_COMBINES = COMBINE_CHOICES.filter((choice) => choice.policy !== "clear");

/** @type {TitleDraft} */
let draft = freshDraft();

/** @type {import("app/combobox").ComboboxApi|null} */
let formatCombo = null;

/** @returns {TitleDraft} */
function freshDraft() {
    return {mode: "format", text: "", template: "", policy: "overwrite"};
}

/** Starts the popover from Format, no format and Replace. */
function resetTitleDraft() {
    draft = freshDraft();
}

/** @param {number} count */
function titlePanelHtml(count) {
    const modeHtml = [["text", "Text"], ["format", "Format"]].map(([mode, label]) => '<button type="button"'
        + ` class="segmented-control__item" aria-pressed="${draft.mode === mode ? "true" : "false"}"`
        + ` data-et-title-mode="${mode}">${label}</button>`).join("");
    const combineHtml = TITLE_COMBINES.map((choice) => '<button type="button" class="segmented-control__item"'
        + ` aria-pressed="${draft.policy === choice.policy ? "true" : "false"}"`
        + ` data-et-title-policy="${escapeHtml(choice.policy)}">${escapeHtml(choice.label)}</button>`).join("");
    const sourceHtml = draft.mode === "text"
        ? '<input type="text" class="control control--sm" data-et-title-text placeholder="Title"'
            + ` aria-label="Title" spellcheck="false" autocomplete="off" value="${escapeHtml(draft.text)}">`
        : "<div data-et-title-format-combo></div>";
    return `<div class="menu-heading">Title of ${escapeHtml(countText(count, "track", "tracks"))}</div>`
        + '<div class="et-action-panel-body">'
        + `<div class="segmented-control segmented-control--sm" role="group" aria-label="Title from">${modeHtml}</div>`
        + sourceHtml
        + '<div class="segmented-control segmented-control--sm segmented-control--fill" role="group"'
        + ` aria-label="How it combines with the current title">${combineHtml}</div>`
        + "</div>"
        + '<div class="menu-sep" role="presentation"></div>'
        + '<div class="menu-heading">Result</div>'
        + '<div class="et-action-results" data-et-title-result></div>'
        + '<div class="et-action-panel-foot">'
        + '<button type="button" class="btn btn--sm btn--ghost" data-et-title-revert>Revert Titles</button>'
        + '<button type="button" class="btn btn--sm btn--ghost" data-et-title-clear>Clear Titles</button>'
        + '<button type="button" class="btn btn--sm btn--primary" data-et-title-set>Set Titles</button>'
        + "</div>";
}

/** Draws the popover into its element, with its format picker and result list. @param {ActionHost} host */
function renderTitlePanel(host) {
    unmountTitlePanel();
    host.panel.innerHTML = titlePanelHtml(host.rows().length);
    mountFormatCombo(host);
    renderTitleResult(host);
}

/** Takes the format picker down before the popover is drawn again or closes. */
function unmountTitlePanel() {
    formatCombo?.destroy();
    formatCombo = null;
}

/** The formats the popover offers: the shipped ones, the saved ones, then Custom. */
function formatOptions() {
    const config = /** @type {{premades: Array<{name: string, template: string}>, saved: Array<{name: string, template: string}>}} */ (
        getTitleFormatConfig()
    );
    /** @type {import("app/combobox").ComboboxOption[]} */
    const options = [...config.premades, ...config.saved]
        .map((format) => ({value: String(format.template), label: String(format.name)}));
    if (options.length > 0) {
        options[options.length - 1].separator = true;
    }
    options.push({value: CUSTOM, label: "Custom…"});
    return options;
}

/** @param {ActionHost} host */
function mountFormatCombo(host) {
    const container = host.panel.querySelector("[data-et-title-format-combo]");
    if (!(container instanceof HTMLElement)) {
        return;
    }
    formatCombo = createComboBox({
        container,
        options: formatOptions(),
        selectedValue: draft.template,
        placeholder: "Pick a format",
        ariaLabel: "Format",
        checkmark: true,
        className: "combobox--sm",
        onChange: (value) => {
            if (value === CUSTOM) {
                openCustomTitle(host);
                return;
            }
            draft = {...draft, template: value};
            renderTitleResult(host);
        },
    });
}

/**
 * The title a row takes from a draft, combined with its original title as a row's own title
 * format combines it. It is null while the draft holds no text or format.
 *
 * @param {TrackRecord} row @param {TitleDraft} from
 * @returns {string|null}
 */
function titleFor(row, from) {
    const source = from.mode === "text"
        ? from.text
        : from.template !== "" ? renderTemplate(from.template, trackTokenContext(row, getTitleFormatConfig().languageNames)) : "";
    if (source.trim() === "") {
        return null;
    }
    const original = row.originalTitle;
    return combineTitle(from.policy, original, source);
}

/** Draws each selected track's current and new title, and arms Set Titles. @param {ActionHost} host */
function renderTitleResult(host) {
    const results = host.rows().map((row) => ({from: readField(row, "title"), to: titleFor(row, draft)}));
    const list = host.panel.querySelector("[data-et-title-result]");
    if (list instanceof HTMLElement) {
        // A track the draft leaves alone shows its title as it stays, unstruck and with no new one.
        const shown = results.slice(0, RESULT_ROWS).map(({from, to}) => {
            const kept = to === null ? " et-action-from--kept" : "";
            const fromHtml = from === ""
                ? `<span class="et-action-from et-action-from--none${kept}">No title</span>`
                : `<span class="et-action-from${kept}">${escapeHtml(from)}</span>`;
            if (to === null) {
                return fromHtml + "<span></span>";
            }
            return fromHtml + (to === ""
                ? '<span class="et-action-to et-action-to--none">No title</span>'
                : `<span class="et-action-to">${escapeHtml(to)}</span>`);
        }).join("");
        const more = results.length > RESULT_ROWS
            ? `<span class="et-action-more">and ${escapeHtml(countText(results.length - RESULT_ROWS, "more track", "more tracks"))}</span>`
            : "";
        list.innerHTML = shown + more;
    }
    const set = host.panel.querySelector("[data-et-title-set]");
    if (set instanceof HTMLButtonElement) {
        set.disabled = results.every(({to}) => to === null);
    }
    const revert = host.panel.querySelector("[data-et-title-revert]");
    if (revert instanceof HTMLButtonElement) {
        revert.disabled = !host.rows().some(titleChanged);
    }
}

/** @param {TrackRecord} row @returns {{title: string, policy: string, template: string}} */
function sourceTitle(row) {
    return {
        title: row.originalTitle,
        policy: row.originalTitlePolicy,
        template: row.originalTitleFormat,
    };
}

/** Whether a row's title, its format or its policy moved since the modal opened. @param {TrackRecord} row */
function titleChanged(row) {
    const source = sourceTitle(row);
    return readField(row, "title") !== source.title || rowTitlePolicy(row) !== source.policy || activeTemplate(row) !== source.template;
}

/**
 * Writes a draft's title to every kept selected track. Text writes a plain title, as one typed
 * into the row does. A format also becomes the row's own format with the combine choice, as
 * the row's title button would set it, so a later language or flag change renders it again.
 *
 * @param {ActionHost} host @param {TitleDraft} from
 */
function writeTitles(host, from) {
    const policy = from.mode === "format" ? from.policy : "leave";
    const template = from.mode === "format" ? from.template : "";
    const changes = host.rows().map((row) => ({row, title: titleFor(row, from)}))
        .filter(({row, title}) => title !== null && (title !== readField(row, "title")
            || rowTitlePolicy(row) !== policy || activeTemplate(row) !== template));
    host.close(true);
    if (changes.length === 0) {
        return;
    }
    host.run(() => changes.forEach(({row, title}) => writeRowTitle(row, policy, template, String(title))),
        `Set the title of ${countText(changes.length, "track", "tracks")}`);
}

/** Blanks the title of every kept selected track, as the clear choice of a row does. @param {ActionHost} host */
function clearTitles(host) {
    const rows = host.rows().filter((row) => readField(row, "title") !== "" || rowTitlePolicy(row) !== "clear");
    host.close(true);
    if (rows.length === 0) {
        return;
    }
    host.run(() => rows.forEach((row) => writeRowTitle(row, "clear", "", "")),
        `Cleared the title of ${countText(rows.length, "track", "tracks")}`);
}

/**
 * Returns the title, format and policy of every changed selected track to how the modal
 * opened them, as a row's revert button does.
 *
 * @param {ActionHost} host
 */
function revertTitles(host) {
    const rows = host.rows().filter(titleChanged);
    host.close(true);
    if (rows.length === 0) {
        return;
    }
    host.run(() => rows.forEach((row) => {
        const source = sourceTitle(row);
        writeRowTitle(row, source.policy, source.template, source.title);
    }), `Reverted the title of ${countText(rows.length, "track", "tracks")}`);
}

/**
 * Sets a row's title format and title together. The title button announces a change, which
 * refreshes its mark where the title itself did not move.
 *
 * @param {TrackRecord} row @param {string} policy @param {string} template @param {string} title
 */
function writeRowTitle(row, policy, template, title) {
    applyRowTitleControls(row, policy, template);
    setTitle(row, title);
    announceField(row, "titleFormat", "change");
}

/** Opens the Custom format editor under the Title button. Its Apply sets the titles. @param {ActionHost} host */
function openCustomTitle(host) {
    const from = {...draft, mode: /** @type {"format"} */ ("format")};
    host.close(false);
    openCustomFormat({
        seed: from.template !== "" ? from.template : DEFAULT_CUSTOM_TEMPLATE,
        anchor: host.anchor,
        onApply: (/** @type {string} */ template) => writeTitles(host, {...from, template}),
    });
}

/**
 * Handles a click inside the popover. It returns false for a click that is not its own.
 *
 * @param {Element} target @param {ActionHost} host
 * @returns {boolean}
 */
function onTitleClick(target, host) {
    const mode = target.closest("[data-et-title-mode]");
    if (mode) {
        draft = {...draft, mode: mode.getAttribute("data-et-title-mode") === "text" ? "text" : "format"};
        host.redraw();
        return true;
    }
    const policy = target.closest("[data-et-title-policy]");
    if (policy) {
        draft = {...draft, policy: policy.getAttribute("data-et-title-policy") || "overwrite"};
        host.panel.querySelectorAll("[data-et-title-policy]").forEach((item) => {
            item.setAttribute("aria-pressed", item.getAttribute("data-et-title-policy") === draft.policy ? "true" : "false");
        });
        renderTitleResult(host);
        return true;
    }
    if (target.closest("[data-et-title-set]")) {
        writeTitles(host, draft);
        return true;
    }
    if (target.closest("[data-et-title-revert]")) {
        revertTitles(host);
        return true;
    }
    if (target.closest("[data-et-title-clear]")) {
        clearTitles(host);
        return true;
    }
    return false;
}

/** Follows the text field, without writing. @param {HTMLInputElement} target @param {ActionHost} host */
function onTitleInput(target, host) {
    if (target.hasAttribute("data-et-title-text")) {
        draft = {...draft, text: target.value};
        renderTitleResult(host);
    }
}

/** Enter in the text field sets the titles. @param {KeyboardEvent} event @param {ActionHost} host */
function onTitleKeydown(event, host) {
    const target = event.target instanceof HTMLElement ? event.target : null;
    if (event.key === "Enter" && target?.hasAttribute("data-et-title-text")) {
        event.preventDefault();
        writeTitles(host, draft);
    }
}

export {
    onTitleClick,
    onTitleInput,
    onTitleKeydown,
    renderTitlePanel,
    resetTitleDraft,
    titleFor,
    unmountTitlePanel,
};
