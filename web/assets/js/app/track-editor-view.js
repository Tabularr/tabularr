/**
 * The list of the Edit Tracks dialog, which draws only the files on the screen and a few
 * around them.
 *
 * A long series opens with a thousand files or more, and the dialog drew every track of every
 * file, about 200 elements a file, which took a browser 35 seconds and 3.7 GB at 2,000 files.
 * The files live in app/track-editor-model instead, and this module draws the shown files
 * whose place falls within the visible part of the list or within `OVERSCAN` pixels of it.
 * Two spacers stand in for the files above and below, sized from each file's measured height,
 * or from an estimate until it has been drawn once, and the file at the top of the screen
 * keeps its place when a measurement replaces an estimate above it.
 *
 * A drawn row is a picture of its track's record. `paintTrack()` writes every value, mark, and
 * tooltip a row shows from the record, and an edit made in a row is written to the record
 * first, by the listeners at the end of this module. A file whose element holds the focus or an
 * open menu stays drawn while it is near the drawn range.
 */
import {isolate} from "app/core";
import {badgeHtml} from "app/badge";
import {
    FIELD_CHANGED,
    FLAG_FIELDS,
    announceField,
    editTracksModel,
    flagChecked,
    flagUnknown,
    shownSupportedFiles,
    trackLabel,
    trackOfElement,
    writeKeep,
    writeLanguage,
    writeTitle,
} from "app/track-editor-model";
import {languageDisplayName} from "app/language-field";
import {heldPresetChanges} from "app/track-editor-state";
import {iconClasses} from "app/icons";
import {joinedList} from "app/list-words";
import {countNoun} from "app/count-formatter";

/** How far beyond each edge of the visible list files are drawn, in pixels. */
const OVERSCAN = 900;

/** The height the list is drawn for while it has none of its own, such as before it is laid out. */
const FALLBACK_HEIGHT = 1200;

/** How many files a held file may add to the drawn range before it is let go. */
const HOLD_LIMIT = 40;

/** The height a file is guessed to have before it is drawn, until drawn files give better numbers. */
const GUESS = {base: 96, perTrack: 44, unsupported: 40};

/**
 * The dialog's list as it is drawn.
 * @typedef {{root: HTMLElement, top: HTMLElement, bottom: HTMLElement, files: import("app/track-editor-model").FileRecord[],
 *     heights: Map<string, number>, drawn: Map<string, {nodes: HTMLElement[], el: HTMLElement}>, rows: Map<string, HTMLElement>,
 *     rowTemplate: HTMLTemplateElement|null, fileTemplate: HTMLTemplateElement|null, icons: Record<string, string>,
 *     flagTooltips: Record<string, string>, measured: {base: number, perTrack: number, count: number}, frame: number,
 *     observer: ResizeObserver|null, onFileDrawn: Array<(file: any, el: HTMLElement) => void>}} DrawnList
 */

/** @type {DrawnList|null} */
let list = null;

/** Callbacks other modules register, run on each file as it is drawn. @type {Array<(file: any, el: HTMLElement) => void>} */
const fileDrawnHooks = [];

/**
 * Runs `hook` on every file as it is drawn, after its rows. The issues module paints a file's
 * findings this way and the selection its check marks.
 *
 * @param {(file: import("app/track-editor-model").FileRecord, el: HTMLElement) => void} hook
 */
export function onFileDrawn(hook) {
    fileDrawnHooks.push(hook);
}

/** The drawn list of the open dialog, or null. @returns {DrawnList|null} */
function currentList() {
    const root = document.getElementById("edit-tracks-root");
    return list && root === list.root && root.isConnected ? list : null;
}

/** @param {string} json @returns {Record<string, string>} */
function parseMap(json) {
    try {
        const parsed = JSON.parse(json || "{}");
        return parsed && typeof parsed === "object" ? parsed : {};
    } catch {
        return {};
    }
}

/** @param {string} id @returns {HTMLTemplateElement|null} */
function templateById(id) {
    const el = document.getElementById(id);
    return el instanceof HTMLTemplateElement ? el : null;
}

// Painting a row.

/** @param {Element|null} element @param {boolean} on */
function toggleModified(element, on) {
    element?.classList.toggle("is-modified", on);
}

/** @param {HTMLElement|null} element @param {string} tooltip */
function setTooltip(element, tooltip) {
    if (!element) {
        return;
    }
    if (tooltip === "") {
        delete element.dataset.tooltip;
    } else if (element.dataset.tooltip !== tooltip) {
        element.dataset.tooltip = tooltip;
    }
}

/** @param {HTMLInputElement|null} input @param {string} value */
function setValue(input, value) {
    if (input && input.value !== value) {
        input.value = value;
    }
}

