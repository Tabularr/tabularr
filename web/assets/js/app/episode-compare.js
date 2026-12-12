/**
 * The side by side list of a series in one episode order: the filter by how a file fits, which
 * hides rows already drawn, the episodes a file's list gains when it is opened, the list of a sure
 * match, which takes the place of its episode when Change is chosen, and the further list Add an
 * Episode gives a file that holds more than one episode. A request that fails says why in the
 * dialog and leaves its list as it was.
 *
 * Set in Plex, Set in Jellyfin, and Set in Emby in the footer open Set Episode Order in Media
 * Servers on their server with the order chosen, as the series' Episode Matching card does, in the
 * layer the list is in, and its Back comes back here on the same order. The footer and the marks in
 * the order's box are drawn again in place when a run of the series ends, as the series' card is,
 * and when any task ends while something in them waits, because a run this tab did not start raises
 * only the live update's end, so a busy Set shows how it ended wherever it was started. They are
 * drawn again too when Set in Tabularr or its Undo moved the series to another order, and what Set
 * in Tabularr did stays beside its Undo.
 */
import {registerActions} from "app/actions";
import {getComboboxFromElement, initComboboxAuto} from "app/combobox";
import {extractErrorMessage} from "app/core";
import {setInlineStatus} from "app/inline-status";
import {CARDS_EVENT} from "app/review-matches-refill";
import {openEpisodeOrder} from "app/set-episode-order";
import {toast} from "app/toast";

/**
 * Shows the rows of one fit, the files named otherwise than Sonarr has them under, or every row.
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
            row.hidden = fit !== "" && (fit === "named" ? !row.hasAttribute("data-named") : row.dataset.fit !== fit);
        }
    }
}

// A request from inside the list carries the filter pressed, so the list drawn again after an
// answer stays on it, and a file a person decided leaves Named Otherwise in its place.
document.addEventListener("htmx:configRequest", (event) => {
    const detail = /** @type {CustomEvent} */ (event).detail;
    const asked = detail?.elt;
    const body = asked instanceof HTMLElement ? asked.closest("#episode-compare-body") : null;
    const pressed = body?.querySelector("[data-action='episode-compare.filter'][aria-pressed='true']");
    if (pressed instanceof HTMLElement && pressed.dataset.fit && detail.parameters) {
        detail.parameters.fit = pressed.dataset.fit;
    }
});

/**
 * Adds the order's episodes to a file's list once, those it holds already and those the file's
 * other lists have chosen left out. The ones another file holds stay under their heading.
 *
 * @param {HTMLElement} list a file's list, the container of its combo box
 */
export function fillChoices(list) {
    const combo = getComboboxFromElement(list);
    const free = document.getElementById("eo-free");
    if (!combo || list.dataset.filled === "1" || !free) {
        return;
    }
    list.dataset.filled = "1";
    const beside = [...(list.closest(".eo-answer")?.querySelectorAll(".eo-choice") ?? [])]
        .filter((other) => other !== list)
        .map((other) => getComboboxFromElement(/** @type {HTMLElement} */ (other))?.getValue());
    const options = combo.getOptions();
    const held = new Set([...options.map((option) => option.value), ...beside]);
    /** @type {Array<{value: string, label: string, group?: string}>} */
    let episodes = [];
    try {
        episodes = JSON.parse(free.dataset.episodes ?? "[]");
    } catch {
        return;
    }
    combo.setOptions([...options, ...episodes.filter((episode) => !held.has(episode.value))]);
}

/**
 * Builds the combo box of a list a template put on the page, lets htmx send its choice, fills it
 * with the order's episodes, and puts the focus on it.
 *
 * @param {HTMLElement} list
 * @param {Element} processed the part of the page htmx reads again
 */
