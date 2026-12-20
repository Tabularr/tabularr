/**
 * Step 2 of Edit Subtitles: which subtitles the action takes, each one's values, and the
 * rows selected in the panel's table.
 *
 * The server draws step 2 from this state, and this module owns only what a partial cannot:
 * row selection with click, Ctrl-click and Shift-click, and the values each row holds. A
 * bulk control sets the selected rows, or every row when none is selected. A
 * subtitle unchecked on the left leaves the action and its row leaves the table.
 *
 * An action with a preview also keeps its run options, the subtitle the preview shows, each
 * subtitle's Keep and Remove choices, the cues a person edited, the changes of Fix a person
 * left out, and the fingerprint each preview read. Both requests
 * send them, because the router's refusals depend on the options and a file changed after
 * its preview is refused.
 */
import {formatCount} from "app/count-formatter";
import {getComboboxFromElement} from "app/combobox";
import {confirmDialog} from "app/confirm";
import {hasLayerWithin, pushLayer} from "app/escape-layers";

/**
 * The values of a Label row, as `SubtitleNameChange` reads them. `title` is null to keep it.
 *
 * @typedef {{language: string, role: string, sdh: string, ad: string, commentary: string, original: string, title: string | null, file_name: string, on_conflict: string}} NameValues
 */

/** @type {Readonly<NameValues>} */
export const NAME_DEFAULTS = Object.freeze({language: "", role: "keep", sdh: "keep", ad: "keep", commentary: "keep", original: "keep", title: null, file_name: "video", on_conflict: "skip"});
/** The values of an Upload row. A taken name starts with no choice. */
export const UPLOAD_DEFAULTS = Object.freeze({language: "", type: "full", on_conflict: "", convert_to_srt: true});

const step = {
    action: "",
    /** @type {string[]} */
    keys: [],
    /** @type {Set<string>} */
    excluded: new Set(),
    /** @type {Set<string>} */
    selected: new Set(),
    anchor: "",
    /** @type {Map<string, Record<string, string | boolean | null>>} */
    values: new Map(),
    /** @type {Record<string, unknown>} the run options the user set */
    options: {},
    preset: "",
    focus: "",
    /** @type {Map<string, Record<string, "keep" | "remove">>} */
    choices: new Map(),
    /** @type {Map<string, Record<string, string>>} the text a person wrote for each cue, by identity */
    edits: new Map(),
    /** @type {Map<string, string[][]>} the changes a person left out, each by its cues' identities */
    undone: new Map(),
    /** @type {Map<string, EditedCue[]>} the whole cue list a person left in the Edit step */
    cues: new Map(),
    /** @type {Map<string, string>} the text of each subtitle whose cues the Edit step holds */
    held: new Map(),
    /** @type {Map<string, {reason: string, text: string}>} the edits whose file changed under them, as text to copy */
    lost: new Map(),
    /** @type {Map<string, Fingerprint>} */
    fingerprints: new Map(),
    /** @type {Map<string, string>} */
    previewRefused: new Map(),
    /** @type {Map<string, Record<string, unknown>>} */
    received: new Map(),
    focused: "",
};

/**
 * Starts step 2 of `action` on the checked subtitles, with every value at its default.
 *
 * @param {string} action
 * @param {string[]} keys
 */
export function beginStep(action, keys) {
    step.action = action;
    step.keys = [...keys];
    step.excluded.clear();
    step.selected.clear();
    step.anchor = "";
    step.values.clear();
    step.options = {};
    step.preset = "";
    step.focus = "";
    step.choices.clear();
    step.edits.clear();
    step.undone.clear();
    step.cues.clear();
    step.held.clear();
    step.lost.clear();
    restored.clear();
    step.fingerprints.clear();
    step.previewRefused.clear();
    step.received.clear();
    step.focused = "";
}

/** Starts Upload on the received files, including those still needing a video. */
export function beginUploadStep(files) {
    const keys = files.map((file) => `received:${String(file.id || "")}`);
    beginStep("upload", keys);
    files.forEach((file, index) => {
        const key = keys[index];
        step.received.set(key, file);
        step.values.set(key, {
            language: String(file.name_language || (file.text_language_reliable ? file.text_language || "" : "")),
            type: file.forced ? "forced" : file.hearing_impaired ? "sdh" : "full",
            on_conflict: "",
            convert_to_srt: String(file.name || "").toLowerCase().match(/\.(ass|ssa|vtt)$/) !== null,
        });
    });
    step.focused = keys.find((key) => Number(step.received.get(key)?.video_id) > 0) || "";
}

