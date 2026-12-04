/** Fetches builder catalogs once per tab and keeps failed opens retryable. */
import {dom} from "app/dom";
import {setBuilderView} from "app/builder-modes";
import {setInlineStatus} from "app/inline-status";
import {requestJson} from "app/json-request";
import {appState} from "app/state";
import {withTaskResultGroup} from "app/task-result-conditions";

/** @type {Promise<import("app/json-request").JsonResult> | null} */
let columnRequest = null;
/** @type {Promise<import("app/json-request").JsonResult> | null} */
let conditionRequest = null;

/** Shares one condition catalog between the filter and style builders. */
export function loadConditionCatalog() {
    if (!conditionRequest) {
        conditionRequest = requestJson("/ui/media/condition-catalog").then((result) => {
            if (!result.ok || !Array.isArray(result.data?.data)) {
                conditionRequest = null;
                return {...result, ok: false};
            }
            applyConditionCatalog(result.data.data);
            return result;
        });
    }
    return conditionRequest;
}

/**
 * Gives both builders the catalog with the recorded values of the run in view. It runs on
 * every open, because the run changes without the catalog being fetched again.
 *
 * @param {Array<*>} catalog
 */
function applyConditionCatalog(catalog) {
    const merged = withTaskResultGroup(catalog);
    appState.filterBuilderCatalog = merged;
    appState.styleBuilderCatalog = merged;
}

/** Returns one shared column request, releasing a failure for the next open. */
export function loadColumnCatalog() {
    if (!columnRequest) {
        columnRequest = requestJson("/ui/media/column-catalog").then((result) => {
            if (!result.ok || !Array.isArray(result.data?.data?.metadata) || !Array.isArray(result.data?.data?.groups)) {
                columnRequest = null;
                return {...result, ok: false};
            }
            appState.columnMetadata = result.data.data.metadata;
            appState.columnBuilderGroups = result.data.data.groups;
            return result;
        });
    }
    return columnRequest;
}

const statuses = {column: dom.columnBuilderStatus, filter: dom.filterBuilderStatus, style: dom.styleBuilderStatus};
const modals = {column: dom.columnBuilderModal, filter: dom.filterBuilderModal, style: dom.styleBuilderModal};
/** @type {WeakMap<HTMLElement, {token: object, restore: () => void}>} */
const opens = new WeakMap();

/**
 * Shows the modal's existing status spinner and prevents edits until its catalog arrives.
 *
 * @param {"column"|"filter"|"style"} builder
 * @param {() => Promise<import("app/json-request").JsonResult>} load
 * @returns {Promise<boolean>}
 */
export async function prepareBuilderCatalog(builder, load) {
    const modal = modals[builder]();
    if (!modal) {
        return false;
    }
    opens.get(modal)?.restore();
    const token = {};
    const regions = Array.from(modal.querySelectorAll(".modal-body .shared-builder-default-only"));
    const buttons = Array.from(modal.querySelectorAll(".modal-footer button"))
        .filter((button) => button.getAttribute("data-action") !== "builder.close");
    const disabled = buttons.map((button) => /** @type {HTMLButtonElement} */ (button).disabled);
    const restore = () => {
        regions.forEach((region) => region.removeAttribute("inert"));
        buttons.forEach((button, index) => { /** @type {HTMLButtonElement} */ (button).disabled = disabled[index]; });
        modal.removeAttribute("aria-busy");
    };
    opens.set(modal, {token, restore});
    regions.forEach((region) => region.setAttribute("inert", ""));
    buttons.forEach((button) => { /** @type {HTMLButtonElement} */ (button).disabled = true; });
    modal.setAttribute("aria-busy", "true");
    const status = statuses[builder]();
    setInlineStatus(status, "Loading catalog…", {busy: true});
    const result = await load();
    if (opens.get(modal)?.token !== token) {
        return false;
    }
    if (modal.hidden) {
        restore();
        opens.delete(modal);
        return false;
    }
    if (!result.ok) {
        modal.removeAttribute("aria-busy");
        setInlineStatus(status, "Could not load the catalog. Close and reopen to try again.", {tone: "error"});
        return false;
    }
    restore();
    opens.delete(modal);
    if (builder !== "column") {
        applyConditionCatalog(builder === "style" ? appState.styleBuilderCatalog : appState.filterBuilderCatalog);
    }
    setInlineStatus(status, "");
    setBuilderView(builder, "default");
    return true;
}
