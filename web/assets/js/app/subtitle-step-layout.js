/**
 * Step 2's frame around the video: the size switch, Hidden, Small or Large, and the list on
 * the left that folds to a rail.
 *
 * Clean, Fix, Basic Sync and Convert share one size, and Cover keeps its own, because its box
 * is dragged on the picture. Until a size is picked each action opens at the size it suits. A
 * panel with room for fewer than four cues opens Hidden, except Cover, and its counts take one
 * line.
 * The modal's root holds both sizes and the server remembers them, as it does Auto Scroll, the Edit
 * step's switch for following the video, which is on until a person turns it off. The list opens folded when
 * it holds one subtitle or the window is narrow, and a fold the user makes holds across the
 * redraws of one step 2.
 */

import {registerActions} from "app/actions";
import {postForm} from "app/csrf";
import {isNarrowWindow, onNarrowChange} from "app/narrow-window";
import {showVideo} from "app/subtitle-step-player";
import {stepAction} from "app/subtitle-step-table";

/** @typedef {"hidden" | "small" | "large"} VideoSize */

/**
 * The event the modal receives once step 2's video has been shown or hidden, so a panel whose
 * buttons need the video, such as Set In in Edit, turns them on or off.
 */
export const VIDEO_SIZE_EVENT = "subtitles:video-size";

/** The event the modal receives once Auto Scroll of the Edit step was turned on or off. */
export const AUTO_SCROLL_EVENT = "subtitles:auto-scroll";

/** The size each action with a video opens at until a size is picked. @type {Record<string, VideoSize>} */
const OPENING_SIZES = {clean: "hidden", fix: "small", edit: "small", sync: "hidden", convert: "small", cover: "large"};

/** How many cues a panel has room for before it gives its height to them. */
const CUES = 4;

/** The height of a cue and its reason, in px, and of one line of Basic Sync's list. */
const CUE_HEIGHT = 64;
const SYNC_CUE_HEIGHT = 34;

/** The height of the heads over the cues, in px. */
const HEAD_HEIGHT = 30;

/** The fold the user made, or null for the one the list's length gives. @type {boolean | null} */
let folded = null;

/** Whether the panel has room for fewer cues than it should show. */
let short = false;

/** Forgets the fold, for a new step 2. */
export function resetLayout() {
    folded = null;
    short = false;
}

/** The size the user picked, or "" until one is. @param {HTMLElement} root @returns {VideoSize | ""} */
function pickedSize(root) {
    const picked = stepAction() === "cover" ? root.dataset.coverVideoSize : root.dataset.videoSize;

    return picked === "hidden" || picked === "small" || picked === "large" ? picked : "";
}

/**
 * The size of the panel's video. One nobody picked is Hidden in a short panel, except in Cover,
 * whose box is dragged on the picture.
 *
 * @param {HTMLElement} root the modal
 * @returns {VideoSize}
 */
export function videoSize(root) {
    const action = stepAction();

    return pickedSize(root) || (short && action !== "cover" ? "hidden" : OPENING_SIZES[action] ?? "hidden");
}

/**
 * Whether the panel, at a size, has room for fewer than four cues under what stands above them.
 *
 * @param {HTMLElement} layout
 * @param {VideoSize} size
 * @returns {boolean}
 */
function isShort(layout, size) {
    const cues = layout.querySelector(".sm-vl-cues");
    const frame = layout.parentElement;
    if (!cues || !frame || frame.clientHeight === 0) {
        return false;
    }
    layout.dataset.videoSize = size;
    paintShort(layout, false);
    const room = frame.getBoundingClientRect().bottom - cues.getBoundingClientRect().top - layout.scrollTop;

    return room < HEAD_HEIGHT + CUES * (stepAction() === "sync" ? SYNC_CUE_HEIGHT : CUE_HEIGHT);
}

/**
 * Gives a short panel's height to the cues: the counts on one line that scrolls.
 *
 * @param {HTMLElement} layout
 * @param {boolean} on
 */
function paintShort(layout, on) {
    layout.toggleAttribute("data-short", on);
    layout.querySelector(".sm-vl-kinds > .diff-kinds")?.classList.toggle("diff-kinds--line", on);
}

/**
 * Takes a size for the panel's video, shows it and remembers it.
 *
 * @param {HTMLElement} root the modal
 * @param {VideoSize} size
 */
