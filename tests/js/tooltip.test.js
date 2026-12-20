/**
 * The app's help tooltip and its pinned sibling, the help popover.
 *
 * Mirrors: web/assets/js/app/tooltip.js
 *
 * The placement math belongs to popover-anchor.js and is tested there; jsdom reports every
 * rect as zero, so repeating it here would assert zeros. What is pinned here is the part a
 * silent regression would cost: that one element serves every trigger, that hover waits and
 * a keyboard focus does not, that a click and a text field open nothing, that the text lands
 * as text, that the trigger says which element describes it while it is open, that a swap
 * takes the help with it, and that Escape closes the pinned form and is spent there while
 * leaving a confirm dialog and a bare hover alone.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {confirmAsk} from "app/confirm";
import {initTooltips, openHelpTrigger, tooltipIsOpen} from "app/tooltip";

const tooltip = () => document.getElementById("app-tooltip");
const popover = () => document.querySelector(".help-popover");

/** jsdom fires no pointer events of its own, so each gesture is dispatched by hand. */
function fire(element, type, init = {}) {
    element.dispatchEvent(new Event(type, {bubbles: true, ...init}));
}

/** `relatedTarget` decides whether a mouseout left the trigger or moved inside it. */
function leave(element, relatedTarget = null) {
    const event = new Event("mouseout", {bubbles: true});
    Object.defineProperty(event, "relatedTarget", {value: relatedTarget});
    element.dispatchEvent(event);
}

/**
 * Escape, pressed on an element rather than on the document.
 *
 * The module handles it in the capture phase, and a capture listener only runs before a
 * bubbling one when the target is below the node they share. Dispatched on the document
 * itself, both would run in the at-target phase in registration order, and the test that the
 * popover keeps the keypress would prove nothing.
 */
function escape(target = document.body) {
    const event = new Event("keydown", {bubbles: true});
    Object.defineProperty(event, "key", {value: "Escape"});
    target.dispatchEvent(event);
}

/**
 * A keyboard focus, which is the only focus that opens a tooltip.
 *
 * jsdom's selector engine accepts `:focus-visible` rather than throwing on it, and answers
 * false for every element, including one it has just focused, so a keyboard focus cannot be
 * reproduced here and is answered for instead. A plain `focusin` is therefore a mouse focus
 * in this file, which is what the click tests rely on.
 */
function keyboardFocus(element) {
    const real = element.matches.bind(element);
    element.matches = (selector) => (selector === ":focus-visible" ? true : real(selector));
    fire(element, "focusin");
}

/** A key pressed on an element, which says how the next focus came about. */
function key(element, name) {
    const event = new Event("keydown", {bubbles: true});
    Object.defineProperty(event, "key", {value: name});
    element.dispatchEvent(event);
}

/** Records every bubbling Escape the document sees, the way global-events.js does. */
function watchBubblingEscape() {
    const seen = [];
    const listener = () => seen.push("escape");
    document.addEventListener("keydown", listener);

    return {seen, stop: () => document.removeEventListener("keydown", listener)};
}

// Delegated listeners live on the document and are installed once, the way main.js does it.
initTooltips();

// jsdom draws no canvas, so the tooltip measures its lines on one where every character is 6 px wide.
HTMLCanvasElement.prototype.getContext = /** @type {any} */ (() => ({font: "", measureText: (/** @type {string} */ text) => ({width: text.length * 6})}));

beforeEach(() => {
    document.body.innerHTML = "";
    vi.useFakeTimers();
});

afterEach(() => {
    // Close whatever a test left open, so the module's state does not cross into the next.
    escape();
    vi.useRealTimers();
});