/** The event that asks the modal to draw step 2 again, which `app/subtitle-manager` answers. */
export const STEP_RENDER_EVENT = "subtitles:step-render";

/** Asks the modal to draw step 2 again from this state. */
export function requestStepRender() {
    document.dispatchEvent(new CustomEvent(STEP_RENDER_EVENT));
}

/**
 * The cue lists of the Edit step that a save was asked for, until its run has written them, by the
 * subtitle. `job` is the run that writes the list, or empty once no run will.
 *
 * @type {Map<string, {job: string, cues: EditedCue[], fingerprint: Fingerprint | undefined, text: string}>}
 */
const asked = new Map();

/**
 * Keeps every cue list the Edit step holds while its run saves it, so a run that fails, is stopped,
 * or leaves a file loses no edit. A list whose run never started is kept from the start.
 *
 * @param {{kind?: string, sources?: string[], job?: {job_id?: unknown} | null}[]} routes what the Apply answered
 * @param {((key: string) => string) | null} [textOf] what a person changed in a list, as text
 * @returns {number} how many lists no run saves
 */
export function keepEdits(routes, textOf = null) {
    let unsaved = 0;
    step.cues.forEach((cues, key) => {
        const job = String(routes.find((route) => route.job && route.sources?.includes(key))?.job?.job_id ?? "");
        asked.set(key, {job, cues: [...cues], fingerprint: step.fingerprints.get(key), text: textOf?.(key) ?? ""});
        unsaved += job === "" ? 1 : 0;
    });
    return unsaved;
}

/**
 * Forgets the cue lists a run that has ended saved, and keeps every other one it was asked to save.
 * A run that wrote as many files as it was given saved them all, and else a track counts as saved
 * with its video and a file with its own path.
 *
 * @param {string} job
 * @param {{id: number, path: string}[]} saved the files the run wrote
 * @returns {number} how many lists the run did not save
 */
export function settleEdits(job, saved) {
    const keys = Array.from(asked.keys()).filter((key) => asked.get(key)?.job === job);
    const fileOf = (/** @type {string} */ key) => /^external:\d+:(.*)$/s.exec(key)?.[1] ?? /^\D+(\d+):/.exec(key)?.[1] ?? "";
    const isWhole = new Set(keys.map(fileOf)).size <= saved.length;
    const written = new Set(saved.flatMap((file) => [String(file.id), file.path]));
    const left = keys.filter((key) => !isWhole && !written.has(fileOf(key)));
    keys.filter((key) => !left.includes(key)).forEach((key) => asked.delete(key));
    left.forEach((key) => Object.assign(asked.get(key) ?? {}, {job: ""}));
    return left.length;
}

/**
 * Puts the cue lists no run saved back into an Edit step that was just opened.
 *
 * @returns {number} how many subtitles got their edits back
 */
export function restoreEdits() {
    const back = step.keys.filter((key) => asked.get(key)?.job === "");
    back.forEach((key) => {
        const kept = asked.get(key);
        asked.delete(key);
        setCues(key, kept?.cues ?? null);
        if (kept?.fingerprint) {
            setFingerprint(key, kept.fingerprint);
        }
        restored.set(key, kept?.text ?? "");
    });
    return back.length;
}

/** @type {Map<string, string>} what a person changed in each list that came back, for one whose file changed since */
const restored = new Map();

/** @returns {string[]} the subtitles whose edits no run saved */
export function unsavedKeys() {
    return Array.from(asked.keys()).filter((key) => asked.get(key)?.job === "");
}

/** @type {((renamed: Record<string, string>) => void)[]} */
const renamers = [];

/**
 * Has `rename` move what a module keeps for a subtitle to the key the subtitle has now.
 *
 * @param {(renamed: Record<string, string>) => void} rename
 */
export function whenRenamed(rename) {
    renamers.push(rename);
}

/**
 * Goes on with each subtitle under the key it has now, because a run that writes a video again gives it
 * and its subtitles new ones: in the step, in the edits no run saved, and in what every module keeps.
 *
 * @param {Record<string, string> | undefined} renamed the new key of each old one
 */
