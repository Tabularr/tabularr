/**
 * The Choose Items dialog a staged output is adjusted in, such as Keep Tracks on a staged track
 * removal and Choose Parts on a staged join, in Staged Files.
 *
 * The dialog lists the items the task chose for the file, each as the task left it with the line
 * that says why, so it opens on what the task did and changes nothing for the person. An item
 * whose box the person changed says what Apply does with it instead, such as Kept when you apply,
 * and gets the task's line back once its box is set back. A checked
 * item is kept, and a task that declares an order also takes the list's order, which the arrows
 * change. Apply runs the task again on the original with the person's choice, and the choice
 * beside it says whether the new output waits in Staged Files or is installed at once, which the
 * browser remembers for the next time. On a join that Trim at the Joins cut stretches out of, a
 * line beside Apply names them, because the join runs again with none cut out.
 */

import {registerActions} from "app/actions";
import {escapeHtml, nameHtml} from "app/core";
import {iconHtml} from "app/icons";
import {requestJson} from "app/json-request";
import {modalCloseHtml, modalHelpHtml, modalTitleHtml} from "app/modal-chrome";
import {closeModal, openModal, wireModalBackdropClose} from "app/settings-editor-core";
import {toast} from "app/toast";

/** Where the browser remembers Apply's last choice. */
const THEN_KEY = "tabularr.choose-items.then";

/**
 * @typedef {{id: string, label: string, detail: string, kept: boolean, fixed?: boolean}} ChosenItem
 * @typedef {{staged_id: number, title: string, task_label: string, item: string, items_name: string, orders: boolean,
 *     file_name: string, items: ChosenItem[], keeping_all_is_original?: boolean, keeping_none_is_original?: boolean, kept_line: string, left_line: string,
 *     trim_line?: string}} ItemsData
 */

/** @type {{data: ItemsData|null, items: ChosenItem[], applying: boolean, opener: HTMLElement|null}} */
const dialog = {data: null, items: [], applying: false, opener: null};

/** @returns {HTMLElement} the dialog, added to the page the first time it opens */
function modal() {
    const found = document.getElementById("choose-items-modal");
    if (found instanceof HTMLElement) {
        return found;
    }
    const root = document.createElement("div");
    root.id = "choose-items-modal";
    root.className = "modal-backdrop";
    root.hidden = true;
    root.innerHTML = `<div class="modal-content modal-size--md cia" role="dialog" aria-modal="true" aria-labelledby="choose-items-title">
        <div class="modal-header"><div class="modal-header__main" data-cia-title></div>
            <div class="modal-header__actions">${modalHelpHtml("choose-items")}${modalCloseHtml({action: "items.close"})}</div></div>
        <div class="modal-body modal-body--scrollable" data-cia-body></div>
        <div class="modal-footer" data-cia-footer></div>
    </div>`;
    document.body.appendChild(root);
    wireModalBackdropClose(root, () => close());
    root.addEventListener("change", changed);

    return root;
}

function close() {
    const root = document.getElementById("choose-items-modal");
    if (root instanceof HTMLElement) {
        closeModal(root);
    }
    if (dialog.opener?.isConnected) {
        dialog.opener.focus();
    }
}

/** @returns {"wait"|"install"} Apply's last choice, Wait in Staged Files until one is made */
function rememberedThen() {
    try {
        return localStorage.getItem(THEN_KEY) === "install" ? "install" : "wait";
    } catch {
        return "wait";
    }
}

/**
 * Whether the person's choice is what the output already has, so Apply has nothing to run.
 * @returns {boolean}
 */
function unchanged() {
    const data = dialog.data;
    // Only the kept items and their order make the output, so moving a left-out item changes nothing.
    const kept = (/** @type {ChosenItem[]} */ items) => items.filter((item) => item.kept).map((item) => item.id).join("\n");
    return data !== null && kept(dialog.items) === kept(data.items);
}

/**
 * Whether the person keeps every item where the items are what the task takes out of the file,
 * such as the tracks a track removal removes, which leaves the original as it is, so Reject does
 * it and Apply has nothing to run.
 * @returns {boolean}
 */
function keepsWhatWasLeftOut() {
    const data = dialog.data;
    return data !== null && data.keeping_all_is_original === true && dialog.items.every((item) => item.kept);
}