describe("the hover tooltip", () => {
    function trigger(text = "Hides the files this run wrote nothing for.") {
        document.body.innerHTML = `<span id="icon" data-tooltip="${text}" tabindex="0">i</span>`;
        return document.getElementById("icon");
    }

    it("waits for the hover delay before it opens", () => {
        fire(trigger(), "mouseover");

        vi.advanceTimersByTime(299);
        expect(tooltipIsOpen()).toBe(false);

        vi.advanceTimersByTime(1);
        expect(tooltipIsOpen()).toBe(true);
        expect(tooltip().hidden).toBe(false);
    });

    /** A pending hover that ends after the trigger opened its menu would cover that menu. */
    it("stays closed on a trigger whose own popup is open", () => {
        const button = trigger("Table Options");
        fire(button, "mouseover");
        button.setAttribute("aria-expanded", "true");

        vi.advanceTimersByTime(300);
        expect(tooltipIsOpen()).toBe(false);
    });

    /** A combobox's hover is on its label, and its open menu is what the reader is looking at. */
    it("stays closed on a label whose control has its popup open", () => {
        document.body.innerHTML = '<label id="name" for="order" data-tooltip="The numbers follow this order.">Order</label>'
            + '<input id="order" aria-expanded="true">';
        fire(document.getElementById("name"), "mouseover");

        vi.advanceTimersByTime(300);
        expect(tooltipIsOpen()).toBe(false);
    });

    /**
     * A menu opened as a popover sits in the browser's top layer, above every z-index on the
     * page, so the hover text of one of its options opens in the top layer too, or it would
     * be drawn under the menu. jsdom has no popover API, so the test stands one in.
     */
    it("opens in the top layer over an option of a menu that is a popover", () => {
        const shown = [];
        HTMLElement.prototype.showPopover = function () {
            shown.push(this);
            this.dataset.testPopoverOpen = "1";
        };
        HTMLElement.prototype.hidePopover = function () {
            delete this.dataset.testPopoverOpen;
        };
        document.body.innerHTML = '<div class="menu" popover="manual"><button id="option" data-tooltip="Shows the tracks of each file.">Media Tracks</button></div>';
        const menu = document.querySelector(".menu");
        const realMatches = menu.matches.bind(menu);
        menu.matches = (selector) => (selector === ":popover-open" ? true : realMatches(selector));
        try {
            fire(document.getElementById("option"), "mouseover");
            vi.advanceTimersByTime(300);

            expect(tooltipIsOpen()).toBe(true);
            expect(shown).toEqual([tooltip()]);
            expect(tooltip().getAttribute("popover")).toBe("manual");

            escape();
            expect(tooltip().dataset.testPopoverOpen).toBeUndefined();
            expect(tooltip().hasAttribute("popover")).toBe(false);
        } finally {
            delete HTMLElement.prototype.showPopover;
            delete HTMLElement.prototype.hidePopover;
        }
    });

    /**
     * 467-REVIEW: the icons in a combo box's field stand beside its open menu, not in it, so
     * their hover text opened under the menu and showed only past its edge. While any popover
     * is open, a tooltip opens in the top layer above it.
     */
    it("opens in the top layer beside an open menu that is a popover", () => {
        const shown = [];
        HTMLElement.prototype.showPopover = function () {
            shown.push(this);
        };
        HTMLElement.prototype.hidePopover = function () {};
        document.body.innerHTML = '<div class="combobox"><span id="mark" data-tooltip="Sonarr numbers the files of this series in TVDB Aired.">S</span>'
            + '<div class="menu" popover="manual"><button>TVDB Aired</button></div></div>';
        const menu = document.querySelector(".menu");
        const realMatches = menu.matches.bind(menu);
        menu.matches = (selector) => (selector === ":popover-open" ? true : realMatches(selector));
        try {
            fire(document.getElementById("mark"), "mouseover");
            vi.advanceTimersByTime(300);

            expect(tooltipIsOpen()).toBe(true);
            expect(shown).toEqual([tooltip()]);
        } finally {
            delete HTMLElement.prototype.showPopover;
            delete HTMLElement.prototype.hidePopover;
        }
    });

    it("stays out of the top layer over a control that is not in a popover", () => {
        fire(trigger(), "mouseover");
        vi.advanceTimersByTime(300);

        expect(tooltip().hasAttribute("popover")).toBe(false);
    });

    /** A reader who tabbed to the control asked for it. A delay there is a dead pause. */
    it("opens at once on a keyboard focus", () => {
        keyboardFocus(trigger());

        expect(tooltipIsOpen()).toBe(true);
    });

    /** A click focuses the button it pressed, and help over that button is in the way. */
    it("stays closed when the focus came from a click", () => {
        fire(trigger(), "focusin");

        expect(tooltipIsOpen()).toBe(false);
    });

    /** Every focus on a text field is `:focus-visible`, so there only a Tab asks for the help. */
    it("opens on a focus of a text field that a Tab made, and on no other", () => {
        document.body.innerHTML = '<input id="field" data-tooltip="One title for every selected track.">';
        const field = document.getElementById("field");

        fire(document.body, "pointerdown");
        keyboardFocus(field);
        expect(tooltipIsOpen()).toBe(false);

        key(document.body, "Tab");
        keyboardFocus(field);
        expect(tooltipIsOpen()).toBe(true);
    });

    /** The panel would hang over the next field for as long as the reader is typing. */
    it("closes when the reader types in the field it opened on", () => {
        document.body.innerHTML = '<input id="field" data-tooltip="One title for every selected track.">';
        const field = document.getElementById("field");
        key(document.body, "Tab");
        keyboardFocus(field);

        key(field, "Shift");
        expect(tooltipIsOpen()).toBe(true);
        key(field, "a");
        expect(tooltipIsOpen()).toBe(false);
    });

    /** The hover covers the box and its label, so the focus on the box finds it on the label. */
    it("opens on a focus of the control its label holds", () => {
        document.body.innerHTML = '<label id="option" data-tooltip="Hide rows with no logs."><input id="box" type="checkbox"> Hide</label>';

        keyboardFocus(document.getElementById("box"));

        expect(tooltip().textContent).toBe("Hide rows with no logs.");
    });

    /** A combobox's hover sits on its label, because its menu is above every tooltip. */
    it("opens on a focus of the control its label names", () => {
        document.body.innerHTML = '<label for="order" data-tooltip="The numbers follow this order.">Order</label>'
            + '<div data-tooltip="Something around it."><input id="order" role="combobox"></div>';

        key(document.body, "Tab");
        keyboardFocus(document.getElementById("order"));

        expect(tooltip().textContent).toBe("The numbers follow this order.");
    });

    it("describes the focused control and keeps what already describes it", () => {
        document.body.innerHTML = '<small id="reason">Off.</small><label data-tooltip="Hide rows with no logs.">'
            + '<input id="box" type="checkbox" aria-describedby="reason"> Hide</label>';
        const box = document.getElementById("box");

        fire(box, "focusin");
        expect(box.getAttribute("aria-describedby")).toBe("reason app-control-help");
        expect(document.getElementById("app-control-help").textContent).toBe("Hide rows with no logs.");

        fire(box, "focusout");
        expect(box.getAttribute("aria-describedby")).toBe("reason");
    });

    it("still opens on hover for a control the reader types into", () => {
        document.body.innerHTML = '<input id="field" data-tooltip="One title for every selected track.">';

        fire(document.getElementById("field"), "mouseover");
        vi.advanceTimersByTime(300);

        expect(tooltipIsOpen()).toBe(true);
    });

    /** A checkbox is activated rather than filled, so its help is on the keyboard path. */
    it("opens on a keyboard focus for a checkbox", () => {
        document.body.innerHTML = '<input id="box" type="checkbox" data-tooltip="Hide rows with no logs.">';

        keyboardFocus(document.getElementById("box"));

        expect(tooltipIsOpen()).toBe(true);
    });

    /** An icon-only button's hover is its name, and a reader would hear it twice. */
    it("skips the description when the trigger's own name is the same sentence", () => {
        document.body.innerHTML = '<button id="icon" data-tooltip="Skip active files."'
            + ' aria-label="Skip active files.">i</button>';
        const icon = document.getElementById("icon");

        keyboardFocus(icon);

        expect(tooltipIsOpen()).toBe(true);
        expect(icon.hasAttribute("aria-describedby")).toBe(false);
    });

    /**
     * `trackAnchor` gives up on a detached anchor rather than hiding what it was tracking,
     * and a pointer over a trigger the task monitor's filters swapped away sends no
     * `mouseout` from an element that is no longer in the document.
     */
    it("hides when a swap takes its trigger away", () => {
        document.body.innerHTML = '<div id="swapped"><span id="icon" data-tooltip="Help.">i</span></div>';
        keyboardFocus(document.getElementById("icon"));
        expect(tooltipIsOpen()).toBe(true);

        document.getElementById("swapped").innerHTML = "<p>Rebuilt.</p>";
        fire(document.getElementById("swapped"), "htmx:afterSwap");

        expect(tooltipIsOpen()).toBe(false);
        expect(tooltip().hidden).toBe(true);
    });

    /**
     * A live update patches a region in place, so the trigger stays in the page with another
     * tooltip, as an Episode Matching cell that said Updating says "15 missing" once a read
     * finds the server done (guest 1223, 2026-12-12). The open tooltip then said the old text
     * over the new cell until the pointer moved.
     */
    it("hides when a swap patches its trigger in place with another tooltip", () => {
        document.body.innerHTML = '<div id="swapped"><button id="cell" data-tooltip="Plex is still applying the new order.">Updating</button></div>';
        keyboardFocus(document.getElementById("cell"));
        expect(tooltipIsOpen()).toBe(true);

        const cell = document.getElementById("cell");
        cell.textContent = "15 missing";
        cell.dataset.tooltip = "Shows the files Plex shows wrong, and what puts them right.";
        fire(document.getElementById("swapped"), "htmx:afterSwap");

        expect(tooltipIsOpen()).toBe(false);
    });

    it("stays open when a swap patches its trigger with the same tooltip", () => {
        document.body.innerHTML = '<div id="swapped"><button id="cell" data-tooltip="Same words.">1 wrong</button></div>';
        keyboardFocus(document.getElementById("cell"));

        document.getElementById("cell").textContent = "2 wrong";
        fire(document.getElementById("swapped"), "htmx:afterSwap");

        expect(tooltipIsOpen()).toBe(true);
    });

    /**
     * HTMX keeps a copy of the page for Back and Forward, taken just before a link it follows
     * pushes a new address, and the tooltip lives in that page. A tooltip open on the pager
     * link that was clicked would come back open with the page, over a link nobody points at.
     */
    it("hides before HTMX keeps a copy of the page for Back and Forward", () => {
        document.body.innerHTML = '<a id="next" href="?page=2" data-tooltip="Next page">2</a>';
        keyboardFocus(document.getElementById("next"));
        expect(tooltipIsOpen()).toBe(true);

        fire(document.body, "htmx:beforeHistorySave");

        expect(tooltipIsOpen()).toBe(false);
        expect(tooltip().hidden).toBe(true);
        expect(tooltip().classList.contains("is-visible")).toBe(false);
    });

    it("hides a trigger that left the document on the next hover elsewhere", () => {
        document.body.innerHTML = '<div id="swapped"><span id="icon" data-tooltip="Help.">i</span></div>'
            + '<span id="other">Elsewhere</span>';
        keyboardFocus(document.getElementById("icon"));

        document.getElementById("swapped").innerHTML = "<p>Rebuilt.</p>";
        fire(document.getElementById("other"), "mouseover");

        expect(tooltipIsOpen()).toBe(false);
    });

    /**
     * A list that draws itself again while the pointer rests on one of its buttons takes the
     * button away before the hover delay is up, and a panel opened for it would hang in the
     * corner of the page, because a detached button has no place to anchor it.
     */
    it("stays closed when a swap takes its trigger away during the hover delay", () => {
        document.body.innerHTML = '<div id="swapped"><span id="icon" data-tooltip="Help.">i</span></div>';
        fire(document.getElementById("icon"), "mouseover");

        document.getElementById("swapped").innerHTML = "<p>Rebuilt.</p>";
        fire(document.getElementById("swapped"), "htmx:afterSwap");
        vi.advanceTimersByTime(1000);

        expect(tooltipIsOpen()).toBe(false);
    });

    /**
     * The tooltip hangs from the body, so a transformed box around its trigger, such as the media
     * panel's Metadata line, is not the box its fixed position resolves against. Centered against
     * that box's origin, it opened that far to the left of its trigger.
     */
    it("centers on a trigger inside a transformed box against the window", () => {
        document.body.innerHTML = '<p id="line" style="transform: translateY(-50%)">'
            + '<span id="name" data-tooltip="Sonarr gave 9 of this title\'s details.">Sonarr</span></p>';
        const line = /** @type {HTMLElement} */ (document.getElementById("line"));
        const name = /** @type {HTMLElement} */ (document.getElementById("name"));
        line.getBoundingClientRect = () => new DOMRect(850, 200, 170, 14);
        name.getBoundingClientRect = () => new DOMRect(900, 200, 40, 14);

        keyboardFocus(name);

        expect(tooltip().style.left).toBe("920px");
        expect(tooltip().style.getPropertyValue("--arrow-x")).toBe("0px");
    });

    it("creates one element and reuses it for every trigger", () => {
        document.body.innerHTML = '<span id="a" data-tooltip="First."></span>'
            + '<span id="b" data-tooltip="Second."></span>';

        keyboardFocus(document.getElementById("a"));
        const first = tooltip();
        keyboardFocus(document.getElementById("b"));

        expect(document.querySelectorAll("#app-tooltip")).toHaveLength(1);
        expect(tooltip()).toBe(first);
        expect(tooltip().textContent).toBe("Second.");
    });

    /** Help carries file names and server text. Markup here would render it. */
    it("writes the help as text, never as markup", () => {
        const icon = trigger("");
        icon.dataset.tooltip = '<img src=x onerror="boom"> & co.';

        keyboardFocus(icon);

        expect(tooltip().textContent).toBe('<img src=x onerror="boom"> & co.');
        expect(tooltip().querySelector("img")).toBeNull();
    });

    /**
     * A tooltip that runs past one line at the stylesheet's limit starts each sentence on a line
     * of its own, measured before it shows, and widens as far as its lines need. One that fits
     * keeps its text and the stylesheet's limit.
     */
    it("lays out the lines of a tooltip that runs past one line before it shows", () => {
        const style = document.createElement("style");
        style.textContent = ".tooltip { max-width: 280px; padding-left: 12px; padding-right: 12px; }";
        document.head.append(style);
        try {
            keyboardFocus(trigger("Plex matches the file to no episode. Found 3 days ago."));
            expect(tooltip().textContent).toBe("Plex matches the file to no episode.\nFound 3 days ago.");
            expect(tooltip().style.maxWidth).toBe("282px");
            expect(document.getElementById("icon")?.dataset.tooltip).toBe("Plex matches the file to no episode. Found 3 days ago.");

            keyboardFocus(trigger("Fits on one line."));
            expect(tooltip().textContent).toBe("Fits on one line.");
            expect(tooltip().style.maxWidth).toBe("");
        } finally {
            style.remove();
        }
    });

    it("describes the trigger while it has the focus", () => {
        const icon = trigger();

        keyboardFocus(icon);
        expect(icon.getAttribute("aria-describedby")).toBe("app-control-help");

        fire(icon, "focusout");
        expect(icon.hasAttribute("aria-describedby")).toBe(false);
    });

    it("closes when the pointer leaves the trigger", () => {
        const icon = trigger();
        keyboardFocus(icon);

        leave(icon);

        expect(tooltipIsOpen()).toBe(false);
        expect(tooltip().hidden).toBe(true);
    });

    it("stays open while the pointer moves inside the trigger", () => {
        document.body.innerHTML = '<span id="icon" data-tooltip="Help."><i id="glyph"></i></span>';
        const icon = document.getElementById("icon");
        keyboardFocus(icon);

        leave(icon, document.getElementById("glyph"));

        expect(tooltipIsOpen()).toBe(true);
    });

    it("drops a pending hover when the pointer leaves before the delay is up", () => {
        const icon = trigger();
        fire(icon, "mouseover");

        leave(icon);
        vi.advanceTimersByTime(1000);

        expect(tooltipIsOpen()).toBe(false);
    });

    it("closes on Escape", () => {
        keyboardFocus(trigger());

        escape();

        expect(tooltipIsOpen()).toBe(false);
    });

    /** A confirm dialog above it takes the press, and the tooltip it covers hides with it. */
    it("lets a confirm dialog above it take Escape", async () => {
        keyboardFocus(trigger());
        const answer = confirmAsk({title: "Discard the edit?"});
        const watcher = watchBubblingEscape();
        try {
            escape();

            expect((await answer).confirmed).toBe(false);
            expect(tooltipIsOpen()).toBe(false);
            expect(watcher.seen).toEqual([]);
        } finally {
            watcher.stop();
        }
    });

    /** A hover was never asked for, so it may not spend the keypress that dismisses it. */
    it("passes Escape on to the dialog behind it", () => {
        const watcher = watchBubblingEscape();
        try {
            keyboardFocus(trigger());

            escape();

            expect(tooltipIsOpen()).toBe(false);
            expect(watcher.seen).toEqual(["escape"]);
        } finally {
            watcher.stop();
        }
    });
});

