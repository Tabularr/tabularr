/**
 * Step 2's work around its diff: the focus and the results the left column remembers, the
 * queue that previews the other selected subtitles, the wait for an extraction, Keep and
 * Remove, and the Only with changes switch.
 *
 * The diff itself is the shared one, drawn by `partials/_cue-diff.php` and shown by
 * `app/diff-view` under the scope {@link STEP_DIFF_SCOPE}. Each request previews one
 * subtitle. Clean, Fix and Cover queue the other selected subtitles after the focused result
 * arrives. Only with changes hides the subtitles on the left known to have nothing to change,
 * and the line under it says how many. They keep their check marks.
 */

import {countText, formatCount} from "app/count-formatter";
import {registerActions} from "app/actions";
import {postJson} from "app/csrf";
import {addMercureTopicsFromUrl, onMercureEvent, onMercureOpen, removeMercureTopics} from "app/mercure-stream";
import {paintDiffScope, resetDiffState} from "app/diff-view";
import {hiddenSentence, onReason, paintHiddenLine} from "app/hidden-line";
import {clearChoices, clearPreviewRefusals, focusKey, requestStepRender, setChoice, setFingerprint, setFocus, setPreviewRefused, stepAction, stepRequest} from "app/subtitle-step-table";

/** The Mercure subscription key of a pending preview. */
const PENDING_TOPIC_KEY = "subtitle-step-pending";

/** The scope step 2's diff, chips and switches name to `app/diff-view`. */
export const STEP_DIFF_SCOPE = "subtitle-step";

/**
 * @typedef {{onlyChanged: boolean}} StepView
 */

/** @type {StepView} */
const view = {onlyChanged: false};

/** @type {Map<string, {html: string, changed: boolean}>} what a preview found for each subtitle */
const results = new Map();

/** Clean, Fix and Cover analyze each selected subtitle after the focused preview is drawn. */
let analysisGeneration = 0;
let analyzingGeneration = -1;
let autoAnalyze = true;
/** @type {Set<string>} */
const attempted = new Set();
/** @type {Map<string, number>} */
const pendingVideos = new Map();
/** @type {Set<string>} */
const bulkTopics = new Set();
/** @type {(() => void) | null} */
let stopBulkEvents = null;

let paintedFocus = "";

/** @type {(() => void) | null} */
let stopWaiting = null;

/** Forgets the view, the reveals and the results, for a new step 2. */
export function resetDiff() {
    invalidateAnalysis(true);
    Object.assign(view, {onlyChanged: false});
    resetDiffState(STEP_DIFF_SCOPE);
    paintedFocus = "";
    stopWaitingForExtraction();
}

/** Forgets what earlier previews found, because an option changed what every preview shows. */
export function clearResults() {
    invalidateAnalysis(false);
}

/** @param {boolean} analyzeAll */
function invalidateAnalysis(analyzeAll) {
    analysisGeneration++;
    autoAnalyze = analyzeAll;
    attempted.clear();
    results.clear();
    pendingVideos.clear();
    bulkTopics.forEach((key) => removeMercureTopics(key));
    bulkTopics.clear();
    stopBulkEvents?.();
    stopBulkEvents = null;
}

/**
 * Brings a drawn step 2 up to date: the focus and fingerprints it previewed, the remembered
 * results on the left, the switches, and which cues show.
 *
 * @param {HTMLElement} root the modal
 */
export function paintStep(root) {
    const bar = root.querySelector("[data-step-focus]");
    const focus = bar instanceof HTMLElement ? String(bar.dataset.stepFocus || "") : "";
    if (focus !== "") {
        setFocus(focus);
    }
    const refusal = root.querySelector("[data-fix-refusal]");
    if (refusal instanceof HTMLElement) {
        setPreviewRefused(String(refusal.dataset.fixRefusalKey || ""), String(refusal.dataset.fixRefusal || ""));
    }
    rememberResults(root);
    paintSwitches(root);
    paintLeft(root);
    paintDiffScope(root, STEP_DIFF_SCOPE);
    waitForExtraction(root);
    paintStepAnalysis(root);
    if (focus !== paintedFocus) {
        const scroller = root.querySelector(".sm-diff-scroll");
        if (scroller) {
            scroller.scrollTop = 0;
        }
        paintedFocus = focus;
    }
}

/**
 * Records the result and fingerprint each drawn row carries, and puts the remembered result
 * on each row the request did not preview.
 *
 * @param {ParentNode} root
 */