/**
 * Whether the person keeps no item where the items are what the task adds to the file, such as
 * the audio tracks Add Stereo AAC Track adds, which leaves the original as it is, so Reject does
 * it and Apply has nothing to run.
 * @returns {boolean}
 */
function keepsNothingAdded() {
    const data = dialog.data;
    return data !== null && data.keeping_none_is_original === true && dialog.items.every((item) => !item.kept);
}

/** Draws the dialog from its state. */
function draw() {
    const data = dialog.data;
    const root = document.getElementById("choose-items-modal");
    const body = root?.querySelector("[data-cia-body]");
    const footer = root?.querySelector("[data-cia-footer]");
    if (!data || !body || !footer) {
        return;
    }
    const last = dialog.items.length - 1;
    const asTheTaskLeftIt = new Map(data.items.map((item) => [item.id, item.kept]));
    const rows = dialog.items.map((item, index) => {
        const name = escapeHtml(item.label);
        // A fixed item stays where it is, so nothing moves past it either.
        const upBlocked = index === 0 || dialog.items[index - 1].fixed === true;
        const downBlocked = index === last || dialog.items[index + 1].fixed === true;
        const arrows = data.orders && item.fixed !== true
            ? "<span class=\"cia-move\">"
                + `<button type="button" class="btn btn--sm btn--icon" data-action="items.move" data-index="${index}" data-step="-1"${upBlocked ? " disabled" : ""} aria-label="Move ${name} up">${iconHtml("move-up")}</button>`
                + `<button type="button" class="btn btn--sm btn--icon" data-action="items.move" data-index="${index}" data-step="1"${downBlocked ? " disabled" : ""} aria-label="Move ${name} down">${iconHtml("move-down")}</button>`
                + "</span>"
            : "";
        // An item whose box the person changed says what Apply does with it, not why the task chose otherwise.
        const detail = asTheTaskLeftIt.get(item.id) === item.kept ? item.detail : (item.kept ? data.kept_line : data.left_line);
        return `<li class="cia-item${item.kept ? "" : " is-left-out"}">`
            + `<label class="cia-keep"><input type="checkbox" data-cia-index="${index}"${item.kept ? " checked" : ""}${item.fixed === true ? " disabled" : ""} aria-label="Keep ${name}"></label>`
            + `<span class="cia-text"><span class="cia-label">${nameHtml(item.label)}</span>${detail === "" ? "" : `<span class="cia-detail">${escapeHtml(detail)}</span>`}</span>`
            + arrows + "</li>";
    }).join("");
    body.innerHTML = `<p class="tla-file">${nameHtml(data.file_name)}</p>`
        + `<p class="cia-lead">Each checked ${escapeHtml(data.item)} is kept${data.orders ? ", in the order of this list" : ""}. ${escapeHtml(data.task_label)} runs again with your choice.</p>`
        + `<ul class="cia-list">${rows}</ul>`;
    const then = rememberedThen();
    // Asking for a change is a hint, because a dialog that opens on what the task did is in no
    // trouble, while a choice Apply refuses is a problem and takes the warning color.
    const hint = unchanged() ? `Change a ${data.item} to run ${data.task_label} again.` : "";
    const problem = hint !== "" ? ""
        : keepsWhatWasLeftOut() ? `Keeping every ${data.item} leaves the original as it is, so reject the output instead.`
        : keepsNothingAdded() ? `Keeping no ${data.item} leaves the original as it is, so reject the output instead.` : "";
    const reason = hint || problem;
    // Apply runs the join again with no stretch cut out, so the stretches Trim at the Joins cut
    // out of this output are named beside it, in the warning color, before the person goes on.
    const trim = reason === "" ? (data.trim_line ?? "") : "";
    footer.innerHTML = "<div class=\"tla-footer\"><fieldset class=\"tla-then\"><legend>New output</legend>"
        + `<label><input type="radio" name="cia-then" value="wait"${then === "wait" ? " checked" : ""}> Wait in Staged Files</label>`
        + `<label><input type="radio" name="cia-then" value="install"${then === "install" ? " checked" : ""}> Install at Once</label></fieldset>`
        + '<span class="cia-actions"><button type="button" class="btn" data-action="items.close">Cancel</button>'
        + `<button type="button" class="btn btn--primary" data-action="items.apply"${reason !== "" || dialog.applying ? " disabled" : ""}>Apply</button></span>`
        + `<span class="${problem === "" && trim === "" ? "cia-hint" : "tla-problem"} cia-status" role="status">${escapeHtml(reason || trim)}</span></div>`;
}