function startList(list, processed) {
    initComboboxAuto();
    if (window.htmx) {
        window.htmx.process(processed);
    }
    fillChoices(list);
    /** @type {HTMLElement | null} */ (list.querySelector(".combobox-input"))?.focus();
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
    const list = cell.querySelector(".eo-choice");
    if (list instanceof HTMLElement) {
        startList(list, cell);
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
    // An element of a template's content belongs to the template's own document until it is placed.
    const list = /** @type {HTMLElement | null} */ (/** @type {DocumentFragment} */ (template.content.cloneNode(true)).querySelector(".eo-choice"));
    if (!list) {
        return;
    }
    button.replaceWith(list);
    template.remove();
    startList(list, list);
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
    // The order's combo box goes back to the order the dialog shows.
    const combo = elt.matches("[data-combo]") ? getComboboxFromElement(elt) : null;
    if (combo) {
        combo.setValue(String(comboConfig(elt).value ?? ""), true);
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
    const pick = document.querySelector("#episode-compare-modal #eo-order-pick");
    const source = pick?.getAttribute("hx-get") ?? "";
    const title = /\/partials\/title\/(\d+)\//.exec(source)?.[1] ?? "";
    const chosen = pick?.querySelector("input[name='pick']");
    if (!(pick instanceof HTMLElement) || !(chosen instanceof HTMLInputElement) || title === "" || !titleIds.map(String).includes(title)) {
        return;
    }
    let body = "";
    try {
        const response = await fetch(source + "&pick=" + encodeURIComponent(chosen.value));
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
    keepUndo(current, drawn);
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
 * Moves the Undo of a Set in Tabularr, and what that Set said, into a footer drawn again, because
 * the server draws a footer without them, so the Undo would go away unasked. The Undo takes the
 * place of the drawn Set in Tabularr, which Tabularr's use of the order disables, and the sentence
 * stays unless the drawn footer has one of its own, such as why a Set in a server failed.
 *
 * @param {HTMLElement} current the footer on the page
 * @param {HTMLElement} drawn the footer drawn again
 */
function keepUndo(current, drawn) {
    const undo = current.querySelector("[data-row-action='undo-use']");
    if (!undo) {
        return;
    }
    const setInTabularr = [...drawn.querySelectorAll("button")].find((button) => button.textContent?.trim() === "Set in Tabularr");
    if (setInTabularr) {
        setInTabularr.replaceWith(undo);
    }
    const said = current.querySelector("[data-compare-footer-status]");
    const drawnSaid = drawn.querySelector("[data-compare-footer-status]");
    if (said && drawnSaid && (drawnSaid.textContent ?? "").trim() === "") {
        drawnSaid.replaceWith(said);
    }
}

/**
 * Whether an open Compare Episodes waits on a run: a Set in its footer is busy, or an app in its
 * order's box is being moved to an order, which the app's spinner marks with `data-order-waiting`.
 *
 * @returns {string} the series it shows, or "" when it waits on nothing
 */
function waitingTitle() {
    const pick = document.querySelector("#episode-compare-modal #eo-order-pick");
    if (!(pick instanceof HTMLElement)) {
        return "";
    }
    const busy = document.querySelector("#episode-compare-footer [aria-busy='true']") !== null;
    const moving = (getComboboxFromElement(pick)?.getOptions() ?? []).some((option) => (option.marksHtml ?? "").includes("data-order-waiting"));
    return busy || moving ? /\/partials\/title\/(\d+)\//.exec(pick.getAttribute("hx-get") ?? "")?.[1] ?? "" : "";
}

/**
 * Gives the orders in the order's combo box the marks of the apps that use them, which the body
 * drawn again holds, and leaves the box itself and its choice as they are, so it keeps its focus.
 *
 * @param {HTMLElement} pick the order's combo box
 * @param {Document} answer the body drawn again
 */
function redrawMarks(pick, answer) {
    const drawn = answer.getElementById("eo-order-pick");
    const combo = getComboboxFromElement(pick);
    if (!drawn || !combo) {
        return;
    }
    const options = comboConfig(drawn).options;
    if (Array.isArray(options)) {
        combo.setOptions(options);
    }
}

/**
 * The configuration a combo box was drawn with.
 *
 * @param {Element} element its container
 * @returns {{value?: string, options?: Array<{value: string, label: string, marksHtml?: string}>}}
 */
function comboConfig(element) {
    try {
        return JSON.parse(element.getAttribute("data-combo") ?? "{}") ?? {};
    } catch {
        return {};
    }
}

document.addEventListener(CARDS_EVENT, (event) => {
    const titleIds = event instanceof CustomEvent && Array.isArray(event.detail?.titleIds) ? event.detail.titleIds : [];
    void redrawFooter(titleIds);
});

// A run this tab did not start raises only the live update's end, which names no series.
document.addEventListener("task-run-ended", () => {
    const title = waitingTitle();
    if (title !== "") {
        void redrawFooter([title]);
    }
});

// Set in Tabularr and its Undo answer with the footer alone, so the marks follow the order's move.
document.addEventListener("metadataChoicesSaved", (event) => {
    const titleIds = event instanceof CustomEvent && Array.isArray(event.detail?.titleIds) ? event.detail.titleIds : [];
    void redrawFooter(titleIds);
});

["htmx:responseError", "htmx:sendError", "htmx:timeout"].forEach((name) => document.addEventListener(name, showFailure));

// Choosing an order or a file's episode draws the body again, so the focus goes back to the new
// order box, or to the first list of the same file.
document.addEventListener("htmx:afterSettle", (event) => {
    const asked = /** @type {CustomEvent} */ (event).detail?.requestConfig?.elt;
    if (!(asked instanceof HTMLElement)) {
        return;
    }
    if (asked.id === "eo-order-pick") {
        document.getElementById("eo-order-pick-input")?.focus();
        return;
    }
    if (asked.matches(".eo-choice")) {
        const entry = entryOf(asked);
        const list = [...document.querySelectorAll("#episode-compare-body .eo-choice")].find((other) => entry !== null && entryOf(other) === entry);
        /** @type {HTMLElement | null | undefined} */ (list?.querySelector(".combobox-input"))?.focus();
    }
});

/**
 * The file a list answers, from the values it posts.
 *
 * @param {Element} list
 * @returns {number | null}
 */
function entryOf(list) {
    try {
        const entry = JSON.parse(list.getAttribute("hx-vals") ?? "{}")?.entry_id;
        return typeof entry === "number" ? entry : null;
    } catch {
        return null;
    }
}

document.addEventListener("htmx:beforeRequest", (event) => {
    const elt = /** @type {CustomEvent} */ (event).detail?.elt;
    if (elt instanceof HTMLElement) {
        setInlineStatus(elt.closest("#episode-compare-modal")?.querySelector("#episode-compare-status") ?? null, "");
    }
});

// A file's list fills before it opens: a press comes before the click that opens it, and the
// keyboard reaches its field before a key opens it.
for (const name of ["mousedown", "focusin"]) {
    document.addEventListener(name, (event) => {
        const list = event.target instanceof Element ? event.target.closest(".eo-choice") : null;
        if (list instanceof HTMLElement) {
            fillChoices(list);
        }
    }, true);
}

registerActions({
    "episode-compare.filter": (button) => filterRows(button),
    "episode-compare.change": (button) => showChoices(button),
    "episode-compare.add": (button) => addEpisode(button),
    "episode-compare.export": (link, event) => void exportList(link, event),
    "episode-compare.set-in-server": (button) => void setInServer(button),
});
