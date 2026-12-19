/**
 * The walk of Edit Subtitles that Review on New Subtitles opened: the subtitles of the dialog
 * that wait on New Subtitles, which Checked in the dialog's strip goes through one after another.
 *
 * The server keeps the order. The dialog's footer holds the walk as `data-new-subtitle-walk`,
 * with the tree row of each step and the rows already checked, and the strip names the steps in
 * `data-walk`, which every request of the strip sends as `walk[]`. Checked and Ignore answer with
 * the strip of the next subtitle that still waits and raise `new-subtitles-walk` with the row it
 * marked and the next one, or with 0 when none is left. The dialog then shows the next subtitle in
 * the tree and the preview, or closes. Each tree row whose subtitle is checked carries the Checked
 * label the strip's template holds, which is drawn again whenever the tree draws a row again.
 *
 * The walk moves the preview and never what is selected, because the dialog opens with every
 * subtitle Review named selected and the selection is the person's from then on.
 *
 * The strip also names, in `data-alert-steps`, every step of the dialog that fixes one of its
 * subtitle's alerts, and in `data-walk-alerts` the steps of every subtitle of the walk that waits.
 * The dialog's bar marks the steps that fix an alert of any subtitle it has selected, because a
 * step acts on all of them, each time the strip is drawn and each time the selection changes.
 */

import {countNoun} from "app/count-formatter";
import {managerRoot, selectedRows, showSource} from "app/subtitle-tree";

/** The event the strip's Checked and Ignore raise once they marked their row. */
export const WALK_EVENT = "new-subtitles-walk";

/**
 * The dialog's walk, or null when Review did not open the dialog.
 *
 * @param {ParentNode | null} root
 * @returns {{holder: HTMLElement, steps: number[], sources: Record<string, string>, checked: string[]} | null}
 */
function walkOf(root) {
    const holder = root?.querySelector("[data-new-subtitle-walk]");
    if (!(holder instanceof HTMLElement)) {
        return null;
    }
    try {
        const walk = JSON.parse(String(holder.dataset.newSubtitleWalk || "{}"));
        return {
            holder,
            steps: Array.isArray(walk.steps) ? walk.steps.map(Number) : [],
            sources: walk.sources && typeof walk.sources === "object" ? walk.sources : {},
            checked: Array.isArray(walk.checked) ? walk.checked.map(String) : [],
        };
    } catch {
        return null;
    }
}

/**
 * The key of the strip's own subtitle, read from its tree row, which is the key each step names
 * the subtitle's row by, or empty when the dialog has no strip or its walk does not hold the
 * strip's subtitle.
 *
 * @param {ParentNode | null} [root]
 * @returns {string}
 */
export function stripKey(root = managerRoot()) {
    const strip = root?.querySelector("#new-subtitles-strip");
    const id = strip instanceof HTMLElement ? String(strip.dataset.newSubtitleId || "") : "";
    const source = walkOf(root ?? null)?.sources[id];
    if (typeof source !== "string" || source === "") {
        return "";
    }
    const row = Array.from(root?.querySelectorAll("[data-source][data-key]") ?? []).find((node) => node instanceof HTMLElement && node.dataset.source === source);
    return row instanceof HTMLElement ? String(row.dataset.key || "") : "";
}

/**
 * Puts the Checked label on each tree row whose subtitle is checked, once, in the row's status
 * cell, where the tree's other labels of a subtitle sit.
 *
 * @param {ParentNode | null} [root]
 */
export function labelCheckedRows(root = managerRoot()) {
    const walk = walkOf(root);
    const template = root?.querySelector("template[data-checked-label]");
    if (!walk || !(template instanceof HTMLTemplateElement)) {
        return;
    }
    walk.checked.forEach((source) => {
        root?.querySelectorAll(`.sm-row-track[data-source="${CSS.escape(source)}"] [data-col="status"]`).forEach((cell) => {
            if (cell.querySelector("[data-walk-checked]") === null) {
                const label = /** @type {DocumentFragment} */ (template.content.cloneNode(true));
                label.firstElementChild?.setAttribute("data-walk-checked", "");
                cell.prepend(label);
            }
        });
    });
}