/** @param {string} code @returns {string} */
function describeLanguage(code) {
    if (code === "") {
        return "no language";
    }
    const name = languageDisplayName(code);
    return name === "" ? code : `${name} (${code})`;
}

/**
 * Writes everything a row shows from its track's record: the values of its fields, its flags,
 * its label, its Modified and Removed marks, its finding marker, its checkbox, and every tooltip.
 *
 * @param {import("app/track-editor-model").TrackRecord} track @param {HTMLElement} row
 * @param {{selected?: boolean}} [state]
 */
export function paintTrack(track, row, state = {}) {
    const view = track.view;
    row.classList.toggle("is-removed", !track.keep);
    row.classList.toggle("is-modified", view.modifiedFields.length > 0);
    if (view.modifiedFields.length > 0) {
        row.dataset.modifiedFields = view.modifiedFields.join(", ");
    } else {
        delete row.dataset.modifiedFields;
    }
    if (state.selected !== undefined) {
        row.classList.toggle("is-selected", state.selected);
        const box = row.querySelector(".et-select-check");
        if (box instanceof HTMLInputElement) {
            box.checked = state.selected;
        }
    }

    const label = row.querySelector(".et-track-label");
    if (label instanceof HTMLElement) {
        label.textContent = view.labelText;
        label.dataset.kindPosition = view.place === null ? "" : String(view.place);
        setTooltip(label, view.labelTooltip);
        toggleModified(label, view.labelMoved);
    }
    const marker = row.querySelector(".et-track-issue");
    if (marker instanceof HTMLElement && (marker.dataset.severity || "") !== track.issue.severity
        || marker instanceof HTMLElement && (marker.dataset.tooltip || "") !== track.issue.tooltip) {
        marker.dataset.severity = track.issue.severity;
        marker.hidden = track.issue.severity === "";
        if (track.issue.severity === "") {
            marker.replaceChildren();
            delete marker.dataset.tooltip;
            marker.removeAttribute("aria-label");
        } else {
            const icon = document.createElement("i");
            icon.className = (list?.icons[track.issue.severity === "error" ? "statusError" : "statusWarning"]) || "";
            icon.setAttribute("aria-hidden", "true");
            marker.replaceChildren(icon);
            marker.dataset.tooltip = track.issue.tooltip;
            marker.setAttribute("aria-label", track.issue.tooltip);
        }
    }

    const keep = row.querySelector('[data-field="keep"]');
    if (keep instanceof HTMLInputElement) {
        keep.checked = track.keep;
    }
    const trash = row.querySelector(".et-drop");
    if (trash instanceof HTMLElement) {
        toggleModified(trash, view.keepModified);
        setTooltip(trash, track.keep ? "Remove this track. This rewrites the whole file." : "Restore this track.");
    }

    const language = row.querySelector('[data-field="language"]');
    if (language instanceof HTMLInputElement) {
        setValue(language, track.language);
        const code = track.language.trim();
        language.size = code === "" ? 4 : Math.max(2, code.length);
        const field = language.closest(".lang-field");
        if (field instanceof HTMLElement) {
            toggleModified(field, view.languageModified);
            setTooltip(field, view.languageModified ? `Was: ${describeLanguage(track.originalLanguage.trim())}` : "");
            const name = field.querySelector(".lang-field-name");
            if (name instanceof HTMLElement && name.dataset.code !== code) {
                name.dataset.code = code;
                name.textContent = languageDisplayName(code);
                language.style.setProperty("--lang-field-chars", String(Math.max(2, (code === "" ? language.placeholder : code).length)));
            }
        }
    }

    const title = row.querySelector('[data-field="title"]');
    if (title instanceof HTMLInputElement) {
        setValue(title, track.title);
        toggleModified(title, view.titleModified);
        setTooltip(title, view.titleModified ? `Was: ${track.originalTitle === "" ? "no title" : isolate(track.originalTitle)}` : "");
    }
    const revert = row.querySelector(".et-title-revert");
    if (revert instanceof HTMLButtonElement) {
        revert.hidden = !view.titleModified;
        revert.closest(".control-affix")?.classList.toggle("has-action", view.titleModified);
        const revertLabel = track.originalTitle === "" ? "Revert to no title" : `Revert to “${isolate(track.originalTitle)}”`;
        revert.setAttribute("aria-label", revertLabel);
        revert.dataset.tooltip = revertLabel;
    }
    const format = row.querySelector(".et-title-format");
    if (format instanceof HTMLElement) {
        toggleModified(format, view.titleFormatModified);
        format.setAttribute("aria-label", view.titleFormatLabel || "Title format");
        setTooltip(format, view.titleFormatTooltip || "Title format");
    }

    FLAG_FIELDS.forEach((field) => {
        const input = row.querySelector(`[data-field="${field}"]`);
        if (!(input instanceof HTMLInputElement)) {
            return;
        }
        const flag = track.flags[field];
        const checked = flagChecked(track, field);
        const unknown = flagUnknown(track, field);
        input.checked = checked;
        input.indeterminate = unknown;
        input.dataset.sourceState = flag.source;
        input.dataset.editDecision = flag.decision;
        input.setAttribute("aria-checked", unknown ? "mixed" : (checked ? "true" : "false"));
        const toggle = input.closest(".track-flag");
        if (toggle instanceof HTMLElement) {
            const modified = view.flagModified[field] === true;
            toggleModified(toggle, modified);
            toggle.classList.toggle("is-on", checked);
            toggle.classList.toggle("is-unknown", unknown);
            const name = input.getAttribute("aria-label") || field;
            const base = list?.flagTooltips[field] || name;
            setTooltip(toggle, modified
                ? `${name}: ${checked ? "on" : "off"}. Was: ${flag.source}`
                : base + (flag.source === "unknown" ? UNKNOWN_FLAG : ""));
        }
    });

    const badge = row.querySelector(".et-modified-mark");
    if (badge instanceof HTMLElement) {
        setTooltip(badge, view.modifiedFields.length > 0 ? `Modified: ${view.modifiedFields.join(", ")}` : "");
    }
}

