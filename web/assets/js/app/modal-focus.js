/**
 * The one rule for a dialog that covers the page, which is every element that says
 * `aria-modal="true"`: a dialog, a confirm, a viewer, or a drawer.
 *
 * While one is open, Tab and Shift+Tab stay inside it, and the page behind it is `inert`.
 * Dialogs open over each other in a stack, and the topmost one wins, so the one under it is
 * inert as well. A dialog takes the focus when it opens, and when it closes the focus goes back
 * to where it was before. When that control has gone, a control in its place takes the focus,
 * and when the dialog's action took it, such as a Delete in a row's menu, its nearest neighbor
 * in its list does.
 * A dialog that a swap replaces in one change keeps the place and the opener of the one before.
 * A dialog that closes under another one hands its opener to the one over it, so a confirm whose
 * own opener went with the dialog under it gives the focus back where that dialog would have.
 *
 * The help panel is not modal. It stays live beside a dialog, and while it holds the focus its
 * Tab is its own. The help panel sets `aria-modal` to false on a dialog then, and marks it with
 * `data-modal-demoted`, so the dialog stays open here. A popover that a dialog hangs off
 * `<body>` stays live too, because only the page's own parts and the dialogs under the top one
 * are made inert.
 *
 * A `MutationObserver` finds a dialog however it opens or closes. A module that moves the focus
 * right after it closes a dialog calls `syncModalFocus()` first, because an inert control takes
 * no focus. `DialogsSayAriaModalTest` fails a dialog that leaves the attribute out.
 */

import {markPlace, neighborOf} from "app/focus-place";

/** What makes an element a dialog that covers the page. */
const DIALOGS = '[aria-modal="true"], [data-modal-demoted]';

/** The page's own parts at the top of `<body>`, which go inert behind a dialog. */
const PAGE_PARTS = ":scope > header, :scope > nav, :scope > main, :scope > footer, :scope > .app-layout, :scope > .topbar-skip, :scope > .old-browser";

/** What stays live whatever is open. */
const STAYS_LIVE = "#help-panel";

/** The elements a dialog's own scrim and frame are drawn by, around the element that is the dialog. */
const BACKDROPS = ".modal-backdrop, .confirm-backdrop";

/** What can be a Tab stop, before the hidden, disabled and inert ones are left out. */
const TABBABLE = 'a[href], area[href], button, input:not([type="hidden"]), select, textarea, iframe, summary, '
    + 'audio[controls], video[controls], [contenteditable]:not([contenteditable="false"]), [tabindex]';

/** Elements that are never a part of the page to make inert. */
const NEVER_INERT = "script, style, template, link, meta";

/** How many recently focused or pressed controls are kept for finding a dialog's opener. */
const RECENT_LIMIT = 8;

/**
 * Where the focus was when a dialog opened, and how to find a control in its place.
 *
 * @typedef {object} OpenerMark
 * @property {HTMLElement} element the control itself
 * @property {string} id its id, or ""
 * @property {string} signature its tag, action, name, and label, for a control drawn again
 * @property {string[]} places the ids of its ancestors, the nearest first
 * @property {import("app/focus-place").FocusPlace|null} place its place in its list, for its neighbor
 * @property {OpenerMark|null} [handed] the opener of the dialog the control sat in, when that
 *     dialog closed while this one stood over it
 */

/**
 * One open dialog.
 *
 * @typedef {object} OpenModal
 * @property {HTMLElement} dialog the element that says `aria-modal`
 * @property {HTMLElement} root its backdrop, or the dialog itself when it has none
 * @property {Element|null} host the element the root sat in when it opened
 * @property {OpenerMark|null} opener where the focus goes back to
 */

/** @type {OpenModal[]} The open dialogs in the order they opened, the topmost last. */
const stack = [];

/** @type {Set<HTMLElement>} The elements this module made inert, and no other. */
const inerted = new Set();

/** @type {HTMLElement[]} The controls focused or pressed most recently, the newest last. */
const recent = [];

/** @type {MutationObserver|null} */
let observer = null;

/**
 * Reads the page again: which dialogs are open, which is on top, what is inert, and where the
 * focus goes. The observer calls it after every change, and a module calls it at once when it
 * moves the focus right after it closed a dialog.
 *
 * @returns {void}
 */
