/**
 * The help panel on the right edge of the window, which shows a help page beside what the
 * person is doing.
 *
 * The layout holds the empty frame, `#help-panel`. A help button opens the topic it names,
 * and Open Help, F1 unless rebound, opens the topic of the topmost open dialog that has one,
 * then the page's, then the list of every page. The panel loads its header and body from
 * `/ui/help/...`, which `HelpController` answers. Back leads through the pages it showed since it
 * opened, and the reader drags its edge to a width it keeps. It sits above an open dialog without
 * closing it, Escape closes it before the dialog under it, and the focus goes back to where
 * it was. While it is open the topmost dialog stands beside it, a dialog opened later
 * included, and while it holds the focus no dialog claims `aria-modal`, which would hide the
 * panel from assistive technology. A press outside the panel closes it, unless the reader
 * pinned it with the pin in its header, which `ui.help_panel_pinned` keeps as a preference
 * that the layout publishes on the frame. docs/HELP_PAGES.md describes the addresses.
 */

import {registerActions} from "app/actions";
import {postForm} from "app/csrf";
import {emptyStateHtml, loadingStateHtml} from "app/empty-state";
import {focusedOpener, pushLayer} from "app/escape-layers";
import {initHelpBody, markScrollBoxes} from "app/help-body";
import {setHelpTopics} from "app/help-topics";
import {iconHtml} from "app/icons";
import {modalCloseHtml, modalTitleHtml} from "app/modal-chrome";
import {registerShortcut} from "app/shortcuts";

const PANEL_ID = "help-panel";

/** The list of every page, which F1 opens when nothing in view has a topic. */
const INDEX_URL = "/ui/help";

/** A topic's page, opened at the anchor the page's `help` header gives the topic. */
const TOPIC_URL = "/ui/help/topic/";

/** A help page's own address, and the panel's copy of it under `/ui`. */
const PAGE_PREFIX = "/help/";
const PANEL_PREFIX = "/ui";

/** The shots a page shows, which are files rather than pages. */
const SHOT_PREFIX = "/help/shots/";

/** The panel's place on the Escape stack while it is open. @type {import("app/escape-layers").EscapeLayer|null} */
let escapeLayer = null;

/** @type {HTMLElement|null} The control that had the focus when the panel opened. */
let opener = null;

/** Where the width the reader dragged the panel to is kept, in px. */
const WIDTH_STORAGE_KEY = "tabularr.help-panel-width";

/** The narrowest the panel goes, and what it always leaves of the window, in px. */
const MIN_WIDTH = 400;
const MIN_WINDOW_LEFT = 160;

/** How far one press of an arrow key moves the panel's edge, in px. */
const WIDTH_STEP = 32;

/** How long the search waits after a key, in ms. */
const SEARCH_DELAY = 200;

/**
 * @typedef {object} HelpPlace
 * @property {string} url the `/ui/help` address
 * @property {string} anchor a heading to open at in place of the one the answer names
 * @property {number|null} scroll how far the body was scrolled when it was left
 */

/** @type {HelpPlace|null} What the panel shows. */
let place = null;

/** @type {HelpPlace[]} What it showed before, the latest last. */
const trail = [];

/** The timer of the search's wait. @type {ReturnType<typeof setTimeout>|undefined} */
let searchTimer;

/** Counts loads, so a slow answer never replaces the page a later click asked for. */
let loadCount = 0;

/** @type {HTMLElement|null} The dialog moved left to stand beside the panel. */
let movedDialog = null;

/** @type {Set<Element>} The dialogs whose `aria-modal` the panel set to false while it holds the focus. */
const demotedDialogs = new Set();

/** @type {MutationObserver|null} Watches for a dialog that opens or closes while the panel is open. */
let dialogWatch = null;

/** @type {((event: FocusEvent) => void)|null} The open panel's focus listener on its document. */
let focusWatch = null;

/** @type {HTMLElement|null} The topmost dialog the panel last placed, whether or not it had to move. */
let placedDialog = null;

/** What counts as a dialog: the shared shell, which not every dialog gives a role, and every role of one. */
const DIALOGS = ".modal-content, [role='dialog'], [role='alertdialog'], dialog";

/** A dialog's help button, which names the topic it opens. */
const HELP_BUTTON = ".help-button[data-help-topic]";

/** The top bar's button, which names the page's topic where the page has one. */
const PAGE_BUTTON = ".topbar-help-btn[data-help-topic]";

