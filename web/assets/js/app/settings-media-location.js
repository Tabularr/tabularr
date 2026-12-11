/**
 * The Change Location dialog of the Libraries settings page, and the question the path
 * dialog asks when an edited path leaves indexed files behind.
 *
 * The dialog has two steps. Locations takes the two folders, and its Next posts them with the
 * library scope for a preview, which the server renders into `#media-location-preview`. A
 * preview that carries `data-media-location-ready` opens Review, whose Update Paths queues the
 * Change Media Location task for what it names. A refused move stays on Locations with the
 * reason under the fields, and an edit to either field withdraws it. The libraries are drawn
 * again in place when the job completes, because the move rewrites the paths the page shows.
 * docs/PATHS.md "Change Media Location" is the design.
 */

import {isolate} from "app/core";
import {followJob} from "app/restore-job";
import {confirmAsk} from "app/confirm";
import {countText} from "app/count-formatter";
import {isOwnHtmxRequest} from "app/htmx-origin";
import {parsePayload} from "app/json-payload";
import {requestJson} from "app/json-request";
import {closeModal, openModal, setModalMessageEl, wireModalBackdropClose} from "app/settings-editor-core";
import {toast} from "app/toast";

/** The dialog's title when the move covers every library. */
const ALL_LIBRARIES_TITLE = "Change Location for All Libraries";

/** The job statuses after which a queued move does nothing more. */
const TERMINAL_STATUSES = ["completed", "completed_with_errors", "failed", "canceled"];

/**
 * The jobs of moves this page queued, which draw the libraries again or report a failure once
 * they end.
 *
 * @type {Set<string>}
 */
const pendingMoves = new Set();

/** Draws the libraries again in place once a move completed, as the page that opened the dialog says. */
let onMovesDone = () => {};

let watchingMoves = false;

/**
 * The dialog's parts, or null when the page does not render it.
 *
 * @returns {{modal: HTMLElement, form: HTMLFormElement, oldField: HTMLInputElement, newField: HTMLInputElement, libraryField: HTMLInputElement|null, title: HTMLElement|null, locations: HTMLElement|null, preview: HTMLElement, back: HTMLElement|null, next: HTMLElement|null, run: HTMLButtonElement, message: HTMLElement|null}|null}
 */
function dialogParts() {
    const modal = document.getElementById("media-location-modal");
    const form = document.getElementById("media-location-form");
    const oldField = document.getElementById("media-location-old");
    const newField = document.getElementById("media-location-new");
    const preview = document.getElementById("media-location-preview");
    const run = document.getElementById("run-media-location-btn");
    if (!modal || !(form instanceof HTMLFormElement) || !(oldField instanceof HTMLInputElement)
        || !(newField instanceof HTMLInputElement) || !preview || !(run instanceof HTMLButtonElement)) {
        return null;
    }
    const libraryField = document.getElementById("media-location-library");

    return {
        modal,
        form,
        oldField,
        newField,
        libraryField: libraryField instanceof HTMLInputElement ? libraryField : null,
        title: document.getElementById("media-location-modal-title"),
        locations: document.getElementById("media-location-step-locations"),
        preview,
        back: document.getElementById("back-media-location-btn"),
        next: document.getElementById("next-media-location-btn"),
        run,
        message: document.getElementById("media-location-message"),
    };
}

/**
 * Shows step 1, Locations, or step 2, Review. Review shows only the preview, so the fields
 * and Next give way to Back and Update Paths, and the Locations step in the strip becomes a
 * way back.
 *
 * @param {NonNullable<ReturnType<typeof dialogParts>>} parts
 * @param {1|2} step
 */
function showStep(parts, step) {
    const review = step === 2;
    if (parts.locations) {
        parts.locations.hidden = review;
    }
    if (parts.back) {
        parts.back.hidden = !review;
    }
    if (parts.next) {
        parts.next.hidden = review;
    }
    parts.run.hidden = !review;
    parts.run.disabled = !review;
    parts.modal.querySelectorAll(".step-progress-step").forEach((item) => {
        const itemStep = Number(/** @type {HTMLElement} */ (item).dataset.step);
        item.classList.toggle("is-active", itemStep === step);
        item.classList.toggle("is-done", itemStep < step);
        if (itemStep === 1 && review) {
            item.setAttribute("role", "button");
            item.setAttribute("tabindex", "0");
        } else {
            item.removeAttribute("role");
            item.removeAttribute("tabindex");
        }
    });
}

/**
 * Withdraws the preview, because the fields no longer say what it describes, and shows the
 * Locations step again.
 *
 * @param {NonNullable<ReturnType<typeof dialogParts>>} parts
 */
function withdrawPreview(parts) {
    parts.preview.replaceChildren();
    showStep(parts, 1);
    setModalMessageEl(parts.message, "", "");
}

/**
 * Goes back from Review to Locations with the fields as they were.
 *
 * @param {NonNullable<ReturnType<typeof dialogParts>>} parts
 */
function backToLocations(parts) {
    withdrawPreview(parts);
    parts.newField.focus();
}

