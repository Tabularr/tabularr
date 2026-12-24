/**
 * The Edit Subtitles modal: its header status, the action bar, the preview column, and the
 * drop zone's hand-off.
 *
 * `app/subtitle-tree` owns the tree and announces the checked and focused subtitles on the
 * modal. This module turns the checked set into the header's status and the action bar's
 * counts, loads `GET /partials/subtitles/preview` for the focused subtitle into
 * `#subtitle-preview`, with `collapsed=1` while the column is folded, and sizes and
 * remembers the column's fold. `app/subtitle-preview` owns the column it loads, which reports
 * its own fold as `subtitle-preview:toggle` when it lands and when it folds.
 *
 * Dropped or chosen files are announced as `subtitles:received` with the `File` list. A
 * listener that takes them sets `event.detail.handled`. Until one does, the modal says that
 * receiving files is not available and sends nothing.
 *
 * An action in the bar opens its step 2, which `POST /partials/subtitles/step/{action}`
 * draws from `app/subtitle-step-table`'s state into the modal's three step slots, again
 * after every change. Step 1 stays in the page, hidden, so Back finds it as it was. Apply
 * returns to step 1 and refreshes the tree once every job it started has finished.
 */

import {queueAffectedRowsForTask} from "app/row-status";
import {requestJson} from "app/json-request";
import {joinNames} from "app/join-names";
import {followJob} from "app/restore-job";
import {toast} from "app/toast";
import {countText, formatCount} from "app/count-formatter";
import {registerActions} from "app/actions";
import {getComboboxFromElement, initComboboxAuto} from "app/combobox";
import {extractErrorMessage} from "app/core";
import {postForm, postJson} from "app/csrf";
import {installLanguageField} from "app/language-field";
import {isNarrowWindow, onNarrowChange} from "app/narrow-window";
import {paintStep, resetDiff, shownStepBoxes, syncStepMaster} from "app/subtitle-diff";
import {paintCover, resetCover} from "app/subtitle-step-cover";
import {autoScroll, paintAutoScroll, paintFold, paintLayout, paintSizes, resetLayout, videoSize} from "app/subtitle-step-layout";
import {openOptions, paintOptions, resetOptions} from "app/subtitle-step-options";
import {OFFSET, paintSync, resetSync, SPEED} from "app/subtitle-step-sync";
import {foldPreviewIn} from "app/subtitle-preview";
import {carryVideo, dropParked, keepPlayer, parkedPlayer, parkPlayer, releaseDetached, syncFixPlayer} from "app/subtitle-step-player";
import {
    applySources,
    beginUploadStep,
    beginStep,
    changesAsText,
    editsCues,
    endStep,
    forgetCueLists,
    keepEdits,
    leaveStepAsking,
    leaveTextBoxesOnEscape,
    paintRows,
    renameKeysOf,
    renameSources,
    restoreEdits,
    selectRow,
    setIncluded,
    setOption,
    setRowValue,
    settleEdits,
    setValue,
    STEP_RENDER_EVENT,
    stepAction,
    stepOptions,
    stepRequest,
    switchStep,
    unsavedKeys,
} from "app/subtitle-step-table";
import {
    clearSelection,
    closeMenu,
    focusedPreviewKey,
    managerRoot,
    receivedSubtitles,
    releaseReceivedForUpload,
    resetTree,
    selectedSources,
    toggleMenu,
} from "app/subtitle-tree";
import {forgetAudioPicks} from "app/subtitle-audio";
import {drawStrip, labelCheckedRows, markAlertSteps, stripKey} from "app/new-subtitle-walk";
import {htmxValuesOf, jsonBodySource} from "app/htmx-json-body";
import {toggleCallout} from "app/callout";
import {afterHold, keepListAt, listPlace, openListAt, paintListRows} from "app/subtitle-step-rows";
import {addsToSelection, opensTheMenu} from "app/key-caps";

/**
 * The Sync to Audio module once a step has shown its panel, or null before. The step loads it
 * with `import()`, because the Media page does not fetch it before it runs.
 *
 * @type {typeof import("app/subtitle-step-speech") | null}
 */
let speechModule = null;

/**
 * The Edit module once its step has opened, or null before. The step loads it with `import()`
 * as Sync to Audio does.
 *
 * @type {typeof import("app/subtitle-step-edit") | null}
 */
let editModule = null;

/**
 * The Spelling module once its step has opened, or null before, loaded as the Edit module is.
 *
 * @type {typeof import("app/subtitle-step-spelling") | null}
 */
let spellingModule = null;

/**
 * What a few steps alone need, or null until one of them has opened, as Sync to Audio does.
 *
 * @type {{convert: typeof import("app/subtitle-step-convert") | null, lost: typeof import("app/subtitle-step-lost") | null}}
 */
const parts = {convert: null, lost: null};

/**
 * Loads what a drawn step needs before it is placed, so it is painted as it enters the page.
 *
 * @param {string} html
 */
async function loadParts(html) {
    if (html.includes("data-convert-panel")) {
        parts.convert ??= await import("app/subtitle-step-convert");
    }
    if (html.includes("data-lost-edits")) {
        parts.lost ??= await import("app/subtitle-step-lost");
    }
}

/** How many refusals an action button's tooltip names before it stops listing. */
const TOOLTIP_REFUSALS = 4;

/** @param {string} text @param {boolean} [warn] */
function setNote(text, warn = false) {
    const note = managerRoot()?.querySelector("[data-subtitle-note]");
    const label = note?.querySelector("[data-subtitle-note-text]");
    if (note instanceof HTMLElement && label) {
        label.textContent = text;
        note.classList.toggle("is-warning", warn);
        // Under a New Subtitles strip the note waits hidden until it has something to say.
        note.hidden = false;
    }
}

/**
 * Takes back a note that told of a step on its way, once the step is over and the list and the
 * preview show what it did. Under a New Subtitles strip the note hides again, and elsewhere it
 * says what the dialog says when it opens.
 */
function clearNote() {
    const note = managerRoot()?.querySelector("[data-subtitle-note]");
    const label = note?.querySelector("[data-subtitle-note-text]");
    if (!(note instanceof HTMLElement) || !label) {
        return;
    }
    note.classList.remove("is-warning");
    if (managerRoot()?.querySelector("#new-subtitles-strip")) {
        note.hidden = true;
        label.textContent = "";
        return;
    }
    label.textContent = "Nothing is written until you apply an action.";
}

/**
 * Why `action` cannot process the subtitle on this row, or an empty string.
 *
 * @param {HTMLElement} row
 * @param {string} action
 * @returns {string}
 */
export function refusalOf(row, action) {
    const entry = String(row.dataset.refuse || "").split(" ").find((part) => part.startsWith(action + ":"));
    if (!entry) {
        return "";
    }
    const block = row.closest("[data-video-block]");
    const texts = block instanceof HTMLElement ? refusalTexts(block) : [];
    const text = texts[Number(entry.slice(action.length + 1))];
    return typeof text === "string" && text !== "" ? text : "It cannot be processed.";
}

/** @type {WeakMap<HTMLElement, unknown[]>} */
const refusalCache = new WeakMap();

/**
 * A file row's refusal sentences, parsed once per rendered block.
 *
 * @param {HTMLElement} block
 * @returns {unknown[]}
 */
function refusalTexts(block) {
    let texts = refusalCache.get(block);
    if (!texts) {
        try {
            const parsed = JSON.parse(String(block.dataset.refusals || "[]"));
            texts = Array.isArray(parsed) ? parsed : [];
        } catch {
            texts = [];
        }
        refusalCache.set(block, texts);
    }
    return texts;
}