/** The gap the dialog keeps from the window's left edge and from the panel, in px. */
const DIALOG_GUTTER = 16;

/** The preference that keeps the panel open on a press outside it. */
const PINNED_SETTING = "ui.help_panel_pinned";

/** What a press may land on outside the panel and leave it open, because it opens help itself. */
const OPENS_HELP = "[data-action='help.open'], [data-action='help.list']";

/** @type {((event: Event) => void)|null} The open panel's listener for a press outside it. */
let outsideWatch = null;

registerActions({
    "help.open": (element) => {
        openHelp(TOPIC_URL + String(element.dataset.helpTopic || ""), {doc: element.ownerDocument, from: element});
    },
    "help.close": (element) => closeHelp(element.ownerDocument),
    "help.back": (element) => goBack(element.ownerDocument),
    "help.list": (element) => {
        openHelp(INDEX_URL, {doc: element.ownerDocument, from: element});
    },
    "help.more": (element) => openHelpList(element),
    "help.pin": (element) => void togglePin(element),
});

/**
 * Shows the folded pages of a help group's list, removes the button that opened them, and
 * moves the focus to the first page it showed. The list stays open until the page reloads.
 * The Help page and the panel's list of every page both draw the button.
 *
 * @param {HTMLElement} button the group's More button
 * @returns {void}
 */
export function openHelpList(button) {
    const list = button.closest("[data-help-list]");
    if (!(list instanceof HTMLElement)) {
        return;
    }
    const folded = Array.from(list.querySelectorAll("li[hidden]"));
    folded.forEach((row) => row.removeAttribute("hidden"));
    button.closest("[data-help-list-more]")?.remove();
    const first = folded[0]?.querySelector("a");
    if (first instanceof HTMLElement) {
        first.focus();
    }
}

/**
 * Sets the claimed topics, registers Open Help, and keeps a link inside the panel in the
 * panel. The help button and the close button are delegated actions.
 *
 * @param {unknown} topics the claimed topics, from `window.mediaUiBootstrap.helpTopics`
 * @param {Document} [doc]
 */
export function installHelpPanel(topics, doc = document) {
    setHelpTopics(topics);
    registerShortcut("help.open", "help-panel", {
        run: () => openHelpInView(doc),
        whileEditing: true,
        overSurfaces: true,
    });
    const panel = doc.getElementById(PANEL_ID);
    panel?.addEventListener("click", (event) => onPanelClick(event, doc));
    panel?.addEventListener("input", (event) => onPanelInput(event, doc));
    const grip = panel?.querySelector("[data-help-panel-grip]");
    if (panel && grip instanceof HTMLElement) {
        installGrip(panel, grip, doc);
    }
}

/**
 * Opens the help for what is in view, and answers whether it opened.
 *
 * @param {Document} [doc]
 * @returns {boolean} false on a page without the frame, which leaves the key to the browser
 */
export function openHelpInView(doc = document) {
    const button = helpButtonInView(doc);
    // A confirm prompt keeps Tab, Enter and Escape for its own buttons, so the key opens only
    // the confirm's own help. It is still taken, which keeps the browser's own help shut too.
    if (confirmPromptOpen(doc) && !button?.closest(".confirm-backdrop")) {
        return true;
    }
    const url = button ? TOPIC_URL + String(button.dataset.helpTopic || "") : INDEX_URL;

    return openHelp(url, {doc});
}

/**
 * The help button of the topmost open dialog that has one, then the page's, or null.
 *
 * A dialog's button is the one in its header, or a confirm's in its corner, so a task tile's
 * further down it is never taken.
 *
 * @param {Document} doc
 * @returns {HTMLElement|null}
 */
export function helpButtonInView(doc = document) {
    for (const dialog of openDialogs(doc)) {
        const own = Array.from(dialog.querySelectorAll(`.modal-header ${HELP_BUTTON}, .confirm-dialog__help ${HELP_BUTTON}`))
            .find((button) => button.closest(DIALOGS) === dialog && isOnScreen(button));
        if (own instanceof HTMLElement) {
            return own;
        }
    }
    const page = doc.querySelector(PAGE_BUTTON);

    return page instanceof HTMLElement && isOnScreen(page) ? page : null;
}

/**
 * Every open dialog, the topmost first, however it is built and hidden.
 *
 * A dialog is anything `DIALOGS` matches, and it is open while it is on screen. The dialogs paint
 * by their layer, and within a layer in the order the page holds them.
 *
 * @param {Document} doc
 * @returns {HTMLElement[]}
 */