/**
 * Writes a track's codec and its facts, which only a read of the file changes, into its row.
 * @param {import("app/track-editor-model").TrackRecord} track @param {HTMLElement} row
 */
function paintTrackFacts(track, row) {
    const codec = row.querySelector(".et-codec");
    if (codec) {
        codec.textContent = track.codec;
    }
    const spec = row.querySelector(".et-spec");
    if (spec instanceof HTMLElement) {
        // A list too narrow for every fact cuts the last one short, so each carries its whole
        // text as a title, or MediaInfo's whole text where the fact is a short name.
        spec.innerHTML = track.spec.map((chip) => badgeHtml(chip, {mono: true, fit: true, attributes: {title: String(track.specTitles[chip] ?? chip)}})).join("");
    }
}

/**
 * Writes what a detailed read says of a file's tracks into its drawn rows, and nothing else of them.
 * @param {import("app/track-editor-model").FileRecord} file
 */
export function paintFacts(file) {
    file.tracks.forEach((track) => {
        const row = list?.rows.get(track.rowId);
        if (row) {
            paintTrackFacts(track, row);
        }
    });
}

/**
 * Shows above a file's tracks that their values come from a fast read, while they do, with the button
 * that reads the file in detail, which says how far the reads are while they run.
 * @param {import("app/track-editor-model").FileRecord} file @param {HTMLElement|null} el
 */
export function paintFastRead(file, el) {
    const notice = el?.querySelector("[data-fast-read]");
    if (!(notice instanceof HTMLElement)) {
        return;
    }
    notice.hidden = !file.fastRead;
    const button = notice.querySelector("button");
    if (button) {
        button.disabled = file.readNote !== "";
        button.textContent = file.readNote || "Read Detailed MediaInfo";
    }
}

/**
 * A new row for a track, from the dialog's row template.
 * @param {import("app/track-editor-model").TrackRecord} track @returns {HTMLElement}
 */
function buildRow(track) {
    const template = list?.rowTemplate;
    const fragment = template ? /** @type {DocumentFragment} */ (template.content.cloneNode(true)) : document.createDocumentFragment();
    const row = /** @type {HTMLElement} */ (fragment.querySelector(".et-track") ?? document.createElement("div"));
    row.dataset.rowId = track.rowId;
    row.dataset.trackId = track.id;
    row.dataset.trackUid = track.uid;
    row.dataset.trackType = track.type;
    const icon = row.querySelector(".et-type");
    if (icon instanceof HTMLElement) {
        icon.className = `fa-solid ${list?.icons[track.type] || "fa-circle"} et-type`;
    }
    paintTrackFacts(track, row);
    const keep = row.querySelector('[data-field="keep"]');
    const trash = row.querySelector(".et-drop");
    if (keep instanceof HTMLInputElement && trash instanceof HTMLLabelElement) {
        keep.id = "et-keep-" + track.rowId;
        trash.htmlFor = keep.id;
    }
    const language = row.querySelector('[data-field="language"]');
    if (language instanceof HTMLInputElement) {
        language.dataset.originalLanguage = track.originalLanguage;
    }
    const title = row.querySelector('[data-field="title"]');
    if (title instanceof HTMLInputElement) {
        title.dataset.originalTitle = track.originalTitle;
    }
    return row;
}

// Painting a file.

