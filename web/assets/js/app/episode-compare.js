/**
 * The side by side list of a series in one episode order: the filter by how a file fits, which
 * hides rows already drawn, the episodes a file's list gains when it is opened, the list of a sure
 * match, which takes the place of its episode when Change is chosen, and the further list Add an
 * Episode gives a file that holds more than one episode. A request that fails says why in the
 * dialog and leaves its list as it was.
 *
 * Set in Plex in the footer asks Plex what setting the order does. When Plex shows nothing the list
 * cannot, the order is set at once: the button shows its work while the run goes on, and then the
 * footer says the order is set, with Undo in the button's place. Otherwise Set Episode Order in
 * Plex opens on the order with the files that change shown and a sentence saying why, and its Back
 * comes back here on the same order.
 */
import {registerActions} from "app/actions";
import {escapeHtml, extractErrorMessage, orderNameHtml} from "app/core";
import {setInlineStatus} from "app/inline-status";
import {requestJson} from "app/json-request";
import {followRun, openEpisodeOrder} from "app/set-episode-order";
import {spinnerHtml} from "app/spinner";
import {toast} from "app/toast";

/**
 * Shows the rows of one fit, or every row.
 *
 * @param {HTMLElement} button
 */
export function filterRows(button) {
    const body = button.closest(".modal-body");
    const fit = button.dataset.fit || "";
    for (const item of button.parentElement?.querySelectorAll("[data-fit]") ?? []) {
        item.setAttribute("aria-pressed", String(item === button));
    }
    for (const row of body?.querySelectorAll("tr[data-fit]") ?? []) {
        if (row instanceof HTMLElement) {
            row.hidden = fit !== "" && row.dataset.fit !== fit;
        }
    }
}

/**
 * Adds the order's episodes to a file's list once, those it holds already and those the file's
 * other lists have chosen left out. The ones another file holds stay in their group.
 *
 * @param {HTMLSelectElement} select
 */
export function fillChoices(select) {
    const free = document.getElementById("eo-free");
    if (select.dataset.filled === "1" || !(free instanceof HTMLTemplateElement)) {
        return;
    }
    select.dataset.filled = "1";
    const beside = [...(select.closest(".eo-answer")?.querySelectorAll("select") ?? [])].filter((other) => other !== select);
    const held = new Set([...[...select.options].map((option) => option.value), ...beside.map((other) => other.value)]);
    const episodes = /** @type {DocumentFragment} */ (free.content.cloneNode(true));
    for (const option of episodes.querySelectorAll("option")) {
        if (held.has(option.value)) {
            option.remove();
        }
    }
    select.append(...[...episodes.children].filter((child) => child.tagName === "OPTION" || child.childElementCount > 0));
}

/**
 * Puts the list of a sure match in the place of its episode.
 *
 * @param {HTMLElement} button
 */
export function showChoices(button) {
    const cell = button.closest("td");
    const template = cell?.querySelector("template");
    if (!cell || !(template instanceof HTMLTemplateElement)) {
        return;
    }
    cell.replaceChildren(...template.content.cloneNode(true).childNodes);
    cell.classList.add("eo-episode--choice");
    if (window.htmx) {
        window.htmx.process(cell);
    }
    const select = cell.querySelector("select");
    if (select) {
        fillChoices(select);
        select.focus();
    }
}

/**
 * Puts a further list in the place of Add an Episode, for another episode the file holds. Choosing
 * an episode in it keeps the file's whole answer.
 *
 * @param {HTMLElement} button
 */
export function addEpisode(button) {
    const template = button.nextElementSibling;
    if (!(template instanceof HTMLTemplateElement)) {
        return;
    }
    const select = /** @type {DocumentFragment} */ (template.content.cloneNode(true)).querySelector("select");
    if (!select) {
        return;
    }
    button.replaceWith(select);
    template.remove();
    if (window.htmx) {
        window.htmx.process(select);
    }
    fillChoices(select);
    select.focus();
}

/**
 * Why a request failed, from the line or the JSON the server answered with.
 *
 * @param {string} body
 * @param {number} status
 * @returns {string}
 */
