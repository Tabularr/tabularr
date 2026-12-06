/**
 * The Triggers settings page: the enabled switches, the row kebabs, the activity dialog and
 * the refresh of `#triggers-list`. It exports `initTriggersPage`, which the page-init
 * registry calls for the triggers page.
 *
 * Each row carries a kebab, `.triggers-actions-combo`, holding Activity, Edit and Delete.
 * Edit opens the trigger wizard of `app/trigger-wizard` on the row's values. Every write
 * asks the server for the list again rather than patching rows.
 *
 * An address with `edit_trigger` opens the wizard on that trigger, which the health list's
 * warning about refused calls links to.
 */

import {isolate} from "app/core";
import {registerActions} from "app/actions";
import {closeModal, openModal, wireModalBackdropClose} from "app/settings-editor-core";
import {createComboBox, getCombobox} from "app/combobox";
import {confirmAsk} from "app/confirm";
import {requestJson} from "app/json-request";
import {buildTriggerUrl, initTriggerWizard, openTriggerWizard, triggerUrlOrigin} from "app/trigger-wizard";
import {copyText} from "app/clipboard";
import {toast} from "app/toast";

const LIST_ID = "triggers-list";
const ACTIVITY_MODAL_ID = "trigger-activity-modal";

/** The trigger id a link opens the wizard on, `RefusedTriggerHealthCheck::OPEN_PARAMETER`. */
const EDIT_TRIGGER_PARAM = "edit_trigger";

registerActions({
    "triggers.toggle": (element) => void toggleTrigger(/** @type {HTMLInputElement} */ (element)),
    "triggers.close-activity": () => closeActivity(),
});

/** Asks the server for the list again. */
export function refreshTriggerList() {
    const list = document.getElementById(LIST_ID);
    if (list && window.htmx && typeof window.htmx.trigger === "function") {
        window.htmx.trigger(list, "triggers-refresh");
    }
}

/**
 * The stored fields a row carries, in the shape the wizard opens on.
 * @param {HTMLElement} row the `.triggers-row`
 * @returns {import("app/trigger-wizard").TriggerFields}
 */
export function rowFields(row) {
    return {
        id: Number(row.dataset.triggerId || 0),
        uid: row.dataset.triggerUid || "",
        name: row.dataset.triggerName || "",
        source: row.dataset.triggerSource || "",
        taskKey: row.dataset.taskKey || "",
        presetIds: (row.dataset.presetIds || "").split(",").filter((id) => id !== ""),
        tokenId: row.dataset.tokenId || "",
    };
}

/**
 * Turns a trigger on or off from its switch, and puts the switch back on a refusal.
 * @param {HTMLInputElement} input
 * @returns {Promise<void>}
 */
export async function toggleTrigger(input) {
    const row = /** @type {HTMLElement|null} */ (input.closest(".triggers-row"));
    const id = Number(row?.dataset.triggerId || 0);
    if (!row || id < 1) {
        return;
    }
    const enabled = input.checked;
    const response = await requestJson(`/ui/settings/triggers/${encodeURIComponent(String(id))}/enabled`, {json: {enabled}});
    if (!response.ok) {
        input.checked = !enabled;
        toast.error(response.message || "The trigger could not be changed.");
        return;
    }
    row.classList.toggle("is-disabled", !enabled);
    // Turning a trigger on clears why Tabularr turned it off, so its sentence goes with it.
    if (enabled) {
        row.querySelector("[data-turned-off-note]")?.remove();
    }
}

/**
 * Runs one kebab action for the trigger a row names.
 * @param {HTMLElement} row
 * @param {string} action
 * @returns {Promise<void>}
 */
export async function handleTriggerAction(row, action) {
    const fields = rowFields(row);
    if (fields.id < 1) {
        return;
    }
    switch (action) {
        case "activity":
            openActivity(fields.id);
            break;
        case "edit":
            openTriggerWizard(fields);
            break;
        case "copy-url":
            await copyTriggerUrl(fields.id, fields.uid, fields.name, row.dataset.retiredHookPath !== undefined);
            break;
        case "delete":
            if (await deleteTrigger(fields.id, fields.name, fields.source)) {
                refreshTriggerList();
            }
            break;
        default:
            break;
    }
}

/**
 * Copies a trigger's URL, and records that the old one is replaced when the row names it.
 * @param {number} id
 * @param {string} uid
 * @param {string} name
 * @param {boolean} replacesOld whether the row asks for its old URL to be replaced
 * @returns {Promise<void>}
 */
export async function copyTriggerUrl(id, uid, name, replacesOld) {
    const page = document.querySelector(".settings-page[data-hooks-base]");
    const hooksBase = page instanceof HTMLElement && page.dataset.hooksBase ? page.dataset.hooksBase : "/hooks";
    if (!(await copyText(buildTriggerUrl(triggerUrlOrigin(), hooksBase, {uid, name})))) {
        toast.error("The URL could not be copied. Open Edit to see it.");
        return;
    }
    toast.success("Copied the URL of “" + name + "”.");
    if (!replacesOld) {
        return;
    }
    const response = await requestJson(`/ui/settings/triggers/${encodeURIComponent(String(id))}/url-copied`, {json: {}});
    if (response.ok) {
        refreshTriggerList();
    }
}