/**
 * The header's status, the bar's summary and each action's count and reason.
 *
 * @param {HTMLElement[]} rows the checked subtitles that show
 * @param {number} hidden how many more are checked and hidden, which no action takes
 */
function renderSelection(rows, hidden = 0) {
    const root = managerRoot();
    if (!root) {
        return;
    }
    const files = new Set(rows.map((row) => row.closest("[data-video-block]")?.getAttribute("data-video-id") || "")).size;
    const single = root.querySelectorAll("[data-video-block]").length === 1;
    const subtitles = countText(rows.length, "subtitle", "subtitles");
    const status = root.querySelector("[data-subtitle-status]");
    if (status) {
        const shown = rows.length === 0 ? "Nothing selected"
            : single ? `${subtitles} selected` : `${subtitles} selected in ${countText(files, "file", "files")}`;
        status.textContent = hidden === 0 ? shown : `${shown}. ${countText(hidden, "selected subtitle is", "selected subtitles are")} hidden and left out.`;
    }
    const sum = root.querySelector("[data-subtitle-sum]");
    if (sum) {
        const shown = rows.length === 0 ? "Nothing selected" : single ? subtitles : `${subtitles} in ${countText(files, "file", "files")}`;
        sum.textContent = hidden === 0 ? shown : `${shown}, ${formatCount(hidden)} hidden and left out`;
    }
    const clear = root.querySelector('[data-action="subtitles.clear"]');
    if (clear instanceof HTMLButtonElement) {
        clear.disabled = rows.length + hidden === 0;
    }
    const hint = root.querySelector("[data-subtitle-select-hint]");
    if (hint instanceof HTMLElement) {
        hint.hidden = rows.length > 0;
    }
    root.querySelectorAll("[data-subtitle-action]").forEach((button) => renderAction(/** @type {HTMLButtonElement} */ (button), rows));
    const more = root.querySelector("[data-subtitle-more]");
    if (more instanceof HTMLButtonElement) {
        const items = Array.from(more.parentElement?.querySelectorAll("[data-subtitle-action]") ?? []);
        more.disabled = items.every((item) => /** @type {HTMLButtonElement} */ (item).disabled);
    }
}

/**
 * One action's button: disabled with the reason when no checked subtitle can take it, and
 * showing `3/4` when some cannot.
 *
 * @param {HTMLButtonElement} button
 * @param {HTMLElement[]} rows
 */
function renderAction(button, rows) {
    const action = String(button.dataset.subtitleAction || "");
    const part = button.querySelector("[data-subtitle-part]");
    const refused = rows.filter((row) => refusalOf(row, action) !== "");
    const able = rows.length - refused.length;
    button.disabled = able === 0;
    if (part instanceof HTMLElement) {
        part.hidden = refused.length === 0 || able === 0;
        part.textContent = `${formatCount(able)}/${formatCount(rows.length)}`;
    }
    // A step that fixes one of the alerts of the subtitle Review opened says so first.
    const note = String(button.dataset.alertNote || "");
    if (rows.length === 0) {
        button.dataset.tooltip = [note, "Select subtitles first"].filter((line) => line !== "").join("\n");
        return;
    }
    const lines = refused.slice(0, TOOLTIP_REFUSALS)
        .map((row) => `${row.dataset.label || ""}: ${refusalOf(row, action)}`);
    if (refused.length > TOOLTIP_REFUSALS) {
        lines.push(`and ${countText(refused.length - TOOLTIP_REFUSALS, "more", "more")}`);
    }
    const lead = able === 0
        ? `None of the selected subtitles can be ${button.dataset.verb || "changed"}.`
        : refused.length > 0 ? `${countText(refused.length, "subtitle", "subtitles")} will be left out.` : "";
    button.dataset.tooltip = [note, lead, ...lines].filter((line) => line !== "").join("\n");
}

// The preview column.

/** @param {string} key */
function loadPreview(key) {
    const body = document.getElementById("subtitle-preview");
    if (!body || !window.htmx || key === "") {
        return;
    }
    const collapsed = managerRoot()?.querySelector("[data-subtitle-body]")?.classList.contains("is-preview-collapsed") === true;
    const query = new URLSearchParams(collapsed ? {source: key, collapsed: "1"} : {source: key});
    const url = String(body.dataset.previewUrl || "") + "?" + query.toString();
    // The source is the column, so htmx fires the request's events there and they reach the modal.
    Promise.resolve(window.htmx.ajax("GET", url, {source: body, target: body, swap: "innerHTML"})).catch(() => previewFailed(body));
}

/**
 * Puts the preview column back to the hint it opens with, from the dialog's template of it, when
 * no subtitle is left to preview, as after Move to Trash took every subtitle of the list.
 */
function emptyPreview() {
    const body = document.getElementById("subtitle-preview");
    const empty = managerRoot()?.querySelector("template[data-subtitle-preview-empty]");
    if (body && empty instanceof HTMLTemplateElement) {
        body.replaceChildren(...empty.content.cloneNode(true).childNodes);
    }
}

/** @param {HTMLElement} body */
function previewFailed(body) {
    const message = body.querySelector("[data-subtitle-preview-message]");
    if (message) {
        message.textContent = "The preview could not be loaded.";
    }
}

/** Whether the preview is folded where it stands beside the list, as the server remembers it. */
let foldedBeside = false;

/**
 * Folds or opens the preview column's grid track, and remembers it where the column stands
 * beside the list. The empty state's own buttons call this, and a loaded column reports its
 * fold as `subtitle-preview:toggle`.
 *
 * @param {boolean} collapsed
 */
function setPreviewCollapsed(collapsed) {
    const body = managerRoot()?.querySelector("[data-subtitle-body]");
    if (!body || body.classList.contains("is-preview-collapsed") === collapsed) {
        return;
    }
    body.classList.toggle("is-preview-collapsed", collapsed);
    // A narrow window opens the preview over the list, which says nothing of it beside the list.
    if (isNarrowWindow()) {
        return;
    }
    foldedBeside = collapsed;
    void postForm("/ui/subtitles/view", {field: "preview_collapsed", value: collapsed ? "1" : "0"}).catch(() => {});
}

/** Folds the preview for a narrow window, and puts it back beside the list in a wider one. */
function fitPreviewToWidth() {
    const body = managerRoot()?.querySelector("[data-subtitle-body]");
    const collapsed = isNarrowWindow() || foldedBeside;
    body?.classList.toggle("is-preview-collapsed", collapsed);
    if (body) {
        foldPreviewIn(body, collapsed);
    }
}

onNarrowChange(fitPreviewToWidth);

// Step 2.

/** The launch checkboxes step 2 carries, as Edit Tracks sends them. */
const LAUNCH_BOXES = ["ask_connections_to_rescan", "rename_in_media_manager", "check_file_use"];

/** The statuses that mean a job is over, as `drop-import.js` reads them. */
const TERMINAL_STATUSES = ["completed", "completed_with_errors", "failed", "canceled"];

/** Counts step 2 draws, so an answer that arrives after a newer request is dropped. */
let stepSequence = 0;

/** The jobs an Apply started that have not finished yet. @type {Set<string>} */
const pendingJobs = new Set();

let watchingJobs = false;

/** The Move to Trash runs an Apply started, which may leave files a program wrote too recently. @type {Set<string>} */
const trashJobs = new Set();

/** The Move to Trash runs that have ended since the list was last refreshed. @type {string[]} */
const endedTrashJobs = [];

/**
 * The actions whose run writes a file only while it is what the dialog read, and leaves one that
 * changed since.
 */
const READ_COMPARED_ACTIONS = ["edit", "clean", "fix"];