function rememberResults(root) {
    root.querySelectorAll("[data-step-source]").forEach((node) => {
        const row = /** @type {HTMLElement} */ (node);
        const key = String(row.dataset.stepSource || "");
        const slot = row.querySelector("[data-step-result]");
        if (row.dataset.stepFingerprint) {
            try {
                const fingerprint = JSON.parse(row.dataset.stepFingerprint);
                setFingerprint(key, {size: Number(fingerprint.size), mtime: Number(fingerprint.mtime)});
            } catch {
                // A row without a readable fingerprint leaves the Apply to date the file.
            }
        }
        if (row.dataset.stepChanged !== undefined && slot) {
            results.set(key, {html: slot.innerHTML, changed: row.dataset.stepChanged === "1"});
            return;
        }
        const known = results.get(key);
        if (known && slot) {
            slot.innerHTML = known.html;
            row.dataset.stepChanged = known.changed ? "1" : "0";
        }
    });
}

/** @param {ParentNode} root */
function paintSwitches(root) {
    root.querySelectorAll("[data-action-change=\"subtitles.diff-view\"]").forEach((node) => {
        if (node instanceof HTMLInputElement) {
            const name = /** @type {keyof StepView} */ (String(node.dataset.diffView || ""));
            node.checked = view[name] === true;
        }
    });
}

/**
 * The include boxes of the subtitles that show on the left, which the box over them covers.
 *
 * @param {ParentNode} root
 * @returns {HTMLInputElement[]}
 */
export function shownStepBoxes(root) {
    return /** @type {HTMLInputElement[]} */ (Array.from(root.querySelectorAll("input[data-step-include]")))
        .filter((box) => box.closest("[data-step-source][hidden]") === null);
}

/** Brings the box over the left column into step with the shown ones. @param {ParentNode} root */
export function syncStepMaster(root) {
    const master = root.querySelector("[data-step-master]");
    if (!(master instanceof HTMLInputElement)) {
        return;
    }
    const boxes = shownStepBoxes(root);
    const checked = boxes.filter((box) => box.checked).length;
    master.disabled = boxes.length === 0;
    master.checked = boxes.length > 0 && checked === boxes.length;
    master.indeterminate = checked > 0 && checked < boxes.length;
}

/**
 * Hides the rows on the left known to have nothing to change, while Only with changes is on.
 *
 * @param {ParentNode} root
 */
function paintLeft(root) {
    root.querySelectorAll("[data-step-source]").forEach((node) => {
        const row = /** @type {HTMLElement} */ (node);
        row.hidden = view.onlyChanged && row.dataset.stepChanged === "0";
    });
    root.querySelectorAll(".sm-sg").forEach((group) => {
        const rows = Array.from(group.querySelectorAll("[data-step-source]"));
        if (rows.length > 0) {
            /** @type {HTMLElement} */ (group).hidden = rows.every((row) => /** @type {HTMLElement} */ (row).hidden);
        }
    });
    syncStepMaster(root);
    const hidden = root.querySelectorAll("[data-step-source][hidden]").length;
    paintHiddenLine(root.querySelector("[data-step-hidden]"), hiddenSentence(hidden, "unchanged subtitle", "unchanged subtitles", [onReason("Only with changes")]));
    paintApply(root);
}

/** The hover of an Apply that a preview found nothing for. */
export const NOTHING_TO_APPLY = "The previews found nothing to change in the included subtitles.";

/**
 * Turns the footer's Apply off while every included subtitle is known to have nothing to
 * change, so Clean 1 File is off beside "Nothing to clean". A subtitle not previewed yet
 * keeps it on, and so does the server's count, which turns it off with nothing to apply.
 *
 * @param {ParentNode} root
 */
export function paintApply(root) {
    const button = root.querySelector('[data-action="subtitles.apply"]');
    if (!(button instanceof HTMLButtonElement)) {
        return;
    }
    const included = Array.from(root.querySelectorAll("[data-step-source]"))
        .filter((node) => node.querySelector("[data-step-include]")?.checked === true);
    const unchanged = included.length > 0 && included.every((node) => /** @type {HTMLElement} */ (node).dataset.stepChanged === "0");
    // A button drawn without a count has no verdict from the server, so only the previews turn it off.
    const counted = button.dataset.applyCount === undefined || Number(button.dataset.applyCount) > 0;
    button.disabled = !counted || unchanged;
    if (unchanged && counted) {
        button.dataset.tooltip = NOTHING_TO_APPLY;
    } else if (button.dataset.tooltip === NOTHING_TO_APPLY) {
        delete button.dataset.tooltip;
    }
}