/**
 * @typedef {object} MediaLocationScope The library a move is scoped to.
 * @property {string} libraryId The library's database id.
 * @property {string} name What the title names as moving: the library or the path.
 */

/**
 * Opens the dialog on Locations. With both locations given, as the path dialog gives them, it
 * checks the move at once and opens Review when the move can run. Otherwise it opens on the
 * suggested current location and an empty new one.
 * A scope limits the move to one library and names it in the title, and without one the move
 * covers every library.
 *
 * @param {string} [oldPrefix]
 * @param {string} [newPrefix]
 * @param {MediaLocationScope|null} [scope]
 */
export function openMediaLocationDialog(oldPrefix, newPrefix, scope = null) {
    const parts = dialogParts();
    if (!parts) {
        return;
    }

    if (parts.libraryField) {
        parts.libraryField.value = scope?.libraryId || "0";
    }
    if (parts.title) {
        parts.title.textContent = scope ? `Change Location: ${isolate(scope.name)}` : ALL_LIBRARIES_TITLE;
    }
    parts.oldField.value = oldPrefix ?? (parts.oldField.dataset.suggested || "");
    parts.newField.value = newPrefix ?? "";
    withdrawPreview(parts);
    openModal(parts.modal);

    if (parts.oldField.value !== "" && parts.newField.value !== "") {
        parts.form.requestSubmit();
        return;
    }
    (parts.oldField.value === "" ? parts.oldField : parts.newField).focus();
}

/**
 * Queues the move the standing preview describes and closes the dialog.
 *
 * @param {NonNullable<ReturnType<typeof dialogParts>>} parts
 * @returns {Promise<void>}
 */
async function runMove(parts) {
    const ready = parts.preview.querySelector("[data-media-location-ready]");
    if (!(ready instanceof HTMLElement)) {
        return;
    }

    parts.run.disabled = true;
    setModalMessageEl(parts.message, "Queuing the move…", "pending");
    const result = await requestJson("/settings/libraries/media-location/move", {
        form: {old_prefix: ready.dataset.oldPrefix || "", new_prefix: ready.dataset.newPrefix || "", library_id: ready.dataset.libraryId || "0"},
    });
    if (!result.ok) {
        setModalMessageEl(parts.message, result.message, "error");
        parts.run.disabled = false;
        return;
    }

    const jobId = String(result.data?.job_id ?? "");
    if (jobId !== "" && jobId !== "0") {
        pendingMoves.add(jobId);
        watchMoves();
    }
    closeModal(parts.modal);
    toast.info("Change Media Location is queued. The paths on this page change when it finishes.");
}

/** Draws the libraries again when a queued move completes, and reports one that did not. */
function watchMoves() {
    if (watchingMoves) {
        return;
    }
    watchingMoves = true;

    // mercure.js redispatches every task message on the window, and this page subscribes to the
    // tasks topic, so this needs no subscription of its own.
    window.addEventListener("task-progress-event", (event) => {
        const payload = parsePayload(/** @type {CustomEvent} */ (event).detail, {objectOnly: true});
        if (payload === null) {
            return;
        }
        settleMove(String(payload.task_job_id ?? "").trim(), String(payload.status ?? ""), String(payload.message ?? ""));
    });
    // A move that ended while live updates were down sent its end to nobody, so each one still
    // waited on is read once.
    document.body.addEventListener("live-updates-opened", () => {
        [...pendingMoves].forEach((jobId) => followJob(jobId, ({status, message}) => settleMove(jobId, status, message)));
    });
}

/**
 * Draws the libraries again when a queued move completed, and reports one that did not.
 *
 * @param {string} jobId
 * @param {string} status
 * @param {string} message
 */
function settleMove(jobId, status, message) {
    if (!pendingMoves.has(jobId) || !TERMINAL_STATUSES.includes(status)) {
        return;
    }

    pendingMoves.delete(jobId);
    if (status === "completed") {
        onMovesDone();
        return;
    }
    const said = message.trim();
    toast.error(said !== "" ? said : "Change Media Location did not finish. Its run on the Task Dashboard page has the log.", {placement: "stack"});
}

/**
 * Asks whether the files under an edited path moved, when the edit leaves indexed files
 * behind. The answer is `move`, `keep` or null for Cancel, and an empty string when there is
 * nothing to ask, which includes a count that could not be read.
 *
 * @param {string} origPath
 * @param {string} path
 * @returns {Promise<string|null>}
 */
async function askWhetherFilesMoved(origPath, path) {
    const result = await requestJson("/settings/libraries/media-location/files-left-behind", {
        form: {orig_path: origPath, path},
    });
    const files = Number(result.data?.files ?? 0);
    if (!result.ok || !(files > 0)) {
        return "";
    }

    const answer = await confirmAsk({
        title: "Did the files move?",
        variant: "primary",
        message: `The library holds ${countText(files, "file", "files")} under the old path. Re-point Files keeps them, their history, and their metadata at the new path, after a preview. Save as New Folder reads the new path from the start, and the files under the old path leave the Media Table with their MediaInfo data and the release details you edited.`,
        detail: [
            {text: String(result.data?.old_path ?? origPath), break: true},
            {text: String(result.data?.new_path ?? path), break: true},
        ],
        okLabel: "Re-point Files",
        altOk: {label: "Save as New Folder"},
    });
    if (answer.choice === "ok") {
        return "move";
    }

    return answer.choice === "alt" ? "keep" : null;
}