export function setVideoSize(root, size) {
    const cover = stepAction() === "cover";
    root.dataset[cover ? "coverVideoSize" : "videoSize"] = size;
    paintLayout(root);
    void postForm("/ui/subtitles/view", {field: cover ? "cover_video_size" : "video_size", value: size}).catch(() => {});
}

/**
 * Marks the size and the fold on a drawn step 2, and shows or hides its video.
 *
 * @param {HTMLElement} root the modal
 */
export function paintLayout(root) {
    const layout = root.querySelector("[data-step-layout]");
    const empty = layout?.classList.contains("is-empty") === true;
    if (layout instanceof HTMLElement && !empty) {
        short = isShort(layout, pickedSize(root) || (OPENING_SIZES[stepAction()] ?? "hidden"));
    }
    const size = videoSize(root);
    if (layout instanceof HTMLElement) {
        layout.dataset.videoSize = empty ? "hidden" : size;
        paintShort(layout, short && !empty);
    }
    paintSizes(root, size);
    showVideo(root, size !== "hidden");
    paintFold(root);
    root.dispatchEvent(new CustomEvent(VIDEO_SIZE_EVENT));
}

/**
 * Marks the chosen size on the size switch. Step 2 calls it on a drawn step before the step
 * enters the page as well, so its buttons arrive chosen and no frame shows the switch without one.
 *
 * @param {ParentNode} scope
 * @param {VideoSize} size
 */
export function paintSizes(scope, size) {
    scope.querySelectorAll("[data-action=\"subtitles.video-size\"]").forEach((button) => {
        const on = button.getAttribute("data-size") === size;
        button.classList.toggle("is-active", on);
        button.setAttribute("aria-pressed", on ? "true" : "false");
    });
}

/**
 * Whether the waveform and the list of the Edit step scroll to what a person clicks and to the
 * playing video.
 *
 * @param {HTMLElement} root the modal
 * @returns {boolean}
 */
export function autoScroll(root) {
    return root.dataset.autoScroll !== "0";
}

/**
 * Draws the Auto Scroll switch, which step 2 also does before a drawn step enters the page, as it
 * does with the size switch.
 *
 * @param {ParentNode} scope
 * @param {boolean} on
 */
export function paintAutoScroll(scope, on) {
    const toggle = scope.querySelector("[data-auto-scroll-toggle]");
    if (toggle instanceof HTMLInputElement) {
        toggle.checked = on;
    }
}

/**
 * Folds the list on the left to its rail, or opens it. Step 2 calls it before a drawn step enters the
 * page as well, because the fold sets how wide the cues are, and so how high each of their rows is.
 *
 * @param {ParentNode} root
 */
export function paintFold(root) {
    const step = root.querySelector(".sm-step");
    const single = root.querySelectorAll(".sm-step-list .sm-si").length === 1;
    step?.classList.toggle("is-list-folded", folded ?? (single || isNarrowWindow()));
}

onNarrowChange(() => {
    const root = document.getElementById("subtitle-manager");
    if (root) {
        folded = null;
        paintFold(root);
    }
});

let resizing = 0;

addEventListener("resize", () => {
    cancelAnimationFrame(resizing);
    resizing = requestAnimationFrame(() => {
        const root = document.getElementById("subtitle-manager");
        if (root?.querySelector("[data-step-layout]")) {
            paintLayout(root);
        }
    });
});

registerActions({
    "subtitles.auto-scroll": (element) => {
        const root = element.closest("#subtitle-manager");
        if (root instanceof HTMLElement && element instanceof HTMLInputElement) {
            const value = element.checked ? "1" : "0";
            root.dataset.autoScroll = value;
            root.dispatchEvent(new CustomEvent(AUTO_SCROLL_EVENT));
            void postForm("/ui/subtitles/view", {field: "auto_scroll", value}).catch(() => {});
        }
    },
    "subtitles.video-size": (element) => {
        const root = element.closest("#subtitle-manager");
        const size = element.dataset.size;
        if (root instanceof HTMLElement && (size === "hidden" || size === "small" || size === "large")) {
            setVideoSize(root, size);
        }
    },
    "subtitles.step-list": (element) => {
        const root = element.closest("#subtitle-manager");
        if (!(root instanceof HTMLElement)) {
            return;
        }
        folded = element.dataset.fold === "1";
        paintFold(root);
        // The button pressed is hidden now, so its counterpart takes the focus.
        const other = root.querySelector(`[data-action="subtitles.step-list"][data-fold="${folded ? "0" : "1"}"]`);
        if (other instanceof HTMLElement) {
            other.focus();
        }
    },
});