export function renameSources(renamed) {
    if (!renamed || Object.keys(renamed).length === 0) {
        return;
    }
    const now = (/** @type {string} */ key) => renamed[key] ?? key;
    step.keys = [...new Set(step.keys.map(now))];
    [step.anchor, step.focus, step.focused] = [now(step.anchor), now(step.focus), now(step.focused)];
    [step.excluded, step.selected].forEach((keys) => {
        const all = [...keys];
        keys.clear();
        all.forEach((key) => keys.add(now(key)));
    });
    [step.values, step.choices, step.edits, step.undone, step.cues, step.held, step.lost, step.fingerprints, step.previewRefused, asked, restored]
        .forEach((kept) => renameKeysOf(/** @type {Map<string, unknown>} */ (kept), renamed));
    renamers.forEach((rename) => rename(renamed));
}

/**
 * Moves each value of a map to the key its subtitle has now.
 *
 * @param {Map<string, unknown>} kept
 * @param {Record<string, string>} renamed
 */
export function renameKeysOf(kept, renamed) {
    Object.entries(renamed).forEach(([was, now]) => {
        if (was !== now && kept.has(was)) {
            kept.set(now, kept.get(was));
            kept.delete(was);
        }
    });
}

/**
 * Takes a subtitle's edits out of the step, because its file changed under them, and keeps what they
 * wrote to copy. With no reason it forgets them.
 *
 * @param {string} key
 * @param {string | null} reason
 * @param {string} [text]
 */
export function loseEdits(key, reason, text = "") {
    if (reason === null) {
        step.lost.delete(key);
        return;
    }
    const wrote = text || restored.get(key) || "";
    restored.delete(key);
    [step.cues, step.edits, step.choices, step.undone, step.held, step.fingerprints].forEach((map) => map.delete(key));
    if (wrote !== "") {
        step.lost.set(key, {reason, text: wrote});
    }
}

/** @returns {{key: string, reason: string, text: string}[]} */
export function lostEdits() {
    return Array.from(step.lost, ([key, lost]) => ({key, ...lost}));
}

/** @returns {string} the action step 2 shows, or an empty string outside step 2 */
export function stepAction() {
    return step.action;
}

/** Leaves step 2. */
export function endStep() {
    beginStep("", []);
}

/** @param {string} key @returns {NameValues} */
export function valuesOf(key) {
    return /** @type {NameValues} */ (step.values.get(key) ?? {...NAME_DEFAULTS});
}

/** @param {string} key */
export function uploadValuesOf(key) {
    return step.values.get(key) ?? {...UPLOAD_DEFAULTS};
}

/** @returns {string} */
export function focusedRow() {
    return step.focused;
}

/** @returns {string[]} the subtitles the action takes, in the tree's order */
export function includedKeys() {
    return step.keys.filter((key) => !step.excluded.has(key));
}

/**
 * Checks or unchecks a subtitle on the left. An unchecked one also leaves the selection.
 *
 * @param {string} key
 * @param {boolean} included
 */
export function setIncluded(key, included) {
    if (included) {
        step.excluded.delete(key);
    } else {
        step.excluded.add(key);
        step.selected.delete(key);
    }
}

/**
 * The rows a bulk control sets: the selected ones, or every row when none is selected.
 *
 * @returns {string[]}
 */
export function targetKeys() {
    const selected = includedKeys().filter((key) => step.selected.has(key));
    return selected.length > 0 ? selected : includedKeys();
}

/**
 * Sets one value on the rows a bulk control sets.
 *
 * @param {string} field
 * @param {string} value
 * @returns {number} how many rows changed
 */
export function setValue(field, value) {
    const keys = targetKeys();
    keys.forEach((key) => setRowValue(key, field, value));
    return keys.length;
}

/**
 * Sets one value on one row.
 *
 * @param {string} key
 * @param {string} field
 * @param {string | null} value
 */
export function setRowValue(key, field, value) {
    const defaults = step.action === "upload" ? UPLOAD_DEFAULTS : NAME_DEFAULTS;
    if (!(field in defaults)) {
        return;
    }
    step.values.set(key, {...(step.values.get(key) ?? defaults), [field]: value});
}

/**
 * Selects a row as a click with these modifier keys does: a plain click selects that row
 * alone, or clears it when it was the only one, Ctrl-click adds or removes it, and
 * Shift-click selects the rows between the last clicked row and it.
 *
 * @param {string} key
 * @param {{ctrl?: boolean, shift?: boolean}} modifiers
 * @param {string[]} order the table's rows, top to bottom
 */
