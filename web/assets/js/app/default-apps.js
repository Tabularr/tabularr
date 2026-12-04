/**
 * The Default Apps rule list on Settings → Desktop: the rules in order, first match wins, that
 * decide what opening a file does.
 *
 * The card is an HTMX partial of lines. `app/opening-rule-dialog` adds, edits, and deletes a
 * rule, and dragging a row or Alt with an arrow key moves one. Every change goes through
 * `sendRuleChange()`, which puts the card the server answers with in place of the old one and
 * keeps the keyboard's place. A refused move puts the row back and says why in the section's
 * header. Changes go out one at a time, because each is applied to the whole list.
 *
 * In the desktop app a rule that names an app this computer does not have says so under its
 * line. A browser has no list of its own, so its rows say nothing.
 */

import {registerActions} from "app/actions";
import {extractErrorMessage} from "app/core";
import {csrfHeaders, csrfToken} from "app/csrf";
import {isDesktopShell, listUserApps, onUserAppsChanged} from "app/desktop-shell";
import {markDropLine} from "app/drop-line";
import {emptyLineHtml, loadingStateHtml} from "app/empty-state";
import {isOwnHtmxRequest} from "app/htmx-origin";
import {setInlineStatus} from "app/inline-status";

/** The id of the card every change swaps in place. */
const CARD_ID = "opening-rules-settings";

/** The path every change goes to, followed by a rule's id, `reorder`, or nothing. */
const RULES_PATH = "/ui/settings/opening-rules";

const NO_ANSWER = "The rule was not saved, because the Server did not answer.";

/** `OpeningChoiceKind::UserApp->value` in `OpeningChoiceKind.php`. */
export const KIND_USER_APP = "user_app";

/**
 * @typedef {{id: string, group: string, title: string, kind: string, browser: string, app: string, isLast: boolean, opensNothing: boolean}} OpeningRule
 * @typedef {{name: string, title: string, extensions: string[], usedBy: string[]}} OpeningGroup
 */

/** @returns {HTMLElement | null} */
function card() {
    return document.getElementById(CARD_ID);
}

/** @returns {HTMLElement[]} */
function rowElements() {
    return /** @type {HTMLElement[]} */ ([...document.querySelectorAll(`#${CARD_ID} [data-rule-item]`)]);
}

/**
 * The rule a row or a control inside it belongs to.
 *
 * @param {Element | null} element
 * @returns {OpeningRule | null}
 */
export function ruleOf(element) {
    const row = element?.closest("[data-rule-item]");
    return row instanceof HTMLElement ? JSON.parse(row.dataset.openingRule ?? "null") : null;
}

/** Every rule on the card, in order. @returns {OpeningRule[]} */
export function openingRules() {
    return /** @type {OpeningRule[]} */ (rowElements().map(ruleOf).filter((rule) => rule !== null));
}

/** Every extension group, as the card was given them. @returns {OpeningGroup[]} */
export function openingGroups() {
    return JSON.parse(card()?.dataset.openingGroups ?? "[]");
}

/**
 * How many rules open files with an app of this name.
 *
 * @param {string} name
 * @returns {number}
 */
export function rulesNamingApp(name) {
    return openingRules().filter((rule) => rule.kind === KIND_USER_APP && rule.app === name).length;
}

// The apps of this computer.

/** @type {string[] | null} This computer's app names, or null in a browser and before the shell answers. */
let knownAppNames = null;

/** This computer's app names, or null when they are not known. @returns {string[] | null} */
export function thisComputersApps() {
    return knownAppNames;
}

/** What a rule's browser choice does, for the missing-app line. */
const BROWSER_WORDS = {
    preview: "open in Preview",
    subtitle_manager: "open in Edit Subtitles",
    "": "offer Download",
};

/**
 * Says that a rule's app is not on this computer, and what its files do instead, or "".
 *
 * @param {{kind: string, app: string, browser: string}} rule
 * @returns {string}
 */
export function missingAppLine(rule) {
    if (knownAppNames === null || rule.kind !== KIND_USER_APP || rule.app === "" || knownAppNames.includes(rule.app)) {
        return "";
    }
    const instead = BROWSER_WORDS[/** @type {keyof typeof BROWSER_WORDS} */ (rule.browser)] ?? BROWSER_WORDS[""];

    return `${rule.app} is not on this computer, so here these files ${instead}.`;
}

function drawMissingApps() {
    rowElements().forEach((row) => {
        const rule = ruleOf(row);
        const line = row.querySelector("[data-rule-missing-app]");
        setInlineStatus(line, rule === null || rule.opensNothing ? "" : missingAppLine(rule), {tone: "warning"});
    });
}

/** @param {string[]} names */
function applyAppNames(names) {
    knownAppNames = names;
    drawMissingApps();
}

/** Readies a card that has just arrived: its app lines, and Add Rule, which needs the groups. */
function mountCard() {
    const add = document.getElementById("opening-rules-add");
    if (add instanceof HTMLButtonElement) {
        add.disabled = false;
    }
    drawMissingApps();
    if (isDesktopShell() && knownAppNames === null) {
        listUserApps().then(applyAppNames).catch(() => {
            // Your Apps says that this computer's apps could not be read.
        });
    }
}