/**
 * Turns Only with changes on or off.
 *
 * @param {HTMLElement | null} root the modal
 * @param {boolean} on
 */
function setOnlyChanged(root, on) {
    view.onlyChanged = on;
    if (root) {
        paintSwitches(root);
        paintLeft(root);
    }
}

/** @param {ParentNode} root @returns {string[]} */
function previewKeys(root) {
    return Array.from(root.querySelectorAll("[data-step-source]"))
        .filter((node) => node.querySelector("[data-step-include]")?.checked === true)
        .map((node) => String(/** @type {HTMLElement} */ (node).dataset.stepSource || ""))
        .filter((key) => key !== "");
}

/** @param {HTMLElement} root */
function paintStepAnalysis(root) {
    const status = root.querySelector("[data-step-analysis-status]");
    if (!(status instanceof HTMLElement) || !["clean", "fix", "cover"].includes(stepAction())) {
        return;
    }
    const keys = previewKeys(root);
    const known = keys.filter((key) => results.has(key)).length;
    const pending = keys.filter((key) => pendingVideos.has(key)).length;
    const unknown = keys.length - known;
    const running = analyzingGeneration === analysisGeneration;
    const queued = keys.some((key) => !results.has(key) && !attempted.has(key));
    status.textContent = keys.length === 0 ? "No subtitles included."
        : running || autoAnalyze && queued ? `Analyzing ${formatCount(known)} of ${formatCount(keys.length)} subtitles…`
            : unknown === 0 ? `Analyzed all ${formatCount(keys.length)} subtitles.`
                : pending > 0 ? `Waiting for ${countText(pending, "subtitle", "subtitles")} to be read.`
                    : `Reanalyze All to check ${countText(unknown, "subtitle", "subtitles")}.`;
    const button = root.querySelector('[data-action="subtitles.step-analyze-all"]');
    if (button instanceof HTMLButtonElement) {
        button.disabled = running || keys.length === 0;
    }
    if (autoAnalyze && !running && queued) {
        void analyzeStepRows(root);
    } else if (autoAnalyze && !running) {
        autoAnalyze = false;
    }
}

/** @param {HTMLElement} root */
async function analyzeStepRows(root) {
    const generation = analysisGeneration;
    const action = stepAction();
    analyzingGeneration = generation;
    paintStepAnalysis(root);
    try {
        while (generation === analysisGeneration && stepAction() === action) {
            const key = previewKeys(root).find((candidate) => !results.has(candidate) && !attempted.has(candidate));
            if (!key) {
                break;
            }
            attempted.add(key);
            const request = stepRequest();
            const source = Array.isArray(request.sources) ? request.sources.find((item) => item.key === key) : null;
            if (!source) {
                continue;
            }
            try {
                const response = await postJson(`/partials/subtitles/step/${action}`, {...request, sources: [source], excluded: [], selected: [], focus: key});
                const html = await response.text();
                if (generation !== analysisGeneration || !response.ok) {
                    continue;
                }
                rememberAnalysis(root, key, html);
            } catch {
                // A failed preview stays visible under Only with changes.
            }
            paintStepAnalysis(root);
        }
    } finally {
        if (generation === analysisGeneration) {
            analyzingGeneration = -1;
            autoAnalyze = false;
            paintStepAnalysis(root);
        }
    }
}

/** @param {HTMLElement} root @param {string} key @param {string} html */
function rememberAnalysis(root, key, html) {
    const template = document.createElement("template");
    template.innerHTML = html;
    const row = /** @type {HTMLElement | null} */ (template.content.querySelector("[data-step-source]"));
    if (!row || row.dataset.stepSource !== key) {
        return;
    }
    if (row.dataset.stepChanged === undefined) {
        const waiting = /** @type {HTMLElement | null} */ (template.content.querySelector("[data-step-pending]"));
        if (waiting) {
            waitForBulkExtraction(key, Number(waiting.dataset.videoId || 0), String(waiting.dataset.mercureUrl || ""));
        }
        return;
    }
    const slot = row.querySelector("[data-step-result]");
    if (!slot) {
        return;
    }
    results.set(key, {html: slot.innerHTML, changed: row.dataset.stepChanged === "1"});
    const refusal = template.content.querySelector("[data-fix-refusal]");
    if (refusal instanceof HTMLElement && refusal.dataset.fixRefusalKey === key) {
        setPreviewRefused(key, String(refusal.dataset.fixRefusal || ""));
    }
    if (row.dataset.stepFingerprint) {
        try {
            const fingerprint = JSON.parse(row.dataset.stepFingerprint);
            setFingerprint(key, {size: Number(fingerprint.size), mtime: Number(fingerprint.mtime)});
        } catch {
            // Apply checks the file again when the preview does not provide a fingerprint.
        }
    }
    const current = /** @type {HTMLElement | null} */ (root.querySelector(`[data-step-source="${CSS.escape(key)}"]`));
    const currentSlot = current?.querySelector("[data-step-result]");
    if (current && currentSlot) {
        current.dataset.stepChanged = row.dataset.stepChanged;
        currentSlot.innerHTML = slot.innerHTML;
        paintLeft(root);
    }
}