export function selectRow(key, modifiers, order) {
    step.focused = key;
    step.anchor = clickSelection(step.selected, step.anchor, key, modifiers, order);
}

/**
 * Changes a selection as a click on a row with these modifier keys does, which is the one rule
 * every table of Edit Subtitles selects by: a plain click selects that row alone, or clears it
 * when it was the only one, Ctrl-click adds or removes it, and Shift-click selects the rows
 * between the last clicked row and it, added to the selection when Ctrl is held too.
 *
 * @template T
 * @param {Set<T>} selected the selection, changed in place
 * @param {T} anchor the last row clicked without Shift, or a value no row has
 * @param {T} key the row clicked
 * @param {{ctrl?: boolean, shift?: boolean}} modifiers
 * @param {T[]} order the table's rows, top to bottom
 * @returns {T} the row a later Shift-click selects from
 */
export function clickSelection(selected, anchor, key, modifiers, order) {
    if (modifiers.shift && order.includes(anchor)) {
        const from = order.indexOf(anchor);
        const to = order.indexOf(key);
        const [low, high] = from < to ? [from, to] : [to, from];
        if (!modifiers.ctrl) {
            selected.clear();
        }
        order.slice(low, high + 1).forEach((rowKey) => selected.add(rowKey));
        return anchor;
    }
    if (modifiers.ctrl) {
        if (selected.has(key)) {
            selected.delete(key);
        } else {
            selected.add(key);
        }
    } else if (selected.size === 1 && selected.has(key)) {
        selected.clear();
    } else {
        selected.clear();
        selected.add(key);
    }
    return key;
}

/** Clears the table's selection. */
export function clearRowSelection() {
    step.selected.clear();
    step.anchor = "";
}

/** @param {string} key @returns {boolean} */
export function isRowSelected(key) {
    return step.selected.has(key);
}

/**
 * Sets one run option, or clears it back to the task's default with `undefined`. A value
 * set by hand leaves the preset the options came from.
 *
 * @param {string} key
 * @param {unknown} value
 */
export function setOption(key, value) {
    if (value === undefined) {
        delete step.options[key];
    } else {
        step.options[key] = value;
    }
    step.preset = "";
    step.previewRefused.clear();
}

/**
 * Replaces the run options with a preset's values, or with none for the defaults.
 *
 * @param {string} preset the preset's id, or an empty string for the defaults
 * @param {Record<string, unknown>} values
 */
export function usePreset(preset, values) {
    // The conversion to MKV that the person agreed to stays, because it is no choice of the preset.
    const agreed = step.options.convert_only_needed ? {convert_to_mkv: true, convert_only_needed: true} : {};
    step.options = {...values, ...agreed};
    step.preset = preset;
    step.previewRefused.clear();
}

/** Records a refusal found by the Fix preview. */
export function setPreviewRefused(key, reason) {
    if (reason === "") {
        step.previewRefused.delete(key);
    } else {
        step.previewRefused.set(key, reason);
    }
}

/** Clears Fix preview refusals before every selected subtitle is analyzed again. */
export function clearPreviewRefusals() {
    step.previewRefused.clear();
}

/** @returns {Record<string, unknown>} */
export function stepOptions() {
    return {...step.options};
}

/**
 * Previews `key` next. The server keeps the focus on it while the action processes it.
 *
 * @param {string} key
 */
export function setFocus(key) {
    step.focus = key;
}

/** @returns {string} */
export function focusKey() {
    return step.focus;
}

/**
 * Sets the Keep or Remove choice of one cue of a subtitle, or clears it with an empty string.
 *
 * @param {string} key
 * @param {string} identity the cue's identity, as the preview names it
 * @param {string} choice `keep`, `remove` or an empty string
 */
export function setChoice(key, identity, choice) {
    const choices = {...(step.choices.get(key) ?? {})};
    if (choice === "keep" || choice === "remove") {
        choices[identity] = choice;
    } else {
        delete choices[identity];
    }
    if (Object.keys(choices).length === 0) {
        step.choices.delete(key);
    } else {
        step.choices.set(key, choices);
    }
}

/** @param {string} key Clears every choice and edit of one subtitle. */
export function clearChoices(key) {
    step.choices.delete(key);
    step.edits.delete(key);
    step.undone.delete(key);
}

