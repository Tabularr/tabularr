/**
 * Step 2's Cover panel: the video with the cover script over it, the Position strip, the drag
 * on the box, Before and After, and Jump to Cue.
 *
 * A strip value or a drag redraws the box at once by rewriting the script's style line in the
 * browser. When the change ends it sets the option and asks for step 2 again, so the box on
 * screen becomes the script the Apply writes. Before shows the video with no subtitle, so the
 * burned-in line shows. The side and the picked cue hold across the redraws of one step 2.
 */

import {registerActions} from "app/actions";
import {diffRows} from "app/diff-view";
import {clearResults} from "app/subtitle-diff";
import {setVideoSize, videoSize} from "app/subtitle-step-layout";
import {replaceAss, stepPlayer, useSubtitles} from "app/subtitle-step-player";
import {focusKey, requestStepRender, setOption} from "app/subtitle-step-table";

export const MARGIN = "cover_bottom_margin";
export const FONT_SIZE = "cover_font_size";
export const BOX_PADDING = "cover_box_padding";

/** The field of the script's style line each strip option writes, counted from Name. */
const STYLE_FIELDS = {[FONT_SIZE]: 2, [BOX_PADDING]: 16, [MARGIN]: 21};

/** The height of a script that sets no `PlayResY`, as `CoverBoxStyle::SCRIPT_HEIGHT`. */
const SCRIPT_HEIGHT = 288;

/** How long a nudge waits for the next one before the preview reruns, in milliseconds. */
const NUDGE_SETTLE_MS = 350;

/** @type {"before" | "after"} */
let side = "after";
let pickedPos = -1;
let pickedFocus = "";
let nudgeTimer = 0;

/** @type {{pointerId: number, startY: number, startMargin: number, pictureHeight: number, host: HTMLElement, moved: boolean} | null} */
let drag = null;

/** Shows After with no cue picked, for a new step 2. */
export function resetCover() {
    side = "after";
    pickedPos = -1;
    pickedFocus = "";
    window.clearTimeout(nudgeTimer);
    drag = null;
}

/**
 * Marks the side and the picked cue, and gives the video its subtitle.
 *
 * @param {ParentNode} root the modal
 */
export function paintCover(root) {
    const panel = root.querySelector("[data-cover-panel]");
    if (!(panel instanceof HTMLElement)) {
        return;
    }
    if (focusKey() !== pickedFocus) {
        pickedFocus = focusKey();
        pickedPos = -1;
    }
    panel.dataset.sideShown = side;
    panel.querySelectorAll("[data-action=\"subtitles.cover-side\"]").forEach((button) => {
        const on = /** @type {HTMLElement} */ (button).dataset.side === side;
        button.classList.toggle("is-active", on);
        button.setAttribute("aria-pressed", on ? "true" : "false");
    });
    coverRows(panel).forEach((row) => row.mark("is-picked", Number(row.data.pos) === pickedPos));
    const script = scriptOf(panel);
    if (script !== "") {
        useSubtitles(root, side === "after" ? [{kind: "ass", text: liveScript(panel, script)}] : []);
    }
}

/**
 * The script the server drew for the focused subtitle, or an empty string.
 *
 * @param {ParentNode} panel
 * @returns {string}
 */
function scriptOf(panel) {
    const block = panel.querySelector("[data-cover-script]");
    if (!block) {
        return "";
    }
    try {
        const parsed = JSON.parse(block.textContent || "{}");
        return typeof parsed?.script === "string" ? parsed.script : "";
    } catch {
        return "";
    }
}

/**
 * The script with the strip's values in its style line, so a value the server has not drawn
 * yet already shows.
 *
 * @param {ParentNode} panel
 * @param {string} script
 * @returns {string}
 */
function liveScript(panel, script) {
    return patchStyle(script, {
        [MARGIN]: stripValue(panel, MARGIN),
        [FONT_SIZE]: stripValue(panel, FONT_SIZE),
        [BOX_PADDING]: stripValue(panel, BOX_PADDING),
    });
}

/**
 * The script with these values written into its one style line, as `CoverAssWriter` writes
 * them. A value that is not a number leaves its field as it is.
 *
 * @param {string} script
 * @param {Record<string, number | null>} values
 * @returns {string}
 */