function openDialogs(doc) {
    /** @type {HTMLElement[]} */
    const dialogs = Array.from(doc.querySelectorAll(DIALOGS))
        .filter((dialog) => dialog instanceof HTMLElement && dialog.closest(`#${PANEL_ID}`) === null && isOnScreen(dialog));

    return dialogs
        .map((dialog, order) => ({dialog, order, layer: layerOf(dialog)}))
        .sort((a, b) => b.layer - a.layer || b.order - a.order)
        .map(({dialog}) => dialog);
}

/**
 * The layer an element paints in, which its outermost ancestor with a `z-index` decides.
 *
 * @param {Element} element
 * @returns {number}
 */
function layerOf(element) {
    const view = element.ownerDocument.defaultView || window;
    let layer = 0;
    for (let node = /** @type {Element|null} */ (element); node !== null; node = node.parentElement) {
        const index = Number.parseInt(view.getComputedStyle(node).zIndex, 10);
        if (!Number.isNaN(index)) {
            layer = index;
        }
    }

    return layer;
}

/**
 * Whether an element shows, which `[hidden]` alone does not answer: a closed dialog can sit in
 * the page behind a class, an inline style or a native `dialog` with no `open`.
 *
 * @param {Element} element
 * @returns {boolean}
 */
function isOnScreen(element) {
    const view = element.ownerDocument.defaultView || window;
    if (element.closest("dialog:not([open])") !== null || view.getComputedStyle(element).visibility === "hidden") {
        return false;
    }
    for (let node = /** @type {Element|null} */ (element); node !== null; node = node.parentElement) {
        if (node.hasAttribute("hidden") || view.getComputedStyle(node).display === "none") {
            return false;
        }
    }

    return true;
}

/**
 * Opens the panel on one of the `/ui/help` addresses, and answers whether it opened.
 *
 * @param {string} url
 * @param {{doc?: Document, from?: HTMLElement|null, anchor?: string}} [options] the control
 *     that opened the panel, which gets the focus back, and a heading to open at in place
 *     of the one the answer names
 * @returns {boolean}
 */
export function openHelp(url, {doc = document, from = null, anchor = ""} = {}) {
    const panel = doc.getElementById(PANEL_ID);
    if (!panel) {
        return false;
    }

    if (panel.hidden) {
        opener = from || focusedOpener();
        trail.length = 0;
        place = null;
        applyStoredWidth(panel, doc);
        // Last on the page, so it sits above a viewer or a dialog that shares its layer.
        doc.body.appendChild(panel);
        panel.hidden = false;
        pushPanelLayer(panel, doc);
        moveDialogBeside(panel, doc);
        publishPanelWidth(panel, doc);
        watchDialogs(panel, doc);
        watchOutside(panel, doc);
        (doc.defaultView || window).addEventListener("resize", onResize);
    }
    // A confirm outranks the panel, so one opened from a confirm sits on it.
    panel.classList.toggle("help-panel--over-confirm", confirmPromptOpen(doc));
    if (place !== null) {
        trail.push({...place, scroll: panelBody(panel)?.scrollTop ?? null});
    }
    show(panel, {url, anchor, scroll: null}, doc);

    return true;
}

/**
 * Shows the page the panel showed before, where the reader left it.
 *
 * @param {Document} [doc]
 */
export function goBack(doc = document) {
    const panel = doc.getElementById(PANEL_ID);
    const last = trail.pop();
    if (panel && !panel.hidden && last) {
        show(panel, last, doc);
    }
}

/**
 * Loads a place into the panel.
 *
 * @param {HTMLElement} panel
 * @param {HelpPlace} next
 * @param {Document} doc
 */