/** The runs of those actions an Apply started. @type {Set<string>} */
const comparedJobs = new Set();

/** The runs of those actions that have ended since the list was last refreshed. @type {string[]} */
const endedComparedJobs = [];

/**
 * Opens step 2 of `action` on the checked subtitles, with `options` set over the defaults and
 * `rows` set on the rows they name, as a detected language sets Label's row of its subtitle.
 *
 * @param {string} action
 * @param {Record<string, unknown>} [options]
 * @param {Record<string, Record<string, string>>} [rows] the values of each row, by its key
 */
function openStep(action, options = {}, rows = {}) {
    const keys = selectedSources();
    if (action === "" || keys.length === 0) {
        return;
    }
    beginStep(action, keys);
    resetDiff();
    resetOptions();
    parts.convert?.resetConvert();
    resetCover();
    editModule?.startEdit();
    spellingModule?.resetSpelling();
    resetSync();
    speechModule?.resetSpeech();
    resetLayout();
    if (editsCues() && restoreEdits() > 0) {
        toast.info("The edits that were not saved are back.");
    }
    Object.entries(options).forEach(([key, value]) => setOption(key, value));
    Object.entries(rows).filter(([key]) => keys.includes(key)).forEach(([key, values]) => {
        Object.entries(values).forEach(([field, value]) => setRowValue(key, field, value));
    });
    void renderStep();
}

/**
 * The format of the video that `action` converts to MKV for the subtitle on this row, or an empty
 * string.
 *
 * @param {HTMLElement} row
 * @param {string} action
 * @returns {string}
 */
export function conversionOf(row, action) {
    const entry = String(row.dataset.converts || "").split(" ").find((part) => part.startsWith(action + ":"));
    return entry && refusalOf(row, action) === "" ? entry.slice(action.length + 1) : "";
}

/** What a video cannot do while it keeps its container, for one video and for several. @type {Record<string, [string, string]>} */
const CANNOT = {
    embed: ["Tabularr cannot embed subtitles into", "Tabularr cannot embed subtitles into"],
    image: ["cannot hold image subtitles", "cannot hold image subtitles"],
    mixed: ["cannot hold these subtitles", "cannot hold these subtitles"],
    name: ["cannot hold these edits", "cannot hold these edits"],
    trash: ["Tabularr cannot remove a track from", "Tabularr cannot remove a track from"],
};

/** Whether a question before a step is up, so a second press asks nothing. */
let askingBeforeStep = false;

/**
 * Opens step 2 of `action` as `openStep()` does, and asks first when the action converts a video
 * to MKV, because its container cannot hold the change. Going on turns the conversion on for
 * those videos, and going back opens nothing.
 *
 * @param {string} action
 * @param {Record<string, unknown>} [options]
 * @param {Record<string, Record<string, string>>} [rows]
 */
async function openStepAsking(action, options = {}, rows = {}) {
    if (askingBeforeStep) {
        return;
    }
    const keys = new Set(selectedSources());
    /** @type {Map<string, string>} */
    const videos = new Map();
    managerRoot()?.querySelectorAll("[data-video-block] [data-key]").forEach((row) => {
        const format = row instanceof HTMLElement && keys.has(String(row.dataset.key)) ? conversionOf(row, action) : "";
        if (format !== "") {
            videos.set(row.closest("[data-video-block]")?.getAttribute("data-video-id") || "", format);
        }
    });
    const formats = [...videos.values()];
    if (formats.length === 0) {
        openStep(action, options, rows);
        return;
    }
    const held = formats.filter((format) => format === "mp4").length;
    const reason = action !== "embed" || held === 0 ? action : held === formats.length ? "image" : "mixed";
    askingBeforeStep = true;
    let answer = "back";
    try {
        const {askToConvert} = await import("app/convert-to-mkv");
        answer = await askToConvert({
            containers: formats,
            cannot: CANNOT[reason] ?? CANNOT.name,
            staged: action !== "embed" && managerRoot()?.dataset.conversionsWait === "1",
        });
    } finally {
        askingBeforeStep = false;
    }
    if (answer === "convert" && managerRoot()) {
        openStep(action, {...options, convert_to_mkv: true, ...(action === "embed" ? {convert_only_needed: true} : {})}, rows);
    }
}

/**
 * The values of Label's row of the strip's subtitle, read from the JSON an alert of New Subtitles
 * carries, by the row's key, or none when there is no strip or no value.
 *
 * @param {string | undefined} json
 * @param {ParentNode | null} [root]
 * @returns {Record<string, Record<string, string>>}
 */
export function labelRowsOf(json, root = managerRoot()) {
    const key = stripKey(root);
    /** @type {Record<string, string>} */
    const values = {};
    Object.entries(stepOptionsOf(json)).forEach(([field, value]) => {
        if (typeof value === "string") {
            values[field] = value;
        }
    });
    return key === "" || Object.keys(values).length === 0 ? {} : {[key]: values};
}

/** Opens Upload on every received file, including those still needing a video. */
function openUploadStep() {
    const files = receivedSubtitles();
    if (files.length === 0) {
        return;
    }
    beginUploadStep(files);
    resetLayout();
    void renderStep();
}

/** Returns to step 1 with its checkboxes as they were. */
function closeStep() {
    stepSequence++;
    endStep();
    const root = managerRoot();
    if (!root) {
        return;
    }
    showStep(root, false);
    root.querySelectorAll("[data-step-slot]").forEach((slot) => slot.replaceChildren());
    dropParked(root);
    releaseDetached();
    resetDiff();
}

/** @param {HTMLElement} root @param {boolean} on */
function showStep(root, on) {
    root.querySelectorAll("[data-step1]").forEach((region) => {
        /** @type {HTMLElement} */ (region).hidden = on;
    });
    root.querySelectorAll("[data-step-slot]").forEach((slot) => {
        /** @type {HTMLElement} */ (slot).hidden = !on;
    });
    root.classList.toggle("is-step-2", on);
    // The Edit step saves with Ctrl+S, the key of a builder's Save, which app/builder-keys sends to the
    // step's Save. The mark is on the dialog, because the box a person types in is the top layer then,
    // so Escape leaves the box, and the key looks for the mark from there.
    root.toggleAttribute("data-builder-keys", on && editsCues());
}

/**
 * The launch checkboxes as step 2's footer holds them. A box not drawn yet, or disabled, is left
 * out, so the task's own default applies.
 *
 * @param {HTMLElement} root
 * @returns {Record<string, boolean>}
 */
function launchBoxes(root) {
    /** @type {Record<string, boolean>} */
    const values = {};
    LAUNCH_BOXES.forEach((name) => {
        const box = root.querySelector(`[data-step-slot="footer"] input[name="${name}"]`);
        if (box instanceof HTMLInputElement && !box.disabled) {
            values[name] = box.checked;
        }
    });
    return values;
}

/** Asks the server to draw step 2 from the current state and places it. */
async function renderStep() {
    const root = managerRoot();
    const action = stepAction();
    if (!root || action === "") {
        return;
    }
    const sequence = ++stepSequence;
    let html = "";
    let failed = false;
    try {
        const response = await postJson(`/partials/subtitles/step/${encodeURIComponent(action)}`, {...stepRequest(), ...launchBoxes(root), ...replacedStaged(root)});
        html = await response.text();
        failed = !response.ok;
        // A server that ran out of memory over a very long subtitle answers with PHP's own words and no step.
        if (!failed && !html.includes("data-step-part")) {
            [html, failed] = ["", true];
        }
        await loadParts(html);
    } catch {
        failed = true;
    }
    // A step placed while a button is held on its list, or while letters are composed, would take them from the person.
    await new Promise((resolve) => afterHold(() => resolve(undefined)));
    if (sequence !== stepSequence || stepAction() !== action) {
        return;
    }
    if (failed) {
        stepFailed(root, html);
        return;
    }
    placeStep(root, html);
}