export function patchStyle(script, values) {
    return script.replace(/^Style: (.*)$/m, (line, body) => {
        const fields = String(body).split(",");
        Object.entries(values).forEach(([key, value]) => {
            const index = STYLE_FIELDS[/** @type {keyof typeof STYLE_FIELDS} */ (key)];
            if (index !== undefined && value !== null && Number.isFinite(value) && index < fields.length) {
                fields[index] = key === MARGIN ? String(Math.round(value)) : styleNumber(value);
            }
        });
        return "Style: " + fields.join(",");
    });
}

/**
 * A size as `CoverAssWriter::number()` writes it: two decimals at most, and at least one.
 *
 * @param {number} value
 * @returns {string}
 */
export function styleNumber(value) {
    const text = value.toFixed(2).replace(/0+$/, "");
    return text.endsWith(".") ? text + "0" : text;
}

/**
 * The strip's value for an option, or null when its field is empty or not a number.
 *
 * @param {ParentNode} panel
 * @param {string} key
 * @returns {number | null}
 */
function stripValue(panel, key) {
    const input = panel.querySelector(`input[type="number"][data-cover-field="${key}"]`);
    if (!(input instanceof HTMLInputElement) || input.value.trim() === "") {
        return null;
    }
    const value = Number(input.value);
    return Number.isFinite(value) ? value : null;
}

/**
 * The value an input holds, kept inside its range.
 *
 * @param {HTMLInputElement} input
 * @param {number} value
 * @returns {number}
 */
function clampTo(input, value) {
    const min = Number(input.min);
    const max = Number(input.max);
    return Math.min(Number.isFinite(max) && input.max !== "" ? max : value, Math.max(Number.isFinite(min) && input.min !== "" ? min : value, value));
}

/**
 * Writes a value into every strip field of its option and its percentage of the picture
 * height, and redraws the box. The field being typed in keeps its text.
 *
 * @param {HTMLElement} panel
 * @param {string} key
 * @param {number} value
 * @param {Element | null} typing
 */
function showValue(panel, key, value, typing) {
    panel.querySelectorAll(`[data-cover-field="${key}"]`).forEach((field) => {
        if (field instanceof HTMLInputElement && field !== typing) {
            field.value = String(value);
        }
    });
    const percent = panel.querySelector(`[data-cover-percent="${key}"]`);
    if (percent) {
        percent.textContent = (value / SCRIPT_HEIGHT * 100).toFixed(1) + "%";
    }
    const script = scriptOf(panel);
    if (script !== "" && side === "after") {
        const root = panel.closest("#subtitle-manager");
        if (root) {
            replaceAss(root, liveScript(panel, script));
        }
    }
}

/**
 * Sets the option a strip field holds and asks for step 2 again.
 *
 * @param {string} key
 * @param {number} value
 */
function commit(key, value) {
    setOption(key, value);
    clearResults();
    requestStepRender();
}

/**
 * The picture the video shows inside its element, which letterboxing makes smaller than the
 * element, in page coordinates.
 *
 * @param {HTMLVideoElement} video
 * @returns {DOMRect | null}
 */
function pictureRect(video) {
    const box = video.getBoundingClientRect();
    if (box.width === 0 || box.height === 0 || video.videoWidth === 0 || video.videoHeight === 0) {
        return null;
    }
    const scale = Math.min(box.width / video.videoWidth, box.height / video.videoHeight);
    const width = video.videoWidth * scale;
    const height = video.videoHeight * scale;
    return new DOMRect(box.left + (box.width - width) / 2, box.top + (box.height - height) / 2, width, height);
}

/**
 * Where the box of a one-line cue sits on the picture, from the strip's values, with a little
 * room around it for the pointer.
 *
 * @param {HTMLElement} panel
 * @param {DOMRect} picture
 * @returns {DOMRect}
 */
function boxZone(panel, picture) {
    const scale = picture.height / SCRIPT_HEIGHT;
    const margin = stripValue(panel, MARGIN) ?? 0;
    const size = stripValue(panel, FONT_SIZE) ?? 20;
    const padding = stripValue(panel, BOX_PADDING) ?? 0;
    const bottom = picture.bottom - margin * scale + 6;
    const height = (size * 1.15 + padding * 2) * scale + 12;
    const width = picture.width * 0.6;
    return new DOMRect(picture.left + (picture.width - width) / 2, bottom - height, width, height);
}

/**
 * The box zone under a pointer on the Cover panel's video, or null when the pointer is
 * elsewhere, on a button, the seek bar, or the Audio menu, whose open list can lie over the picture,
 * or the box is hidden. The player's control bar spans
 * the bottom of the picture where the box sits, so only its controls themselves win.
 *
 * @param {PointerEvent} event
 * @returns {{panel: HTMLElement, host: HTMLElement, picture: DOMRect} | null}
 */