function show(panel, next, doc) {
    const load = ++loadCount;
    place = next;
    clearTimeout(searchTimer);
    fill(panel, frameHtml(loadingStateHtml("Loading…", {fill: true})));
    panel.focus({preventScroll: true});
    demoteDialogs(panel, doc);

    const view = doc.defaultView || window;
    const {url, anchor, scroll} = next;
    view.fetch(url, {credentials: "same-origin", headers: {"HX-Request": "true"}})
        .then((response) => response.text().then((body) => ({
            body,
            isFragment: String(response.headers?.get("Content-Type") || "").startsWith("text/html"),
        })))
        .then(({body, isFragment}) => {
            if (load !== loadCount || panel.hidden) {
                return;
            }
            // A refusal from before any controller ran, such as a database upgrade, answers
            // JSON. It shows as a failure in the panel's own frame, which keeps the close button.
            fill(panel, isFragment ? body : frameHtml(emptyStateHtml(refusalMessage(body), {icon: "error-alert", error: true})));
            initHelpBody(panel);
            showPin(panel);
            const heading = anchor || String(panel.querySelector("[data-help-anchor]")?.getAttribute("data-help-anchor") || "");
            scrollToAnchor(panel, heading);
            pointFullPageAt(panel, heading);
            const shown = panelBody(panel);
            if (shown && scroll !== null) {
                shown.scrollTop = scroll;
            }
        })
        .catch(() => {
            if (load === loadCount && !panel.hidden) {
                fill(panel, frameHtml(emptyStateHtml("The help page could not be loaded.", {icon: "error-alert", error: true})));
            }
        });
}

/**
 * Points Open Full Page at the heading the panel opened at, so a click, a middle click, and a
 * copied link all land there.
 *
 * @param {HTMLElement} panel
 * @param {string} anchor
 */
function pointFullPageAt(panel, anchor) {
    const link = panel.querySelector("a[data-help-page-link]");
    if (link instanceof HTMLAnchorElement) {
        const page = String(link.getAttribute("href") || "").split("#")[0];
        link.setAttribute("href", anchor === "" ? page : `${page}#${anchor}`);
    }
}

/**
 * Puts a fragment in the panel. Its ids take a prefix, because the page under it may be the same
 * page, and Back shows while there is a page to go back to.
 *
 * @param {HTMLElement} panel
 * @param {string} html
 */
function fill(panel, html) {
    const content = contentOf(panel);
    content.innerHTML = html;
    for (const element of content.querySelectorAll(".help-panel-body [id]")) {
        element.setAttribute("data-help-id", element.id);
        element.id = `${PANEL_ID}--${element.id}`;
    }
    for (const name of ["aria-controls", "aria-labelledby", "aria-describedby"]) {
        for (const element of content.querySelectorAll(`.help-panel-body [${name}]`)) {
            element.setAttribute(name, `${PANEL_ID}--${element.getAttribute(name)}`);
        }
    }
    content.querySelector("[data-action='help.back']")?.toggleAttribute("hidden", trail.length === 0);
}

/**
 * What the panel shows, beside its grip.
 *
 * @param {HTMLElement} panel
 * @returns {Element}
 */
function contentOf(panel) {
    return panel.querySelector("[data-help-panel-content]") ?? panel;
}

/**
 * The part of the panel that scrolls.
 *
 * @param {HTMLElement} panel
 * @returns {Element|null}
 */
function panelBody(panel) {
    return panel.querySelector(".help-panel-body");
}

/**
 * Asks for the pages a search of the list finds, and swaps in the part under its box. The address
 * of the place takes the words, so Back from a page leads back to them.
 *
 * @param {Event} event
 * @param {Document} doc
 */
function onPanelInput(event, doc) {
    const input = event.target;
    const panel = doc.getElementById(PANEL_ID);
    if (!(input instanceof HTMLInputElement) || !panel || !input.hasAttribute("data-help-panel-search")) {
        return;
    }
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
        const load = ++loadCount;
        const query = input.value.trim();
        const url = query === "" ? INDEX_URL : `${INDEX_URL}?q=${encodeURIComponent(query)}`;
        const view = doc.defaultView || window;
        view.fetch(url, {credentials: "same-origin", headers: {"HX-Request": "true"}})
            .then((response) => (response.ok ? response.text() : Promise.reject(new Error(String(response.status)))))
            .then((body) => {
                const results = panel.querySelector("[data-help-panel-results]");
                const found = new DOMParser().parseFromString(body, "text/html").querySelector("[data-help-panel-results]");
                if (load === loadCount && !panel.hidden && results && found) {
                    results.replaceWith(found);
                    place = {url, anchor: "", scroll: null};
                }
            })
            .catch(() => {
                // A failed search leaves the list as it was.
            });
    }, SEARCH_DELAY);
}

/**
 * Lets the reader drag the panel's edge, or move it with the arrow keys, to a width the browser
 * keeps. A double click goes back to the width the window gives.
 *
 * @param {HTMLElement} panel
 * @param {HTMLElement} grip
 * @param {Document} doc
 */