/** @param {string} key @param {number} videoId @param {string} url */
function waitForBulkExtraction(key, videoId, url) {
    if (videoId < 1 || url === "") {
        return;
    }
    pendingVideos.set(key, videoId);
    const topicKey = `subtitle-step-bulk-${videoId}`;
    if (!bulkTopics.has(topicKey)) {
        addMercureTopicsFromUrl(topicKey, url);
        bulkTopics.add(topicKey);
    }
    if (stopBulkEvents) {
        return;
    }
    const eventName = window.mediaUiBootstrap?.mercure?.events?.EMBEDDED_TEXT_EXTRACTED || "embedded.text.extracted";
    const offEvents = onMercureEvent(eventName, (frame) => {
        let payload = frame.data;
        if (typeof payload === "string") {
            try {
                payload = JSON.parse(payload);
            } catch {
                return;
            }
        }
        const completed = Number(payload?.media_file_id);
        pendingVideos.forEach((id, pendingKey) => {
            if (id === completed) {
                pendingVideos.delete(pendingKey);
                attempted.delete(pendingKey);
            }
        });
        const topic = `subtitle-step-bulk-${completed}`;
        if (bulkTopics.has(topic)) {
            removeMercureTopics(topic);
            bulkTopics.delete(topic);
            autoAnalyze = true;
            const root = document.getElementById("subtitle-manager");
            if (root) {
                paintStepAnalysis(root);
            }
        }
    });
    // An extraction that ended before its video's topic reached the hub, or while live updates
    // were down, sent its end to nobody, so every preview still waiting is asked for again.
    const offOpen = onMercureOpen(() => {
        if (pendingVideos.size === 0) {
            return;
        }
        pendingVideos.forEach((_id, pendingKey) => attempted.delete(pendingKey));
        pendingVideos.clear();
        bulkTopics.forEach((topic) => removeMercureTopics(topic));
        bulkTopics.clear();
        autoAnalyze = true;
        const root = document.getElementById("subtitle-manager");
        if (root) {
            paintStepAnalysis(root);
        }
    });
    stopBulkEvents = () => {
        offEvents();
        offOpen();
    };
}

/**
 * Waits for the focused track's extraction to end, or for the check against the speech the
 * panel names, and then draws step 2 again. The dev server has no hub, so the panel also offers
 * Check Again.
 *
 * @param {ParentNode} root
 */
