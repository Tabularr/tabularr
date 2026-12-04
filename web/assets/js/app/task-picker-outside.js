/**
 * The Outside Libraries half of the task picker's folder step.
 *
 * While "Tasks Outside Libraries" is Allowed, the step offers a switch between the library
 * folder picker and one folder typed or chosen anywhere on the server. Each change of that
 * folder asks `/ui/work-folders/check` what a launch there would run in, and the sentence
 * it answers with is shown under the field before anything is created. Continue is enabled
 * only by an answer that allows the launch, and the folder then goes to the task tiles as
 * the one target, which the launch turns into a work folder.
 *
 * The answers arrive out of order when the user types faster than the server replies, so
 * each carries a sequence number and only the latest one is shown.
 */

import {csrfHeaders} from "app/csrf";
import {requestJson} from "app/json-request";
import {setInlineStatus} from "app/inline-status";

/** @typedef {"libraries" | "outside"} FoldersScope */

/** @type {FoldersScope} */
let scope = "libraries";

/** The folder the last allowing answer was for, or "" when there is none. */
let allowedTarget = "";

let checkSequence = 0;

/** @type {ReturnType<typeof setTimeout> | null} */
let checkTimer = null;

/** How long typing pauses before the folder is checked, in milliseconds. */
const CHECK_DELAY_MS = 300;

/** @type {() => void} */
let onChange = () => {
};

/**
 * Registers what runs when the scope or the allowed folder changes, so the picker can
 * enable its Continue button.
 *
 * @param {() => void} callback
 */
export function onOutsideChange(callback) {
    onChange = callback;
}

/** @returns {FoldersScope} */
export function foldersScope() {
    return scope;
}

/** The folder a launch may run on, or "" while none is allowed. */
export function outsideTarget() {
    return scope === "outside" ? allowedTarget : "";
}

/**
 * @param {string} path
 * @returns {Promise<{ok: boolean, allowed: boolean, status: string, message: string}>}
 */
async function fetchCheck(path) {
    let url;
    try {
        url = "/ui/work-folders/check?path=" + encodeURIComponent(path);
    } catch {
        return {ok: false, allowed: false, status: "refused", message: "The folder could not be checked."};
    }
    // The check asks the disk about the folder, so the server takes it only with the token.
    const response = await requestJson(url, {headers: csrfHeaders()});
    if (!response.ok && !response.data) {
        return {ok: false, allowed: false, status: "refused", message: "The folder could not be checked."};
    }
    const json = response.data;

    return {
        ok: response.ok && json?.ok === true,
        allowed: json?.allowed === true,
        status: String(json?.status || ""),
        message: response.ok ? String(json?.message || "") : response.message,
    };
}

/**
 * Shows the scope switch when outside tasks are allowed and hides it otherwise. The answer is
 * asked for each time the step opens, because the setting can change in another tab.
 */
export async function refreshOutsideAvailability() {
    const switcher = document.getElementById("task-picker-folders-scope");
    if (!switcher) {
        return;
    }
    const answer = await fetchCheck("");
    switcher.hidden = !answer.allowed;
    if (!answer.allowed && scope === "outside") {
        setFoldersScope("libraries");
    }
}

/**
 * Switches the step between the library folder picker and the outside folder field.
 *
 * @param {FoldersScope} next
 */
export function setFoldersScope(next) {
    scope = next === "outside" ? "outside" : "libraries";
    document.querySelectorAll("#task-picker-folders-scope [data-folders-scope]").forEach((button) => {
        button.setAttribute("aria-pressed", button.getAttribute("data-folders-scope") === scope ? "true" : "false");
    });
    const picker = document.getElementById("task-picker-folders-picker");
    const intro = document.getElementById("task-picker-folders-intro");
    const outside = document.getElementById("task-picker-folders-outside");
    if (picker) {
        picker.hidden = scope === "outside";
    }
    if (intro) {
        intro.hidden = scope === "outside";
    }
    if (outside) {
        outside.hidden = scope !== "outside";
    }
    if (scope === "outside") {
        const input = document.getElementById("task-picker-outside-path");
        if (input instanceof HTMLInputElement) {
            input.focus();
        }
    }
    onChange();
}

/**
 * Puts the step back to the library picker with an empty folder field, for a picker that
 * opens again.
 */
export function resetOutside() {
    checkSequence++;
    if (checkTimer !== null) {
        clearTimeout(checkTimer);
        checkTimer = null;
    }
    allowedTarget = "";
    const input = document.getElementById("task-picker-outside-path");
    if (input instanceof HTMLInputElement) {
        input.value = "";
    }
    showCheck("", "");
    setFoldersScope("libraries");
}

/**
 * Checks the typed folder after a pause, and shows what a launch there would run in.
 *
 * @param {string} value
 */
export function outsidePathChanged(value) {
    allowedTarget = "";
    onChange();
    if (checkTimer !== null) {
        clearTimeout(checkTimer);
    }
    const path = value.trim();
    const sequence = ++checkSequence;
    if (path === "") {
        showCheck("", "");
        return;
    }
    checkTimer = setTimeout(() => {
        checkTimer = null;
        void fetchCheck(path).then((answer) => {
            if (sequence !== checkSequence) {
                return;
            }
            allowedTarget = answer.ok ? path : "";
            showCheck(answer.message, answer.ok ? "success" : "error");
            onChange();
        });
    }, CHECK_DELAY_MS);
}

/**
 * @param {string} message
 * @param {"success" | "error" | ""} tone
 */
function showCheck(message, tone) {
    setInlineStatus(document.getElementById("task-picker-outside-check"), message, {tone});
}