function installGrip(panel, grip, doc) {
    const view = doc.defaultView || window;
    const follow = () => {
        moveDialogBeside(panel, doc);
        publishPanelWidth(panel, doc);
        markScrollBoxes(panel);
    };
    grip.addEventListener("pointerdown", (event) => {
        if (event.button !== 0) {
            return;
        }
        event.preventDefault();
        grip.setPointerCapture(event.pointerId);
        grip.classList.add("is-dragging");
    });
    grip.addEventListener("pointermove", (event) => {
        if (grip.classList.contains("is-dragging")) {
            setWidth(panel, doc.documentElement.clientWidth - event.clientX, doc);
        }
    });
    const finish = () => {
        if (grip.classList.contains("is-dragging")) {
            grip.classList.remove("is-dragging");
            storeWidth(panel.offsetWidth, view);
            follow();
        }
    };
    grip.addEventListener("pointerup", finish);
    grip.addEventListener("pointercancel", finish);
    grip.addEventListener("keydown", (event) => {
        const step = {ArrowLeft: WIDTH_STEP, ArrowRight: -WIDTH_STEP}[event.key];
        if (step === undefined) {
            return;
        }
        event.preventDefault();
        setWidth(panel, panel.offsetWidth + step, doc);
        storeWidth(panel.offsetWidth, view);
        follow();
    });
    grip.addEventListener("dblclick", () => {
        panel.style.removeProperty("--help-panel-width");
        storeWidth(null, view);
        follow();
    });
}

/**
 * @param {HTMLElement} panel
 * @param {number} width in px
 * @param {Document} doc
 */
function setWidth(panel, width, doc) {
    const widest = Math.max(MIN_WIDTH, doc.documentElement.clientWidth - MIN_WINDOW_LEFT);
    panel.style.setProperty("--help-panel-width", `${Math.round(Math.min(Math.max(width, MIN_WIDTH), widest))}px`);
}

/**
 * Gives the panel the width the reader left it at.
 *
 * @param {HTMLElement} panel
 * @param {Document} doc
 */
function applyStoredWidth(panel, doc) {
    let stored = Number.NaN;
    try {
        stored = Number.parseInt((doc.defaultView || window).localStorage.getItem(WIDTH_STORAGE_KEY) ?? "", 10);
    } catch {
        // A blocked store leaves the panel at the width the window gives.
    }
    if (Number.isNaN(stored)) {
        panel.style.removeProperty("--help-panel-width");
    } else {
        setWidth(panel, stored, doc);
    }
}

/**
 * @param {number|null} width in px, or null to keep none
 * @param {Window} view
 */
function storeWidth(width, view) {
    try {
        if (width === null) {
            view.localStorage.removeItem(WIDTH_STORAGE_KEY);
        } else {
            view.localStorage.setItem(WIDTH_STORAGE_KEY, String(width));
        }
    } catch {
        // A blocked store keeps the width for this page.
    }
}

/**
 * Closes the panel and gives the focus back to the control that opened it.
 *
 * @param {Document} [doc]
 */
export function closeHelp(doc = document) {
    const panel = doc.getElementById(PANEL_ID);
    if (!panel || panel.hidden) {
        return;
    }
    loadCount++;
    // The focus goes back only from the panel. A dialog opened beside it keeps the focus it took.
    const hadFocus = panel.contains(doc.activeElement) || doc.activeElement === doc.body;
    panel.hidden = true;
    panel.classList.remove("help-panel--over-confirm");
    contentOf(panel).innerHTML = "";
    clearTimeout(searchTimer);
    trail.length = 0;
    place = null;
    (doc.defaultView || window).removeEventListener("resize", onResize);
    unwatchOutside(doc);
    unwatchDialogs(doc);
    restoreDialogs();
    restoreDialog();
    publishPanelWidth(null, doc);
    escapeLayer?.release();
    escapeLayer = null;
    const target = opener;
    opener = null;
    if (hadFocus && target?.isConnected) {
        target.focus({preventScroll: true});
    }
}

/**
 * Whether the reader pinned the panel, so a press outside it leaves it open.
 *
 * @param {HTMLElement} panel
 * @returns {boolean}
 */
function isPinned(panel) {
    return panel.dataset.helpPinned === "1";
}

/**
 * Has the header's pin show whether the panel is pinned, which the frame holds rather than the
 * header, because every page the panel loads draws a new header.
 *
 * @param {HTMLElement} panel
 */
