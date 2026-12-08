/**
 * The side by side list of a series in one episode order: the filter by how a file fits, which
 * hides rows already drawn, the episodes a file's list gains when it is opened, the list of a sure
 * match, which takes the place of its episode when Change is chosen, and the further list Add an
 * Episode gives a file that holds more than one episode. A request that fails says why in the
 * dialog and leaves its list as it was.
 *
 * Set in Plex, Set in Jellyfin, and Set in Emby in the footer open Set Episode Order in Media
 * Servers on their server with the order chosen, as the series' Episode Matching card does, in the
 * layer the list is in, and its Back comes back here on the same order. When a run of the series
 * ends, the footer is drawn again, as the series' card is, so a busy Set shows how it ended.
 */
import {registerActions} from "app/actions";
import {extractErrorMessage} from "app/core";
import {setInlineStatus} from "app/inline-status";
import {CARDS_EVENT} from "app/review-matches-refill";
import {openEpisodeOrder} from "app/set-episode-order";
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
 * A media server's Set from the footer: opens Set Episode Order in Media Servers on that server with
 * the order chosen, the same dialog the series' card opens, with a way back to this list.
 *
 * @param {HTMLElement} button
 * @returns {Promise<void>}
 */
export function setInServer(button) {
    const {setOrderTitles: title = "", setOrderWish: wish = "", setOrderConnection: connection = "", compareBack: back = ""} = button.dataset;
    return openEpisodeOrder({mode: "set", titles: [title], wish, connection, back, into: layerOf(button)});
}

/**
 * A press on the marks in the order's box opens the box's list, as a press anywhere else on the box
 * does, because the marks stand over the box to show their tooltips. A browser that cannot open a
 * list from a script puts the focus on the box, where a key opens it.
 *
 * @param {HTMLElement} marks
 */
export function openOrder(marks) {
    const pick = marks.closest(".eo-order-pick")?.querySelector("select");
    if (!(pick instanceof HTMLSelectElement)) {
        return;
    }
    pick.focus();
    try {
        pick.showPicker();
    } catch {
        // The focus stays on the box.
    }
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
 * Draws the footer and the marks in the order's box of an open Compare Episodes again when a run of
 * its series ended, as the series' card is drawn again, so a Set that was busy there shows how it
 * ended. The list stays as it is, and focus in the footer stays on the button of the same name. A
 * footer that cannot be read again stays as it was, and opening Compare Episodes again shows the
 * run's end.
 *
 * @param {Array<string|number>} titleIds the series the run changed
 * @returns {Promise<void>}
 */
export async function redrawFooter(titleIds) {
    const pick = document.querySelector("#episode-compare-modal select[name='pick']");
    const source = pick?.getAttribute("hx-get") ?? "";
    const title = /\/partials\/title\/(\d+)\//.exec(source)?.[1] ?? "";
    if (!(pick instanceof HTMLSelectElement) || title === "" || !titleIds.map(String).includes(title)) {
        return;
    }
    let body = "";
    try {
        const response = await fetch(source + "&pick=" + encodeURIComponent(pick.value));
        if (!response.ok) {
            return;
        }
        body = await response.text();
    } catch {
        return;
    }
    const answer = new DOMParser().parseFromString(body, "text/html");
    redrawMarks(pick, answer);
    const drawn = answer.getElementById("episode-compare-footer");
    const current = document.getElementById("episode-compare-footer");
    if (!drawn || !current) {
        return;
    }
    drawn.removeAttribute("hx-swap-oob");
    const focused = current.contains(document.activeElement) ? document.activeElement?.textContent?.trim() ?? "" : "";
    current.replaceWith(drawn);
    if (window.htmx) {
        window.htmx.process(drawn);
    }
    if (focused !== "") {
        [...drawn.querySelectorAll("button")].find((button) => button.textContent?.trim() === focused)?.focus();
    }
}

/**
 * Puts the marks of the apps that use the order, which the body drawn again holds, in the order's
 * box, and leaves the box itself and the list as they are, so the box keeps its focus and choice.
 *
 * @param {HTMLSelectElement} pick the order's box
 * @param {Document} answer the body drawn again
 */
function redrawMarks(pick, answer) {
    const box = pick.closest(".eo-order-pick");
    const drawnBox = answer.querySelector(".eo-order-pick");
    if (!(box instanceof HTMLElement) || !(drawnBox instanceof HTMLElement)) {
        return;
    }
    box.className = drawnBox.className;
    box.querySelector(".eo-order-pick__users")?.remove();
    const marks = drawnBox.querySelector(".eo-order-pick__users");
    if (marks) {
        box.append(marks);
    }
    const described = drawnBox.querySelector("select")?.getAttribute("aria-describedby") ?? null;
    if (described === null) {
        pick.removeAttribute("aria-describedby");
    } else {
        pick.setAttribute("aria-describedby", described);
    }
}

document.addEventListener(CARDS_EVENT, (event) => {
    const titleIds = event instanceof CustomEvent && Array.isArray(event.detail?.titleIds) ? event.detail.titleIds : [];
    void redrawFooter(titleIds);
});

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
    "episode-compare.set-in-server": (button) => void setInServer(button),
    "episode-compare.open-order": (marks) => openOrder(marks),
});
