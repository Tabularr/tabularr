/**
 * The Notifications settings page: the enabled switches, the row kebabs, the Deliveries
 * dialog and the refresh of `#notifications-list`. It exports `initNotificationsPage`, which
 * the page-init registry calls for the notifications page.
 *
 * Each row carries a kebab, `.notifications-actions-combo`, holding Deliveries, Send Test,
 * Edit and Delete. Edit opens `app/notification-target-dialog` on the row's fields. Every write
 * and every `notification.delivered` event asks the server for the list again rather than
 * patching rows, and an open Deliveries dialog for the same target reloads too.
 */

import {isolate} from "app/core";
import {registerActions} from "app/actions";
import {closeModal, openModal, wireModalBackdropClose} from "app/settings-editor-core";
import {createComboBox, getCombobox} from "app/combobox";
import {confirmAsk} from "app/confirm";
import {requestJson} from "app/json-request";
import {initTargetDialog, openTargetDialog, showTestResult} from "app/notification-target-dialog";
import {toast} from "app/toast";

const LIST_ID = "notifications-list";
const DELIVERIES_MODAL_ID = "notification-deliveries-modal";
const BASE = "/ui/settings/notifications";

/** The target whose deliveries the open dialog shows, or 0. */
let deliveriesTargetId = 0;

/** A pending list refresh, so a burst of deliveries asks for the list once. */
let refreshTimer = 0;

registerActions({
    "notifications.add": () => openTargetDialog(),
    "notifications.toggle": (element) => void toggleTarget(/** @type {HTMLInputElement} */ (element)),
    "notifications.close-deliveries": () => closeDeliveries(),
});

/** Asks the server for the list again. */
export function refreshNotificationList() {
    const list = document.getElementById(LIST_ID);
    if (list && window.htmx && typeof window.htmx.trigger === "function") {
        window.htmx.trigger(list, "notifications-refresh");
    }
}

/**
 * The stored fields a row carries, in the shape the dialog opens on.
 * @param {HTMLElement} row the `.notifications-row`
 * @returns {import("app/notification-target-dialog").NotificationTargetFields|null}
 */
export function rowFields(row) {
    try {
        const fields = JSON.parse(row.dataset.notificationTarget || "");
        return fields && Number(fields.id) > 0 ? fields : null;
    } catch {
        return null;
    }
}

/**
 * Switches a target on or off from its switch, and puts the switch back on a refusal.
 * @param {HTMLInputElement} input
 * @returns {Promise<void>}
 */
export async function toggleTarget(input) {
    const row = /** @type {HTMLElement|null} */ (input.closest(".notifications-row"));
    const fields = row ? rowFields(row) : null;
    if (!row || !fields) {
        return;
    }
    const enabled = input.checked;
    const response = await requestJson(`${BASE}/${encodeURIComponent(String(fields.id))}/enabled`, {json: {enabled}});
    if (!response.ok) {
        input.checked = !enabled;
        toast.error(response.message || "The target could not be changed.");
        return;
    }
    row.classList.toggle("is-disabled", !enabled);
}

/**
 * Runs one kebab action for the target a row names.
 * @param {HTMLElement} row
 * @param {string} action
 * @returns {Promise<void>}
 */
export async function handleTargetAction(row, action) {
    const fields = rowFields(row);
    if (!fields) {
        return;
    }
    switch (action) {
        case "deliveries":
            openDeliveries(fields.id);
            break;
        case "test":
            await sendTest(fields.id, fields.name);
            break;
        case "edit":
            openTargetDialog(fields);
            break;
        case "delete":
            if (await deleteTarget(fields.id, fields.name)) {
                refreshNotificationList();
            }
            break;
        default:
            break;
    }
}

/**
 * Sends a test from a row and says it left. The result shows in the row once delivered.
 * @param {number} id
 * @param {string} name
 */
async function sendTest(id, name) {
    const response = await requestJson(`${BASE}/${encodeURIComponent(String(id))}/test`, {json: {}});
    if (!response.ok) {
        toast.error(response.message || "The test could not be sent.");
        return;
    }
    toast.success(`A test is on its way to ${isolate(name)}.`);
}

