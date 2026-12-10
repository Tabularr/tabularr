/**
 * Step 2's Sync to Audio panel: the switch that shows the video with the subtitle as it is now
 * or as Sync writes it, the Check buttons of the parts and the cue rows that play the video from
 * a line, and the audio track the check listens to.
 *
 * The server draws everything the check found. This module only feeds the step video the text
 * the switch names, which is the subtitle after the sync until a person picks Now, and asks for
 * step 2 again with another audio track or other speeds to try. A refusal's Ask Bazarr to Sync shows while the strip of
 * New Subtitles under the dialog offers it, and presses the strip's own button, so the ask has one
 * route and the strip shows how it ended.
 */

import {registerActions} from "app/actions";
import {stepPlayer, useSubtitles} from "app/subtitle-step-player";
import {requestStepRender, setOption} from "app/subtitle-step-table";

export const AUDIO_TRACK = "speech_audio_track";
export const SPEEDS = "speech_speeds";

/** @type {"now" | "after"} */
let view = "after";

/** Starts a new step with the video showing the subtitle after the sync. */
export function resetSpeech() {
    view = "after";
}

/**
 * Shows the switch's choice and gives the step video the text it names.
 *
 * @param {ParentNode} root
 */
export function paintSpeech(root) {
    const panel = root.querySelector("[data-speech-panel]");
    if (!(panel instanceof HTMLElement)) {
        return;
    }
    const shown = paintViews(root);
    const ask = panel.querySelector("[data-action=\"subtitles.speech-ask-bazarr\"]");
    if (ask instanceof HTMLElement) {
        ask.hidden = stripAsk(root) === null;
    }
    const text = subtitleOf(panel, shown);
    const host = panel.closest("#subtitle-manager");
    if (host instanceof HTMLElement && text) {
        useSubtitles(host, [text]);
    }
}

/**
 * Marks the switch's choice, the subtitle after the sync until a person picks Now, and returns
 * it. Step 2 calls it on a drawn step before the step enters the page as well, so the switch
 * arrives chosen and no frame shows the switch without one.
 *
 * @param {ParentNode} scope
 * @returns {"now" | "after"}
 */
export function paintViews(scope) {
    const panel = scope.querySelector("[data-speech-panel]");
    const shown = panel instanceof HTMLElement && panel.dataset.hasAfter === "1" ? view : "now";
    scope.querySelectorAll("[data-action=\"subtitles.speech-view\"]").forEach((button) => {
        const on = /** @type {HTMLElement} */ (button).dataset.view === shown;
        button.classList.toggle("is-active", on);
        button.setAttribute("aria-pressed", on ? "true" : "false");
    });

    return shown;
}

/**
 * The subtitle the video shows for a choice of the switch, from the JSON the server drew.
 *
 * @param {HTMLElement} panel
 * @param {"now" | "after"} shown
 * @returns {{kind: "ass" | "text", text: string} | null}
 */
export function subtitleOf(panel, shown) {
    const node = panel.querySelector(shown === "after" ? "[data-speech-after]" : "[data-speech-source]");
    let data = null;
    try {
        data = JSON.parse(node?.textContent || "null");
    } catch {
        data = null;
    }
    if (!data || typeof data.text !== "string") {
        return null;
    }
    return {kind: data.kind === "ass" ? "ass" : "text", text: data.text};
}

/**
 * Where a row or a part's Check button starts the video, in seconds: the line's time in the
 * subtitle the switch shows, or the time the button names.
 *
 * @param {HTMLElement} element
 * @param {"now" | "after"} shown
 * @returns {number}
 */
export function seekSeconds(element, shown) {
    if (element.dataset.seekMs !== undefined) {
        return Math.max(0, Number(element.dataset.seekMs || 0)) / 1000;
    }
    const at = shown === "after" ? element.dataset.afterMs : element.dataset.nowMs;
    return Math.max(0, Number(at || 0)) / 1000;
}

/**
 * The Ask Bazarr to Sync button of the strip that Edit Subtitles shows when it was opened from a
 * row of New Subtitles, while it can ask, or null.
 *
 * @param {ParentNode} root
 * @returns {HTMLButtonElement | null}
 */
function stripAsk(root) {
    const button = root.querySelector("#new-subtitles-strip [data-strip-ask=\"resync\"]");

    return button instanceof HTMLButtonElement && !button.disabled ? button : null;
}

registerActions({
    "subtitles.speech-ask-bazarr": (element) => {
        const root = element.closest("#subtitle-manager");
        stripAsk(root ?? document)?.click();
    },
    "subtitles.speech-view": (element) => {
        view = element.dataset.view === "now" ? "now" : "after";
        const root = element.closest("#subtitle-manager");
        if (root) {
            paintSpeech(root);
        }
    },
    "subtitles.speech-seek": (element) => {
        const panel = element.closest("[data-speech-panel]");
        const root = element.closest("#subtitle-manager");
        const host = root?.querySelector("[data-step-player]");
        const player = root ? stepPlayer(root) : null;
        if (!(panel instanceof HTMLElement) || !root || !player || !(host instanceof HTMLElement) || host.hidden) {
            return;
        }
        if (element.dataset.view === "after" && panel.dataset.hasAfter === "1" && view !== "after") {
            view = "after";
            paintSpeech(root);
        }
        player.seek(seekSeconds(element, panel.dataset.hasAfter === "1" ? view : "now"));
        player.play();
    },
    "subtitles.speech-track": (element) => {
        const input = element.querySelector("input[name=\"speech_audio_track\"]");
        const value = element.dataset.track ?? (input instanceof HTMLInputElement ? input.value : "0");
        const track = Math.max(0, Math.trunc(Number(value || 0)));
        setOption(AUDIO_TRACK, track === 0 ? undefined : track);
        requestStepRender();
    },
    "subtitles.speech-speeds": (element) => {
        const input = element.querySelector("input[name=\"speech_speeds\"]");
        const value = input instanceof HTMLInputElement ? input.value : "";
        setOption(SPEEDS, value === "" || value === "pal" ? undefined : value);
        requestStepRender();
    },
});