describe("the pinned help popover", () => {
    function help(id = "one") {
        document.body.innerHTML = `<button id="btn-${id}" class="help-icon" data-help="body-${id}"`
            + ` data-help-title="Skip active files" aria-expanded="false">i</button>`
            + `<div id="body-${id}" hidden><p>Protect recently modified files.</p></div>`;
        return document.getElementById(`btn-${id}`);
    }

    it("opens on a click, with the heading and the body the trigger names", () => {
        fire(help(), "click");

        expect(popover()).not.toBeNull();
        expect(popover().querySelector(".help-popover__title").textContent).toBe("Skip active files");
        expect(popover().querySelector(".help-popover__body").textContent)
            .toBe("Protect recently modified files.");
    });

    it("tracks its open state on the trigger", () => {
        const button = help();

        fire(button, "click");
        expect(button.getAttribute("aria-expanded")).toBe("true");
        expect(openHelpTrigger()).toBe(button);

        fire(button, "click");
        expect(button.getAttribute("aria-expanded")).toBe("false");
        expect(openHelpTrigger()).toBeNull();
    });

    it("closes on its dismiss button", () => {
        fire(help(), "click");

        fire(popover().querySelector(".help-popover__close"), "click");

        expect(popover()).toBeNull();
    });

    it("closes on a click outside it and stays open on a click inside", () => {
        fire(help(), "click");

        fire(popover().querySelector(".help-popover__body"), "click");
        expect(popover()).not.toBeNull();

        fire(document.body, "click");
        expect(popover()).toBeNull();
    });

    /**
     * The presenter emits no id: a page assembles itself from partials HTMX fetches out of
     * either worker process, and a counter in one of them cannot be unique across the page.
     */
    it("reads the body from the trigger's next sibling, so nothing needs an id", () => {
        document.body.innerHTML = '<button id="btn" data-help data-help-title="Skip active files">i</button>'
            + '<span data-help-body hidden>Protect recently modified files.</span>';

        fire(document.getElementById("btn"), "click");

        expect(popover().querySelector(".help-popover__body").textContent)
            .toBe("Protect recently modified files.");
    });

    it("gives each trigger its own body when two on a page are spelled the same", () => {
        document.body.innerHTML = '<button id="first" data-help data-help-title="First">i</button>'
            + '<span data-help-body hidden>The first body.</span>'
            + '<button id="second" data-help data-help-title="Second">i</button>'
            + '<span data-help-body hidden>The second body.</span>';

        fire(document.getElementById("second"), "click");

        expect(popover().querySelector(".help-popover__body").textContent).toBe("The second body.");
    });

    it("closes on Escape", () => {
        fire(help(), "click");

        escape();

        expect(popover()).toBeNull();
    });

    /**
     * global-events.js dismisses the context dialog, the task monitor or the task picker on a
     * bubbling Escape. A reader who opens help inside a move dialog and presses Escape means
     * the help, and losing the dialog with it costs everything they typed into it.
     */
    it("keeps the Escape that dismisses it", () => {
        const watcher = watchBubblingEscape();
        try {
            fire(help(), "click");

            escape();

            expect(popover()).toBeNull();
            expect(watcher.seen).toEqual([]);
        } finally {
            watcher.stop();
        }
    });

    /** It says `role="dialog"`, and it hangs off `body`, so Tab from the trigger misses it. */
    it("moves focus into the panel and returns it to the trigger", () => {
        const button = help();

        fire(button, "click");
        expect(document.activeElement).toBe(popover().querySelector(".help-popover__close"));

        escape();
        expect(document.activeElement).toBe(button);
    });

    /** A reader who clicked elsewhere is working there now, not back on the icon. */
    it("leaves focus alone when it is dismissed from outside", () => {
        document.body.innerHTML = '<button id="btn" data-help data-help-title="Help">i</button>'
            + '<span data-help-body hidden>A body.</span>'
            + '<button id="elsewhere">Elsewhere</button>';
        fire(document.getElementById("btn"), "click");

        const elsewhere = document.getElementById("elsewhere");
        elsewhere.focus();
        fire(elsewhere, "click");

        expect(popover()).toBeNull();
        expect(document.activeElement).toBe(elsewhere);
    });

    it("closes when a swap takes its trigger away", () => {
        document.body.innerHTML = '<div id="swapped">'
            + '<button id="btn" data-help data-help-title="Help">i</button>'
            + '<span data-help-body hidden>A body.</span>'
            + "</div>";
        fire(document.getElementById("btn"), "click");
        expect(popover()).not.toBeNull();

        document.getElementById("swapped").innerHTML = "<p>Rebuilt.</p>";
        fire(document.getElementById("swapped"), "htmx:afterSwap");

        expect(popover()).toBeNull();
        expect(openHelpTrigger()).toBeNull();
    });

    it("says what its icon now says when a live update patches the region and keeps the icon", () => {
        document.body.innerHTML = '<div id="swapped"><button id="btn" data-help data-help-title="What Fails Until It Is Available" aria-expanded="false">i</button>'
            + '<span data-help-body hidden>Syncs that need Lab Radarr fail.</span></div>';
        const button = document.getElementById("btn");
        button.click();
        const panel = document.querySelector(".help-popover");
        const close = panel.querySelector(".help-popover__close");
        expect(document.activeElement).toBe(close);

        // The patch writes the server's attributes onto the icon that stays, its closed state included.
        button.dataset.helpTitle = "What Fails Until They Are Available";
        button.setAttribute("aria-expanded", "false");
        button.nextElementSibling.textContent = "Syncs that need Lab Radarr or Lab Sonarr fail.";
        fire(document.getElementById("swapped"), "htmx:afterSwap");

        expect(openHelpTrigger()).toBe(button);
        expect(document.querySelectorAll(".help-popover")).toHaveLength(1);
        expect(panel.querySelector(".help-popover__title").textContent).toBe("What Fails Until They Are Available");
        expect(panel.getAttribute("aria-label")).toBe("What Fails Until They Are Available");
        expect(panel.querySelector(".help-popover__body").textContent).toBe("Syncs that need Lab Radarr or Lab Sonarr fail.");
        expect(button.getAttribute("aria-expanded")).toBe("true");
        expect(document.activeElement).toBe(close);
    });

    it("closes before HTMX keeps a copy of the page for Back and Forward", () => {
        document.body.innerHTML = '<button id="btn" data-help data-help-title="Help">i</button>'
            + '<span data-help-body hidden>A body.</span>';
        fire(document.getElementById("btn"), "click");
        expect(popover()).not.toBeNull();

        fire(document.body, "htmx:beforeHistorySave");

        expect(popover()).toBeNull();
        expect(openHelpTrigger()).toBeNull();
    });

    /** One at a time. Two open panels of help are two places to look. */
    it("closes the one already open when a second trigger is pressed", () => {
        document.body.innerHTML = '<button id="a" data-help="body-a" data-help-title="First">i</button>'
            + '<div id="body-a" hidden><p>First body.</p></div>'
            + '<button id="b" data-help="body-b" data-help-title="Second">i</button>'
            + '<div id="body-b" hidden><p>Second body.</p></div>';

        fire(document.getElementById("a"), "click");
        fire(document.getElementById("b"), "click");

        expect(document.querySelectorAll(".help-popover")).toHaveLength(1);
        expect(openHelpTrigger()).toBe(document.getElementById("b"));
        expect(document.getElementById("a").getAttribute("aria-expanded")).toBe("false");
    });
});

