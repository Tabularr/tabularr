/**
 * The Flags popover of the Edit Tracks action bar.
 *
 * It lists the flags in menu order, each with how many selected tracks have it and Leave, On
 * and Off, and Set Flags writes the choices. Default on also turns Default off on the
 * other tracks of that type in each file, through a box that starts checked. A value equal
 * to a track's source state takes no decision, which is where a hand click on the flag lands.
 */
import {countText, formatCount} from "app/count-formatter";
import {escapeHtml} from "app/core";
import {joinedList} from "app/list-words";
import {PROPERTY_ICONS} from "app/track-editor-selector";
import {flagChecked, flagUnknown, writeFlag as writeFlagDecision} from "app/track-editor-model";

/** @typedef {import("app/track-editor-model").TrackRecord} TrackRecord */

/** @typedef {import("app/track-editor-actions").ActionHost} ActionHost */

/**
 * The flags in menu order. A separator follows Default.
 *
 * @type {ReadonlyArray<{field: string, label: string, icon: string, tone: string}>}
 */
const FLAG_ROWS = Object.freeze([
    {field: "enabled", label: "Enabled", icon: PROPERTY_ICONS.disabled, tone: ""},
    {field: "forced", label: "Forced", icon: PROPERTY_ICONS.forced, tone: "et-selector-icon--forced"},
    {field: "default", label: "Default", icon: PROPERTY_ICONS.default, tone: "et-selector-icon--default"},
    {field: "hearing_impaired", label: "Hearing Impaired (SDH)", icon: PROPERTY_ICONS.hearing_impaired, tone: ""},
    {field: "commentary", label: "Commentary", icon: PROPERTY_ICONS.commentary, tone: ""},
    {field: "visual_impaired", label: "Visually Impaired (AD)", icon: PROPERTY_ICONS.visual_impaired, tone: ""},
    {field: "original", label: "Original", icon: PROPERTY_ICONS.original, tone: ""},
]);

/** The choices staged, by field. A field left out is Leave. @type {Record<string, "on"|"off">} */
let draft = {};

/** Whether Default on turns Default off on the other tracks of that type in each file. */
let turnsOthersOff = true;

/** Starts the popover with every flag on Leave and the Default box checked. */
function resetFlagDraft() {
    draft = {};
    turnsOthersOff = true;
}

/** How many of the tracks have a flag on, in words. @param {{on: number, off: number, unknown: number}} counts @param {number} total */
function flagStateText(counts, total) {
    if (total > 0 && counts.unknown === total) {
        return "unknown";
    }
    if (counts.on === 0) {
        return "none";
    }
    return counts.on === total ? "all" : `${formatCount(counts.on)} of ${formatCount(total)}`;
}

/** Draws the popover into its element. @param {ActionHost} host */
function renderFlagsPanel(host) {
    const kept = host.summary();
    const rowsHtml = FLAG_ROWS.map((flag) => {
        const choice = draft[flag.field] || "leave";
        const segments = [["leave", "Leave"], ["on", "On"], ["off", "Off"]].map(([value, label]) => '<button type="button"'
            + ` class="segmented-control__item" aria-pressed="${choice === value ? "true" : "false"}"`
            + ` data-et-flag="${escapeHtml(flag.field)}" data-et-flag-choice="${value}">${label}</button>`).join("");
        const note = flag.field === "default" && choice === "on"
            ? '<label class="et-action-flag-note"><input type="checkbox" data-et-default-others'
                + `${turnsOthersOff ? " checked" : ""}><span>Turn It Off on the Other Tracks of That Type</span></label>`
            : "";
        const separator = flag.field === "default" ? '<div class="menu-sep" role="presentation"></div>' : "";
        return '<div class="et-action-flag">'
            + `<i class="${escapeHtml(flag.icon)}${flag.tone !== "" ? " " + flag.tone : ""}" aria-hidden="true"></i>`
            + `<span class="et-action-flag-name">${escapeHtml(flag.label)}`
            + ` <span class="et-action-flag-state">${escapeHtml(flagStateText(kept.flags[flag.field], kept.count))}</span></span>`
            + `<div class="segmented-control segmented-control--sm" role="group" aria-label="${escapeHtml(flag.label)}">${segments}</div>`
            + `</div>${note}${separator}`;
    }).join("");
    const staged = Object.keys(draft).length > 0;
    host.panel.innerHTML = `<div class="menu-heading">Flags of ${escapeHtml(countText(kept.count, "track", "tracks"))}</div>`
        + `<div class="et-action-flags">${rowsHtml}</div>`
        + '<div class="et-action-panel-foot">'
        + `<button type="button" class="btn btn--sm btn--primary" data-et-flags-set${staged ? "" : " disabled"}>Set Flags</button>`
        + "</div>";
}