/** The list of subtitles and the cues, which scroll on their own in step 2. */
const LIST_SCROLLERS = [".sm-step-list", ".sm-step-scroll", ".sm-vl--edit .sm-vl-side"];

/** The options panel, which a redraw after each option change would otherwise send to its top. */
const OPTIONS_SCROLLER = ".sm-step-options";

const STEP_SCROLLERS = [...LIST_SCROLLERS, OPTIONS_SCROLLER];

/**
 * Where the cues of each subtitle a dialog's step 2 has shown were scrolled, by the subtitle.
 *
 * @type {WeakMap<HTMLElement, Map<string, ReturnType<typeof listPlace>>>}
 */
const cuePlaces = new WeakMap();

/**
 * The list of the cues in a step. Label has a list of subtitles that scrolls above it.
 *
 * @param {ParentNode} scope
 */
function cueList(scope) {
    return scope.querySelector("[data-step-slot] [data-list-scroll]") ?? scope.querySelector(".sm-step-scroll");
}

/**
 * Where the cues of the subtitle a step now shows belong. A step that shows one subtitle at a time
 * names it on its player or over its cues, so the cues of another subtitle open where they were left, or at the first
 * one, and never at the place of the subtitle before. Every other step keeps its place.
 *
 * @param {HTMLElement} root
 * @param {ParentNode} drawn the step about to be placed
 * @param {ReturnType<typeof listPlace>} now where the cues are scrolled
 * @returns {ReturnType<typeof listPlace>}
 */
function cuePlace(root, drawn, now) {
    const source = (/** @type {ParentNode} */ scope) => scope.querySelector("[data-step-player]")?.getAttribute("data-source")
        ?? scope.querySelector("[data-step-focus]")?.getAttribute("data-step-focus") ?? "";
    const [from, to] = [source(root), source(drawn)];
    if (from === to || from === "" || to === "") {
        return now;
    }
    const places = cuePlaces.get(root) ?? new Map();
    cuePlaces.set(root, places.set(from, now));
    return places.get(to) ?? {scrolled: 0};
}

/**
 * Goes on with the subtitles under the keys the answer gives them, because a run wrote their video again
 * while the dialog was open: what the page keeps by a key moves to the new one, and so does what the
 * drawn step is compared with, so the cues, the tools, and the place of each stay. The new video plays
 * from where the old one was.
 *
 * @param {HTMLElement} root
 * @param {ParentNode} drawn the step about to be placed
 */
function goOnUnderNewKeys(root, drawn) {
    const frame = drawn.querySelector("[data-renamed-keys]");
    /** @type {Record<string, string>} */
    const renamed = JSON.parse(frame?.getAttribute("data-renamed-keys") || "{}");
    if (Object.keys(renamed).length === 0) {
        return;
    }
    renameSources(renamed);
    renameKeysOf(/** @type {Map<string, unknown>} */ (cuePlaces.get(root) ?? new Map()), renamed);
    carryVideo(root, Object.fromEntries(Object.entries(renamed).map((keys) => keys.map((key) => Number(/^\w+:(\d+):/.exec(key)?.[1] ?? 0)))));
    root.querySelectorAll("[data-step-slot] [data-source], [data-step-slot] [data-step-keep], .sm-row[data-key]").forEach((node) => {
        ["data-source", "data-step-keep", "data-key"].forEach((name) => {
            const value = node.getAttribute(name) ?? "";
            const [was, now] = Object.entries(renamed).find(([key]) => value === key || /** A kept part names its kind first. */ value.endsWith(`:${key}`)) ?? ["", ""];
            if (was !== "") {
                node.setAttribute(name, value.slice(0, value.length - was.length) + now);
            }
        });
    });
}

/**
 * Scrolls each of `selectors` back to where it was before a redraw.
 *
 * @param {ParentNode} root
 * @param {number[]} scrolled the offsets of {@link STEP_SCROLLERS}, in its order
 * @param {string[]} selectors
 */
function restoreScroll(root, scrolled, selectors) {
    selectors.forEach((selector) => {
        const element = root.querySelector(selector);
        if (element) {
            element.scrollTop = scrolled[STEP_SCROLLERS.indexOf(selector)] ?? 0;
        }
    });
}

/**
 * Puts each part of a drawn step 2 into its slot, keeping where the lists were scrolled, and where
 * the cues of each subtitle were.
 *
 * An element marked `data-step-keep` survives the redraw when the new step has one with the
 * same value, if it is marked `data-step-keep-always` or holds the focus. The panel's video
 * and a field being edited keep their state that way. The video stays for every subtitle of its file,
 * and waits out of sight while the step of one of them has no place for it. Moving a kept element blurs
 * it, so the element that held the focus takes it back, as a token field does after each value.
 *
 * @param {HTMLElement} root
 * @param {string} html
 */
function placeStep(root, html) {
    const template = document.createElement("template");
    template.innerHTML = html;
    goOnUnderNewKeys(root, template.content);
    parts.lost?.setLostEditsAside(template.content, changesAsText);
    // The switches arrive chosen, because a choice marked once they are in the page leaves a
    // frame in which neither switch shows one. The frame arrives at its size, with the list on the left
    // folded and the options open as they were, because a list that scrolls to a row as it is drawn needs
    // the height and the width it keeps.
    paintSizes(template.content, videoSize(root));
    paintFold(template.content);
    openOptions(template.content);
    const layout = template.content.querySelector("[data-step-layout]");
    if (layout instanceof HTMLElement) {
        layout.dataset.videoSize = layout.classList.contains("is-empty") ? "hidden" : videoSize(root);
    }
    paintAutoScroll(template.content, autoScroll(root));
    speechModule?.paintViews(template.content);
    const scrolled = STEP_SCROLLERS.map((selector) => root.querySelector(selector)?.scrollTop ?? 0);
    const cues = STEP_SCROLLERS.indexOf(".sm-step-scroll");
    const place = cuePlace(root, template.content, listPlace(cueList(root)));
    if (cueList(root) === root.querySelector(".sm-step-scroll")) {
        scrolled[cues] = place.scrolled;
    }
    const focused = document.activeElement;
    /** @type {Map<string, Element>} */
    const kept = new Map();
    root.querySelectorAll("[data-step-slot] [data-step-keep]").forEach((node) => {
        if (node.hasAttribute("data-step-keep-always") || node.contains(document.activeElement)) {
            kept.set(String(node.getAttribute("data-step-keep")), node);
        }
    });
    const waiting = parkedPlayer(root);
    if (waiting) {
        kept.set(String(waiting.dataset.stepKeep), waiting);
    }
    ["header", "body", "footer"].forEach((part) => {
        const source = template.content.querySelector(`[data-step-part="${part}"]`);
        const slot = root.querySelector(`[data-step-slot="${part}"]`);
        if (source && slot) {
            slot.replaceChildren(...Array.from(source.childNodes));
        }
    });
    kept.forEach((node, value) => keepNode(root, node, value));
    showStep(root, true);
    initComboboxAuto();
    restoreScroll(root, scrolled, LIST_SCROLLERS);
    openListAt(cueList(root), place);
    paintRows(root);
    syncStepMaster(root);
    if (stepAction() === "upload") {
        const preview = root.querySelector("[data-upload-preview]");
        if (preview instanceof HTMLElement && window.htmx) {
            const query = new URLSearchParams({source: String(preview.dataset.source || ""), video_id: String(preview.dataset.videoId || "")});
            void Promise.resolve(window.htmx.ajax("GET", "/partials/subtitles/preview?" + query, {source: preview, target: preview, swap: "innerHTML"}));
        }
    }
    parts.lost?.paintLostEdits(root);
    paintStep(root);
    paintOptions(root);
    parts.convert?.paintConvert(root);
    paintCover(root);
    const cuesAt = scrolled[cues];
    if (editModule !== null) {
        editModule.paintEdit(root, cuesAt);
    } else if (root.querySelector("[data-edit-table]") !== null) {
        void import("app/subtitle-step-edit").then((module) => {
            editModule = module;
            module.paintEdit(root, cuesAt);
        });
    }
    if (root.querySelector("[data-spelling-list]") !== null) {
        void import("app/subtitle-step-spelling").then((module) => {
            spellingModule = module;
            module.paintSpelling(root, cuesAt);
        });
    }
    paintSync(root);
    const labelCues = root.querySelector("[data-label-cues]");
    if (labelCues instanceof HTMLElement) {
        paintListRows(labelCues);
    }
    if (root.querySelector("[data-speech-panel]") !== null) {
        void import("app/subtitle-step-speech").then((module) => {
            speechModule = module;
            module.paintSpeech(root);
        });
    }
    syncFixPlayer(root);
    paintLayout(root);
    // The options panel shows its fields only once it is painted, so it scrolls back last.
    restoreScroll(root, scrolled, [OPTIONS_SCROLLER]);
    keepListAt(cueList(root), place);
    // The panels are shown again by now, and a hidden element cannot take the focus.
    if (focused instanceof HTMLElement && focused !== document.activeElement && focused.isConnected) {
        focused.focus({preventScroll: true});
    }
    releaseDetached();
}

