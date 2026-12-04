/**
 * A modal stacked on another, such as a file's log over the task monitor or a run's log over
 * the folder history. It closes on Escape back to the one under it and leaves that open.
 */

import {pushLayer} from "app/escape-layers";

document.addEventListener("htmx:afterSwap", (event) => {
    const target = event.target;
    const stacked = target instanceof HTMLElement && target.id === "task-monitor-stack-anchor"
        ? target.querySelector(":scope > .modal-backdrop")
        : null;
    if (stacked instanceof HTMLElement) {
        pushLayer({element: stacked, dismiss: () => stacked.remove()});
    }
});