export function syncModalFocus() {
    const shown = openDialogs();
    const closed = [];
    for (let index = stack.length - 1; index >= 0; index -= 1) {
        if (!shown.includes(stack[index].dialog)) {
            closed.unshift({entry: stack[index], index, replaced: false});
            stack.splice(index, 1);
        }
    }
    closed.forEach(({entry}) => handOpener(entry));

    /** @type {OpenModal|null} */
    let opened = null;
    let swapped = false;
    shown.filter((dialog) => !stack.some((entry) => entry.dialog === dialog)).forEach((dialog) => {
        const root = rootOf(dialog);
        const before = closed.find((gone) => !gone.replaced && replaces(gone.entry, dialog, root));
        if (before) {
            before.replaced = true;
            swapped = true;
            const entry = {dialog, root, host: root.parentElement, opener: before.entry.opener};
            stack.splice(Math.min(before.index, stack.length), 0, entry);
        } else {
            opened = {dialog, root, host: root.parentElement, opener: markOpener(dialog)};
            stack.push(opened);
        }
    });

    const top = topModal();
    applyInert(top);
    placeFocus(top, opened, swapped, closed.filter((gone) => !gone.replaced).map((gone) => gone.entry));
}

/**
 * Hands a closed dialog's opener to each dialog still open whose opener sat inside it, as a
 * confirm over a group dialog keeps Edit Group once the group dialog has gone. The focus then
 * goes back to the first dialog's place when the last one closes.
 *
 * @param {OpenModal} gone
 */
function handOpener(gone) {
    stack.forEach((entry) => {
        const mark = entry.opener;
        if (mark !== null && !mark.handed && gone.root.contains(mark.element)) {
            mark.handed = gone.opener;
        }
    });
}

/**
 * The topmost open dialog, or null when none is open.
 *
 * @returns {HTMLElement|null}
 */
export function topModalDialog() {
    return topModal()?.dialog ?? null;
}

/**
 * Starts watching the page. It runs once when the module loads, and a test calls it again after
 * `resetModalFocusForTests()`.
 *
 * @returns {void}
 */
export function installModalFocus() {
    if (observer !== null) {
        return;
    }
    // A test's page can be taken down before the observer hands over its last change.
    observer = new MutationObserver(() => typeof document !== "undefined" && syncModalFocus());
    observer.observe(document.documentElement, {
        subtree: true,
        childList: true,
        attributes: true,
        attributeFilter: ["hidden", "aria-modal", "data-modal-demoted", "open", "inert"],
    });
    document.addEventListener("keydown", onKeydown);
    document.addEventListener("focusin", (event) => remember(event.target), true);
    document.addEventListener("pointerdown", (event) => {
        const target = event.target instanceof Element ? event.target.closest(TABBABLE) : null;
        remember(target);
    }, true);
    syncModalFocus();
}

/**
 * Forgets every dialog and gives back every inert part, so one test's dialogs never answer the
 * next test's keys.
 *
 * @returns {void}
 */
export function resetModalFocusForTests() {
    stack.length = 0;
    recent.length = 0;
    inerted.forEach((element) => element.removeAttribute("inert"));
    inerted.clear();
}

/**
 * Every dialog that covers the page and shows now, in the order the page holds them.
 *
 * @returns {HTMLElement[]}
 */
function openDialogs() {
    return Array.from(document.querySelectorAll(DIALOGS))
        .filter((dialog) => dialog instanceof HTMLElement && dialog.closest(STAYS_LIVE) === null && isShown(dialog))
        .map((dialog) => /** @type {HTMLElement} */ (dialog));
}

/**
 * Whether an element is in the page and drawn.
 *
 * @param {HTMLElement} element
 * @returns {boolean}
 */
function isShown(element) {
    if (!element.isConnected || element.closest("[hidden], dialog:not([open])") !== null) {
        return false;
    }
    return typeof element.checkVisibility !== "function" || element.checkVisibility();
}

/**
 * The outermost element a dialog draws, which is its backdrop when it has one.
 *
 * @param {HTMLElement} dialog
 * @returns {HTMLElement}
 */
function rootOf(dialog) {
    const backdrop = dialog.closest(BACKDROPS);
    return backdrop instanceof HTMLElement ? backdrop : dialog;
}

/**
 * Whether a dialog that opened takes the place of one that closed in the same change: it has
 * the same id, or it sits where the other one sat.
 *
 * @param {OpenModal} gone
 * @param {HTMLElement} dialog
 * @param {HTMLElement} root
 * @returns {boolean}
 */