/**
 * Puts an element that survives a redraw in the place of the one the server drew for it. A video whose
 * step has no place for it now waits while the step is still about a subtitle of it, and goes otherwise.
 *
 * @param {HTMLElement} root
 * @param {Element} node
 * @param {string} value its `data-step-keep`
 */
function keepNode(root, node, value) {
    const drawn = root.querySelector(`[data-step-slot] [data-step-keep="${CSS.escape(value)}"]`);
    if (drawn) {
        drawn.replaceWith(node);
        if (value.startsWith("player:")) {
            keepPlayer(node, drawn);
            dropParked(root);
        }
        return;
    }
    if (!value.startsWith("player:") || !(node instanceof HTMLElement)) {
        return;
    }
    const focus = String(root.querySelector("[data-step-slot] [data-step-focus]")?.getAttribute("data-step-focus"));
    if (/^\w+:(\d+):/.exec(focus)?.[1] === node.dataset.videoId) {
        parkPlayer(root, node);
    } else {
        dropParked(root);
    }
}

/**
 * Says in step 1's footer why step 2 could not be drawn, or in step 2's when it is showing.
 *
 * @param {HTMLElement} root
 * @param {string} html the error partial the server sent, if any
 */
function stepFailed(root, html) {
    const fallback = "Step 2 could not be loaded.";
    let text = "";
    // The kernel's guards, such as the CSRF check, answer with a JSON error, not a partial.
    try {
        text = extractErrorMessage(JSON.parse(html), fallback);
    } catch {
        text = new DOMParser().parseFromString(html, "text/html").body.textContent?.trim() || fallback;
    }
    if (root.classList.contains("is-step-2")) {
        stepNote(root, text, true);
        return;
    }
    endStep();
    setNote(text, true);
}

/** @param {HTMLElement} root @param {string} text @param {boolean} warn */
function stepNote(root, text, warn) {
    const note = root.querySelector("[data-step-slot=\"footer\"] .sm-foot-note");
    const label = note?.querySelector("[data-step-note]");
    if (note && label) {
        label.textContent = text;
        note.classList.toggle("is-warning", warn);
    }
}

/**
 * Launches the tasks of step 2, returns to step 1, and waits for the jobs.
 *
 * @param {HTMLElement} button
 */
async function applyStep(button) {
    const root = managerRoot();
    const action = stepAction();
    if (!root || action === "" || !(button instanceof HTMLButtonElement)) {
        return;
    }
    button.disabled = true;
    // What was typed in a cue's boxes, which Ctrl+S saves without leaving the box, is taken first.
    editModule?.takeTypedBeforeSave(root);
    spellingModule?.finishSpelling(root);
    /** @type {any} */
    let payload = null;
    let ok = false;
    let request = null;
    try {
        request = action === "upload"
            ? {...JSON.parse(String(root.querySelector("[data-upload-plan]")?.getAttribute("data-upload-plan") || "{}")), ...launchBoxes(root)}
            : {sources: applySources(), options: stepOptions(), ...launchBoxes(root), ...replacedStaged(root)};
    } catch {
        ok = false;
    }
    if (request !== null) {
        // Edit and Spelling change one list of cues, which Edit's tasks save.
        const response = await requestJson(`/ui/subtitles/apply/${encodeURIComponent(editsCues() ? "edit" : action)}`, {json: request});
        payload = response.data;
        ok = response.ok && payload?.ok === true;
    }
    if (!ok) {
        const note = extractErrorMessage(payload, "The tasks could not be started.");
        stepNote(root, note, true);
        button.disabled = false;
        const code = payload?.error?.code;
        if (code === "edits_do_not_fit" || code === "still_read" || (action === "upload" && code === "not_launched")) {
            // The step drawn again shows the edits apart, beside the subtitle as it is now, or says that
            // the new video is being read and draws itself again once it was. An upload shows its
            // subtitles under the names of the videos as they are now.
            await renderStep();
            if (code !== "edits_do_not_fit") {
                stepNote(root, note, true);
            }
        }
        return;
    }

    const routes = Array.isArray(payload?.data?.routes) ? payload.data.routes : [];
    const started = routes.filter((route) => route?.job);
    if (action === "upload") {
        releaseReceivedForUpload(started.flatMap((route) => Array.isArray(route.sources) ? route.sources : [])
            .map((key) => String(key).replace(/^received:/, "")));
    }
    if (action !== "upload") {
        started.filter((route) => action !== "trash" || route.kind === "embedded").forEach((route) => queueAffectedRowsForTask(String(route.task_key || ""), [], route.target_paths || [], String(route.job?.job_id || "")));
    }
    if (action === "trash") {
        started.filter((route) => route.kind !== "embedded").forEach((route) => trashJobs.add(String(route.job?.job_id ?? "")));
    }
    if (editsCues() || READ_COMPARED_ACTIONS.includes(action)) {
        started.forEach((route) => comparedJobs.add(String(route.job?.job_id ?? "")));
    }
    renameSources(payload?.data?.renamed);
    const unsaved = keepEdits(routes, changesAsText);
    // The file gets another text now, which the changes before the save do not fit.
    forgetCueLists();
    closeStep();
    const failed = routes.filter((route) => !route?.job);
    const refused = Array.isArray(payload?.data?.refused) ? payload.data.refused.length : 0;
    setNote(startedNote(started, failed, action === "upload" ? 0 : refused), failed.length > 0);
    if (unsaved > 0) {
        toast.warning(unsavedNote(unsaved));
    }
    watchJobs(started.map((route) => String(route.job?.job_id ?? "")));
}

/**
 * What a toast says once the runs of a save have left edits of a person unsaved.
 *
 * @param {number} subtitles how many subtitles
 * @returns {string}
 */
function unsavedNote(subtitles) {
    return `The edits of ${countText(subtitles, "subtitle", "subtitles")} were not saved, and Edit shows them again when you open it.`;
}