/**
 * The decision a flag takes for a value. A value equal to the source state is no decision.
 *
 * @param {TrackRecord} track @param {string} field @param {boolean} value
 * @returns {"leave"|"on"|"off"}
 */
function decisionFor(track, field, value) {
    const state = value ? "on" : "off";
    return track.flags[field].source === state ? "leave" : state;
}

/** Whether writing a value would change a flag. @param {TrackRecord} track @param {string} field @param {boolean} value */
function flagWouldMove(track, field, value) {
    return track.flags[field].decision !== decisionFor(track, field, value) || flagChecked(track, field) !== value || flagUnknown(track, field);
}

/** Sets one flag to a value and announces the change. @param {TrackRecord} track @param {string} field @param {boolean} value */
function writeFlag(track, field, value) {
    if (flagWouldMove(track, field, value)) {
        writeFlagDecision(track, field, decisionFor(track, field, value));
    }
}

/**
 * The tracks Default on turns Default off on: in each file with a track taking Default, the
 * other kept tracks of that type whose Default is on.
 *
 * @param {TrackRecord[]} rows the tracks taking Default
 * @returns {TrackRecord[]}
 */
function otherDefaultRows(rows) {
    const chosen = new Set(rows);
    /** @type {TrackRecord[]} */
    const others = [];
    const seen = new Set();
    rows.forEach((row) => {
        const key = row.fileId + ":" + row.type;
        if (seen.has(key)) {
            return;
        }
        seen.add(key);
        row.file.tracks.forEach((other) => {
            if (!chosen.has(other) && other.keep && other.type === row.type && flagChecked(other, "default")) {
                others.push(other);
            }
        });
    });
    return others;
}

/** Writes the staged flags to every kept selected track. @param {ActionHost} host */
function writeFlags(host) {
    const staged = {...draft};
    const fields = Object.keys(staged);
    const rows = host.rows();
    const changed = rows.filter((row) => fields.some((field) => flagWouldMove(row, field, staged[field] === "on")));
    const others = staged.default === "on" && turnsOthersOff ? otherDefaultRows(rows) : [];
    host.close(true);
    if (changed.length === 0 && others.length === 0) {
        return;
    }
    host.run(() => {
        rows.forEach((row) => fields.forEach((field) => writeFlag(row, field, staged[field] === "on")));
        others.forEach((row) => writeFlag(row, "default", false));
    }, flagsMessage(staged, changed.length, others.length));
}

/**
 * What the toast says after Set Flags.
 *
 * @param {Record<string, "on"|"off">} staged @param {number} count @param {number} others
 */
function flagsMessage(staged, count, others) {
    const parts = FLAG_ROWS.filter((flag) => staged[flag.field]).map((flag) => `${flag.label} ${staged[flag.field]}`);
    const lead = count > 0 ? `Turned ${joinedList(parts)} for ${countText(count, "track", "tracks")}` : "";
    const rest = others > 0 ? `Default off for ${countText(others, "other track", "other tracks")}` : "";
    if (lead === "") {
        return "Turned " + rest;
    }
    return rest === "" ? lead : `${lead}, and ${rest}`;
}

/**
 * Handles a click inside the popover. It returns false for a click that is not its own.
 *
 * @param {Element} target @param {ActionHost} host
 * @returns {boolean}
 */
function onFlagsClick(target, host) {
    const flag = target.closest("[data-et-flag]");
    if (flag) {
        const field = flag.getAttribute("data-et-flag") || "";
        const choice = flag.getAttribute("data-et-flag-choice") || "leave";
        if (choice === "on" || choice === "off") {
            draft = {...draft, [field]: choice};
        } else {
            const {[field]: _left, ...rest} = draft;
            draft = rest;
        }
        renderFlagsPanel(host);
        const pressed = host.panel.querySelector(`[data-et-flag="${field}"][data-et-flag-choice="${choice}"]`);
        if (pressed instanceof HTMLElement) {
            pressed.focus();
        }
        return true;
    }
    if (target.closest("[data-et-flags-set]")) {
        writeFlags(host);
        return true;
    }
    return false;
}

/** Follows the Default box. @param {HTMLInputElement} target */
function onFlagsChange(target) {
    if (target.hasAttribute("data-et-default-others")) {
        turnsOthersOff = target.checked;
    }
}

export {flagsMessage, onFlagsChange, onFlagsClick, renderFlagsPanel, resetFlagDraft};
