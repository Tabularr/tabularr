/**
 * The popover that holds a date rule's date helper in the preset builders: the date and time
 * field, the Now, Today, and Add buttons, and the sentence of examples. A rule whose value has a
 * help line of its own, such as the examples of a File Size, a Duration, or a Bit Rate, opens the
 * same popover with that line alone, so its row keeps one height as well.
 *
 * The helper used to sit under the value in the row, which made a date rule about four times as
 * tall as any other. It opens over the dialog instead, so every row keeps one height whether the
 * popover is open or not, and nothing in the list moves when it opens or closes. It opens when
 * the person clicks or tabs into a date rule's value, or presses the calendar button beside it,
 * and it closes on Escape, on a click outside it, and when focus leaves the value and the
 * popover. A date picked or typed in its field and not yet added is added when it closes, except
 * on Escape, which leaves the rule as it was.
 *
 * The popover lives in the dialog rather than in the row, because adding a value draws the row
 * again, and it stays inside the dialog, under the value or above it when there is no room
 * below. The value's own menu of templates opens as the person types, and typing closes the
 * popover, so the two never cover each other. Tab moves from the value to the calendar button
 * and into the popover, Tab from its last control leaves it for the control after the button,
 * and Shift+Tab from the start of the date field returns to the button.
 */

import {iconHtml} from "app/icons";
import {openMenu} from "app/menu-controller";
import {fixedOriginFor} from "app/popover-anchor";
import {escapeHtml} from "app/core";
import {dateFieldHtml, settleDateInput} from "app/date-field";

/** Gap between the value and the popover, in px. */
const GAP = 4;

/** Room kept between the popover and the dialog's edges, in px. */
const MARGIN = 8;

/** What a keyboard can reach in the dialog, in document order. */
const FOCUSABLE = "button:not([disabled]):not([tabindex='-1']), input:not([disabled]):not([type='hidden']), textarea:not([disabled]), a[href], [tabindex]:not([tabindex='-1'])";

/**
 * Where a popover of `size` goes beside `anchor` inside `bounds`: under the anchor when it fits
 * there or when there is more room below than above, else above it, and shifted left only as
 * far as keeps it inside. `maxHeight` is the room on the chosen side, which the popover scrolls
 * in when it is taller.
 *
 * @param {{top: number, bottom: number, left: number}} anchor
 * @param {{top: number, bottom: number, left: number, right: number}} bounds
 * @param {{width: number, height: number}} size
 * @returns {{top: number, left: number, above: boolean, maxHeight: number}}
 */
export function placeWithin(anchor, bounds, size) {
    const below = Math.max(0, bounds.bottom - MARGIN - anchor.bottom - GAP);
    const above = Math.max(0, anchor.top - GAP - bounds.top - MARGIN);
    const isAbove = size.height > below && above > below;
    const maxHeight = isAbove ? above : below;
    const height = Math.min(size.height, maxHeight);
    const left = Math.max(bounds.left + MARGIN, Math.min(anchor.left, bounds.right - MARGIN - size.width));

    return {top: isAbove ? anchor.top - GAP - height : anchor.bottom + GAP, left, above: isAbove, maxHeight};
}