/**
 * The staged output the dialog was opened from, which the run Apply starts replaces once its new
 * output exists, or nothing when the dialog was opened anywhere else.
 *
 * @param {HTMLElement} root
 * @returns {{replaces_staged?: number[]}}
 */
export function replacedStaged(root) {
    const id = Number(root.dataset.replacesStaged || "0");
    return Number.isInteger(id) && id > 0 ? {replaces_staged: [id]} : {};
}

/**
 * What an Apply started, each task it could not start with the reason, and how many
 * subtitles it left out.
 *
 * @param {any[]} started
 * @param {any[]} failed
 * @param {number} refused
 * @returns {string}
 */
export function startedNote(started, failed, refused) {
    const label = (/** @type {any} */ route) => String(route?.task_label || route?.task_key || "");
    const parts = [started.length === 0 ? "No task was started."
        : `${joinNames(started.map(label))} ${started.length === 1 ? "is running, and the list updates when it finishes"
            : "are running, and the list updates when they finish"}.`];
    failed.forEach((route) => parts.push(`${label(route)} did not start${route?.error ? ": " + route.error : "."}`));
    if (refused > 0) {
        parts.push(`${countText(refused, "subtitle was", "subtitles were")} left out.`);
    }
    return parts.join(" ");
}

/**
 * Refreshes the tree once every job in `ids` reports that it is over. The Refresh button
 * does it at once, for a development server that has no hub to report.
 *
 * @param {string[]} ids
 */
function watchJobs(ids) {
    ids.filter((id) => id !== "" && id !== "0").forEach((id) => pendingJobs.add(id));
    showRefresh(pendingJobs.size > 0);
    if (watchingJobs || pendingJobs.size === 0) {
        return;
    }
    watchingJobs = true;
    // mercure.js redispatches every task message on the window, as drop-import.js reads it.
    document.defaultView?.addEventListener("task-progress-event", (event) => {
        let payload = /** @type {CustomEvent} */ (event).detail;
        if (typeof payload === "string") {
            try {
                payload = JSON.parse(payload);
            } catch {
                return;
            }
        }
        const id = String(payload?.task_job_id ?? "");
        if (!pendingJobs.has(id) || !TERMINAL_STATUSES.includes(String(payload?.status ?? ""))) {
            return;
        }
        jobEnded(id);
    });
    // A task that ended while live updates were down sent its end to nobody, so each one still
    // waited on is read once.
    document.body.addEventListener("live-updates-opened", () => {
        [...pendingJobs].forEach((id) => followJob(id, () => jobEnded(id)));
    });
}

/**
 * Forgets a job that has ended and, once none the dialog started still runs, refreshes the list
 * and says which files a Move to Trash run left because a program wrote them too recently.
 *
 * @param {string} id
 */
function jobEnded(id) {
    if (!pendingJobs.delete(id)) {
        return;
    }
    if (trashJobs.delete(id)) {
        endedTrashJobs.push(id);
    }
    if (comparedJobs.delete(id)) {
        endedComparedJobs.push(id);
    }
    if (pendingJobs.size === 0) {
        void refreshTree().then(() => reportTrashWaits()).then(() => reportChangedFiles());
    }
}

/**
 * Shows, as a warning in the note, what the ended Move to Trash runs say about the files they
 * left where they were because a program wrote them less than two minutes before, with the time
 * each can move. A run that left none says nothing, and the note stays as the refresh left it.
 */
async function reportTrashWaits() {
    const ids = endedTrashJobs.splice(0);
    const sentences = [];
    for (const id of ids) {
        const response = await requestJson(`/ui/subtitles/trash/waited?job=${encodeURIComponent(id)}`, {cache: "no-store"});
        const sentence = response.ok ? String(response.data?.data?.sentence ?? "") : "";
        if (sentence !== "") {
            sentences.push(sentence);
        }
    }
    if (sentences.length > 0) {
        setNote(sentences.join(" "), true);
    }
}

/**
 * Says in a warning toast which files the ended runs of Edit, Clean, and Fix left because another
 * program changed them after the dialog read them, so the person opens them again, and how many
 * subtitles of the Edit step keep edits a run did not save. A run that left none says nothing.
 */
async function reportChangedFiles() {
    const ids = endedComparedJobs.splice(0);
    const sentences = [];
    let unsaved = 0;
    for (const id of ids) {
        const response = await requestJson(`/ui/subtitles/changed?job=${encodeURIComponent(id)}`, {cache: "no-store"});
        const sentence = response.ok ? String(response.data?.data?.sentence ?? "") : "";
        if (sentence !== "") {
            sentences.push(sentence);
        }
        const saved = response.ok ? response.data?.data?.saved : null;
        unsaved += Array.isArray(saved) ? settleEdits(id, saved) : 0;
    }
    if (unsaved > 0) {
        sentences.push(unsavedNote(unsaved));
    }
    if (sentences.length > 0) {
        toast.warning(sentences.join(" "));
    }
}

/** Whether a task the dialog started still runs, which keeps the note in its running place. */
let noteRunning = false;

/** Whether the note follows a redraw of the New Subtitles strip, which is set up once. */
let followingStrip = false;

/**
 * Shows Refresh at the end of the note while a task the dialog started still runs, beside the
 * sentence that says what runs, and never on a row of its own. Opened from a New Subtitles row,
 * the note joins the end of the strip's blue callout above the strip's buttons, and elsewhere it
 * is a blue bar of its own. The button goes, and the note returns to its place, when the task ends.
 *
 * @param {boolean} on
 */
function showRefresh(on) {
    const root = managerRoot();
    const note = root?.querySelector("[data-subtitle-note]");
    if (!root || !(note instanceof HTMLElement)) {
        return;
    }
    noteRunning = on;
    const button = note.querySelector("[data-subtitle-refresh]");
    if (button instanceof HTMLElement) {
        button.hidden = !on;
    }
    placeNote(root, note, on);
    followStripRedraws();
}

/**
 * Puts the note where it belongs: at the end of the strip's callout or in a bar of its own while
 * a task runs, and back in its line of the footer when none does.
 *
 * @param {HTMLElement} root
 * @param {HTMLElement} note
 * @param {boolean} running
 */
function placeNote(root, note, running) {
    const callout = running ? root.querySelector("#new-subtitles-strip .ns-strip-callout.callout--info") : null;
    const own = running && callout === null;
    const warn = note.classList.contains("is-warning");
    note.classList.toggle("is-running", running);
    note.classList.toggle("is-in-callout", callout !== null);
    toggleCallout(note, own, {tone: warn ? "warning" : "info", small: true});
    root.querySelectorAll("#new-subtitles-strip .callout--centered").forEach((held) => held.classList.remove("callout--centered"));
    callout?.classList.add("callout--centered");
    const home = root.querySelector(".sm-foot-strip-note");
    if (callout) {
        callout.appendChild(note);
    } else if (home && note.parentElement !== home) {
        home.appendChild(note);
    }
}

/**
 * Keeps the note through a redraw of the New Subtitles strip while a task runs: it steps out of
 * the strip's callout before the strip is replaced, and joins the new callout afterwards.
 */
function followStripRedraws() {
    if (followingStrip) {
        return;
    }
    followingStrip = true;
    const stripOf = (/** @type {Event} */ event) => {
        const target = /** @type {CustomEvent} */ (event).detail?.target;
        return target instanceof HTMLElement && target.id === "new-subtitles-strip";
    };
    document.addEventListener("htmx:beforeSwap", (event) => {
        const root = managerRoot();
        const note = root?.querySelector("[data-subtitle-note]");
        if (noteRunning && stripOf(event) && root && note instanceof HTMLElement) {
            placeNote(root, note, false);
        }
    });
    document.addEventListener("htmx:afterSettle", () => {
        const root = managerRoot();
        const note = root?.querySelector("[data-subtitle-note]");
        if (noteRunning && root && note instanceof HTMLElement && !note.classList.contains("is-running")) {
            placeNote(root, note, true);
        }
    });
}