function showPin(panel) {
    const pin = panel.querySelector("[data-action='help.pin']");
    if (!(pin instanceof HTMLElement)) {
        return;
    }
    const pinned = isPinned(panel);
    pin.setAttribute("aria-pressed", pinned ? "true" : "false");
    pin.classList.toggle("btn--active", pinned);
    pin.dataset.tooltip = pinned
        ? "The help stays open when you click outside it. Click to have it close."
        : "The help closes when you click outside it. Click to keep it open.";
}

/**
 * Pins or unpins the panel and saves the choice as a preference, so it holds in every browser
 * and after a restart. A save that fails takes the choice back, so the pin never shows a choice
 * that the next page load would not keep.
 *
 * @param {HTMLElement} pin
 * @returns {Promise<void>}
 */
async function togglePin(pin) {
    const panel = pin.closest(`#${PANEL_ID}`);
    if (!(panel instanceof HTMLElement)) {
        return;
    }
    const pinned = !isPinned(panel);
    panel.dataset.helpPinned = pinned ? "1" : "0";
    showPin(panel);
    let saved = false;
    try {
        const response = await postForm("/settings/save", {key: PINNED_SETTING, value: pinned ? "1" : "0"});
        saved = response.ok;
    } catch {
        saved = false;
    }
    if (!saved) {
        panel.dataset.helpPinned = pinned ? "0" : "1";
        showPin(panel);
    }
}

/**
 * Closes the panel on a press outside it while it is not pinned. A press on a control that opens
 * help leaves it open, because that control changes the page the panel shows. The listener runs
 * in the capture phase, so a control that stops its own event still counts as outside.
 *
 * @param {HTMLElement} panel
 * @param {Document} doc
 */
function watchOutside(panel, doc) {
    unwatchOutside(doc);
    outsideWatch = (event) => {
        const target = event.target;
        if (panel.hidden || isPinned(panel) || !(target instanceof Element)) {
            return;
        }
        if (panel.contains(target) || target.closest(OPENS_HELP) !== null) {
            return;
        }
        closeHelp(doc);
    };
    doc.addEventListener("pointerdown", outsideWatch, true);
}

/** @param {Document} doc */
function unwatchOutside(doc) {
    if (outsideWatch !== null) {
        doc.removeEventListener("pointerdown", outsideWatch, true);
        outsideWatch = null;
    }
}

/**
 * Whether a confirm prompt is open. It sits above the panel, so the panel opens over it.
 *
 * @param {Document} doc
 * @returns {boolean}
 */
function confirmPromptOpen(doc) {
    return Array.from(doc.querySelectorAll(".confirm-backdrop")).some((prompt) => prompt.closest("[hidden]") === null);
}

/**
 * The words a refusal that is not a help fragment shows: its JSON `error`, or a general line.
 *
 * @param {string} body
 * @returns {string}
 */
function refusalMessage(body) {
    try {
        const error = JSON.parse(body)?.error;
        if (typeof error === "string" && error !== "") {
            return error;
        }
    } catch {
        // Not JSON, so the general line stands.
    }
    return "The help page could not be loaded.";
}

/**
 * Moves the topmost open dialog left, as far as the window allows, so the panel covers as
 * little of it as it can.
 *
 * The dialog takes an end margin, because its backdrop centers it. A transform would make the
 * dialog the containing block of every fixed menu inside it. A dialog the person dragged
 * stays where they put it. The panel slides in and a dialog may scale in, so both are
 * measured by layout, which no transform changes: the panel by the width it rests at against
 * the window's right edge, the dialog by its offset in its backdrop.
 *
 * @param {HTMLElement} panel
 * @param {Document} doc
 */
function moveDialogBeside(panel, doc) {
    restoreDialog();
    const dialog = topmostDialog(doc);
    placedDialog = dialog;
    if (!dialog) {
        return;
    }
    const panelLeft = doc.documentElement.clientWidth - panel.offsetWidth;
    const room = panelLeft - DIALOG_GUTTER;
    const left = Math.max(DIALOG_GUTTER, (room - dialog.offsetWidth) / 2);
    const shift = dialog.offsetLeft - left;
    if (shift > 0) {
        movedDialog = dialog;
        dialog.style.marginInlineEnd = `${Math.round(2 * shift)}px`;
    }
}

/**
 * Tells the popovers pinned to their anchors where the panel starts, and has them pin again.
 *
 * A popover such as the folder picker hangs off a control in the dialog, and the panel sits
 * above it, so app/popover-anchor keeps it left of the width this publishes.
 *
 * @param {HTMLElement|null} panel the open panel, or null once it closes
 * @param {Document} doc
 */