/** @param {Event} event */
function changed(event) {
    const target = event.target;
    if (!(target instanceof HTMLInputElement)) {
        return;
    }
    if (target.name === "cia-then") {
        try {
            localStorage.setItem(THEN_KEY, target.value === "install" ? "install" : "wait");
        } catch {
            // A browser that keeps nothing asks again next time.
        }
        return;
    }
    const index = Number(target.dataset.ciaIndex ?? "-1");
    if (index >= 0 && index < dialog.items.length) {
        dialog.items[index] = {...dialog.items[index], kept: target.checked};
        draw();
        document.querySelector(`#choose-items-modal [data-cia-index="${index}"]`)?.focus();
    }
}

/**
 * Moves an item one place up or down, and keeps the focus on the arrow that moved it.
 * @param {HTMLElement} element
 */
function move(element) {
    const index = Number(element.dataset.index);
    const step = Number(element.dataset.step);
    const to = index + step;
    if (!Number.isInteger(index) || to < 0 || to >= dialog.items.length || dialog.items[to].fixed === true || dialog.items[index].fixed === true) {
        return;
    }
    const [item] = dialog.items.splice(index, 1);
    dialog.items.splice(to, 0, item);
    draw();
    const arrow = document.querySelector(`#choose-items-modal [data-action="items.move"][data-index="${to}"][data-step="${step}"]`);
    (arrow instanceof HTMLButtonElement && !arrow.disabled ? arrow : document.querySelector(`#choose-items-modal [data-cia-index="${to}"]`))?.focus();
}

async function apply() {
    const data = dialog.data;
    if (!data || dialog.applying || unchanged() || keepsWhatWasLeftOut()) {
        return;
    }
    dialog.applying = true;
    draw();
    const then = rememberedThen();
    const response = await requestJson(`/ui/items/staged/${encodeURIComponent(String(data.staged_id))}`, {
        json: {items: dialog.items.map((item) => ({id: item.id, kept: item.kept})), then},
    });
    dialog.applying = false;
    if (!response.ok) {
        draw();
        toast.error(response.message || `${data.task_label} could not be run again with these ${data.items_name}.`);
        return;
    }
    const jobId = Number(response.data?.data?.job_id || 0);
    close();
    toast.success(`${data.task_label} runs again with your ${data.items_name}${jobId > 0 ? ` as task #${jobId}` : ""}, and the new output ${then === "install" ? "is installed at once" : "waits in Staged Files"}.`);
}

/**
 * Opens Choose Items on a staged output, with the focus on the item `focusId` names when a
 * button for one item opened it, and that item checked when the button was Keep This.
 * @param {string} stagedId
 * @param {HTMLElement|null} [opener]
 * @param {string} [focusId]
 * @param {boolean} [keep]
 */
export async function openStagedItems(stagedId, opener = null, focusId = "", keep = false) {
    const response = await requestJson(`/ui/items/staged/${encodeURIComponent(stagedId)}`);
    const data = response.ok && response.data?.ok ? /** @type {ItemsData} */ (response.data.data) : null;
    if (!data) {
        toast.error(response.message || "The items of the output could not be read.");
        return;
    }
    dialog.data = data;
    dialog.items = data.items.map((item) => ({...item, kept: item.kept || (keep && item.id === focusId)}));
    dialog.applying = false;
    dialog.opener = opener;
    const root = modal();
    const title = root.querySelector("[data-cia-title]");
    if (title) {
        title.innerHTML = modalTitleHtml(data.title, {icon: "staged-adjust", id: "choose-items-title"});
    }
    draw();
    openModal(root);
    const index = Math.max(0, dialog.items.findIndex((item) => item.id === focusId));
    document.querySelector(`#choose-items-modal [data-cia-index="${index}"]`)?.focus();
}

registerActions({
    "items.close": () => close(),
    "items.move": (element) => move(element),
    "items.apply": () => void apply(),
});
