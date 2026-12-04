// @ts-check
/**
 * Whether the window is in the Narrow tier of STYLE_GUIDELINES section 12, for a part of a
 * dialog that opens folded there. A layout that only looks different asks CSS.
 */

const NARROW = "(width < 960px)";

/** @returns {boolean} */
export function isNarrowWindow() {
    return typeof globalThis.matchMedia === "function" && globalThis.matchMedia(NARROW).matches;
}

/**
 * Runs a callback each time the window enters or leaves Narrow.
 * @param {() => void} onChange
 */
export function onNarrowChange(onChange) {
    if (typeof globalThis.matchMedia === "function") {
        globalThis.matchMedia(NARROW).addEventListener("change", onChange);
    }
}