function zoneAt(event) {
    const target = event.target;
    if (!(target instanceof Element) || side !== "after" || target.closest("button, input, .shaka-range-container, .sm-audio")) {
        return null;
    }
    const host = target.closest("[data-cover-panel] [data-step-player]");
    const panel = host?.closest("[data-cover-panel]");
    const video = host?.querySelector("video");
    if (!(host instanceof HTMLElement) || !(panel instanceof HTMLElement) || !(video instanceof HTMLVideoElement)) {
        return null;
    }
    const picture = pictureRect(video);
    if (!picture) {
        return null;
    }
    const zone = boxZone(panel, picture);
    const inside = event.clientX >= zone.left && event.clientX <= zone.right && event.clientY >= zone.top && event.clientY <= zone.bottom;
    return inside ? {panel, host, picture} : null;
}

/**
 * Draws the bottom margin as a band from the picture's bottom edge while the box is dragged,
 * or removes the band with a null margin.
 *
 * @param {HTMLElement} host
 * @param {number | null} margin
 */
function paintGuide(host, margin) {
    const video = host.querySelector("video");
    const picture = margin === null || !(video instanceof HTMLVideoElement) ? null : pictureRect(video);
    let guide = host.querySelector(":scope > .sm-cover-guide");
    if (!picture || margin === null) {
        guide?.remove();
        return;
    }
    if (!(guide instanceof HTMLElement)) {
        guide = document.createElement("div");
        guide.className = "sm-cover-guide";
        guide.setAttribute("aria-hidden", "true");
        guide.append(document.createElement("b"));
        host.append(guide);
    }
    const frame = host.getBoundingClientRect();
    const height = margin * picture.height / SCRIPT_HEIGHT;
    Object.assign(/** @type {HTMLElement} */ (guide).style, {
        left: `${picture.left - frame.left}px`,
        width: `${picture.width}px`,
        top: `${picture.bottom - frame.top - height}px`,
        height: `${height}px`,
    });
    const label = guide.querySelector("b");
    if (label) {
        label.textContent = String(margin);
    }
}

/** @param {PointerEvent} event */
function startDrag(event) {
    if (event.button !== 0) {
        return;
    }
    const zone = zoneAt(event);
    if (!zone) {
        return;
    }
    event.preventDefault();
    event.stopPropagation();
    drag = {
        pointerId: event.pointerId,
        startY: event.clientY,
        startMargin: stripValue(zone.panel, MARGIN) ?? 0,
        pictureHeight: zone.picture.height,
        host: zone.host,
        moved: false,
    };
    zone.host.setPointerCapture?.(event.pointerId);
    zone.host.classList.add("is-dragging-box");
    paintGuide(zone.host, drag.startMargin);
}

/** @param {PointerEvent} event */
function moveDrag(event) {
    if (!drag) {
        const host = event.target instanceof Element ? event.target.closest("[data-cover-panel] [data-step-player]") : null;
        if (host instanceof HTMLElement) {
            host.classList.toggle("is-over-box", zoneAt(event) !== null);
        }
        return;
    }
    if (event.pointerId !== drag.pointerId) {
        return;
    }
    const panel = drag.host.closest("[data-cover-panel]");
    const input = panel?.querySelector(`input[type="number"][data-cover-field="${MARGIN}"]`);
    if (!(panel instanceof HTMLElement) || !(input instanceof HTMLInputElement)) {
        return;
    }
    const value = Math.round(clampTo(input, drag.startMargin - (event.clientY - drag.startY) * SCRIPT_HEIGHT / drag.pictureHeight));
    drag.moved = drag.moved || value !== drag.startMargin;
    showValue(panel, MARGIN, value, null);
    paintGuide(drag.host, value);
}

/** @param {PointerEvent} event */
function endDrag(event) {
    if (!drag || event.pointerId !== drag.pointerId) {
        return;
    }
    const ended = drag;
    drag = null;
    ended.host.classList.remove("is-dragging-box");
    paintGuide(ended.host, null);
    ended.host.releasePointerCapture?.(event.pointerId);
    // A drag is not a click, so the player does not take it as play or pause. The click
    // follows its pointerup in the same task, so the guard ends with that task, and a
    // canceled drag, which no click follows, leaves the next click alone.
    if (event.type === "pointerup") {
        const swallow = (/** @type {MouseEvent} */ click) => {
            click.stopPropagation();
            click.preventDefault();
        };
        document.addEventListener("click", swallow, {capture: true, once: true});
        window.setTimeout(() => document.removeEventListener("click", swallow, {capture: true}), 0);
    }
    const panel = ended.host.closest("[data-cover-panel]");
    const value = panel instanceof HTMLElement ? stripValue(panel, MARGIN) : null;
    if (ended.moved && value !== null) {
        commit(MARGIN, value);
    }
}