export function failureText(body, status) {
    if (status === 0) {
        return "The server did not answer.";
    }
    try {
        return extractErrorMessage(JSON.parse(body), "The server refused this.");
    } catch {
        const text = new DOMParser().parseFromString(body, "text/html").body.textContent?.replace(/\s+/g, " ").trim() ?? "";
        return text !== "" && text.length <= 400 ? text : "The server could not do this.";
    }
}

/**
 * Says in the dialog why a request of it failed and puts the list that asked back as it was. A
 * dialog that did not open says it at the button pressed.
 *
 * @param {Event} event
 */
export function showFailure(event) {
    const {elt, xhr} = /** @type {CustomEvent} */ (event).detail ?? {};
    if (!(elt instanceof HTMLElement)) {
        return;
    }
    const dialog = elt.closest("#episode-compare-modal");
    // A lost sign-in goes to its page by itself.
    if (xhr?.status === 401 || (!dialog && !(elt.getAttribute("hx-get") ?? "").includes("/episode-compare"))) {
        return;
    }
    const message = failureText(String(xhr?.responseText ?? ""), Number(xhr?.status ?? 0));
    if (!dialog) {
        toast.error(message);
        return;
    }
    if (elt instanceof HTMLSelectElement) {
        for (const option of elt.options) {
            option.selected = option.defaultSelected;
        }
        if (elt.selectedIndex < 0) {
            elt.selectedIndex = 0;
        }
    }
    setInlineStatus(dialog.querySelector("#episode-compare-status"), message, {tone: "error"});
}

/**
 * The name the server gives the file it sends, the series and the order, from its
 * Content-Disposition: the UTF-8 name first, which keeps every letter, then the plain one, then the
 * link's own.
 *
 * @param {Response} response
 * @param {string} fallback
 * @returns {string}
 */
export function savedName(response, fallback) {
    const disposition = response.headers.get("Content-Disposition") || "";
    const encoded = /filename\*=UTF-8''([^;]+)/i.exec(disposition)?.[1];
    if (encoded) {
        try {
            return decodeURIComponent(encoded.trim());
        } catch {
            // A name that does not decode falls back to the plain one.
        }
    }

    return /filename="([^"]+)"/i.exec(disposition)?.[1] || fallback;
}

/**
 * Saves the list as a file, and says in the dialog why it could not be read.
 *
 * @param {HTMLElement} link
 * @param {Event} event
 */
export async function exportList(link, event) {
    if (!(link instanceof HTMLAnchorElement)) {
        return;
    }
    event.preventDefault();
    const status = link.closest(".modal-body")?.querySelector("#episode-compare-status") ?? null;
    setInlineStatus(status, "");
    /** @type {Response} */
    let response;
    try {
        response = await fetch(link.href);
    } catch {
        setInlineStatus(status, failureText("", 0), {tone: "error"});
        return;
    }
    if (!response.ok) {
        setInlineStatus(status, failureText(await response.text(), response.status), {tone: "error"});
        return;
    }
    const url = URL.createObjectURL(await response.blob());
    const save = document.createElement("a");
    save.href = url;
    save.download = savedName(response, link.download);
    // Firefox follows a click only on a link in the page, and WebKit, which the Mac window
    // runs on, reads the address after the click returns, so the address is let go a turn later.
    document.body.appendChild(save);
    save.click();
    save.remove();
    setTimeout(() => URL.revokeObjectURL(url), 0);
}

/**
 * Set in Plex from the footer: sets the order at once, or opens Set Episode Order in Media Servers on it
 * with the reason, or says why nothing is set.
 *
 * @param {HTMLElement} button
 */