/**
 * Follows the strip's Checked and Ignore: labels the row it checked, then shows the next
 * subtitle that waits, or closes the dialog when none is left. Both wait until the strip's
 * answer has been drawn, because closing the dialog first would leave the answer nowhere to go.
 *
 * @param {CustomEvent} event `new-subtitles-walk`
 */
export function followWalk(event) {
    const root = managerRoot();
    const walk = walkOf(root);
    if (!root || !walk) {
        return;
    }
    const marked = String(event.detail?.marked ?? "");
    const next = String(event.detail?.next ?? "0");
    const source = walk.sources[marked];
    if (event.detail?.checked === true && source && !walk.checked.includes(source)) {
        walk.holder.dataset.newSubtitleWalk = JSON.stringify({steps: walk.steps, sources: walk.sources, checked: [...walk.checked, source]});
    }
    setTimeout(() => {
        labelCheckedRows(root);
        const nextSource = walk.sources[next];
        if (next !== "0" && nextSource) {
            showSource(nextSource);
            return;
        }
        if (next === "0") {
            const close = root.querySelector('[data-action="ctx.dismiss"]');
            if (close instanceof HTMLElement) {
                close.click();
            }
        }
    }, 0);
}

/**
 * The steps of the walk as `walk[]` values, which a strip drawn again sends, so it counts what is
 * left, with `missing`, how many selected subtitles the dialog could not show, so it says so again.
 *
 * @param {ParentNode | null} [root]
 * @returns {URLSearchParams}
 */
export function walkParams(root = managerRoot()) {
    const params = new URLSearchParams();
    const strip = root?.querySelector("#new-subtitles-strip");
    String(strip instanceof HTMLElement ? strip.dataset.walk || "" : "").split(" ").filter((id) => /^\d+$/.test(id)).forEach((id) => params.append("walk[]", id));
    const missing = strip instanceof HTMLElement ? String(strip.dataset.missing || "") : "";
    if (/^\d+$/.test(missing)) {
        params.append("missing", missing);
    }
    return params;
}

/**
 * Draws the strip of the New Subtitles row the dialog opened from again, with the walk it
 * carries, so its count of what still waits stays. A dialog opened anywhere else has no strip.
 *
 * @param {ParentNode | null} [root]
 * @returns {Promise<unknown> | undefined} the drawing, or undefined when there is no strip
 */
export function drawStrip(root = managerRoot()) {
    const strip = root?.querySelector("#new-subtitles-strip");
    const id = strip instanceof HTMLElement ? String(strip.dataset.newSubtitleId || "") : "";
    const htmx = /** @type {any} */ (window).htmx;
    if (!(strip instanceof HTMLElement) || !/^\d+$/.test(id) || !htmx) {
        return undefined;
    }
    const walk = walkParams(root).toString().replaceAll("%5B%5D", "[]");

    return htmx.ajax("GET", "/partials/new-subtitles/strip/" + id + (walk === "" ? "" : "?" + walk), {source: strip, target: "#new-subtitles-strip", swap: "outerHTML"});
}

/**
 * The place, among the strip's controls, of the one that held the keyboard focus when the strip
 * was drawn again, or -1. A live update of the strip's row and the strip's own buttons draw the
 * whole strip again, and HTMX puts the focus back only on a control with an id, which the strip's
 * buttons have none of. The strip keeps its buttons in their places whatever its row's state, so
 * the control in the same place is the one the person was on.
 */
let stripFocus = -1;

/**
 * @param {Element} strip
 * @returns {HTMLElement[]} the strip's controls that take the keyboard focus, in their order
 */
function stripControls(strip) {
    return /** @type {HTMLElement[]} */ (Array.from(strip.querySelectorAll("button, a[href], input, [tabindex]:not([tabindex='-1'])")))
        .filter((element) => !(element instanceof HTMLButtonElement) || !element.disabled);
}

