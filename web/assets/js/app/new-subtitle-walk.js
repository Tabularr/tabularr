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
 * The strip also names, in `data-alert-steps`, every step of the dialog that fixes one of its
 * subtitle's alerts, and each drawing of the strip marks those steps in the dialog's bar, so the
 * next subtitle of the walk marks its own.
 */

import {countNoun} from "app/count-formatter";
import {managerRoot, showSource} from "app/subtitle-tree";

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
 * Marks every step of the dialog's bar that the strip names in `data-alert-steps`, and the bar's
 * More button when a step it holds is marked, and takes the mark off every other step. A marked
 * step's tooltip starts with the alerts it answers, which the strip's alerts name, and the step
 * of an alert the strip does not show, such as Video changed, says that it answers an alert of
 * the subtitle. A dialog without a strip marks nothing.
 *
 * @param {ParentNode | null} [root]
 */
export function markAlertSteps(root = managerRoot()) {
    if (!root) {
        return;
    }
    const strip = root.querySelector("#new-subtitles-strip");
    const steps = strip instanceof HTMLElement ? String(strip.dataset.alertSteps || "").split(" ").filter((step) => step !== "") : [];
    root.querySelectorAll("[data-subtitle-action]").forEach((button) => {
        if (!(button instanceof HTMLElement)) {
            return;
        }
        const action = String(button.dataset.subtitleAction || "");
        const marked = steps.includes(action);
        const labels = marked && strip
            ? Array.from(strip.querySelectorAll("[data-step]")).filter((alert) => alert instanceof HTMLElement && alert.dataset.step === action).map((alert) => String(alert.textContent).trim())
            : [];
        const note = !marked ? "" : labels.length === 0
            ? "This step answers an alert of this subtitle."
            : `This step answers the ${countNoun(labels.length, "alert", "alerts")} ${joined(labels)}.`;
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
    stripOwed = true;
    setTimeout(() => {
        stripOwed = false;
        void drawStrip();
    }, 0);
}

document.addEventListener(WALK_EVENT, (event) => followWalk(/** @type {CustomEvent} */ (event)));
document.addEventListener("new-subtitles-changed", (event) => followElsewhere(/** @type {CustomEvent} */ (event)));
// A change made while live updates were down reached nobody, so the strip is drawn again.
document.addEventListener("live-updates-opened", (event) => followElsewhere(/** @type {CustomEvent} */ (event)));
document.addEventListener("htmx:beforeRequest", followOwnMark);
document.addEventListener("htmx:afterRequest", followOwnMark);
document.addEventListener("htmx:afterSettle", (event) => {
    const root = managerRoot();
    if (root && event.target instanceof Node && root.contains(event.target)) {
        labelCheckedRows(root);
        markAlertSteps(root);
    }
});