/**
 * Draws the tree again from the files as they are now, keeping the check marks that still exist, and
 * then loads the preview column of the focused subtitle again, so the cue list and the player
 * show the file as a step left it, or shows the column's hint when no subtitle is left. The column's player is kept for the same video, so the play
 * position stays.
 *
 * @returns {Promise<void>} settles once the tree and the preview are drawn again
 */
function refreshTree() {
    const root = managerRoot();
    const region = document.getElementById("subtitle-tree-region");
    showRefresh(false);
    if (!root || !region || !window.htmx) {
        return Promise.resolve();
    }
    // The scope can name a thousand files, which is too long for an address, so it is posted.
    const source = jsonBodySource();
    const values = {
        ...htmxValuesOf(new URLSearchParams(String(root.dataset.scope || ""))),
        ...(unsavedKeys().length > 0 ? {unsaved_keys: JSON.stringify(unsavedKeys())} : {}),
    };
    return Promise.resolve(window.htmx.ajax("POST", "/partials/subtitles/tree", {source, target: region, swap: "innerHTML", values}))
        .finally(() => source.remove())
        .then(() => {
            const renamed = region.querySelector("[data-renamed-keys]");
            if (renamed instanceof HTMLElement) {
                renameSources(JSON.parse(renamed.dataset.renamedKeys || "{}"));
            }
            // A subtitle that is gone hands the focus to the first one shown, which loads its own
            // preview, and when none is shown the column goes back to its hint.
            const key = focusedPreviewKey();
            if (key !== "") {
                loadPreview(key);
            } else if (root.querySelector(".sm-row-track.is-focused") === null) {
                emptyPreview();
            }
        })
        .then(() => clearNote())
        // The strip of the New Subtitles row the dialog opened from is drawn again after the tree,
        // so it says what the files hold now and shows no alert a step has answered, such as Ads
        // found after the cleaner ran.
        .then(() => drawStrip(root))
        .catch(() => setNote("The list could not be refreshed.", true));
}

/**
 * The row value a Label flag sets when its box is checked or unchecked. Forced and default are
 * one role, so checking one gives the role and unchecking it leaves neither.
 *
 * @param {string} flag @param {boolean} checked @returns {[string, string]}
 */
export function labelFlagValue(flag, checked) {
    if (flag === "forced" || flag === "default") {
        return ["role", checked ? flag : "none"];
    }
    return [flag, checked ? "on" : "off"];
}

/**
 * Selects a table row on a click, with Ctrl and Shift. A click on a
 * control inside the row is the control's.
 *
 * @param {MouseEvent} event
 */
function clickRow(event) {
    const target = event.target;
    if (!(target instanceof Element) || target.closest("button, input, select, a, label")) {
        return;
    }
    const row = target.closest("#subtitle-manager [data-step-row]");
    const root = managerRoot();
    // A Ctrl+click on a Mac is a right-click, which selects nothing.
    if (!(row instanceof HTMLElement) || !root || opensTheMenu(event)) {
        return;
    }
    const order = Array.from(root.querySelectorAll("[data-step-row]")).map((node) => String(/** @type {HTMLElement} */ (node).dataset.stepRow || ""));
    selectRow(String(row.dataset.stepRow || ""), {ctrl: addsToSelection(event), shift: event.shiftKey}, order);
    paintRows(root);
    // Upload previews the row picked, and Label lists its cues.
    if (stepAction() === "upload" || stepAction() === "name") {
        void renderStep();
    }
}

document.addEventListener("click", clickRow);
installLanguageField();

// A panel's own modules change the step's state and ask for it to be drawn again.
document.addEventListener(STEP_RENDER_EVENT, () => void renderStep());

// Received files.

/** @param {FileList | File[]} files */
function receive(files) {
    const list = Array.from(files);
    const root = managerRoot();
    if (list.length === 0 || !root) {
        return;
    }
    const detail = {files: list, handled: false};
    root.dispatchEvent(new CustomEvent("subtitles:received", {detail}));
    if (!detail.handled) {
        setNote("Receiving subtitle files is not available yet. Nothing was uploaded.", true);
    }
}

/** @param {DragEvent} event @returns {HTMLElement | null} */
function paneUnderDrag(event) {
    const types = Array.from(event.dataTransfer?.types ?? []);
    if (!types.includes("Files") || !(event.target instanceof Element)) {
        return null;
    }
    const pane = event.target.closest("#subtitle-manager .sm-tree-pane");
    return pane instanceof HTMLElement ? pane : null;
}

// The whole tree pane takes a drop, because a drop that misses the strip would make the
// browser open the file in place of the page.
/**
 * Marks the pane and its drop strip while files are dragged over the pane.
 *
 * @param {Element} pane
 * @param {boolean} on
 */
function markDragOver(pane, on) {
    pane.classList.toggle("is-drag-over", on);
    pane.querySelector("[data-subtitle-drop]")?.classList.toggle("is-drag-over", on);
}

document.addEventListener("dragover", (event) => {
    const pane = paneUnderDrag(event);
    if (!pane) {
        return;
    }
    event.preventDefault();
    if (event.dataTransfer) {
        event.dataTransfer.dropEffect = "copy";
    }
    markDragOver(pane, true);
});

document.addEventListener("dragleave", (event) => {
    const pane = paneUnderDrag(event);
    const next = event.relatedTarget;
    if (pane && !(next instanceof Node && pane.contains(next))) {
        markDragOver(pane, false);
    }
});

document.addEventListener("drop", (event) => {
    const pane = paneUnderDrag(event);
    if (!pane) {
        return;
    }
    event.preventDefault();
    markDragOver(pane, false);
    receive(event.dataTransfer?.files ?? []);
});

/**
 * Starts a newly opened modal: forgets the last one's check marks and follows this one's tree.
 *
 * @param {HTMLElement} root
 */
function mount(root) {
    forgetAudioPicks();
    forgetCueLists();
    foldedBeside = root.querySelector("[data-subtitle-body]")?.classList.contains("is-preview-collapsed") === true;
    fitPreviewToWidth();
    resetTree();
    endStep();
    stepSequence++;
    leaveTextBoxesOnEscape(root);
    root.addEventListener("subtitles:selection", (event) => {
        const detail = /** @type {CustomEvent<{rows: HTMLElement[], hidden: number}>} */ (event).detail;
        renderSelection(detail.rows, detail.hidden);
    });
    root.addEventListener("subtitles:focus", (event) => {
        loadPreview(/** @type {CustomEvent<{key: string}>} */ (event).detail.key);
    });
    root.addEventListener("subtitle-preview:toggle", (event) => {
        setPreviewCollapsed(/** @type {CustomEvent<{collapsed: boolean}>} */ (event).detail.collapsed === true);
    });
    // The folded column shows its rail until a loaded preview fills it.
    root.addEventListener("htmx:afterSwap", (event) => {
        const body = document.getElementById("subtitle-preview");
        if (body && event.target instanceof Node && body.contains(event.target)) {
            body.closest(".sm-preview")?.classList.toggle("has-preview", body.querySelector('[data-on-mount="subtitle-preview.mount"]') !== null);
        }
    });
    root.addEventListener("htmx:responseError", (event) => {
        const target = /** @type {CustomEvent<{target?: Element}>} */ (event).detail.target;
        if (target instanceof HTMLElement && target.id === "subtitle-preview") {
            previewFailed(target);
        }
    });
    // Opened by Review, every step that fixes one of the subtitle's alerts is marked in the bar.
    markAlertSteps(root);
    renderSelection([]);
    // Opened by Review, each tree row whose subtitle is already checked carries the Checked label.
    labelCheckedRows(root);
    // A Basic Sync button on New Subtitles names the speed that brings its subtitle back inside
    // the video, or the speed and the offset a timing comparison found, so the dialog opens Basic
    // Sync with them once the tree, which arrives in a request of its own, has checked the
    // subtitle it opened on.
    const speed = root.dataset.openSpeed || "";
    if (speed !== "") {
        const offset = Number(root.dataset.openOffset ?? "");
        const values = root.dataset.openOffset !== undefined && Number.isFinite(offset) ? {[SPEED]: speed, [OFFSET]: Math.trunc(offset)} : {[SPEED]: speed};
        root.addEventListener("subtitles:opened", () => openStep("sync", values), {once: true});
    } else if (root.dataset.openStep) {
        // A click on another alert of New Subtitles opens the step that fixes what it found, and
        // Text errors opens Fix with only the options that repair a text error.
        const step = root.dataset.openStep;
        const options = stepOptionsOf(root.dataset.openOptions);
        root.addEventListener("subtitles:opened", () => void openStepAsking(step, options, labelRowsOf(root.dataset.openLabelValues, root)), {once: true});
    }
}