/**
 * Sets the text a person wrote for one cue of a subtitle, or gives the cue back to the run with
 * an empty string.
 *
 * @param {string} key
 * @param {string} identity the cue's identity, as the preview names it
 * @param {string} text
 */
export function setEdit(key, identity, text) {
    const edits = {...(step.edits.get(key) ?? {})};
    if (text.trim() !== "") {
        edits[identity] = text;
    } else {
        delete edits[identity];
    }
    if (Object.keys(edits).length === 0) {
        step.edits.delete(key);
    } else {
        step.edits.set(key, edits);
    }
}

/**
 * Leaves out one change of Fix, named by the identities of the cues it took, or brings it back.
 *
 * @param {string} key
 * @param {string[]} identities
 * @param {boolean} leftOut
 */
export function setUndone(key, identities, leftOut) {
    const named = new Set(identities);
    const kept = (step.undone.get(key) ?? []).filter((change) => !change.some((identity) => named.has(identity)));
    if (leftOut && identities.length > 0) {
        kept.push([...identities]);
    }
    if (kept.length === 0) {
        step.undone.delete(key);
    } else {
        step.undone.set(key, kept);
    }
}

/**
 * One cue as the Edit step leaves it: its start and end in milliseconds, its text, and the key of
 * the cue of the file it came from, or an empty string for a cue the person inserted. A cue is never
 * changed in place, because the lists, the undo history, and the rows of the Edit step share it: a
 * change puts a new cue in its place.
 *
 * @typedef {{start: number, end: number, text: string, from: string}} EditedCue
 */

/**
 * Sets the whole cue list a person left in the Edit step for one subtitle, or forgets it with null
 * when the list is the file's own again.
 *
 * @param {string} key
 * @param {EditedCue[] | null} cues
 */
export function setCues(key, cues) {
    if (cues === null) {
        step.cues.delete(key);
    } else {
        step.cues.set(key, [...cues]);
    }
}

/** @param {string} key @returns {EditedCue[] | null} the cue list a person left for one subtitle, or null for the file's own */
export function cuesOf(key) {
    const cues = step.cues.get(key);
    return cues ? [...cues] : null;
}

/**
 * Notes that the page holds the cues of this subtitle, so the server leaves them out when it draws the
 * Edit step again and the subtitle still has the text they were read from.
 *
 * @param {string} key
 */
export function setHeld(key) {
    const text = step.fingerprints.get(key)?.text;
    if (text) {
        step.held.set(key, text);
    } else {
        step.held.delete(key);
    }
}

/**
 * Whether step 2 holds a change a person made and has not saved: a Keep or Remove choice, a cue
 * edited with its pencil, a change of Fix left out with Undo, the cues of the Edit step, or edits whose
 * file changed under them.
 *
 * @returns {boolean}
 */
export function hasUnsavedEdits() {
    return step.action !== "" && (step.choices.size + step.edits.size + step.undone.size + step.cues.size + step.lost.size) > 0;
}

/**
 * Asks before the dialog closes on a step that holds unsaved edits, and answers whether it may
 * close. A step with nothing unsaved closes at once. Keep Editing gives the focus back to where
 * it was, as every confirmation does.
 *
 * @returns {Promise<boolean>}
 */
export async function discardEditsBeforeClose() {
    if (!hasUnsavedEdits()) {
        return true;
    }
    return Boolean(await confirmDialog({
        title: "Discard your edits?",
        message: "Closing Edit Subtitles discards the edits you have not saved.",
        variant: "warning",
        okLabel: "Discard Edits",
        cancelLabel: "Keep Editing",
        initialFocus: "cancel",
    }));
}

/**
 * Leaves step 2 for the list with `leave`, at once when the step holds nothing unsaved, and else
 * only once the person chose Discard Edits, because Back drops the edits as closing does.
 *
 * @param {() => unknown} leave
 * @returns {Promise<void>}
 */
export async function leaveStepAsking(leave) {
    if (!hasUnsavedEdits()) {
        leave();
        return;
    }
    const discard = await confirmDialog({
        title: "Discard your edits?",
        message: "Going back discards the edits you have not saved.",
        variant: "warning",
        okLabel: "Discard Edits",
        cancelLabel: "Keep Editing",
        initialFocus: "cancel",
    });
    if (discard) {
        leave();
    }
}