function publishPanelWidth(panel, doc) {
    if (panel) {
        doc.documentElement.dataset.sidePanelWidth = String(panel.offsetWidth);
    } else {
        delete doc.documentElement.dataset.sidePanelWidth;
    }
    (doc.defaultView || window).dispatchEvent(new CustomEvent("modaloffsetchange", {detail: {modal: movedDialog}}));
}

/**
 * The topmost open dialog the panel may move, or null.
 *
 * A viewer fills the window and a dialog the person dragged stays put, so neither moves.
 *
 * @param {Document} doc
 * @returns {HTMLElement|null}
 */
function topmostDialog(doc) {
    return openDialogs(doc).find((dialog) => dialog.matches(".modal-backdrop:not(.modal-backdrop--viewer) > .modal-content")
        && !dialog.classList.contains("is-modal-moved")) || null;
}

/**
 * Puts the panel on top of the Escape stack, where it stands above every dialog.
 *
 * Its focus goes back to the control that opened it, and only while the focus is in the
 * panel, so Escape leaves a dialog opened beside it with its focus.
 *
 * @param {HTMLElement} panel
 * @param {Document} doc
 */
function pushPanelLayer(panel, doc) {
    escapeLayer = pushLayer({
        element: panel,
        dismiss: () => closeHelp(doc),
        returnFocus: () => (panel.contains(doc.activeElement) ? opener : null),
    });
}

/**
 * Places a dialog that opens or closes while the panel is open, and follows the focus in and
 * out of the panel for `aria-modal`.
 *
 * A dialog opens by being added or by losing `hidden`, so the watch reads both, only while
 * the panel is open. The observer hands over its changes in one batch, and the dialogs are
 * placed only when the topmost one changed. A new dialog sits under the panel, so the panel
 * takes the top of the Escape stack back from it, and Escape closes the panel first.
 *
 * @param {HTMLElement} panel
 * @param {Document} doc
 */
function watchDialogs(panel, doc) {
    unwatchDialogs(doc);
    const view = doc.defaultView || window;
    dialogWatch = new view.MutationObserver(() => {
        if (panel.hidden) {
            return;
        }
        const top = topmostDialog(doc);
        if (top !== placedDialog) {
            moveDialogBeside(panel, doc);
            publishPanelWidth(panel, doc);
            if (top !== null) {
                pushPanelLayer(panel, doc);
            }
        }
        if (panel.contains(doc.activeElement)) {
            demoteDialogs(panel, doc);
        }
    });
    dialogWatch.observe(doc.body, {subtree: true, childList: true, attributes: true, attributeFilter: ["hidden"]});
    focusWatch = (event) => {
        if (event.target instanceof Node && panel.contains(event.target)) {
            demoteDialogs(panel, doc);
        } else {
            restoreDialogs();
        }
    };
    doc.addEventListener("focusin", focusWatch);
}

/**
 * Stops watching for dialogs and for the focus.
 *
 * @param {Document} doc
 */
function unwatchDialogs(doc) {
    dialogWatch?.disconnect();
    dialogWatch = null;
    placedDialog = null;
    if (focusWatch) {
        doc.removeEventListener("focusin", focusWatch);
        focusWatch = null;
    }
}

/**
 * Sets `aria-modal` to false on every open dialog while the panel holds the focus.
 *
 * Assistive technology treats everything outside a dialog that claims `aria-modal` as inert,
 * the panel included, though the panel sits beside the dialog by design. `data-modal-demoted`
 * tells app/modal-focus that the dialog is still open.
 *
 * @param {HTMLElement} panel
 * @param {Document} doc
 */
function demoteDialogs(panel, doc) {
    doc.querySelectorAll('[aria-modal="true"]').forEach((dialog) => {
        if (!panel.contains(dialog) && dialog.closest("[hidden]") === null) {
            dialog.setAttribute("data-modal-demoted", "");
            dialog.setAttribute("aria-modal", "false");
            demotedDialogs.add(dialog);
        }
    });
}

/** Gives each dialog the panel demoted its `aria-modal` back. */
function restoreDialogs() {
    demotedDialogs.forEach((dialog) => {
        if (dialog.isConnected) {
            dialog.setAttribute("aria-modal", "true");
            dialog.removeAttribute("data-modal-demoted");
        }
    });
    demotedDialogs.clear();
}