/**
 * Notes the place of the focused control of a strip about to be drawn again.
 *
 * @param {Event} event `htmx:beforeSwap`
 */
export function keepStripFocus(event) {
    const target = /** @type {any} */ (/** @type {CustomEvent} */ (event).detail)?.target;
    const active = document.activeElement;
    if (target instanceof HTMLElement && target.id === "new-subtitles-strip" && active instanceof HTMLElement && target.contains(active)) {
        stripFocus = stripControls(target).indexOf(active);
    }
}

/**
 * Puts the focus on the control in the same place of the strip drawn again, unless the focus
 * found a place of its own meanwhile, without scrolling, so the dialog stays where it was.
 *
 * @param {Event} event `htmx:afterSwap`
 */
export function restoreStripFocus(event) {
    const place = stripFocus;
    const strip = document.getElementById("new-subtitles-strip");
    const active = document.activeElement;
    if (place < 0 || !strip || !(event.target instanceof Node) || !strip.contains(event.target)) {
        return;
    }
    stripFocus = -1;
    if (active instanceof HTMLElement && active !== document.body && document.body.contains(active)) {
        return;
    }
    const controls = stripControls(strip);
    controls[Math.min(place, controls.length - 1)]?.focus({preventScroll: true});
}

document.addEventListener("htmx:beforeSwap", keepStripFocus);
document.addEventListener("htmx:afterSwap", restoreStripFocus);

/** The class that marks a step of the dialog's bar that fixes one of the subtitle's alerts. */
export const ALERT_STEP_CLASS = "is-alert-step";

/**
 * The labels joined as a sentence lists them, such as "Long lines and Text errors".
 *
 * @param {string[]} labels
 * @returns {string}
 */
function joined(labels) {
    return labels.length < 2 ? labels.join("") : `${labels.slice(0, -1).join(", ")}${labels.length > 2 ? "," : ""} and ${labels[labels.length - 1]}`;
}

/**
 * A step to mark: the labels of the alerts it answers, how many subtitles have an alert it
 * answers, and whether those are the selected subtitles rather than the one the strip shows.
 *
 * @typedef {{labels: string[], count: number, selected: boolean}} AlertMark
 */

/**
 * The steps that fix an alert of each subtitle the dialog has selected, from the strip's
 * `data-walk-alerts`, or of the strip's own subtitle when the strip names no walk.
 *
 * @param {ParentNode} root
 * @param {HTMLElement} strip
 * @param {HTMLElement[] | undefined} rows the selected rows, or undefined to read them from the tree
 * @returns {Map<string, AlertMark>}
 */
function alertMarks(root, strip, rows) {
    /** @type {Map<string, AlertMark>} */
    const marks = new Map();
    const walk = walkOf(root);
    let entries = null;
    try {
        entries = strip.dataset.walkAlerts === undefined ? null : JSON.parse(strip.dataset.walkAlerts);
    } catch {
        entries = null;
    }
    if (walk && Array.isArray(entries)) {
        const selected = new Set((rows ?? selectedRows()).map((row) => String(row.dataset.source || "")));
        entries.filter((entry) => selected.has(String(walk.sources[String(entry?.id)] ?? ""))).forEach((entry) => {
            Object.entries(entry.steps && typeof entry.steps === "object" ? entry.steps : {}).forEach(([step, labels]) => {
                const mark = marks.get(step) ?? {labels: [], count: 0, selected: true};
                (Array.isArray(labels) ? labels : []).map(String).filter((label) => !mark.labels.includes(label)).forEach((label) => mark.labels.push(label));
                mark.count++;
                marks.set(step, mark);
            });
        });
        return marks;
    }
    String(strip.dataset.alertSteps || "").split(" ").filter((step) => step !== "").forEach((step) => {
        const labels = Array.from(strip.querySelectorAll("[data-step]")).filter((alert) => alert instanceof HTMLElement && alert.dataset.step === step).map((alert) => String(alert.textContent).trim());
        marks.set(step, {labels, count: 1, selected: false});
    });
    return marks;
}