function replaces(gone, dialog, root) {
    if (dialog.id !== "" && dialog.id === gone.dialog.id) {
        return true;
    }
    return gone.host !== null && gone.host.isConnected && gone.host === root.parentElement;
}

/**
 * The topmost dialog that can take the focus. A dialog that another one stands in for, which its
 * module made inert, waits under the one in front.
 *
 * @returns {OpenModal|null}
 */
function topModal() {
    for (let index = stack.length - 1; index >= 0; index -= 1) {
        if (!underForeignInert(stack[index].dialog)) {
            return stack[index];
        }
    }
    return null;
}

/**
 * Whether an element sits in a part that some other module made inert.
 *
 * @param {Element} element
 * @returns {boolean}
 */
function underForeignInert(element) {
    for (let node = /** @type {Element|null} */ (element); node !== null; node = node.parentElement) {
        if (node.hasAttribute("inert") && !inerted.has(/** @type {HTMLElement} */ (node))) {
            return true;
        }
    }
    return false;
}

/**
 * Makes the page behind the top dialog inert, and the dialogs under it, and gives back what is
 * inert no longer. Only the elements that change are written.
 *
 * @param {OpenModal|null} top
 */
function applyInert(top) {
    /** @type {Set<HTMLElement>} */
    const wanted = new Set();
    if (top !== null) {
        let node = top.root;
        while (node.parentElement !== null && node.parentElement !== document.body && node.parentElement !== document.documentElement) {
            Array.from(node.parentElement.children).forEach((sibling) => {
                if (sibling !== node) {
                    addPart(wanted, sibling);
                }
            });
            node = node.parentElement;
        }
        document.body.querySelectorAll(PAGE_PARTS).forEach((part) => {
            if (!part.contains(top.root)) {
                addPart(wanted, part);
            }
        });
        stack.forEach((entry) => {
            if (entry !== top && !entry.root.contains(top.root)) {
                addPart(wanted, entry.root);
            }
        });
    }
    inerted.forEach((element) => {
        if (!wanted.has(element)) {
            element.removeAttribute("inert");
            inerted.delete(element);
        }
    });
    wanted.forEach((element) => {
        if (!inerted.has(element) && !element.hasAttribute("inert")) {
            element.setAttribute("inert", "");
            inerted.add(element);
        }
    });
}

/**
 * Adds an element to the parts to make inert, unless it stays live or draws nothing.
 *
 * @param {Set<HTMLElement>} wanted
 * @param {Element} element
 */
function addPart(wanted, element) {
    if (element instanceof HTMLElement && !element.matches(NEVER_INERT) && !element.matches(STAYS_LIVE)) {
        wanted.add(element);
    }
}

/**
 * Moves the focus into a dialog that opened without it, or back to where it was before a
 * dialog closed and took the focus with it.
 *
 * A change that opened and closed nothing leaves the focus alone, so a click on a dialog's text
 * never sends it anywhere, and a dialog that opens beside the help panel leaves it its focus.
 * The focus that goes back never scrolls the page, because the person is still where they opened
 * the dialog: when the dialog's action disabled its opener, as Set Order does with the button that
 * opened it, the focus goes to the first control of the opener's card, and scrolling to that control
 * would move a person who was far down a long card away from where they stood.
 *
 * @param {OpenModal|null} top
 * @param {OpenModal|null} opened the dialog that opened in this change, when it is a new one
 * @param {boolean} swapped whether a dialog took the place of another in this change
 * @param {OpenModal[]} closed the dialogs that closed in this change, the lowest first
 */
function placeFocus(top, opened, swapped, closed) {
    const inHelp = document.activeElement instanceof Element && document.activeElement.closest(STAYS_LIVE) !== null;
    if (top !== null && top === opened && !inHelp && !top.dialog.contains(document.activeElement)) {
        focusInto(top.dialog);
        return;
    }
    if ((closed.length === 0 && !swapped) || !focusIsLost()) {
        return;
    }
    for (let index = closed.length - 1; index >= 0; index -= 1) {
        const target = resolveOpener(closed[index].opener);
        if (target !== null && (top === null || top.dialog.contains(target))) {
            target.focus({preventScroll: true});
            return;
        }
    }
    if (top !== null) {
        focusInto(top.dialog);
    } else if (closed.length > 0) {
        focusPage();
    }
}

