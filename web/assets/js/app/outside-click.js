/**
 * The one answer to whether a click landed outside an open surface.
 *
 * A drag that starts inside a popover and ends outside it fires its click on the nearest
 * element holding both ends, which is outside the popover. A closer that reads only the
 * click target therefore shuts the popover on every text selection that overshoots its
 * edge. `isOutsideClick()` also asks where the press began, and a click is outside only
 * when both ends are.
 *
 * One `window` capture listener records the press before any other listener can stop it.
 * Modal backdrops ask a narrower question, whether both ends hit the backdrop itself, and
 * keep their own tracking.
 */

import {opensTheMenu} from "app/key-caps";

/** @type {Node|null} */
let pressTarget = null;

window.addEventListener("pointerdown", (event) => {
    pressTarget = event.target instanceof Node ? event.target : null;
}, true);

/**
 * Whether the click and the press that began it both fall outside every surface.
 *
 * A click with no pointer press behind it, which is a keyboard activation or a scripted
 * `click()`, has a `detail` of 0 and is judged on its target alone, because the recorded
 * press belongs to an earlier gesture. A Ctrl+click on a Mac is a right-click, and WebKit
 * follows the context menu it opens with a click, so that click is outside nothing, as a
 * right-click on Windows and Linux sends no click at all.
 *
 * @param {Event} event the click
 * @param {...(Node|null|undefined)} surfaces the open surface, its trigger, anything that counts as inside
 * @returns {boolean}
 */
export function isOutsideClick(event, ...surfaces) {
    if (event instanceof MouseEvent && opensTheMenu(event)) {
        return false;
    }
    const inside = (/** @type {unknown} */ node) => node instanceof Node
        && surfaces.some((surface) => surface instanceof Node && surface.contains(node));
    if (inside(event.target)) {
        return false;
    }
    const fromPointer = event instanceof MouseEvent && event.detail > 0;
    return !(fromPointer && inside(pressTarget));
}