/** Puts the dialog the panel moved back in the middle. */
function restoreDialog() {
    movedDialog?.style.removeProperty("margin-inline-end");
    movedDialog = null;
}

/** Measures the dialog again for the new window width. */
function onResize() {
    const panel = movedDialog?.ownerDocument.getElementById(PANEL_ID) || document.getElementById(PANEL_ID);
    if (panel && !panel.hidden) {
        applyStoredWidth(panel, panel.ownerDocument);
        moveDialogBeside(panel, panel.ownerDocument);
        publishPanelWidth(panel, panel.ownerDocument);
    }
}

/**
 * Keeps a link to another help page or to a heading in the panel. Open Full Page and a link to a
 * page of the app leave for it, and the panel closes as the page goes, so a page that asks first
 * and is kept still has it. While a dialog is open under the panel they open in a new tab, which
 * the desktop window makes another window, because no dialog asks before the page goes and what
 * was typed in it would be lost. The website opens as it is.
 *
 * @param {MouseEvent} event
 * @param {Document} doc
 */
function onPanelClick(event, doc) {
    const link = event.target instanceof Element ? event.target.closest("a[href]") : null;
    if (!(link instanceof HTMLAnchorElement) || event.defaultPrevented || event.button !== 0
        || event.ctrlKey || event.metaKey || event.shiftKey) {
        return;
    }
    if (link.hasAttribute("data-help-page-link")) {
        leaveFor(link, doc);
        return;
    }
    const panel = doc.getElementById(PANEL_ID);
    const href = String(link.getAttribute("href") || "");
    if (href.startsWith("#") && panel) {
        event.preventDefault();
        scrollToAnchor(panel, href.slice(1));
        return;
    }
    const url = new URL(href, doc.baseURI);
    if (url.origin !== new URL(doc.baseURI).origin || url.pathname.startsWith(SHOT_PREFIX)) {
        return;
    }
    if (url.pathname.startsWith(PAGE_PREFIX)) {
        event.preventDefault();
        openHelp(PANEL_PREFIX + url.pathname, {doc, anchor: url.hash.slice(1)});
        return;
    }
    const here = new URL(doc.baseURI);
    if (url.pathname === here.pathname && url.search === here.search) {
        closeHelp(doc);
        return;
    }
    leaveFor(link, doc);
}

/**
 * Follows a link that leaves the page: in this tab with no dialog open under the panel, else in a
 * new tab, which leaves the dialog and the panel as they are.
 *
 * @param {HTMLAnchorElement} link
 * @param {Document} doc
 */
function leaveFor(link, doc) {
    if (openDialogs(doc).length > 0) {
        link.setAttribute("target", "_blank");
        link.setAttribute("rel", "noopener");
        return;
    }
    link.removeAttribute("target");
    link.removeAttribute("rel");
    closeAsThePageLeaves(doc);
}

/**
 * Closes the panel when the page goes. A page with unsaved work asks first, and staying keeps the
 * panel where it was.
 *
 * @param {Document} doc
 */
function closeAsThePageLeaves(doc) {
    (doc.defaultView || window).addEventListener("pagehide", () => closeHelp(doc), {once: true});
}

/**
 * Scrolls the panel's body to a heading, or to the top for none.
 *
 * @param {HTMLElement} panel
 * @param {string} anchor
 */
function scrollToAnchor(panel, anchor) {
    const body = panelBody(panel);
    if (!(body instanceof HTMLElement)) {
        return;
    }
    const heading = anchor === "" ? null : body.querySelector(`[data-help-id="${anchor.replace(/["\\]/g, "")}"]`);
    if (heading instanceof HTMLElement) {
        heading.scrollIntoView({block: "start"});
    } else {
        body.scrollTop = 0;
    }
}

/**
 * The panel's header and a body, while the page loads or when it cannot.
 *
 * @param {string} bodyHtml
 * @returns {string}
 */
function frameHtml(bodyHtml) {
    return '<div class="modal-header modal-header--sm help-panel-header">'
        + `<button type="button" class="btn btn--icon btn--sm btn--ghost" data-action="help.back" aria-label="Back" data-tooltip="Back" hidden>${iconHtml("back")}</button>`
        + modalTitleHtml("Help", {icon: "help", id: "help-panel-title", extra: "modal-title--sm"})
        + `<div class="modal-header__actions">${modalCloseHtml({label: "Close help", action: "help.close"})}</div>`
        + `</div><div class="help-panel-body">${bodyHtml}</div>`;
}