/** @param {import("app/track-editor-model").FileRecord} file @returns {HTMLElement} */
function buildFile(file) {
    const template = list?.fileTemplate;
    const fragment = template ? /** @type {DocumentFragment} */ (template.content.cloneNode(true)) : document.createDocumentFragment();
    const el = /** @type {HTMLElement} */ (fragment.querySelector(".et-file") ?? document.createElement("div"));
    el.dataset.mediaFileId = file.id;
    el.dataset.path = file.path;
    el.dataset.container = file.container;
    el.dataset.supported = file.supported ? "1" : "0";
    el.classList.toggle("et-file--disabled", !file.supported);
    const icon = el.querySelector(".et-file-icon");
    if (icon) {
        icon.innerHTML = file.iconHtml;
    }
    const name = el.querySelector(".et-file-name");
    if (name) {
        name.textContent = file.filename;
    }
    if (file.supported) {
        el.querySelector(".et-file-note")?.remove();
        const summary = el.querySelector(".et-file-summary");
        if (summary instanceof HTMLElement) {
            summary.replaceChildren(...["video", "audio", "text"].filter((type) => (file.counts[type] || 0) > 0).map((type) => {
                const span = document.createElement("span");
                const glyph = document.createElement("i");
                glyph.className = list?.icons[type + "Classes"] || "";
                glyph.setAttribute("aria-hidden", "true");
                span.append(glyph, String(file.counts[type]));
                return span;
            }));
        }
        const container = el.querySelector(".et-file-meta > .badge");
        if (container) {
            container.textContent = file.container.toUpperCase();
        }
        const analysis = el.querySelector("[data-analysis-region]");
        if (analysis instanceof HTMLElement) {
            analysis.innerHTML = file.analysisHtml;
        }
        const host = el.querySelector(".et-tracks");
        if (host instanceof HTMLElement) {
            host.replaceChildren(...file.tracks.map((track) => {
                const row = buildRow(track);
                list?.rows.set(track.rowId, row);
                return row;
            }));
        }
    } else {
        el.querySelectorAll(".et-select--file, .et-file-summary, .et-file-selected, .et-file-meta > .badge, [data-file-changed], .et-tracks").forEach((node) => node.remove());
        const note = el.querySelector(".et-file-note");
        if (note) {
            note.textContent = file.reason;
        }
    }
    paintFile(file, el);
    return el;
}

/** What a flag's tooltip adds when Tabularr has not read the flag from the file, which a hand edit or a preset still sets. */
const UNKNOWN_FLAG = ". Tabularr has not read whether the file sets this flag, so the flag stays as the file has it unless you turn it on or off.";

/** The names Edit Tracks gives the flags, as its column headings and the builder do. */
const FLAG_NAMES = {
    default: "Default",
    forced: "Forced",
    enabled: "Enabled",
    hearing_impaired: "Hearing Impaired (SDH)",
    visual_impaired: "Visually Impaired (AD)",
    commentary: "Commentary",
    original: "Original",
};

/**
 * What a preset would do to a track, in words, such as "remove this track".
 * @param {import("app/track-editor-state").HeldChange} change @returns {string}
 */
function heldChangeWords(change) {
    if (change.field === "keep") {
        return "remove this track";
    }
    if (change.field === "language") {
        return `set its language to ${languageDisplayName(change.value) || change.value}`;
    }
    if (change.field === "title") {
        return change.value === "" ? "clear its title" : `set its title to \u201c${change.value}\u201d`;
    }
    return `turn its ${FLAG_NAMES[/** @type {keyof typeof FLAG_NAMES} */ (change.field)] ?? change.field} flag ${change.value}`;
}

/**
 * Says above a file's tracks which changes of the applied presets its hand edits hold back,
 * with a button that lets the presets make them. A file with none hides the notice.
 *
 * @param {import("app/track-editor-model").FileRecord} file @param {HTMLElement} el
 */