// Only the shell tells this, and a page with no card ignores it.
onUserAppsChanged((apps) => applyAppNames(apps.map((app) => app.name)));

// Changes.

/** @param {string} message @param {"success" | "error"} tone */
function say(message, tone) {
    setInlineStatus(document.getElementById("opening-rules-status"), message, {tone, fade: tone === "success"});
}

/** @type {Promise<unknown>} */
let lastChange = Promise.resolve();

/** How many changes have not been answered yet. */
let waiting = 0;

/** The newest card an answer held, until the last waiting change is answered. */
let newestCardHtml = "";

/**
 * Posts a change once every earlier one is answered, and draws the card again after the last.
 *
 * @param {"POST" | "PUT" | "DELETE"} method
 * @param {string} path A path under `/ui/settings/opening-rules`, or "" for the list itself.
 * @param {URLSearchParams} fields
 * @returns {Promise<{ok: boolean, message: string}>}
 */
export function sendRuleChange(method, path, fields) {
    waiting += 1;
    const change = lastChange.then(() => requestChange(method, path, fields)).then(({ok, body}) => {
        waiting -= 1;
        newestCardHtml = ok ? body : newestCardHtml;
        if (waiting === 0 && newestCardHtml !== "") {
            swapCard(newestCardHtml);
            newestCardHtml = "";
        }
        if (!ok) {
            return {ok, message: body};
        }
        say("Saved", "success");
        return {ok, message: ""};
    });
    lastChange = change;

    return change;
}

/**
 * @param {"POST" | "PUT" | "DELETE"} method
 * @param {string} path
 * @param {URLSearchParams} fields
 * @returns {Promise<{ok: boolean, body: string}>} The card's markup, or the reason it was refused.
 */
async function requestChange(method, path, fields) {
    const token = csrfToken();
    fields.set("_csrf", token);
    let response;
    let text;
    try {
        response = await fetch(RULES_PATH + path, {
            method,
            headers: {
                "Content-Type": "application/x-www-form-urlencoded",
                ...csrfHeaders(token),
                "HX-Request": "true",
            },
            body: fields,
            credentials: "same-origin",
        });
        text = await response.text();
    } catch {
        return {ok: false, body: NO_ANSWER};
    }
    if (response.ok) {
        return {ok: true, body: text};
    }
    try {
        return {ok: false, body: extractErrorMessage(JSON.parse(text), "The rule was not saved.")};
    } catch {
        return {ok: false, body: "The rule was not saved."};
    }
}

/**
 * Replaces the card, and keeps focus on the same control when it was inside.
 *
 * @param {string} cardHtml
 */
function swapCard(cardHtml) {
    const old = card();
    if (!old) {
        return;
    }
    const focused = document.activeElement instanceof HTMLElement && old.contains(document.activeElement) ? document.activeElement.id : "";
    old.outerHTML = cardHtml;
    const replaced = card();
    if (replaced) {
        window.htmx.process(replaced);
    }
    mountCard();
    if (focused !== "") {
        document.getElementById(focused)?.focus({preventScroll: true});
    }
}

// Loading.

/** @param {Event} event */
function onLoadFailed(event) {
    const section = card();
    if (!section || !isOwnHtmxRequest(section, event)) {
        return;
    }
    section.innerHTML = emptyLineHtml("The rules could not be loaded.", {icon: "status-error", error: true});
    const line = section.firstElementChild;
    const retry = document.createElement("button");
    retry.type = "button";
    retry.className = "btn btn--sm";
    retry.dataset.action = "default-apps.retry";
    retry.textContent = "Try Again";
    line?.setAttribute("role", "alert");
    line?.append(retry);
}

registerActions({
    "default-apps.card-mounted": () => mountCard(),
    "default-apps.retry": () => {
        const section = card();
        if (section) {
            section.innerHTML = loadingStateHtml();
            window.htmx.trigger(section, "retry");
        }
    },
});

// Drag reordering. `data-rule-item` is the draggable rows. `data-rule-everything-else` opts the
// last row out of being dragged or being a drop target, since it always stays last.

const RULE_HANDLE = "[data-rule-item] .shared-builder-drag-handle";

/** @type {{handle: HTMLElement, item: HTMLElement, list: HTMLElement} | null} */
let dragged = null;

/** @type {{item: HTMLElement, placement: "before" | "after"} | null} */
let dropAt = null;

/** @param {HTMLElement} list @returns {HTMLElement[]} The rows a person orders. */
function rowsOf(list) {
    return /** @type {HTMLElement[]} */ ([...list.children].filter((node) => node instanceof HTMLElement
        && node.hasAttribute("data-rule-item") && !node.hasAttribute("data-rule-everything-else")));
}