function waitForExtraction(root) {
    stopWaitingForExtraction();
    const pending = root.querySelector("[data-step-pending]");
    if (!(pending instanceof HTMLElement) || !pending.dataset.mercureUrl) {
        return;
    }
    const videoId = Number(pending.dataset.videoId || 0);
    addMercureTopicsFromUrl(PENDING_TOPIC_KEY, pending.dataset.mercureUrl);
    // A panel names the event it waits for, such as Sync to Audio's check against the speech,
    // and every other panel waits for the extraction of the video's subtitles.
    const events = window.mediaUiBootstrap?.mercure?.events || {};
    const eventName = pending.dataset.pendingEvent === "SPEECH_CHECKED"
        ? events.SPEECH_CHECKED || "subtitles.speech.checked"
        : events.EMBEDDED_TEXT_EXTRACTED || "embedded.text.extracted";
    const off = onMercureEvent(eventName, (frame) => {
        if (Number(payloadOf(frame)?.media_file_id) === videoId) {
            stopWaitingForExtraction();
            requestStepRender();
        }
    });
    // While the check waits for the video's audio to be read, the panel says that it waits for its
    // turn. The read's first progress, which it sends as it begins, puts the sentence the panel
    // carries for the read in its place, and the line after it says how many minutes of the audio
    // the read has read, in place, without drawing the step.
    const offProgress = pending.dataset.pendingEvent === "SPEECH_CHECKED"
        ? onMercureEvent(events.SPEECH_READ_PROGRESS || "subtitles.speech.read.progress", (frame) => {
            const payload = payloadOf(frame);
            if (Number(payload?.media_file_id) !== videoId) {
                return;
            }
            const text = root.querySelector("[data-step-pending] [data-speech-wait-text]");
            if (text instanceof HTMLElement && text.dataset.speechReadingText) {
                text.textContent = text.dataset.speechReadingText;
            }
            const line = root.querySelector("[data-step-pending] [data-speech-read-progress]");
            if (line instanceof HTMLElement) {
                const total = payload.total_minutes;
                line.textContent = readProgressText(Number(payload.read_minutes || 0), typeof total === "number" ? total : null);
            }
        })
        : () => {};
    // An extraction that ended before the video's topic reached the hub, or while live updates
    // were down, sent its end to nobody, so step 2 is drawn again each time they open.
    const offOpen = onMercureOpen(() => {
        stopWaitingForExtraction();
        requestStepRender();
    });
    stopWaiting = () => {
        off();
        offProgress();
        offOpen();
        removeMercureTopics(PENDING_TOPIC_KEY);
    };
}

/**
 * How far a read of a video's audio has got, as the sentence "It has read 12 of the video's 43
 * minutes.", or "It has read 12 minutes of the video." when the video does not say how long its
 * audio plays.
 *
 * @param {number} read the whole minutes read
 * @param {number | null} total the minutes the audio plays, or null when unknown
 * @returns {string}
 */
export function readProgressText(read, total) {
    return total === null
        ? "It has read " + countText(read, "minute", "minutes") + " of the video."
        : "It has read " + formatCount(read) + " of the video's " + countText(total, "minute", "minutes") + ".";
}

/**
 * The payload of a hub frame, which arrives as JSON text or already read, or null when the
 * text is not JSON.
 *
 * @param {{data?: unknown}} frame
 * @returns {Record<string, unknown> | null}
 */
function payloadOf(frame) {
    let payload = frame.data;
    if (typeof payload === "string") {
        try {
            payload = JSON.parse(payload);
        } catch {
            return null;
        }
    }

    return payload !== null && typeof payload === "object" ? /** @type {Record<string, unknown>} */ (payload) : null;
}

function stopWaitingForExtraction() {
    stopWaiting?.();
    stopWaiting = null;
}

/** @param {HTMLElement} element */
function modalOf(element) {
    return /** @type {HTMLElement | null} */ (element.closest("#subtitle-manager"));
}

/**
 * Opens the subtitle a name's button names in the view panel, unless the button is turned off
 * because the subtitle is left out of the step, which a click on a child of the button reaches
 * all the same.
 *
 * @param {HTMLElement} button
 */
function pickSource(button) {
    const key = String(button.dataset.key || "");
    if (button instanceof HTMLButtonElement && button.disabled) {
        return;
    }
    if (key !== "" && key !== focusKey()) {
        setFocus(key);
        requestStepRender();
    }
}

registerActions({
    "subtitles.diff-view": (element) => {
        if (!(element instanceof HTMLInputElement)) {
            return;
        }
        setOnlyChanged(modalOf(element), element.checked);
    },
    "subtitles.step-show-all": (element) => setOnlyChanged(modalOf(element), false),
    "subtitles.step-focus": (element) => pickSource(element),
    // The card of a subtitle in the list, so that a click on its result chips or around them
    // opens it as its name does. A click on its checkbox only includes or leaves it out.
    "subtitles.step-pick-row": (element, event) => {
        if (event.target instanceof Element && event.target.closest(".checkbox-hit-area") !== null) {
            return;
        }
        const pick = element.querySelector(".sm-si-pick");
        if (pick instanceof HTMLButtonElement) {
            pickSource(pick);
        }
    },
    "subtitles.step-line": (element) => {
        const key = focusKey();
        if (key !== "") {
            setChoice(key, String(element.dataset.identity || ""), String(element.dataset.choice || ""));
            requestStepRender();
        }
    },
    "subtitles.step-line-reset": () => {
        clearChoices(focusKey());
        requestStepRender();
    },
    "subtitles.step-refresh": () => requestStepRender(),
    "subtitles.step-analyze-all": () => {
        invalidateAnalysis(true);
        clearPreviewRefusals();
        requestStepRender();
    },
});
