/** Observes the lifetime of a surface owned by a dialog. */
import {dom} from "app/dom";

/**
 * Watches a surface's button and closes the surface when its dialog removes the button.
 * @param {() => HTMLElement|null} button @param {() => void} close
 * @param {MutationObserver|null} [previous] @returns {MutationObserver|null}
 */
export function watchDialogRemoval(button, close, previous = null) {
    previous?.disconnect();
    const anchor = dom.ctxDialogAnchor();
    if (!(anchor instanceof HTMLElement)) {
        return previous;
    }
    const observer = new MutationObserver(() => {
        const current = button();
        if (current && !current.isConnected) {
            close();
        }
    });
    observer.observe(anchor, {childList: true, subtree: true});
    return observer;
}