/**
 * The first line of a marked step's tooltip, which names the alerts it answers and, when more
 * than one selected subtitle has them, in how many.
 *
 * @param {AlertMark} mark
 * @returns {string}
 */
function alertNote(mark) {
    if (mark.labels.length === 0) {
        return mark.count > 1
            ? `This step answers an alert in ${mark.count} of the selected subtitles.`
            : `This step answers an alert of ${mark.selected ? "the selected" : "this"} subtitle.`;
    }
    const where = mark.count > 1 ? ` in ${mark.count} of the selected subtitles` : "";

    return `This step answers the ${countNoun(mark.labels.length, "alert", "alerts")} ${joined(mark.labels)}${where}.`;
}

/**
 * Marks every step of the dialog's bar that fixes an alert of a selected subtitle, as the strip's
 * `data-walk-alerts` names them, or of the strip's own subtitle, as its `data-alert-steps` names
 * them, when the strip names no walk, and the bar's More button when a step it holds is marked,
 * and takes the mark off every other step. A marked step's tooltip starts with the alerts it
 * answers, and the step of an alert the strip does not show, such as Video changed, says that it
 * answers an alert of the subtitle. A dialog without a strip marks nothing.
 *
 * @param {ParentNode | null} [root]
 * @param {HTMLElement[]} [rows] the selected rows, when the selection just changed
 */
export function markAlertSteps(root = managerRoot(), rows = undefined) {
    if (!root) {
        return;
    }
    const strip = root.querySelector("#new-subtitles-strip");
    const marks = strip instanceof HTMLElement ? alertMarks(root, strip, rows) : new Map();
    root.querySelectorAll("[data-subtitle-action]").forEach((button) => {
        if (!(button instanceof HTMLElement)) {
            return;
        }
        const mark = marks.get(String(button.dataset.subtitleAction || ""));
        const marked = mark !== undefined;
        const note = mark === undefined ? "" : alertNote(mark);
        const before = String(button.dataset.alertNote || "");
        button.classList.toggle(ALERT_STEP_CLASS, marked);
        if (note === "") {
            delete button.dataset.alertNote;
        } else {
            button.dataset.alertNote = note;
        }
        const lines = String(button.dataset.tooltip || "").split("\n").filter((line) => line !== "" && line !== before);
        button.dataset.tooltip = [note, ...lines].filter((line) => line !== "").join("\n");
    });
    const more = root.querySelector("[data-subtitle-more]");
    if (more instanceof HTMLElement) {
        more.classList.toggle(ALERT_STEP_CLASS, more.parentElement?.querySelector(`[data-subtitle-action].${ALERT_STEP_CLASS}`) !== null);
    }
}

/** Whether a drawing of the strip that a change made elsewhere asked for waits to be sent. */
let stripOwed = false;

/** The path of the strip's Checked, Still Fits the Video, and Ignore. */
const STRIP_MARK_PATH = /^\/ui\/new-subtitles\/(?:check|ignore)(?:$|\?)/;

/**
 * The rows the strip's own Checked or Ignore marked, whose copy of `new-subtitles-changed` from
 * the hub this tab hears too, with the count, and often before the answer has drawn the next
 * subtitle's strip. A drawing sent then would ask for the strip of the subtitle just marked and
 * could land after the answer, so the strip would show it in place of the next one.
 *
 * @type {Set<string>}
 */
const ownMarks = new Set();

/**
 * Remembers the row the strip's own mark is about, as its request leaves, and forgets it when
 * the request fails, because the hub then says nothing of it.
 *
 * @param {Event} event `htmx:beforeRequest` or `htmx:afterRequest`
 */