/** The text boxes a press of Escape leaves rather than closing the dialog. */
const TEXT_BOX = 'textarea, input:not([type]), input[type="text"], input[type="search"], input[type="number"]';

/**
 * Makes Escape in a text box of the dialog leave the box, so it never closes the dialog. A cue's
 * box of the Edit step puts back what it held and hands the focus to the cue's play button, and
 * any other box keeps what was typed and hands the focus to the dialog. A box inside a surface
 * that has a layer of its own, such as the pencil's editor, is left to that layer.
 *
 * @param {HTMLElement} root the dialog
 */
export function leaveTextBoxesOnEscape(root) {
    if (root.dataset.escapeLeavesBoxes === "1") {
        return;
    }
    root.dataset.escapeLeavesBoxes = "1";
    /** @type {{release: () => void} | null} */
    let layer = null;
    root.addEventListener("focusin", (event) => {
        const box = event.target;
        layer?.release();
        layer = null;
        if (!(box instanceof HTMLElement) || !box.matches(TEXT_BOX) || hasLayerWithin(root, box)) {
            return;
        }
        layer = pushLayer({element: box, dismiss: () => {
            layer?.release();
            layer = null;
            leaveBox(root, box);
        }});
    });
    root.addEventListener("focusout", (event) => {
        if (event.target instanceof HTMLElement && event.target.matches(TEXT_BOX)) {
            layer?.release();
            layer = null;
        }
    });
}

/**
 * @param {HTMLElement} root
 * @param {HTMLElement} box
 */
function leaveBox(root, box) {
    const row = box.closest("[data-edit-row]");
    if (row && (box instanceof HTMLInputElement || box instanceof HTMLTextAreaElement) && box.dataset.editField) {
        box.value = box.defaultValue;
        // The row's measures and the text's direction follow what the box holds.
        box.dispatchEvent(new Event("input", {bubbles: true}));
        const play = row.querySelector(".sm-edit-play");
        if (play instanceof HTMLElement) {
            play.focus();
            return;
        }
    }
    if (!root.hasAttribute("tabindex")) {
        root.setAttribute("tabindex", "-1");
    }
    root.focus({preventScroll: true});
}

/** @param {string} key @returns {Record<string, string>} the cues of one subtitle a person edited */
export function editsOf(key) {
    return {...(step.edits.get(key) ?? {})};
}

/**
 * When the file a preview read was written, how large it is, and which text it holds.
 *
 * @typedef {{size: number, mtime: number, text?: string}} Fingerprint
 */

/**
 * Records the fingerprint a preview read, which the Apply sends so a later change is refused.
 *
 * @param {string} key
 * @param {Fingerprint} fingerprint
 */
export function setFingerprint(key, {size, mtime, text}) {
    step.fingerprints.set(key, {size: Number(size), mtime: Number(mtime), ...(text ? {text: String(text)} : {})});
}

/**
 * What the Apply sends for each subtitle it takes.
 *
 * @returns {Array<StepSource>}
 */
export function applySources() {
    return includedKeys().filter((key) => step.action !== "fix" || !step.previewRefused.has(key)).map((key) => sourceOf(key));
}

/**
 * The step 2 request: every listed subtitle with its values, the unchecked and selected
 * ones, for Label the row whose cues it lists, and for a previewed action the options, the
 * preset and the focus.
 *
 * @returns {{sources: Array<StepSource>, excluded: string[], selected: string[], options?: Record<string, unknown>, preset?: string, focus?: string, held_cues?: Record<string, string>}}
 */
export function stepRequest() {
    if (step.action === "upload") {
        return {
            received: step.keys.map((key) => ({...step.received.get(key), values: uploadValuesOf(key)})),
            excluded: step.keys.filter((key) => step.excluded.has(key)),
            selected: step.keys.filter((key) => step.selected.has(key)),
            focused: step.focused,
        };
    }
    const request = {
        sources: step.keys.map((key) => sourceOf(key)),
        excluded: step.keys.filter((key) => step.excluded.has(key)),
        selected: step.keys.filter((key) => step.selected.has(key)),
    };
    if (step.action === "name") {
        // Label lists the cues of the row a person picked last, and its one option is the
        // conversion to MKV that the person agreed to.
        return {...request, focus: step.focused, ...(Object.keys(step.options).length === 0 ? {} : {options: stepOptions()})};
    }
    const preview = {...request, options: stepOptions(), preset: step.preset, focus: step.focus};
    if (step.action === "edit") {
        return {...preview, sources: request.sources.map(summaryOf), held_cues: Object.fromEntries(step.held)};
    }
    return step.action === "fix" ? {...preview, preview_refused: Object.fromEntries(step.previewRefused)} : preview;
}