/** @param {string} ruleId @returns {string} */
function selectorFor(ruleId) {
    const escaped = typeof CSS !== "undefined" && typeof CSS.escape === "function" ? CSS.escape(ruleId) : ruleId.replace(/"/g, '\\"');
    return `.shared-builder-value-cell:is([data-date-rule-id="${escaped}"], [data-hint-rule-id="${escaped}"])`;
}

/**
 * The calendar button a date rule's value cell holds beside its value.
 *
 * @param {string} ruleId
 * @returns {string}
 */
export function dateButtonHtml(ruleId) {
    const id = escapeHtml(ruleId);
    return `<button class="btn btn--icon condition-date-button" type="button" data-role="date-popover-button" data-rule-id="${id}"`
        + ` aria-label="Pick a Date and Time" data-tooltip="Picks a date and time, or adds now or today." aria-haspopup="dialog" aria-expanded="false">${iconHtml("date-picker")}</button>`;
}

/**
 * @typedef {object} DatePopoverHost
 * @property {(ruleId: string, source: string) => void} apply adds now, today, or the picked date
 *     to the rule's values, as the date helper's buttons do
 * @property {(ruleId: string) => string} hintFor the sentence of examples for the rule's field
 */

/** Each dialog's popover. @type {WeakMap<Element, {sync: () => void}>} */
const bound = new WeakMap();

/** The host of each container of rows. @type {WeakMap<Element, DatePopoverHost>} */
const hosts = new WeakMap();

/**
 * The host of the rows a value cell is in, which is the nearest container bound to one.
 *
 * @param {Element | null} node
 * @returns {DatePopoverHost | null}
 */
function hostOf(node) {
    for (let el = node; el; el = el.parentElement) {
        const host = hosts.get(el);
        if (host) {
            return host;
        }
    }
    return null;
}

/**
 * Gives the dialog that holds a container of builder rows its date popover. It is safe to call
 * after every draw of the rows: a builder draws its rows into a new container, so the popover
 * belongs to the dialog, is made once, and finds its rule's value in the dialog after each draw.
 *
 * @param {HTMLElement} container the element that holds the rows
 * @param {DatePopoverHost} host
 * @returns {void}
 */
export function bindDateValuePopover(container, host) {
    hosts.set(container, host);
    const root = /** @type {HTMLElement} */ (container.closest("[role='dialog']") ?? document.body);
    const existing = bound.get(root);
    if (existing) {
        existing.sync();
        return;
    }

    const popover = document.createElement("div");
    popover.className = "popover condition-date-popover";
    popover.setAttribute("role", "dialog");
    popover.setAttribute("aria-label", "Date and Time");
    popover.hidden = true;
    // Shift+Tab from the date field's first part reaches the start marker, which hands focus back
    // to the calendar button. Shift+Tab inside the field moves between its parts as it always does.
    popover.innerHTML = `<span class="condition-date-popover__start" tabindex="0" data-role="date-popover-start"></span>
        <div class="condition-datetime-tools" data-rule-id="">
            ${dateFieldHtml({kind: "datetime", step: 1, small: true, className: "condition-datetime-field", ariaLabel: "Date and Time", attributes: {"data-role": "datetime-input"}})}
            <button class="condition-datetime-btn" type="button" data-date-source="now">Now</button>
            <button class="condition-datetime-btn" type="button" data-date-source="today">Today</button>
            <button class="condition-datetime-btn" type="button" data-date-source="picked">Add</button>
        </div>
        <p class="condition-date-popover__hint"></p>`;
    const tools = /** @type {HTMLElement} */ (popover.querySelector(".condition-datetime-tools"));
    const input = /** @type {HTMLInputElement} */ (popover.querySelector("[data-role='datetime-input']"));
    const hint = /** @type {HTMLElement} */ (popover.querySelector(".condition-date-popover__hint"));

    /** @type {string} */
    let ruleId = "";
    /** The control focus returns to on Escape. @type {HTMLElement | null} */
    let opener = null;
    /** The date field's value when it was last added, so a close does not add it twice. */
    let added = "";
    /** @type {import("app/menu-controller").MenuHandle | null} */
    let handle = null;
    /** @type {MutationObserver | null} */
    let observer = null;
    let frame = 0;

    /** The rows' scroller, which moves the value under the popover. @type {Element | null} */
    let scroller = null;

    const dialog = () => root;
    const cell = () => (ruleId === "" ? null : /** @type {HTMLElement | null} */ (root.querySelector(selectorFor(ruleId))));
    const button = () => /** @type {HTMLElement | null} */ (cell()?.querySelector("[data-role='date-popover-button']") ?? null);
    const isOpen = () => !popover.hidden;

    const place = () => {
        frame = 0;
        const anchor = cell();
        if (!isOpen()) {
            return;
        }
        if (!anchor) {
            close(true);
            return;
        }
        const bounds = dialog().getBoundingClientRect();
        const rect = anchor.getBoundingClientRect();
        // A value scrolled out of the rows has nothing to stand beside.
        const rows = anchor.closest(".shared-builder-body, .modal-body");
        const view = rows ? rows.getBoundingClientRect() : bounds;
        if (rect.bottom < view.top || rect.top > view.bottom) {
            close(true);
            return;
        }
        popover.style.maxHeight = "";
        const spot = placeWithin(rect, bounds, {width: popover.offsetWidth, height: popover.scrollHeight});
        const origin = fixedOriginFor(popover);
        popover.style.left = `${Math.floor(spot.left - origin.left)}px`;
        popover.style.top = `${Math.floor(spot.top - origin.top)}px`;
        popover.style.maxHeight = `${Math.floor(spot.maxHeight)}px`;
        popover.dataset.side = spot.above ? "above" : "below";
    };

    const schedule = () => {
        if (frame === 0) {
            frame = requestAnimationFrame(place);
        }
    };

    /** Marks the open rule's button, which a draw of the rows makes again. */
    const sync = () => {
        root.querySelectorAll("[data-role='date-popover-button'][aria-expanded='true']").forEach((node) => node.setAttribute("aria-expanded", "false"));
        button()?.setAttribute("aria-expanded", isOpen() ? "true" : "false");
        if (isOpen()) {
            schedule();
        }
    };

    /** Adds the date the field holds when it was never added. */
    const keepPending = () => {
        settleDateInput(input);
        if (ruleId !== "" && input.value !== "" && input.value !== added && !Number.isNaN(new Date(input.value).getTime())) {
            added = input.value;
            hostOf(cell())?.apply(ruleId, "picked");
        }
    };

    /** @param {boolean} keep whether a date picked and not added is added */
    const close = (keep) => {
        if (!isOpen()) {
            return;
        }
        if (keep) {
            keepPending();
        }
        popover.hidden = true;
        button()?.setAttribute("aria-expanded", "false");
        handle?.release();
        handle = null;
        observer?.disconnect();
        observer = null;
        document.removeEventListener("focusin", onDocumentFocusin);
        window.removeEventListener("resize", schedule);
        window.removeEventListener("modaloffsetchange", schedule);
        scroller?.removeEventListener("scroll", schedule);
        scroller = null;
        ruleId = "";
        tools.dataset.ruleId = "";
    };

    /**
     * @param {string} id
     * @param {HTMLElement} from the control that opened it, which Escape returns focus to
     */
    const open = (id, from) => {
        if (isOpen() && id === ruleId) {
            opener = from;
            return;
        }
        close(true);
        ruleId = id;
        opener = from;
        added = "";
        input.value = "";
        tools.dataset.ruleId = id;
        // A value with a help line and no date shows the line alone.
        const isDate = root.querySelector(selectorFor(id))?.hasAttribute("data-date-rule-id") ?? false;
        tools.hidden = !isDate;
        popover.setAttribute("aria-label", isDate ? "Date and Time" : "Help for the Value");
        hint.textContent = hostOf(root.querySelector(selectorFor(id)))?.hintFor(id) ?? "";
        if (popover.parentElement !== dialog()) {
            dialog().append(popover);
        }
        popover.hidden = false;
        place();
        sync();
        handle = openMenu({
            element: popover,
            anchor: cell(),
            isInside: (node) => cell()?.contains(node) ?? false,
            dismiss: () => close(false),
            close: () => close(true),
            returnFocus: () => (opener?.isConnected ? opener : button() ?? cell()?.querySelector(".token-field-text") ?? null),
        });
        observer = new MutationObserver(sync);
        observer.observe(root, {childList: true, subtree: true});
        document.addEventListener("focusin", onDocumentFocusin);
        window.addEventListener("resize", schedule);
        window.addEventListener("modaloffsetchange", schedule);
        scroller = cell()?.closest(".shared-builder-body, .modal-body") ?? null;
        scroller?.addEventListener("scroll", schedule, {passive: true});
    };

    /** @param {FocusEvent} event */
    function onDocumentFocusin(event) {
        const target = event.target instanceof Node ? event.target : null;
        if (target && !popover.contains(target) && !(cell()?.contains(target))) {
            close(true);
        }
    }

    /** The rule of the value cell `node` is in, when that value has a popover. @param {Element} node @returns {string} */
    const dateRuleOf = (node) => {
        const cellNode = /** @type {HTMLElement | null} */ (node.closest("[data-date-rule-id], [data-hint-rule-id]"));
        return String(cellNode?.dataset.dateRuleId || cellNode?.dataset.hintRuleId || "");
    };

    // Focus that comes back from the popover, as Escape returns it, leaves the popover closed.
    root.addEventListener("focusin", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const from = event.relatedTarget instanceof Node ? event.relatedTarget : null;
        if (target?.matches(".token-field-text") && !(from && popover.contains(from))) {
            const id = dateRuleOf(target);
            if (id !== "") {
                open(id, /** @type {HTMLElement} */ (target));
            }
        }
    });

    root.addEventListener("click", (event) => {
        const clicked = event.target instanceof Element ? event.target : null;
        // A click into a value that already has focus, as after Escape, opens it again. A
        // click on a value's token edits or removes the token and leaves the popover alone.
        const field = clicked?.closest("[data-role='value-tokens']");
        if (field instanceof HTMLElement && !isOpen() && !clicked?.closest(".token-field-token")) {
            const id = dateRuleOf(field);
            const typing = field.querySelector(".token-field-text");
            if (id !== "" && typing instanceof HTMLElement) {
                open(id, typing);
            }
            return;
        }
        const target = clicked?.closest("[data-role='date-popover-button']");
        if (!(target instanceof HTMLElement)) {
            return;
        }
        const id = String(target.dataset.ruleId || "");
        if (isOpen() && id === ruleId && opener === target) {
            close(true);
            return;
        }
        open(id, target);
        input.focus();
    });

    // Typing in the value turns to its own menu of templates, which the popover would cover.
    root.addEventListener("input", (event) => {
        if (isOpen() && event.target instanceof Element && event.target.matches(".token-field-text") && dateRuleOf(event.target) === ruleId) {
            close(true);
        }
    });

    root.addEventListener("keydown", (event) => {
        const target = event.target instanceof HTMLElement ? event.target : null;
        if (!isOpen() || !target || dateRuleOf(target) !== ruleId) {
            return;
        }
        if (event.key === "ArrowDown" || event.key === "ArrowUp") {
            // The arrows open the value's own menu.
            close(true);
            return;
        }
        if (event.key === "Tab" && !event.shiftKey && target.matches("[data-role='date-popover-button']")) {
            event.preventDefault();
            opener = target;
            input.focus();
        }
    });

    popover.querySelector("[data-role='date-popover-start']")?.addEventListener("focus", () => {
        const from = button();
        if (from) {
            opener = from;
            from.focus();
        }
    });

    popover.addEventListener("click", (event) => {
        const source = event.target instanceof Element ? event.target.closest("[data-date-source]") : null;
        if (source instanceof HTMLElement && ruleId !== "") {
            hostOf(cell())?.apply(ruleId, String(source.dataset.dateSource));
            added = input.value;
        }
    });

    popover.addEventListener("keydown", (event) => {
        const controls = [...popover.querySelectorAll(FOCUSABLE)];
        if (event.key === "Enter" && event.target === input) {
            event.preventDefault();
            settleDateInput(input);
            hostOf(cell())?.apply(ruleId, "picked");
            added = input.value;
            return;
        }
        if (event.key !== "Tab") {
            return;
        }
        if (!event.shiftKey && event.target === controls[controls.length - 1]) {
            event.preventDefault();
            const from = button();
            const order = [...dialog().querySelectorAll(FOCUSABLE)]
                .filter((node) => !popover.contains(node) && /** @type {HTMLElement} */ (node).offsetParent !== null);
            const next = from ? order[order.indexOf(from) + 1] : null;
            close(true);
            /** @type {HTMLElement | null} */ (next ?? from)?.focus();
        }
    });

    bound.set(root, {sync});
}