document.addEventListener("pointerdown", startDrag, {capture: true});
document.addEventListener("pointermove", moveDrag);
document.addEventListener("pointerup", endDrag);
document.addEventListener("pointercancel", endDrag);

/**
 * @param {ParentNode} panel
 * @returns {import("app/subtitle-step-rows").ListRow[]} every row of the panel's diff, in the page or not
 */
function coverRows(panel) {
    const diff = panel.querySelector("[data-diff]");
    return diff instanceof HTMLElement ? diffRows(diff) : [];
}

/**
 * The row Jump to Cue goes to: the picked one, else the first that shows a bottom cue.
 *
 * @param {ParentNode} panel
 * @returns {import("app/subtitle-step-rows").ListRow | null}
 */
function jumpRow(panel) {
    const rows = coverRows(panel);
    return rows.find((row) => Number(row.data.pos) === pickedPos)
        ?? rows.find((row) => row.data.top === "0")
        ?? rows[0]
        ?? null;
}

/**
 * Seeks the panel's video into the cue and pauses there, showing a hidden video first.
 *
 * @param {HTMLElement} root
 * @param {number} seconds
 */
async function jumpTo(root, seconds) {
    if (videoSize(root) === "hidden") {
        setVideoSize(root, "large");
    }
    let player = stepPlayer(root);
    for (let wait = 0; !player && wait < 100; wait++) {
        await new Promise((resolve) => window.setTimeout(resolve, 100));
        player = stepPlayer(root);
    }
    if (player) {
        player.video.pause();
        player.seek(seconds);
    }
}

registerActions({
    "subtitles.cover-side": (element) => {
        side = element.dataset.side === "before" ? "before" : "after";
        const root = element.closest("#subtitle-manager");
        if (root instanceof HTMLElement) {
            paintCover(root);
        }
    },
    "subtitles.cover-live": (element) => {
        const panel = element.closest("[data-cover-panel]");
        const key = String(element.dataset.coverField || "");
        if (!(panel instanceof HTMLElement) || !(element instanceof HTMLInputElement) || element.value.trim() === "") {
            return;
        }
        const value = Number(element.value);
        if (Number.isFinite(value)) {
            showValue(panel, key, clampTo(element, value), element);
        }
    },
    "subtitles.cover-commit": (element) => {
        const key = String(element.dataset.coverField || "");
        if (!(element instanceof HTMLInputElement) || element.value.trim() === "" || !Number.isFinite(Number(element.value))) {
            return;
        }
        const value = clampTo(element, Number(element.value));
        element.value = String(value);
        commit(key, value);
    },
    "subtitles.cover-nudge": (element, event) => {
        const panel = element.closest("[data-cover-panel]");
        const input = panel?.querySelector(`input[type="number"][data-cover-field="${MARGIN}"]`);
        if (!(panel instanceof HTMLElement) || !(input instanceof HTMLInputElement)) {
            return;
        }
        const step = Number(element.dataset.step || 0) * (event instanceof MouseEvent && event.shiftKey ? 10 : 1);
        const value = clampTo(input, (stripValue(panel, MARGIN) ?? 0) + step);
        showValue(panel, MARGIN, value, null);
        window.clearTimeout(nudgeTimer);
        nudgeTimer = window.setTimeout(() => commit(MARGIN, value), NUDGE_SETTLE_MS);
    },
    "subtitles.cover-pick": (element, event) => {
        if (event.target instanceof Element && event.target.closest("button")) {
            return;
        }
        pickedPos = Number(element.dataset.pos);
        const root = element.closest("#subtitle-manager");
        if (root instanceof HTMLElement) {
            paintCover(root);
        }
    },
    "subtitles.cover-jump": (element) => {
        const root = element.closest("#subtitle-manager");
        const panel = element.closest("[data-cover-panel]");
        const row = panel ? jumpRow(panel) : null;
        if (root instanceof HTMLElement && row) {
            pickedPos = Number(row.data.pos);
            paintCover(root);
            void jumpTo(root, Number(row.data.jump || row.data.start || 0) / 1000);
        }
    },
});