/**
 * An edited subtitle as the request for step 2 names it. Step 2 only shows whether a person edited it
 * and whether a cue with text is left, so one such cue stands for a list of thousands. The Apply sends
 * the whole list.
 *
 * @param {StepSource} source
 * @returns {StepSource}
 */
function summaryOf(source) {
    const left = source.cues?.find((cue) => cue.text.trim() !== "");
    return left ? {...source, cues: [left]} : source;
}

/**
 * One subtitle as a request names it.
 *
 * @typedef {{key: string, name?: NameValues, fingerprint?: Fingerprint, line_overrides?: Record<string, "keep" | "remove">, cue_edits?: Record<string, string>, undone_changes?: string[][], cues?: EditedCue[]}} StepSource
 */

/** @param {string} key @returns {StepSource} */
function sourceOf(key) {
    if (step.action === "name") {
        return {key, name: valuesOf(key)};
    }
    /** @type {StepSource} */
    const source = {key};
    const fingerprint = step.fingerprints.get(key);
    if (fingerprint) {
        source.fingerprint = fingerprint;
    }
    const choices = step.choices.get(key);
    if (choices) {
        source.line_overrides = {...choices};
    }
    const edits = step.edits.get(key);
    if (edits) {
        source.cue_edits = {...edits};
    }
    const undone = step.undone.get(key);
    if (undone) {
        source.undone_changes = undone.map((change) => [...change]);
    }
    const cues = step.cues.get(key);
    if (cues) {
        source.cues = cues.map((cue) => ({...cue}));
    }
    return source;
}

/**
 * Draws the selection onto the table's rows and the line saying which rows a bulk control
 * sets.
 *
 * @param {ParentNode} root
 */
export function paintRows(root) {
    const rows = Array.from(root.querySelectorAll("[data-step-row]"));
    rows.forEach((row) => {
        const on = step.selected.has(String(/** @type {HTMLElement} */ (row).dataset.stepRow || ""));
        row.classList.toggle("is-selected", on);
        row.setAttribute("aria-selected", on ? "true" : "false");
    });
    const applies = root.querySelector("[data-step-applies]");
    if (applies) {
        const selected = rows.filter((row) => row.classList.contains("is-selected")).length;
        applies.textContent = selected === 0 || selected === rows.length ? `Applies to all ${formatCount(rows.length)}` : `Applies to ${formatCount(selected)} selected`;
    }
    paintControls(root);
}

/**
 * The value every row a bulk control sets holds, or `mixed` when they differ.
 *
 * @param {string} field
 * @returns {string}
 */
export function commonValue(field) {
    const values = new Set(targetKeys().map((key) => String((step.values.get(key) ?? (step.action === "upload" ? UPLOAD_DEFAULTS : NAME_DEFAULTS))[field] ?? "")));
    return values.size === 1 ? String(values.values().next().value) : "mixed";
}

/**
 * Shows a value on a bulk control's list. Rows that differ show Mixed, an option that cannot be
 * picked and leaves the list once the rows agree again.
 *
 * @param {HTMLElement} host
 * @param {string} value
 */
function paintList(host, value) {
    const combo = getComboboxFromElement(host);
    if (!combo) {
        return;
    }
    const options = combo.getOptions().filter((option) => option.value !== "mixed");
    combo.setOptions(value === "mixed" ? [{value: "mixed", label: "Mixed", disabled: true}, ...options] : options, value);
}

/**
 * Shows on each bulk control the value of the rows it sets, as the server draws it.
 *
 * @param {ParentNode} root
 */
function paintControls(root) {
    root.querySelectorAll("[data-step-controls] [data-field]").forEach((control) => {
        const field = String(/** @type {HTMLElement} */ (control).dataset.field || "");
        const value = commonValue(field);
        if (control.hasAttribute("data-combo")) {
            paintList(/** @type {HTMLElement} */ (control), value);
            return;
        }
        const on = String(/** @type {HTMLElement} */ (control).dataset.value || "") === value;
        control.classList.toggle("is-active", on);
        control.setAttribute("aria-pressed", on ? "true" : "false");
    });
}