/**
 * Whether the focus rests nowhere a person can reach: on the page itself, or on a control that
 * has gone, is hidden, or is inert.
 *
 * @returns {boolean}
 */
function focusIsLost() {
    const active = document.activeElement;
    if (!(active instanceof HTMLElement) || active === document.body || !active.isConnected) {
        return true;
    }
    return active.closest("[inert], [hidden]") !== null;
}

/**
 * Focuses a dialog's control that asks for it, else the dialog itself, which a screen reader
 * names by its title. Tab then goes on to its first control, and a dialog opened with the
 * pointer shows no focus ring on a button nobody chose.
 *
 * @param {HTMLElement} dialog
 */
function focusInto(dialog) {
    const asked = Array.from(dialog.querySelectorAll("[autofocus]")).find((element) => element instanceof HTMLElement && isTabStop(element));
    if (asked instanceof HTMLElement) {
        asked.focus();
        return;
    }
    if (!dialog.hasAttribute("tabindex")) {
        dialog.setAttribute("tabindex", "-1");
    }
    dialog.focus({preventScroll: true});
}

/** Focuses the page's main part, the last place left when the opener and every place it sat in have gone. */
function focusPage() {
    const main = document.querySelector("main");
    if (!(main instanceof HTMLElement) || main.closest("[inert]") !== null) {
        return;
    }
    if (!main.hasAttribute("tabindex")) {
        main.setAttribute("tabindex", "-1");
    }
    main.focus({preventScroll: true});
}

/**
 * Notes a control that took the focus or was pressed, so a dialog it opens knows its opener in
 * a browser that does not focus a pressed button.
 *
 * @param {EventTarget|null} target
 */
function remember(target) {
    if (!(target instanceof HTMLElement) || target === document.body) {
        return;
    }
    const known = recent.indexOf(target);
    if (known !== -1) {
        recent.splice(known, 1);
    }
    recent.push(target);
    if (recent.length > RECENT_LIMIT) {
        recent.shift();
    }
}

/**
 * Notes where the focus is as a dialog opens: the focused control, or the newest one focused or
 * pressed outside the dialog when its module already moved the focus in.
 *
 * @param {HTMLElement} dialog
 * @returns {OpenerMark|null}
 */
function markOpener(dialog) {
    const active = document.activeElement;
    let element = active instanceof HTMLElement && active !== document.body && !dialog.contains(active) ? active : null;
    for (let index = recent.length - 1; element === null && index >= 0; index -= 1) {
        if (recent[index].isConnected && !dialog.contains(recent[index])) {
            element = recent[index];
        }
    }
    if (element === null) {
        return null;
    }
    /** @type {string[]} */
    const places = [];
    for (let node = element.parentElement; node !== null && places.length < 6; node = node.parentElement) {
        if (node.id !== "") {
            places.push(node.id);
        }
    }
    return {element, id: element.id, signature: signatureOf(element), places, place: markPlace(element)};
}

/**
 * What tells a control apart from its neighbors when it is drawn again.
 *
 * @param {Element} element
 * @returns {string}
 */
function signatureOf(element) {
    return [
        element.tagName,
        element.getAttribute("data-action") ?? "",
        element.getAttribute("name") ?? "",
        element.getAttribute("aria-label") ?? "",
        (element.textContent ?? "").trim().slice(0, 60),
    ].join("|");
}

/**
 * The control to give the focus back to: the opener, else the control with its id, else, for a
 * row of a menu that has closed, the button that opens the menu, which names it in
 * `aria-controls`, else, for a control in a keyed list, one like it in its row drawn again or in
 * the nearest row, as `app/focus-place` finds one, else one like it in the nearest place it sat
 * in, else the first Tab stop of the nearest place it sat in.
 *
 * @param {OpenerMark|null} mark
 * @returns {HTMLElement|null}
 */