export async function setInPlex(button) {
    const footer = button.closest("#episode-compare-footer");
    const status = footer?.querySelector("[data-compare-footer-status]") ?? null;
    const {compareTitle: title = "", compareWish: wish = "", compareName: name = "", compareBack: back = ""} = button.dataset;
    const label = button.textContent ?? "";
    working(button, true, label);
    setInlineStatus(status, "Reading the series from Plex…", {busy: true});
    const answer = await requestJson("/ui/title/" + encodeURIComponent(title) + "/set-episode-order/direct", {json: {wish, name}});
    if (!answer.ok) {
        working(button, false, label);
        setInlineStatus(status, answer.message, {tone: "error"});
        return;
    }
    const data = answer.data?.data ?? {};
    if (typeof data.review === "string") {
        working(button, false, label);
        setInlineStatus(status, "");
        void openEpisodeOrder({titles: [title], wish, connection: String(data.connection ?? ""), filter: "change", note: String(data.review_html ?? escapeHtml(data.review)), back, into: layerOf(button)});
        return;
    }
    if (typeof data.nothing === "string") {
        working(button, false, label);
        setInlineStatus(status, String(data.nothing_html ?? escapeHtml(data.nothing)), {markup: true});
        return;
    }
    setInlineStatus(status, "Setting " + orderNameHtml(name) + " in Plex…", {busy: true, markup: true});
    followRun(String(data.job_id ?? ""), title, wish, (ended, message) => {
        if (!button.isConnected) {
            return;
        }
        if (ended !== "completed") {
            working(button, false, label);
            setInlineStatus(status, message || "Set Episode Order in Media Servers failed.", {tone: "error"});
            return;
        }
        setInlineStatus(status, orderNameHtml(name) + " is set in Plex.", {tone: "success", markup: true});
        button.replaceWith(undoButton(title));
    });
}

/**
 * The modal anchor Compare Episodes is drawn in, such as the one stacked over the Task Monitor, so
 * Set Episode Order in Media Servers opens in the same layer and leaves what is under it open.
 *
 * @param {HTMLElement} button @returns {string} its selector, or "" when it has no anchor
 */
function layerOf(button) {
    const anchor = button.closest("#episode-compare-modal")?.parentElement;
    return anchor instanceof HTMLElement && anchor.id !== "" ? "#" + anchor.id : "";
}

/**
 * Shows the button pressed and busy while Plex is read and the order is set, as every button
 * that opens Set Episode Order in Media Servers shows a run of its series.
 *
 * @param {HTMLElement} button @param {boolean} busy @param {string} label
 */
function working(button, busy, label) {
    /** @type {HTMLButtonElement} */ (button).disabled = busy;
    if (busy) {
        button.setAttribute("aria-busy", "true");
        button.setAttribute("aria-pressed", "true");
        button.innerHTML = spinnerHtml();
        button.append(label);
    } else {
        button.removeAttribute("aria-busy");
        button.removeAttribute("aria-pressed");
        button.textContent = label;
    }
}

/** @param {string} title @returns {HTMLButtonElement} the Undo that stands where Set in Plex did */
function undoButton(title) {
    const undo = document.createElement("button");
    undo.type = "button";
    undo.className = "btn btn--primary";
    undo.dataset.action = "set-episode-order.open-dialog";
    undo.dataset.setOrderMode = "undo";
    undo.dataset.setOrderTitles = title;
    undo.dataset.tooltip = "Opens Undo Episode Order, which sets the order Plex had before";
    undo.textContent = "Undo…";
    return undo;
}

["htmx:responseError", "htmx:sendError", "htmx:timeout"].forEach((name) => document.addEventListener(name, showFailure));

document.addEventListener("htmx:beforeRequest", (event) => {
    const elt = /** @type {CustomEvent} */ (event).detail?.elt;
    if (elt instanceof HTMLElement) {
        setInlineStatus(elt.closest("#episode-compare-modal")?.querySelector("#episode-compare-status") ?? null, "");
    }
});

// Focus comes before the list opens, with a pointer and with the keyboard.
document.addEventListener("focusin", (event) => {
    if (event.target instanceof HTMLSelectElement && event.target.matches(".eo-choice")) {
        fillChoices(event.target);
    }
});

registerActions({
    "episode-compare.filter": (button) => filterRows(button),
    "episode-compare.change": (button) => showChoices(button),
    "episode-compare.add": (button) => addEpisode(button),
    "episode-compare.export": (link, event) => void exportList(link, event),
    "episode-compare.set-in-plex": (button) => void setInPlex(button),
});