/** @param {Element | null} handle @returns {{item: HTMLElement, list: HTMLElement} | null} */
function draggedRowOf(handle) {
    const item = handle?.closest("[data-rule-item]");
    const list = item?.parentElement;
    if (!(item instanceof HTMLElement) || !(list instanceof HTMLElement) || !list.hasAttribute("data-rule-list") || item.hasAttribute("data-rule-everything-else")) {
        return null;
    }
    return {item, list};
}

function clearDropIndicator() {
    dropAt?.item.classList.remove("is-drag-over-before", "is-drag-over-after");
    dropAt = null;
}

/** @param {DragEvent} event */
function onDragStart(event) {
    const origin = event.target instanceof Element ? event.target : null;
    const handle = origin?.closest(RULE_HANDLE);
    const row = draggedRowOf(handle ?? null);
    if (!(handle instanceof HTMLElement) || !row) {
        return;
    }
    dragged = {handle, ...row};
    row.item.classList.add("is-dragging");
    if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = "move";
        event.dataTransfer.setData("text/plain", row.item.dataset.ruleId || "");
    }
}

/** @param {DragEvent} event */
function onDragOver(event) {
    if (!dragged) {
        return;
    }
    const over = event.target instanceof Element ? event.target.closest("[data-rule-item]") : null;
    if (!(over instanceof HTMLElement) || over === dragged.item || over.parentElement !== dragged.list || over.hasAttribute("data-rule-everything-else")) {
        clearDropIndicator();
        return;
    }
    event.preventDefault();
    const bounds = over.getBoundingClientRect();
    const placement = event.clientY - bounds.top > bounds.height / 2 ? "after" : "before";
    if (dropAt?.item !== over || dropAt.placement !== placement) {
        clearDropIndicator();
        dropAt = {item: over, placement};
        markDropLine(over, placement === "after");
    }
    if (event.dataTransfer) {
        event.dataTransfer.dropEffect = "move";
    }
}

/** @param {DragEvent} event */
function onDrop(event) {
    if (!dragged || !dropAt) {
        return;
    }
    event.preventDefault();
    const {item, list} = dragged;
    const {item: over, placement} = dropAt;
    clearDropIndicator();
    void moveRow(list, () => (placement === "after" ? over.after(item) : over.before(item)));
}

function onDragEnd() {
    clearDropIndicator();
    dragged?.item.classList.remove("is-dragging");
    dragged = null;
}

/**
 * Moves a row and posts the new order. A refused move puts the rows back, unless a later change
 * is on its way with an order of its own.
 *
 * @param {HTMLElement} list
 * @param {() => void} move
 * @returns {Promise<void>}
 */
async function moveRow(list, move) {
    const before = rowsOf(list);
    move();
    const after = rowsOf(list);
    if (after.every((row, index) => row === before[index])) {
        return;
    }
    renumber(after);
    const fields = new URLSearchParams();
    after.forEach((row) => fields.append("order[]", row.dataset.ruleId || ""));

    const {ok, message} = await sendRuleChange("POST", "/reorder", fields);
    if (ok) {
        return;
    }
    say(message, "error");
    if (waiting === 0 && list.isConnected) {
        const focused = document.activeElement;
        list.prepend(...before);
        renumber(before);
        if (focused instanceof HTMLElement && list.contains(focused)) {
            focused.focus({preventScroll: true});
        }
    }
}

/** @param {HTMLElement[]} rows */
function renumber(rows) {
    rows.forEach((row, index) => {
        const number = row.querySelector(".shared-builder-row-num");
        if (number) {
            number.textContent = String(index + 1);
        }
    });
}

/**
 * Alt and an arrow key on a focused drag handle moves its rule one place: Up toward the top,
 * Down away from it. Moving a row drops focus, so the handle takes it back.
 *
 * @param {KeyboardEvent} event
 */
function onKeydown(event) {
    if (!event.altKey || !["ArrowUp", "ArrowDown"].includes(event.key)) {
        return;
    }
    const handle = event.target instanceof HTMLElement && event.target.matches(RULE_HANDLE) ? event.target : null;
    const row = draggedRowOf(handle);
    if (!handle || !row) {
        return;
    }
    event.preventDefault();
    const rows = rowsOf(row.list);
    const from = rows.indexOf(row.item);
    const beside = rows[from + (event.key === "ArrowUp" ? -1 : 1)];
    if (!beside) {
        return;
    }
    void moveRow(row.list, () => {
        if (event.key === "ArrowUp") {
            beside.before(row.item);
        } else {
            beside.after(row.item);
        }
        handle.focus({preventScroll: true});
    });
}

/** Wires reordering and the load error through listeners on the document, so a redrawn card needs nothing rewired. */
export function installDefaultApps() {
    document.addEventListener("dragstart", onDragStart);
    document.addEventListener("dragover", onDragOver);
    document.addEventListener("drop", onDrop);
    document.addEventListener("dragend", onDragEnd);
    document.addEventListener("keydown", onKeydown);
    ["htmx:responseError", "htmx:sendError", "htmx:timeout"].forEach((name) => document.addEventListener(name, onLoadFailed));
}
