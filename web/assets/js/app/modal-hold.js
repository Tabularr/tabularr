/**
 * A dialog keeps its top edge where it is while a closed list inside it opens and closes, such
 * as What Detailed Adds in the connection dialog, so the dialog grows and shrinks downward and
 * the controls beside the list stay in place. A dialog is centered on the screen, so without
 * this it would move up by half of what the list adds.
 *
 * The press on the list's summary holds the dialog before the list opens, by lining up the
 * backdrop's contents at the top with the dialog's present distance from it. A list that makes the
 * dialog taller than the room under that distance raises the hold just enough to keep the dialog's
 * buttons above the window's foot, because staying in place matters less than the buttons being
 * on the screen. The hold ends when
 * no list in the dialog is open any more, because the dialog is then as tall as it was and
 * centering puts it back where it is, and when the dialog closes, so it opens centered the next
 * time. The listeners are delegated from `document`, so they cover a dialog HTMX inserts later.
 */

/** The backdrop's class while it holds its dialog's top edge, which modals.css styles. */
export const HELD_CLASS = "is-top-held";
/** The custom property that carries the held distance from the backdrop's top. */
export const HELD_TOP = "--modal-held-top";

/** @type {WeakMap<HTMLElement, MutationObserver>} */
const closeWatchers = new WeakMap();
let installed = false;

/** Installs the delegated listeners. Calling it again is safe. */
export function installModalHold() {
    if (installed) {
        return;
    }
    installed = true;
    document.addEventListener("click", holdBeforeOpening, true);
    document.addEventListener("toggle", releaseWhenAllClosed, true);
}

/** Removes the delegated listeners. The tests use it. */
export function uninstallModalHold() {
    installed = false;
    document.removeEventListener("click", holdBeforeOpening, true);
    document.removeEventListener("toggle", releaseWhenAllClosed, true);
}

/**
 * Holds the dialog of a pressed summary, in the capture phase, so the hold is in place before the
 * list opens and the dialog never draws a frame at its new centered place.
 *
 * @param {Event} event
 */
function holdBeforeOpening(event) {
    const summary = event.target instanceof Element ? event.target.closest("summary") : null;
    const details = summary?.parentElement;
    if (!(details instanceof HTMLDetailsElement) || details.querySelector(":scope > summary") !== summary) {
        return;
    }
    const content = details.closest(".modal-content");
    const backdrop = content?.parentElement;
    if (!(content instanceof HTMLElement) || !(backdrop instanceof HTMLElement)
        || !backdrop.classList.contains("modal-backdrop") || backdrop.classList.contains(HELD_CLASS)) {
        return;
    }

    // offsetTop counts a dragged dialog's relative `top`, which stays on the dialog, and the
    // dialog's own margin, which the backdrop's padding then leaves out.
    const style = getComputedStyle(content);
    const top = content.offsetTop - (parseFloat(style.top) || 0) - (parseFloat(style.marginTop) || 0);
    backdrop.style.setProperty(HELD_TOP, `${Math.max(0, top)}px`);
    backdrop.classList.add(HELD_CLASS);

    const watcher = new MutationObserver(() => {
        if (backdrop.hidden || !backdrop.isConnected) {
            release(backdrop);
        }
    });
    watcher.observe(backdrop, {attributes: true, attributeFilter: ["hidden"]});
    closeWatchers.set(backdrop, watcher);
}

/**
 * Lets go of the hold once no list in the dialog is open, and keeps a dialog that a list made
 * taller above the window's foot.
 *
 * @param {Event} event
 */
function releaseWhenAllClosed(event) {
    const details = event.target;
    if (!(details instanceof HTMLDetailsElement)) {
        return;
    }
    const backdrop = details.closest(`.modal-backdrop.${HELD_CLASS}`);
    if (!(backdrop instanceof HTMLElement)) {
        return;
    }
    if (backdrop.querySelector(".modal-content details[open]") === null) {
        release(backdrop);
    } else if (details.open) {
        keepAboveFoot(backdrop, details.closest(".modal-content"));
    }
}

/**
 * Raises the hold by as much as the grown dialog passes the backdrop's padding at the window's
 * foot, and no higher than the top, because a list that adds more than the room under the held
 * top would otherwise push the dialog's buttons off the screen, where a centered dialog of the
 * same height still fits. A dialog that still fits keeps its place.
 *
 * @param {HTMLElement} backdrop
 * @param {Element|null} content
 */
function keepAboveFoot(backdrop, content) {
    // A backdrop with no height is not drawn, so it has no foot to keep the dialog above.
    if (!(content instanceof HTMLElement) || backdrop.clientHeight === 0) {
        return;
    }
    // The room is read from the held distance and the dialog's height rather than from where the
    // dialog stands, so a second toggle event of the same list changes nothing.
    const foot = backdrop.clientHeight - (parseFloat(getComputedStyle(backdrop).paddingBottom) || 0);
    const held = parseFloat(backdrop.style.getPropertyValue(HELD_TOP)) || 0;
    const fits = Math.max(0, Math.floor(foot - content.getBoundingClientRect().height));
    if (fits < held) {
        backdrop.style.setProperty(HELD_TOP, `${fits}px`);
    }
}

/** @param {HTMLElement} backdrop */
function release(backdrop) {
    backdrop.classList.remove(HELD_CLASS);
    backdrop.style.removeProperty(HELD_TOP);
    closeWatchers.get(backdrop)?.disconnect();
    closeWatchers.delete(backdrop);
}