function paintHeldChanges(file, el) {
    const target = el.querySelector("[data-held-edits]");
    if (!(target instanceof HTMLElement)) {
        return;
    }
    const held = heldPresetChanges(file);
    const signature = JSON.stringify([held.presets, held.tracks.map(({track, changes}) => [track.identity, track.view.labelText, track.title, changes])]);
    if (target.dataset.heldSignature === signature) {
        return;
    }
    target.dataset.heldSignature = signature;
    target.hidden = held.tracks.length === 0;
    if (held.tracks.length === 0) {
        target.replaceChildren();
        return;
    }
    const preset = countNoun(held.presets, "preset", "presets");
    const one = held.tracks.length === 1;
    const item = (/** @type {string} */ title, /** @type {string} */ message) => {
        const node = document.createElement("li");
        node.className = "issue-region-item";
        const text = document.createElement("span");
        text.className = "issue-region-text";
        if (title !== "") {
            const heading = document.createElement("span");
            heading.className = "issue-region-title";
            heading.textContent = title;
            text.append(heading);
        }
        const words = document.createElement("span");
        words.className = "issue-region-message";
        words.textContent = message;
        text.append(words);
        node.append(text);
        return node;
    };
    const head = item("", `Your edits keep the ${preset} from changing ${one ? "this track" : "these tracks"}.`);
    const actions = document.createElement("span");
    actions.className = "issue-region-actions";
    const button = document.createElement("button");
    button.type = "button";
    button.className = "btn btn--ghost btn--xs";
    button.dataset.heldApply = "";
    // Each label is written out whole, so the manual's name for it can be found in the code.
    if (held.presets === 1) {
        button.textContent = one ? "Let the Preset Change It" : "Let the Preset Change Them";
    } else {
        button.textContent = one ? "Let the Presets Change It" : "Let the Presets Change Them";
    }
    actions.append(button);
    head.append(actions);
    const lines = held.tracks.map(({track, changes}) => {
        const label = track.view.labelText || trackLabel(track.type, track.sourcePlace);
        const name = track.title.trim() || languageDisplayName(track.language) || track.language;
        return item(name ? `${label} ${name}` : label, `The ${preset} would ${joinedList(changes.map(heldChangeWords))}.`);
    });
    const list = document.createElement("ul");
    list.className = "issue-region-list";
    list.append(head, ...lines);
    const icon = document.createElement("i");
    icon.className = iconClasses("status-warning");
    icon.setAttribute("aria-hidden", "true");
    const panel = document.createElement("div");
    panel.className = "issue-region-panel issue-region-panel--warning";
    panel.append(icon, list);
    const region = document.createElement("div");
    region.className = "issue-region";
    region.append(panel);
    target.replaceChildren(region);
}

/**
 * Writes what a file's heading shows from its record and its tracks: the unsaved dot, the
 * preset mark, and each row.
 *
 * @param {import("app/track-editor-model").FileRecord} file @param {HTMLElement} el
 */
export function paintFile(file, el) {
    el.toggleAttribute("data-preset-skipped", file.presetSkipped);
    paintHeldChanges(file, el);
    paintFastRead(file, el);
    el.dataset.issueErrors = String(file.issueErrors);
    el.dataset.issueWarnings = String(file.issueWarnings);
    const dot = el.querySelector(".et-file-head [data-file-changed]");
    if (dot instanceof HTMLElement) {
        dot.hidden = !file.changed;
    }
    file.tracks.forEach((track) => {
        const row = list?.rows.get(track.rowId);
        if (row) {
            paintTrack(track, row);
        }
    });
}

// The drawn range.

/** A file's height, measured or guessed. @param {import("app/track-editor-model").FileRecord} file */
function heightOf(file) {
    const known = list?.heights.get(file.id);
    if (known !== undefined) {
        return known;
    }
    if (!file.supported) {
        return GUESS.unsupported;
    }
    const measured = list?.measured;
    const base = measured && measured.count > 0 ? measured.base : GUESS.base;
    const perTrack = measured && measured.count > 0 ? measured.perTrack : GUESS.perTrack;
    return base + perTrack * file.tracks.length;
}

/** The scroll host's height, or a stand-in while it has none. @param {HTMLElement} root */
function viewportHeight(root) {
    return root.clientHeight > 0 ? root.clientHeight : FALLBACK_HEIGHT;
}

/** Where the files start within the scroll host's content. @param {DrawnList} drawn */
function contentStart(drawn) {
    return drawn.top.getBoundingClientRect().top - drawn.root.getBoundingClientRect().top + drawn.root.scrollTop - drawn.root.clientTop;
}

/**
 * The first and the last file the range covers, from the offsets of the files.
 * @param {DrawnList} drawn @param {number[]} offsets
 * @returns {[number, number]}
 */
function rangeFor(drawn, offsets) {
    const count = drawn.files.length;
    if (count === 0) {
        return [0, -1];
    }
    const view = drawn.root.scrollTop - contentStart(drawn);
    const from = view - OVERSCAN;
    const to = view + viewportHeight(drawn.root) + OVERSCAN;
    let first = 0;
    while (first < count - 1 && offsets[first + 1] <= from) {
        first++;
    }
    let last = first;
    while (last < count - 1 && offsets[last + 1] < to) {
        last++;
    }
    return [first, last];
}

/** Whether a drawn file holds the focus or an open menu, so it stays drawn. @param {HTMLElement} el */
function isHeld(el) {
    return el.contains(document.activeElement) || el.querySelector('[aria-expanded="true"]') !== null;
}