/**
 * Confirms and deletes a target, its events and its deliveries.
 * @param {number} id
 * @param {string} name
 * @returns {Promise<boolean>} whether the target was deleted
 */
export async function deleteTarget(id, name) {
    const result = await confirmAsk({
        title: "Delete Target",
        message: `This deletes the target “${isolate(name)}” and its deliveries. Events waiting for it are not sent.`,
        variant: "danger",
        okLabel: "Delete",
        task: {
            submit: async () => {
                const response = await requestJson(`${BASE}/${encodeURIComponent(String(id))}/delete`, {json: {}});
                return response.ok ? {ok: true} : {ok: false, error: response.message || "Could not delete the target."};
            },
        },
    });
    return result.confirmed;
}

/**
 * Opens the Deliveries dialog and loads the target's newest deliveries into it.
 * @param {number} id
 */
export function openDeliveries(id) {
    const modal = document.getElementById(DELIVERIES_MODAL_ID);
    const body = document.getElementById("notification-deliveries-body");
    if (!modal || !body) {
        return;
    }
    deliveriesTargetId = id;
    body.replaceChildren();
    openModal(modal);
    loadDeliveries();
}

function loadDeliveries() {
    const body = document.getElementById("notification-deliveries-body");
    if (body && deliveriesTargetId > 0 && window.htmx && typeof window.htmx.ajax === "function") {
        void window.htmx.ajax("GET", `/settings/notifications/${encodeURIComponent(String(deliveriesTargetId))}/deliveries`, {target: body, swap: "innerHTML"});
    }
}

function closeDeliveries() {
    deliveriesTargetId = 0;
    const modal = document.getElementById(DELIVERIES_MODAL_ID);
    if (modal) {
        closeModal(modal);
    }
}

/**
 * Follows one delivery the hub reports: the dialog's test result, the list, and the open log.
 * @param {Event} event
 */
function onDelivered(event) {
    const detail = /** @type {CustomEvent} */ (event).detail || {};
    showTestResult(detail);
    window.clearTimeout(refreshTimer);
    refreshTimer = window.setTimeout(refreshNotificationList, 250);
    if (deliveriesTargetId > 0 && Number(detail.target_id) === deliveriesTargetId) {
        loadDeliveries();
    }
}

/**
 * Builds the kebab of every row in `root` that has none yet.
 * @param {ParentNode} root
 */
function initRowMenus(root) {
    root.querySelectorAll(".notifications-actions-combo:not(.combo-initialized)").forEach((element) => {
        const container = /** @type {HTMLElement} */ (element);
        container.classList.add("combo-initialized");
        const row = /** @type {HTMLElement|null} */ (container.closest(".notifications-row"));
        let cfg;
        try {
            cfg = JSON.parse(container.getAttribute("data-notification-combo") || "{}");
        } catch {
            return;
        }
        if (!row || !Array.isArray(cfg.options)) {
            return;
        }
        const name = String(rowFields(row)?.name || "").trim();
        createComboBox({
            container,
            options: cfg.options,
            selectedValue: "",
            icon: cfg.icon || "",
            placeholder: "",
            ariaLabel: name === "" ? "Actions" : "Actions for " + name,
            closeOnSelect: true,
            checkmark: false,
            className: "combobox--icon-menu combobox--icon-menu-quiet combobox--sm",
            registryId: container.id || undefined,
            onChange: (value) => {
                getCombobox(container.id)?.setValue("", true);
                void handleTargetAction(row, String(value));
            },
        });
    });
}

export function initNotificationsPage() {
    const list = document.getElementById(LIST_ID);
    if (!list) {
        return;
    }
    initRowMenus(list);
    document.body.addEventListener("htmx:afterSettle", (event) => {
        const target = event.target;
        if (target === list || (target instanceof Element && list.contains(target))) {
            initRowMenus(list);
        }
    });
    const deliveries = document.getElementById(DELIVERIES_MODAL_ID);
    if (deliveries) {
        wireModalBackdropClose(deliveries, closeDeliveries);
    }
    window.addEventListener("notification-delivered-event", onDelivered);
    // A delivery that ended while live updates were down reached nobody.
    document.body.addEventListener("live-updates-opened", () => refreshNotificationList());
    initTargetDialog({onSaved: refreshNotificationList});
}