function followOwnMark(event) {
    const strip = event.target instanceof Element ? event.target.closest("#new-subtitles-strip") : null;
    const detail = /** @type {any} */ (/** @type {CustomEvent} */ (event).detail);
    const id = strip instanceof HTMLElement ? String(strip.dataset.newSubtitleId || "") : "";
    if (id === "" || !STRIP_MARK_PATH.test(String(detail?.requestConfig?.path || ""))) {
        return;
    }
    if (event.type === "htmx:beforeRequest") {
        ownMarks.add(id);
    } else if (detail?.successful !== true) {
        ownMarks.delete(id);
    }
}

/**
 * Draws the strip again after a change that another tab, a task, or Bazarr made on New
 * Subtitles, because the strip's count of what still waits, such as "2 of 5 still wait", is
 * drawn only when the dialog moves to a subtitle. Such a change names how many subtitles wait
 * in all, which the answer's own copy of a mark of this strip's Checked or Ignore does not,
 * because that answer brings the strip already. The hub's copy of that mark does name the count,
 * so a change that names only rows the strip marked itself is left alone too. A burst of changes
 * sends one drawing.
 *
 * @param {CustomEvent} event `new-subtitles-changed`
 */
export function followElsewhere(event) {
    if (stripOwed || !Number.isFinite(Number(event.detail?.count)) || event.detail?.count === null) {
        return;
    }
    const named = ["checked", "ignored"].flatMap((list) => (Array.isArray(event.detail?.[list]) ? event.detail[list] : [])).map(String);
    if (named.length > 0 && named.every((id) => ownMarks.has(id))) {
        named.forEach((id) => ownMarks.delete(id));
        return;
    }
    oweStrip();
}

/**
 * Draws the strip again when the background has read again the alerts of its row or of a row of
 * its walk, as when a check against the audio ends, because the strip shows its row's alerts and
 * marks in the bar the steps that fix the alerts of every row of its walk. The rows of the list
 * draw themselves again on the same event, so the strip and its row say the same.
 *
 * @param {CustomEvent} event `new-subtitles-read`
 */
export function followRead(event) {
    const strip = managerRoot()?.querySelector("#new-subtitles-strip");
    if (stripOwed || !(strip instanceof HTMLElement)) {
        return;
    }
    const own = new Set([String(strip.dataset.newSubtitleId || ""), ...walkParams().getAll("walk[]")]);
    const read = Array.isArray(event.detail?.rows) ? event.detail.rows.map(String) : [];
    if (read.some((id) => own.has(id))) {
        oweStrip();
    }
}

/** Sends one drawing of the strip once the events that ask for it now have all been heard. */
function oweStrip() {
    stripOwed = true;
    setTimeout(() => {
        stripOwed = false;
        void drawStrip();
    }, 0);
}

document.addEventListener(WALK_EVENT, (event) => followWalk(/** @type {CustomEvent} */ (event)));
document.addEventListener("new-subtitles-changed", (event) => followElsewhere(/** @type {CustomEvent} */ (event)));
document.addEventListener("new-subtitles-read", (event) => followRead(/** @type {CustomEvent} */ (event)));
// A change made while live updates were down reached nobody, so the strip is drawn again.
document.addEventListener("live-updates-opened", (event) => followElsewhere(/** @type {CustomEvent} */ (event)));
document.addEventListener("htmx:beforeRequest", followOwnMark);
document.addEventListener("htmx:afterRequest", followOwnMark);
// The tree announces a change of the selection on the dialog alone, which a listener on the
// document hears while the event passes down to it.
document.addEventListener("subtitles:selection", (event) => {
    const root = managerRoot();
    if (root && event.target === root) {
        markAlertSteps(root, /** @type {CustomEvent<{rows: HTMLElement[]}>} */ (event).detail?.rows);
    }
}, true);
document.addEventListener("htmx:afterSettle", (event) => {
    const root = managerRoot();
    if (root && event.target instanceof Node && root.contains(event.target)) {
        labelCheckedRows(root);
        markAlertSteps(root);
    }
});