function resolveOpener(mark) {
    if (mark === null) {
        return null;
    }
    if (canTakeFocus(mark.element)) {
        return mark.element;
    }
    const same = mark.id !== "" ? document.getElementById(mark.id) : null;
    if (same instanceof HTMLElement && canTakeFocus(same)) {
        return same;
    }
    const menu = mark.element.closest('[role="menu"][id]');
    const menuButton = menu !== null ? document.querySelector(`[aria-controls="${CSS.escape(menu.id)}"]`) : null;
    if (menuButton instanceof HTMLElement && canTakeFocus(menuButton)) {
        return menuButton;
    }
    // A control in a keyed list goes to its own row drawn again, else to the nearest row, before
    // a control like it anywhere around the list, because every row's Delete is like it and the
    // first of them is the list's first row.
    const neighbor = neighborOf(mark.place);
    if (neighbor !== null && canTakeFocus(neighbor)) {
        return neighbor;
    }
    const places = mark.places.map((place) => document.getElementById(place))
        .filter((container) => container instanceof HTMLElement && container.closest("[inert], [hidden]") === null)
        .map((container) => /** @type {HTMLElement} */ (container));
    for (const container of places) {
        const like = Array.from(container.querySelectorAll(mark.element.tagName))
            .find((element) => element instanceof HTMLElement && signatureOf(element) === mark.signature && canTakeFocus(element));
        if (like instanceof HTMLElement) {
            return like;
        }
    }
    const handed = mark.handed ? resolveOpener(mark.handed) : null;
    if (handed !== null) {
        return handed;
    }
    for (const container of places) {
        const first = tabStops(container)[0];
        if (first instanceof HTMLElement) {
            return first;
        }
    }
    return null;
}

/**
 * Whether a control can take the focus now.
 *
 * @param {HTMLElement} element
 * @returns {boolean}
 */
function canTakeFocus(element) {
    if (!element.isConnected || element.closest("[inert], [hidden]") !== null || element.matches(":disabled")) {
        return false;
    }
    if (typeof element.checkVisibility === "function" && !element.checkVisibility()) {
        return false;
    }
    return element.tabIndex >= 0 || element.hasAttribute("tabindex");
}

/**
 * Whether an element is a Tab stop now.
 *
 * @param {HTMLElement} element
 * @returns {boolean}
 */
function isTabStop(element) {
    return element.tabIndex >= 0 && canTakeFocus(element);
}

/**
 * A container's Tab stops in page order. A group of radio buttons is one stop, its checked one.
 *
 * @param {HTMLElement} container
 * @returns {HTMLElement[]}
 */
function tabStops(container) {
    /** @type {Set<string>} */
    const groups = new Set();
    return Array.from(container.querySelectorAll(TABBABLE))
        .filter((element) => element instanceof HTMLElement && isTabStop(element))
        .map((element) => /** @type {HTMLElement} */ (element))
        .filter((element) => {
            if (!(element instanceof HTMLInputElement) || element.type !== "radio" || element.name === "") {
                return true;
            }
            const group = container.querySelectorAll(`input[type="radio"][name="${CSS.escape(element.name)}"]`);
            const checked = Array.from(group).some((radio) => radio instanceof HTMLInputElement && radio.checked);
            if (checked ? !element.checked : groups.has(element.name)) {
                return false;
            }
            groups.add(element.name);
            return true;
        });
}

/**
 * Keeps Tab inside the top dialog: Tab after its last stop goes to its first, Shift+Tab before
 * its first goes to its last, and a Tab from the page itself goes into it. A key some other
 * module took, and Tab in the help panel or in a dialog's popover, are left alone.
 *
 * @param {KeyboardEvent} event
 */
function onKeydown(event) {
    if (event.key !== "Tab" || event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey) {
        return;
    }
    const top = topModal();
    if (top === null) {
        return;
    }
    const active = document.activeElement;
    const inside = active instanceof Node && top.dialog.contains(active);
    if (!inside && !focusIsLost()) {
        return;
    }
    const stops = tabStops(top.dialog);
    if (stops.length === 0) {
        event.preventDefault();
        focusInto(top.dialog);
        return;
    }
    const first = stops[0];
    const last = stops[stops.length - 1];
    if (!inside || !(active instanceof Node)) {
        event.preventDefault();
        (event.shiftKey ? last : first).focus();
        return;
    }
    const before = stops.filter((stop) => stop !== active && (stop.compareDocumentPosition(active) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0);
    const after = stops.filter((stop) => stop !== active && (stop.compareDocumentPosition(active) & Node.DOCUMENT_POSITION_PRECEDING) !== 0);
    if (event.shiftKey && before.length === 0) {
        event.preventDefault();
        last.focus();
    } else if (!event.shiftKey && after.length === 0) {
        event.preventDefault();
        first.focus();
    }
}

installModalFocus();