/** @param {DrawnList} drawn @param {number} index @returns {HTMLElement[]} */
function nodesFor(drawn, index) {
    const file = drawn.files[index];
    const existing = drawn.drawn.get(file.id);
    const el = existing?.el ?? buildFile(file);
    /** @type {HTMLElement[]} */
    const nodes = [];
    if (index > 0) {
        const divider = existing && existing.nodes.length > 1 ? existing.nodes[0] : document.createElement("div");
        divider.className = "shared-builder-divider et-divider";
        divider.setAttribute("aria-hidden", "true");
        // A notice line on either side gives back the divider's margin, so the notices sit close.
        divider.classList.toggle("et-divider--beside-unsupported", !file.supported || !drawn.files[index - 1].supported);
        nodes.push(divider);
    }
    nodes.push(el);
    if (!existing) {
        drawn.drawn.set(file.id, {nodes, el});
        drawn.observer?.observe(el);
        fileDrawnHooks.forEach((hook) => hook(file, el));
    } else {
        existing.nodes = nodes;
    }
    return nodes;
}

/** @param {DrawnList} drawn @param {string} id */
function undraw(drawn, id) {
    const entry = drawn.drawn.get(id);
    if (!entry) {
        return;
    }
    drawn.observer?.unobserve(entry.el);
    entry.nodes.forEach((node) => node.remove());
    entry.el.querySelectorAll(".et-track").forEach((row) => drawn.rows.delete(row instanceof HTMLElement ? row.dataset.rowId || "" : ""));
    drawn.drawn.delete(id);
    document.dispatchEvent(new CustomEvent("edit-tracks:file-undrawn", {detail: {element: entry.el}}));
}

/**
 * Measures the drawn files and keeps what it learns: each file's own height, and the height a
 * file of so many tracks may be guessed to have. A file's height runs from its divider to the
 * next file's divider, which takes in the gap between them. A file teaches the guess once, the
 * first time it is measured, so drawing the same files again leaves the guess and the length of
 * the list as they were.
 *
 * @param {DrawnList} drawn @param {number} first @param {number} last
 * @returns {boolean} whether a height changed
 */
function measure(drawn, first, last) {
    if (drawn.root.clientHeight === 0) {
        return false;
    }
    const gap = parseFloat(getComputedStyle(drawn.root).rowGap) || 0;
    let changed = false;
    for (let index = first; index <= last; index++) {
        const file = drawn.files[index];
        const entry = drawn.drawn.get(file.id);
        if (!entry) {
            continue;
        }
        const start = entry.nodes[0].offsetTop;
        const next = index < last ? drawn.drawn.get(drawn.files[index + 1].id)?.nodes[0] : null;
        const height = next ? next.offsetTop - start : entry.el.offsetTop + entry.el.offsetHeight + gap - start;
        if (height <= 0) {
            continue;
        }
        const first = !drawn.heights.has(file.id);
        if (Math.abs((drawn.heights.get(file.id) ?? -1) - height) > 0.5) {
            drawn.heights.set(file.id, height);
            changed = true;
        }
        const rows = entry.el.querySelector(".et-tracks");
        if (first && file.supported && file.tracks.length > 0 && rows instanceof HTMLElement) {
            const perTrack = rows.offsetHeight / file.tracks.length;
            const m = drawn.measured;
            m.perTrack = (m.perTrack * m.count + perTrack) / (m.count + 1);
            m.base = (m.base * m.count + (height - rows.offsetHeight)) / (m.count + 1);
            m.count = Math.min(m.count + 1, 200);
        }
    }
    return changed;
}

/** @param {DrawnList} drawn @returns {number[]} the offset of each file, and the total after the last */
function offsetsOf(drawn) {
    const offsets = new Array(drawn.files.length + 1);
    let at = 0;
    drawn.files.forEach((file, index) => {
        offsets[index] = at;
        at += heightOf(file);
    });
    offsets[drawn.files.length] = at;
    return offsets;
}

/**
 * Draws the files the range covers and lets go of the others. The file at the top of the
 * screen keeps its place on the screen when the heights above it change, and a list scrolled
 * to its end stays at its end when the files drawn there turn out taller or shorter than
 * guessed, so a jump to the end shows the last file.
 */
