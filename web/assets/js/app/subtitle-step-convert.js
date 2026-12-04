/**
 * Step 2's Convert panel: the target format, and the Before and After switch.
 *
 * The target format is a run option, so choosing one asks for step 2 again, because the
 * preview and the router's refusals depend on it. Before and After choose what the sample cue
 * and the video show, the source as it is or the text the Apply writes, without a request.
 * The choice holds across the redraws of one step 2.
 */

import {registerActions} from "app/actions";
import {clearResults} from "app/subtitle-diff";
import {useSubtitles} from "app/subtitle-step-player";
import {requestStepRender, setOption} from "app/subtitle-step-table";

/** @type {"before" | "after"} */
let side = "after";

/** Shows After again, for a new step 2. */
export function resetConvert() {
    side = "after";
}

/**
 * Marks the side the panel shows and gives the video its subtitle.
 *
 * @param {ParentNode} root the modal
 */
export function paintConvert(root) {
    const panel = root.querySelector("[data-convert-panel]");
    if (!(panel instanceof HTMLElement)) {
        return;
    }
    panel.dataset.sideShown = side;
    panel.querySelectorAll("[data-action=\"subtitles.convert-side\"]").forEach((button) => {
        const on = /** @type {HTMLElement} */ (button).dataset.side === side;
        button.classList.toggle("is-active", on);
        button.setAttribute("aria-pressed", on ? "true" : "false");
    });
    useSubtitles(root, side === "after" ? afterSubtitles(root) : null);
}

/**
 * The text the Apply writes, as the video shows it, from the panel's JSON block.
 *
 * @param {ParentNode} root
 * @returns {Array<{kind: "ass" | "text", text: string}> | null}
 */
export function afterSubtitles(root) {
    const block = root.querySelector("[data-step-after-text]");
    if (!block) {
        return null;
    }
    try {
        const after = JSON.parse(block.textContent || "null");
        if (after && typeof after.text === "string") {
            return [{kind: after.kind === "ass" ? "ass" : "text", text: after.text}];
        }
    } catch {
        // A block that does not parse leaves the video on the source.
    }
    return null;
}

registerActions({
    "subtitles.convert-target": (element) => {
        const target = String(element.dataset.target || "");
        // The task's own default travels as no value, so a preset that sets none still matches.
        setOption("target_format", target === "" || target === element.dataset.default ? undefined : target);
        clearResults();
        requestStepRender();
    },
    "subtitles.convert-side": (element) => {
        side = element.dataset.side === "before" ? "before" : "after";
        const root = element.closest("#subtitle-manager");
        if (root instanceof HTMLElement) {
            paintConvert(root);
        }
    },
});