describe("help inside a confirm", () => {
    const helpIcon = (body) => `<button class="help-icon" data-help data-help-title="Help" aria-expanded="false">i</button><span data-help-body hidden>${body}</span>`;

    it("rises above the confirm it sits in, and stays at the overlay layer elsewhere", () => {
        document.body.innerHTML = `<div class="modal-backdrop confirm-backdrop">${helpIcon("Above it.")}</div>`
            + `<div id="page">${helpIcon("Below it.")}</div>`;
        const [inside, outside] = document.querySelectorAll(".help-icon");

        fire(inside, "click");
        expect(popover().style.zIndex).toBe("var(--z-over-confirm)");

        escape();
        fire(outside, "click");
        expect(popover().style.zIndex).toBe("var(--z-overlay)");
    });
});

/**
 * A help icon opens three ways: a hover after the delay, a keyboard focus at once, and a click
 * that pins it.
 */
describe("a help icon", () => {
    function popoverIcon() {
        document.body.innerHTML = '<button id="icon" class="help-icon" data-help data-help-title="Rescan in Sonarr"'
            + ' aria-expanded="false">i</button><span data-help-body hidden>Sonarr rescans the series.</span>'
            + '<button id="elsewhere">Elsewhere</button>';
        return document.getElementById("icon");
    }

    it("opens a popover on a hover after the delay and closes it when the pointer leaves", () => {
        const icon = popoverIcon();

        fire(icon, "mouseover");
        vi.advanceTimersByTime(299);
        expect(popover()).toBeNull();

        vi.advanceTimersByTime(1);
        expect(popover()).not.toBeNull();
        expect(icon.getAttribute("aria-expanded")).toBe("true");

        leave(icon, document.getElementById("elsewhere"));
        vi.advanceTimersByTime(150);
        expect(popover()).toBeNull();
    });

    it("keeps a hovered popover open while the pointer crosses into it", () => {
        const icon = popoverIcon();
        fire(icon, "mouseover");
        vi.advanceTimersByTime(300);

        leave(icon, null);
        fire(popover().querySelector(".help-popover__body"), "mouseover");
        vi.advanceTimersByTime(500);

        expect(popover()).not.toBeNull();
    });

    it("does not take focus or other menus when it only peeks", () => {
        const icon = popoverIcon();
        const elsewhere = document.getElementById("elsewhere");
        elsewhere.focus();

        fire(icon, "mouseover");
        vi.advanceTimersByTime(300);

        expect(document.activeElement).toBe(elsewhere);
    });

    it("opens a popover at once on a keyboard focus and closes it when the focus moves on", () => {
        const icon = popoverIcon();

        keyboardFocus(icon);
        expect(popover()).not.toBeNull();

        const elsewhere = document.getElementById("elsewhere");
        const out = new Event("focusout", {bubbles: true});
        Object.defineProperty(out, "relatedTarget", {value: elsewhere});
        icon.dispatchEvent(out);
        fire(elsewhere, "focusin");

        expect(popover()).toBeNull();
    });

    it("pins a hovered popover on a click, so leaving no longer closes it", () => {
        const icon = popoverIcon();
        fire(icon, "mouseover");
        vi.advanceTimersByTime(300);

        fire(icon, "click");
        leave(icon, document.getElementById("elsewhere"));
        vi.advanceTimersByTime(1000);

        expect(popover()).not.toBeNull();
        expect(openHelpTrigger()).toBe(icon);

        fire(icon, "click");
        expect(popover()).toBeNull();
    });

    /** The browser counts the focus Escape hands back as a keyboard one, which would reopen it. */
    it("stays closed when Escape hands the focus back to the icon", () => {
        const icon = popoverIcon();
        const real = icon.matches.bind(icon);
        icon.matches = (selector) => (selector === ":focus-visible" ? true : real(selector));

        fire(icon, "click");
        escape(popover().querySelector(".help-popover__close"));

        expect(document.activeElement).toBe(icon);
        expect(popover()).toBeNull();
    });

    /** A tooltip on a button that acts is help about that button, and the click asked for the action. */
    it("leaves a click on a control that is not an info icon alone", () => {
        document.body.innerHTML = '<button id="act" data-tooltip="Refresh the list.">R</button>';
        const button = document.getElementById("act");
        fire(button, "mouseover");
        vi.advanceTimersByTime(300);

        fire(button, "click");
        leave(button, null);

        expect(tooltipIsOpen()).toBe(false);
    });
});