export function renderList() {
    const drawn = currentList();
    if (!drawn) {
        return;
    }
    drawn.frame = 0;
    // A list with no height yet has no end to keep.
    const atEnd = drawn.root.clientHeight > 0 && drawn.root.scrollTop > 0
        && drawn.root.scrollTop >= drawn.root.scrollHeight - drawn.root.clientHeight - 1;
    // The file at the top of the screen, and how far its top is from the screen's top.
    const view = drawn.root.scrollTop - contentStart(drawn);
    let offsets = offsetsOf(drawn);
    let anchor = -1;
    for (let index = 0; index < drawn.files.length; index++) {
        if (offsets[index + 1] > view) {
            anchor = index;
            break;
        }
    }
    const anchorGap = anchor >= 0 ? offsets[anchor] - view : 0;

    let [first, last] = rangeFor(drawn, offsets);
    // A file that holds the focus or an open menu stays drawn while it is near the range.
    drawn.drawn.forEach((entry, id) => {
        const index = drawn.files.findIndex((file) => file.id === id);
        if (index >= 0 && isHeld(entry.el)) {
            if (index < first && first - index <= HOLD_LIMIT) {
                first = index;
            } else if (index > last && index - last <= HOLD_LIMIT) {
                last = index;
            }
        }
    });
    const keep = new Set(drawn.files.slice(first, last + 1).map((file) => file.id));
    [...drawn.drawn.keys()].filter((id) => !keep.has(id)).forEach((id) => undraw(drawn, id));
    /** @type {HTMLElement[]} */
    const nodes = [];
    for (let index = first; index <= last; index++) {
        nodes.push(...nodesFor(drawn, index));
    }
    // Only the nodes out of place move, so a scroll by one file touches one file.
    let cursor = /** @type {ChildNode} */ (drawn.top);
    nodes.forEach((node) => {
        if (cursor.nextSibling !== node) {
            cursor.after(node);
        }
        cursor = node;
    });
    const place = () => {
        drawn.top.style.height = `${offsets[first] ?? 0}px`;
        drawn.bottom.style.height = `${last >= first ? offsets[drawn.files.length] - offsets[last + 1] : 0}px`;
    };
    place();
    if (measure(drawn, first, last)) {
        offsets = offsetsOf(drawn);
        place();
    }
    if (atEnd) {
        drawn.root.scrollTop = drawn.root.scrollHeight - drawn.root.clientHeight;
    } else if (anchor >= 0 && anchor < drawn.files.length) {
        const want = offsets[anchor] - anchorGap + contentStart(drawn);
        if (Math.abs(drawn.root.scrollTop - want) > 1 && drawn.root.scrollTop > 0) {
            drawn.root.scrollTop = want;
        }
    }
}

/** Draws the list again at the next frame, once however often it is asked. */
export function scheduleRender() {
    const drawn = currentList();
    if (!drawn || drawn.frame !== 0) {
        return;
    }
    if (typeof requestAnimationFrame !== "function") {
        renderList();
        return;
    }
    drawn.frame = requestAnimationFrame(() => renderList());
}

/**
 * Takes in a new set of shown files, after a filter changed, and draws the list again.
 */
export function refreshShownFiles() {
    const drawn = currentList();
    if (!drawn) {
        return;
    }
    const shown = (editTracksModel()?.files ?? []).filter((file) => !file.hidden);
    drawn.files = shown;
    // A divider belongs to the file after it, and that file may now be first.
    renderList();
}

/** Writes every drawn row and heading from the records again. */
export function repaintDrawn() {
    const drawn = currentList();
    if (!drawn) {
        return;
    }
    const model = editTracksModel();
    drawn.drawn.forEach((entry, id) => {
        const file = model?.byId.get(id);
        if (file) {
            paintFile(file, entry.el);
        }
    });
}

/**
 * Puts a file's drawn rows in the order of its tracks, after a move or an Undo.
 * @param {import("app/track-editor-model").FileRecord} file
 */
export function reorderDrawnRows(file) {
    const host = drawnFileElement(file)?.querySelector(".et-tracks");
    if (!(host instanceof HTMLElement)) {
        return;
    }
    file.tracks.forEach((track) => {
        const row = list?.rows.get(track.rowId);
        if (row) {
            host.appendChild(row);
        }
    });
}

/** @param {import("app/track-editor-model").FileRecord} file @returns {HTMLElement|null} */
export function drawnFileElement(file) {
    return currentList()?.drawn.get(file.id)?.el ?? null;
}

/** @param {import("app/track-editor-model").TrackRecord} track @returns {HTMLElement|null} */
export function drawnRow(track) {
    const drawn = currentList();
    const row = drawn?.rows.get(track.rowId);
    return row && row.isConnected ? row : null;
}

/** The drawn files' elements, in their order. @returns {HTMLElement[]} */
export function drawnFileElements() {
    const drawn = currentList();
    return drawn ? drawn.files.map((file) => drawn.drawn.get(file.id)?.el).filter((el) => el instanceof HTMLElement) : [];
}

/**
 * Scrolls a file into view and draws it, then returns its element.
 * @param {import("app/track-editor-model").FileRecord} file @param {number} [offset] how far below the top of the list its top lands
 * @returns {HTMLElement|null}
 */
export function scrollToFile(file, offset = 0) {
    const drawn = currentList();
    if (!drawn) {
        return null;
    }
    const index = drawn.files.indexOf(file);
    if (index < 0) {
        return null;
    }
    drawn.root.scrollTop = offsetsOf(drawn)[index] + contentStart(drawn) - offset;
    renderList();
    const el = drawnFileElement(file);
    if (el) {
        // The estimate may have been off, so the file lands where it was asked once it is drawn.
        drawn.root.scrollTop += el.getBoundingClientRect().top - drawn.root.getBoundingClientRect().top - offset;
        renderList();
    }
    return drawnFileElement(file);
}