/** The apps whose webhook Tabularr adds for a trigger, and removes when the trigger is deleted, by source. */
const WEBHOOK_APPS = {sonarr: "Sonarr", radarr: "Radarr", lidarr: "Lidarr"};

/**
 * Confirms and deletes a trigger and its activity, then says for each webhook Tabularr added for
 * it whether it was removed from Sonarr, Radarr, or Lidarr, or is still there and where to remove it.
 * @param {number} id
 * @param {string} name
 * @param {string} [source] the trigger's source, which names the app whose webhook goes too
 * @returns {Promise<boolean>} whether the trigger was deleted
 */
export async function deleteTrigger(id, name, source = "") {
    /** @type {Array<{line: string, error: boolean}>} */
    let webhooks = [];
    const app = WEBHOOK_APPS[/** @type {keyof typeof WEBHOOK_APPS} */ (source)] ?? "";
    const removes = app === "" ? "" : `, and removes from ${app} the webhook that Tabularr added for it`;
    const result = await confirmAsk({
        title: "Delete Trigger",
        message: `This deletes the trigger “${isolate(name)}” and its activity${removes}. Its app's requests are refused from then on.`,
        variant: "danger",
        okLabel: "Delete",
        task: {
            submit: async () => {
                const response = await requestJson(`/ui/settings/triggers/${encodeURIComponent(String(id))}/delete`, {json: {}});
                webhooks = Array.isArray(response.data?.data?.webhooks) ? response.data.data.webhooks : [];
                return response.ok ? {ok: true} : {ok: false, error: response.message || "Could not delete the trigger."};
            },
        },
    });
    if (result.confirmed) {
        // The confirmation closes as these show, and a toast placed by the button last pressed
        // would close with it, so they join the page's stack.
        webhooks.forEach((webhook) => (webhook.error ? toast.warning : toast.success)(String(webhook.line || ""), {placement: "stack"}));
    }
    return result.confirmed;
}

/**
 * Opens the activity dialog and loads the trigger's newest requests into it.
 * @param {number} id
 */
export function openActivity(id) {
    const modal = document.getElementById(ACTIVITY_MODAL_ID);
    const body = document.getElementById("trigger-activity-body");
    if (!modal || !body) {
        return;
    }
    body.replaceChildren();
    openModal(modal);
    if (window.htmx && typeof window.htmx.ajax === "function") {
        void window.htmx.ajax("GET", `/settings/triggers/${encodeURIComponent(String(id))}/activity`, {target: body, swap: "innerHTML"});
    }
}

function closeActivity() {
    const modal = document.getElementById(ACTIVITY_MODAL_ID);
    if (modal) {
        closeModal(modal);
    }
}

/**
 * Builds the kebab of every row in `root` that has none yet.
 * @param {ParentNode} root
 */
function initRowMenus(root) {
    root.querySelectorAll(".triggers-actions-combo:not(.combo-initialized)").forEach((element) => {
        const container = /** @type {HTMLElement} */ (element);
        container.classList.add("combo-initialized");
        const row = /** @type {HTMLElement|null} */ (container.closest(".triggers-row"));
        let cfg;
        try {
            cfg = JSON.parse(container.getAttribute("data-trigger-combo") || "{}");
        } catch {
            return;
        }
        if (!row || !Array.isArray(cfg.options)) {
            return;
        }
        const name = (row.dataset.triggerName || "").trim();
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
                void handleTriggerAction(row, String(value));
            },
        });
    });
}

/**
 * Opens the wizard on the trigger the address names. The query is dropped from the address
 * first, so a reload shows the page as it is. A trigger that is gone opens nothing.
 */
export function openTriggerFromAddress() {
    const url = new URL(window.location.href);
    const wanted = url.searchParams.get(EDIT_TRIGGER_PARAM);
    if (wanted === null) {
        return;
    }
    url.searchParams.delete(EDIT_TRIGGER_PARAM);
    history.replaceState(history.state, "", url.pathname + url.search + url.hash);
    const rows = /** @type {NodeListOf<HTMLElement>} */ (document.querySelectorAll(".triggers-row"));
    const row = [...rows].find((candidate) => candidate.dataset.triggerId === wanted);
    if (row) {
        openTriggerWizard(rowFields(row));
    }
}

export function initTriggersPage() {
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
    const activity = document.getElementById(ACTIVITY_MODAL_ID);
    if (activity) {
        wireModalBackdropClose(activity, closeActivity);
    }
    initTriggerWizard({onSaved: refreshTriggerList});
    openTriggerFromAddress();
}