/**
 * Puts the moved-files question in front of the path dialog's save. The answer travels as
 * `location_choice`, and LibraryController::upsertPath() reads `move` as a request to keep the
 * stored path and open this dialog, which its response does once the swap settles.
 *
 * @param {() => void} beforeRepoint readies the path dialog to save its stored path
 */
function wirePathDialogQuestion(beforeRepoint) {
    const form = document.getElementById("path-form");
    const choice = document.getElementById("path-location-choice");
    const orig = document.getElementById("path-orig");
    const input = document.getElementById("path-input");
    if (!(form instanceof HTMLFormElement) || !(choice instanceof HTMLInputElement)
        || !(orig instanceof HTMLInputElement) || !(input instanceof HTMLInputElement)) {
        return;
    }

    form.addEventListener("htmx:confirm", (event) => {
        if (!isOwnHtmxRequest(form, event) || choice.value !== "" || orig.value === "") {
            return;
        }
        const detail = /** @type {{issueRequest?: (skipConfirmation?: boolean) => void}} */ (/** @type {CustomEvent} */ (event).detail);
        const issueRequest = detail?.issueRequest;
        if (typeof issueRequest !== "function") {
            return;
        }

        event.preventDefault();
        void askWhetherFilesMoved(orig.value, input.value).then((answer) => {
            if (answer === null) {
                return;
            }
            if (answer === "move") {
                beforeRepoint();
            }
            choice.value = answer;
            issueRequest(true);
        });
    });

    // The answer belongs to one save, so it never outlives the request that carried it.
    form.addEventListener("htmx:afterRequest", (event) => {
        if (isOwnHtmxRequest(form, event)) {
            choice.value = "";
        }
    });
}

/**
 * Wires the dialog and the path dialog's question on the Libraries page. The scan
 * menu of All Libraries and the library and path menus open the dialog themselves.
 *
 * `beforeRepoint` runs when the user answers Re-point Files, before the path dialog saves.
 * The media servers were asked about the typed path, which they do not know until the move
 * adds its mapping, so their suggested check marks would clear the stored path's servers.
 * `onMoved` runs when a move this page queued completed, and draws the libraries again in place.
 *
 * @param {{beforeRepoint?: () => void, onMoved?: () => void}} [options]
 */
export function initMediaLocationDialog({beforeRepoint = () => {}, onMoved = () => {}} = {}) {
    const parts = dialogParts();
    if (!parts) {
        return;
    }
    onMovesDone = onMoved;

    const close = () => closeModal(parts.modal);
    document.getElementById("close-media-location-modal")?.addEventListener("click", close);
    document.getElementById("cancel-media-location-modal")?.addEventListener("click", close);
    wireModalBackdropClose(parts.modal, close);

    [parts.oldField, parts.newField].forEach((field) => field.addEventListener("input", () => withdrawPreview(parts)));

    // HTMX fires afterRequest on the form once the preview is swapped in. A move that can run
    // opens Review, and a refusal stays under the Locations fields.
    parts.form.addEventListener("htmx:afterRequest", (event) => {
        if (!isOwnHtmxRequest(parts.form, event)) {
            return;
        }
        const detail = /** @type {{successful?: boolean}} */ (/** @type {CustomEvent} */ (event).detail);
        if (detail?.successful !== true) {
            setModalMessageEl(parts.message, "The preview could not be read.", "error");
            return;
        }
        if (parts.preview.querySelector("[data-media-location-ready]") !== null) {
            showStep(parts, 2);
            parts.run.focus();
        }
    });
    parts.run.addEventListener("click", () => void runMove(parts));
    parts.back?.addEventListener("click", () => backToLocations(parts));

    // The Locations step in the strip is a button only while Review shows.
    const locationsStep = parts.modal.querySelector('.step-progress-step[data-step="1"]');
    locationsStep?.addEventListener("click", () => {
        if (locationsStep.getAttribute("role") === "button") {
            backToLocations(parts);
        }
    });
    locationsStep?.addEventListener("keydown", (event) => {
        const key = /** @type {KeyboardEvent} */ (event).key;
        if (locationsStep.getAttribute("role") === "button" && (key === "Enter" || key === " ")) {
            event.preventDefault();
            backToLocations(parts);
        }
    });

    // LibraryController::upsertPath() names this event after the path dialog's Re-point Files.
    document.body.addEventListener("media-location-open", (event) => {
        const detail = /** @type {{old_prefix?: string, new_prefix?: string}} */ (/** @type {CustomEvent} */ (event).detail);
        openMediaLocationDialog(String(detail?.old_prefix ?? ""), String(detail?.new_prefix ?? ""));
    });

    wirePathDialogQuestion(beforeRepoint);
}