/**
 * Draws a track's row, scrolls it into view, and returns it.
 * @param {import("app/track-editor-model").TrackRecord} track @returns {HTMLElement|null}
 */
export function revealTrack(track) {
    if (!drawnRow(track)) {
        scrollToFile(track.file, 48);
    }
    const row = drawnRow(track);
    row?.scrollIntoView?.({block: "nearest"});
    return row;
}

/**
 * The file at the top of the list and how far it is scrolled, or null with no file shown.
 * @returns {{id: string, offset: number}|null}
 */
export function topFile() {
    const drawn = currentList();
    if (!drawn) {
        return null;
    }
    const view = drawn.root.scrollTop - contentStart(drawn);
    const offsets = offsetsOf(drawn);
    for (let index = 0; index < drawn.files.length; index++) {
        if (offsets[index + 1] > view) {
            return {id: drawn.files[index].id, offset: offsets[index] - view};
        }
    }
    return null;
}

/**
 * Sets the list up for a dialog that has just opened: its spacers, its templates, and the
 * listeners that draw it again as it scrolls or changes size.
 *
 * @param {HTMLElement} root the dialog's `#edit-tracks-root`
 */
export function mountList(root) {
    if (list?.root === root) {
        return;
    }
    list?.observer?.disconnect();
    const top = document.createElement("div");
    top.className = "et-spacer et-spacer--top";
    top.setAttribute("aria-hidden", "true");
    const bottom = document.createElement("div");
    bottom.className = "et-spacer et-spacer--bottom";
    bottom.setAttribute("aria-hidden", "true");
    const header = root.querySelector(":scope > .et-colheader");
    if (header) {
        header.after(top);
    } else {
        root.prepend(top);
    }
    top.after(bottom);
    const rowTemplate = templateById("et-track-template");
    const fileTemplate = templateById("et-file-template");
    list = {
        root,
        top,
        bottom,
        files: (editTracksModel()?.files ?? []).filter((file) => !file.hidden),
        heights: new Map(),
        drawn: new Map(),
        rows: new Map(),
        rowTemplate,
        fileTemplate,
        icons: parseMap(rowTemplate?.dataset.icons || ""),
        flagTooltips: {},
        measured: {base: GUESS.base, perTrack: GUESS.perTrack, count: 0},
        frame: 0,
        observer: typeof ResizeObserver === "function" ? new ResizeObserver(() => scheduleRender()) : null,
        onFileDrawn: fileDrawnHooks,
    };
    rowTemplate?.content.querySelectorAll(".track-flag").forEach((toggle) => {
        const input = toggle.querySelector("input[data-field]");
        if (toggle instanceof HTMLElement && input instanceof HTMLInputElement && list) {
            list.flagTooltips[input.dataset.field || ""] = toggle.dataset.tooltip || "";
        }
    });
    list.observer?.observe(root);
    root.addEventListener("scroll", scheduleRender, {passive: true});
    renderList();
}

// Edits made in a drawn row are written to its track.

/** @param {Event} event @returns {{track: import("app/track-editor-model").TrackRecord, input: HTMLInputElement, field: string}|null} */
function rowField(event) {
    const input = event.target;
    if (!(input instanceof HTMLInputElement) || !input.closest("#edit-tracks-root .et-track")) {
        return null;
    }
    const field = input.dataset.field || "";
    const track = trackOfElement(input);
    return track && field !== "" ? {track, input, field} : null;
}

function installRowListeners() {
    document.addEventListener("input", (event) => {
        const hit = rowField(event);
        if (hit?.field === "language") {
            writeLanguage(hit.track, hit.input.value, "input");
        } else if (hit?.field === "title") {
            writeTitle(hit.track, hit.input.value, "input");
        }
    }, true);
    document.addEventListener("change", (event) => {
        const hit = rowField(event);
        if (!hit) {
            return;
        }
        if (hit.field === "keep") {
            writeKeep(hit.track, hit.input.checked);
        } else if (hit.field === "language" || hit.field === "title") {
            // The value arrived with its input events, and this ends the typing.
            if (hit.field === "language") {
                writeLanguage(hit.track, hit.input.value, "input");
            } else {
                writeTitle(hit.track, hit.input.value, "input");
            }
            announceField(hit.track, hit.field, "change");
        }
    }, true);
    // A write repaints the row it belongs to, so a row never shows a value its record lost.
    document.addEventListener(FIELD_CHANGED, (event) => {
        const track = /** @type {CustomEvent} */ (event).detail?.track;
        const row = track ? drawnRow(track) : null;
        if (row) {
            paintTrack(track, row);
        }
    });
}

installRowListeners();

export {shownSupportedFiles};