/**
 * The options a step opens with, read from the JSON an alert of New Subtitles carries, or none
 * when it carries none or JSON that holds no object.
 *
 * @param {string | undefined} json
 * @returns {Record<string, unknown>}
 */
export function stepOptionsOf(json) {
    if (!json) {
        return {};
    }
    try {
        const options = JSON.parse(json);
        return options !== null && typeof options === "object" && !Array.isArray(options) ? options : {};
    } catch {
        return {};
    }
}

/**
 * Opens the step that an alert of the New Subtitles strip names on the checked subtitle, with the
 * Basic Sync speed and offset the alert carries, when it carries them, and with the options
 * Text errors opens Fix with.
 *
 * @param {HTMLElement} element
 */
function openStepFromAlert(element) {
    const step = String(element.dataset.step || "");
    /** @type {Record<string, unknown>} */
    const values = stepOptionsOf(element.dataset.stepOptions);
    if (step === "sync" && element.dataset.speed) {
        values[SPEED] = element.dataset.speed;
    }
    const offset = Number(element.dataset.offset ?? "");
    if (step === "sync" && element.dataset.offset !== undefined && Number.isFinite(offset)) {
        values[SPEED] ??= "none";
        values[OFFSET] = Math.trunc(offset);
    }
    void openStepAsking(step, values, labelRowsOf(element.dataset.labelValues));
}

/**
 * Opens Basic Sync on the checked subtitle with the speed and the offset that a New Subtitles
 * strip's Basic Sync button names, which the row's timing comparison found.
 *
 * @param {HTMLElement} element
 */
function openSyncFromStrip(element) {
    const offset = Number(element.dataset.offset ?? "");
    openStep("sync", {[SPEED]: element.dataset.speed || "none", [OFFSET]: Number.isFinite(offset) ? Math.trunc(offset) : 0});
}

registerActions({
    "subtitles.mount": (element) => mount(element),
    "subtitles.open-sync": (element) => openSyncFromStrip(element),
    "subtitles.open-step": (element) => openStepFromAlert(element),
    "subtitles.clear": () => clearSelection(),
    "subtitles.toggle-preview": () => {
        setPreviewCollapsed(!managerRoot()?.querySelector("[data-subtitle-body]")?.classList.contains("is-preview-collapsed"));
    },
    "subtitles.open-bar-more": (element) => toggleMenu(element),
    "subtitles.run-action": (element) => {
        if (element.closest(".sm-menu")) {
            closeMenu(false);
        }
        if (element.dataset.stepReady !== "1") {
            setNote(`${element.dataset.label || "This action"} is not available yet. Nothing was changed.`, true);
            return;
        }
        void openStepAsking(String(element.dataset.subtitleAction || ""));
    },
    "subtitles.review-upload": () => openUploadStep(),
    "subtitles.switch-step": (element) => {
        const to = element.dataset.step === "spelling" ? "spelling" : "edit";
        const key = String(managerRoot()?.querySelector("[data-step-slot] [data-edit-cues]")?.getAttribute("data-key") ?? "");
        const index = to === "spelling" ? editModule?.currentEditCue(key) : spellingModule?.currentSpellingCue(key);
        switchStep(to, index === null || index === undefined ? null : {key, index});
        void renderStep();
    },
    "subtitles.back": () => void leaveStepAsking(closeStep),
    "subtitles.apply": (element) => void applyStep(element),
    "subtitles.refresh": () => refreshTree(),
    "subtitles.step-include": (element) => {
        if (element instanceof HTMLInputElement) {
            setIncluded(element.value, element.checked);
            void renderStep();
        }
    },
    "subtitles.step-master": (element) => {
        if (!(element instanceof HTMLInputElement)) {
            return;
        }
        const root = managerRoot();
        shownStepBoxes(root ?? document).forEach((box) => setIncluded(box.value, element.checked));
        void renderStep();
    },
    "subtitles.step-value": (element) => {
        setValue(String(element.dataset.field || ""), String(element.dataset.value || ""));
        void renderStep();
    },
    "subtitles.step-combo": (element, event) => {
        const value = event?.target instanceof HTMLInputElement ? event.target.value : "";
        if (value !== "mixed" && element.contains(/** @type {Node} */ (event?.target))) {
            setValue(String(element.dataset.field || ""), value);
            void renderStep();
        }
    },
    "subtitles.label-flag": (element) => {
        const row = element.closest("[data-step-row]");
        if (!(row instanceof HTMLElement) || !(element instanceof HTMLInputElement)) {
            return;
        }
        const [field, value] = labelFlagValue(String(element.dataset.labelFlag || ""), element.checked);
        setRowValue(String(row.dataset.stepRow || ""), field, value);
        void renderStep();
    },
    "subtitles.label-field": (element) => {
        const row = element.closest("[data-step-row]");
        if (!(row instanceof HTMLElement) || !(element instanceof HTMLInputElement)) {
            return;
        }
        const field = String(element.dataset.labelField || "");
        const value = element.value.trim();
        if (field === "language") {
            const code = value.toLowerCase();
            const valid = code === "" || /^[a-z]{2}$/.test(code);
            element.classList.toggle("is-invalid", !valid);
            if (!valid) {
                setNote("A language is a two-letter code, such as en.", true);
                return;
            }
            setRowValue(String(row.dataset.stepRow || ""), "language", code);
        } else {
            setRowValue(String(row.dataset.stepRow || ""), "title", value);
        }
        void renderStep();
    },
    "subtitles.step-conflict": (element) => {
        const row = element.closest("[data-step-row]");
        if (row instanceof HTMLElement) {
            setRowValue(String(row.dataset.stepRow || ""), "on_conflict", String(element.dataset.value || ""));
            void renderStep();
        }
    },
    "subtitles.upload-row-select": (element) => {
        const row = element.closest("[data-step-row]");
        const value = getComboboxFromElement(element)?.getValue();
        if (row instanceof HTMLElement && typeof value === "string") {
            setRowValue(String(row.dataset.stepRow || ""), String(element.dataset.field || ""), value);
            void renderStep();
        }
    },
    "subtitles.received": (element) => {
        if (element instanceof HTMLInputElement && element.files) {
            receive(element.files);
            element.value = "";
        }
    },
});
