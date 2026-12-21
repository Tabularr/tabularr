/**
 * The edits of a step of Edit Subtitles that fit their file no longer, because a run or another program
 * changed the file, or took it away, while the dialog was open.
 *
 * The server finds them, and names each with the reason in the step it draws. They leave the step, so no
 * Apply saves them over the changed file, and what the person wrote stays above the step as text to copy
 * until they discard it.
 */

import {registerActions} from "app/actions";
import {calloutHtml} from "app/callout";
import {iconHtml} from "app/icons";
import {cuesOf, editsOf, lostEdits, loseEdits} from "app/subtitle-step-table";
import {cueTime} from "app/subtitle-step-sync";

/**
 * Takes the edits the drawn step names out of it and keeps what they wrote.
 *
 * @param {ParentNode} drawn the step about to be placed
 * @param {((key: string) => string) | null} textOf the cues a person changed in the Edit step, as text
 */
export function setLostEditsAside(drawn, textOf) {
    const script = drawn.querySelector("[data-lost-edits]");
    if (!script) {
        return;
    }
    /** @type {{key: string, reason: string}[]} */
    const lost = JSON.parse(script.textContent || "[]");
    script.remove();
    lost.forEach(({key, reason}) => loseEdits(key, reason, cuesOf(key) === null ? pencilEdits(key) : textOf?.(key) ?? ""));
}

/**
 * The text a person wrote for single cues with the pencil, each under the time its cue starts.
 *
 * @param {string} key
 * @returns {string}
 */
function pencilEdits(key) {
    return Object.entries(editsOf(key))
        .map(([cue, text]) => /** @type {[number, string]} */ ([parseInt(cue, 10) || 0, text]))
        .sort(([left], [right]) => left - right)
        .map(([start, text]) => `${cueTime(start)}\n${text}`)
        .join("\n\n");
}

/** @param {ParentNode} root Shows the edits that were set aside above the step, or nothing when there are none. */
export function paintLostEdits(root) {
    const host = root.querySelector("[data-step-lost]");
    if (!(host instanceof HTMLElement)) {
        return;
    }
    host.hidden = lostEdits().length === 0;
    host.replaceChildren(...lostEdits().map(({key, reason, text}) => {
        const block = document.createElement("div");
        block.className = "sm-lost-edit";
        block.innerHTML = calloutHtml(reason, {tone: "warning", icon: "status-warning", small: true, breakAll: true}) + `
            <textarea class="control control--fill" rows="4" readonly aria-label="Your edits"></textarea>
            <div class="sm-lost-edit-actions">
                <button type="button" class="btn btn--xs" data-action="clipboard.copy">${iconHtml("copy-action", "button-icon")} Copy Edits</button>
                <button type="button" class="btn btn--xs btn--ghost" data-action="subtitles.discard-lost">Discard Edits</button>
            </div>`;
        const box = block.querySelector("textarea");
        const [copy, discard] = /** @type {NodeListOf<HTMLElement>} */ (block.querySelectorAll("button"));
        if (box) {
            box.value = text;
        }
        copy.dataset.copyText = text;
        discard.dataset.key = key;
        return block;
    }));
}

registerActions({
    "subtitles.discard-lost": (button) => {
        loseEdits(String(button.dataset.key || ""), null);
        const root = button.closest("[data-step-slot]") ?? document;
        paintLostEdits(root);
    },
});
