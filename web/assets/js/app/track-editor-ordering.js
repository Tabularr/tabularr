/**
 * The order of the tracks in each file of Edit Tracks: the labels such as A2, and the drag
 * that reorders a file's drawn rows by their handles.
 *
 * A drop puts the dragged track before or after another track of the same file, in the file's
 * record, and announces `edit-tracks:order-changed`, which the labels, the plan, and Undo follow.
 */
import {markDropLine} from "app/drop-line";
import {kindLabel, orderTracks, trackLabel, trackLabelTooltip, trackOfElement} from "app/track-editor-model";
import {recordManualOrder} from "app/track-editor-state";
import {reorderDrawnRows} from "app/track-editor-view";

/** @type {HTMLElement|null} */
let draggedRow = null;
/** @type {HTMLElement|null} */
let dropTarget = null;
let dropPlacement = "";
/** Whether the drag under way landed a drop and moved a track. */
let dropLanded = false;

function clearDropIndicator() {
    if (dropTarget) {
        dropTarget.classList.remove("is-drag-over-before", "is-drag-over-after");
    }
    dropTarget = null;
    dropPlacement = "";
}

function installTrackOrdering() {
    document.body.addEventListener("dragstart", (event) => {
        // This listener sits on <body>, so EVERY dragstart on the page reaches it: the column,
        // filter and style preset builders, the track preset builder, the task option list,
        // the Edit Tracks preset chips, and a plain text, image or link drag. Only a drag that
        // starts inside the Edit Tracks list belongs to this handler. Canceling anything else
        // refuses the drag session for every one of them, so the row of another list grays out
        // and its drop never lands.
        const origin = event.target instanceof Element ? event.target : null;
        if (!origin || !origin.closest("#edit-tracks-root")) {
            return;
        }
        const handle = origin.closest(".shared-builder-drag-handle[draggable=\"true\"]");
        const row = handle instanceof Element ? handle.closest(".et-track") : null;
        if (!(row instanceof HTMLElement)) {
            // This is inside the list and is not a handle drag, such as text dragged out of a
            // title input. It is refused, because only the handle reorders.
            event.preventDefault();
            return;
        }
        draggedRow = row;
        dropLanded = false;
        clearDropIndicator();
        row.classList.add("et-dragging");
        if (event.dataTransfer) {
            event.dataTransfer.effectAllowed = "move";
            if (typeof event.dataTransfer.setData === "function") {
                event.dataTransfer.setData("text/plain", row.dataset.trackUid || "");
            }
        }
    });
    document.body.addEventListener("dragend", () => {
        clearDropIndicator();
        if (draggedRow) {
            draggedRow.classList.remove("et-dragging");
            const track = trackOfElement(draggedRow);
            if (track && dropLanded) {
                recordManualOrder([track.file]);
            }
            // `moved` tells a drag that dropped nowhere, released off the list or back on
            // itself, from one that reordered the file. The Undo step armed at dragstart is
            // owed to the second alone.
            document.dispatchEvent(new CustomEvent("edit-tracks:order-changed", {detail: {moved: dropLanded}}));
        }
        draggedRow = null;
        dropLanded = false;
    });
    document.body.addEventListener("dragover", (event) => {
        if (!draggedRow) {
            return;
        }
        const over = event.target instanceof Element ? event.target.closest(".et-track") : null;
        if (!(over instanceof HTMLElement) || over === draggedRow || !over.parentElement || over.parentElement !== draggedRow.parentElement) {
            clearDropIndicator();
            return;
        }
        event.preventDefault();
        const bounds = over.getBoundingClientRect();
        const placement = event.clientY - bounds.top > bounds.height / 2 ? "after" : "before";
        if (dropTarget !== over || dropPlacement !== placement) {
            clearDropIndicator();
            dropTarget = over;
            dropPlacement = placement;
            markDropLine(over, placement === "after");
        }
        if (event.dataTransfer) {
            event.dataTransfer.dropEffect = "move";
        }
    });
    document.body.addEventListener("drop", (event) => {
        const dragged = trackOfElement(draggedRow);
        const target = trackOfElement(dropTarget);
        if (!dragged || !target || dragged.file !== target.file) {
            clearDropIndicator();
            return;
        }
        event.preventDefault();
        const order = dragged.file.tracks.filter((track) => track !== dragged);
        order.splice(order.indexOf(target) + (dropPlacement === "after" ? 1 : 0), 0, dragged);
        orderTracks(dragged.file, order.map((track) => track.identity));
        reorderDrawnRows(dragged.file);
        dropLanded = true;
        clearDropIndicator();
    });
}

export {installTrackOrdering, kindLabel, trackLabel, trackLabelTooltip};
