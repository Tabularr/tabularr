/**
 * The Set Episode Order in Media Servers, Pin to TVDB, and Undo Episode Order dialogs. It exports
 * `openEpisodeOrder`.
 *
 * A dialog is a list of series, a page at a time where there are many. Tabularr keeps what it
 * read of each series from the media server, so the shown page is drawn first from what was kept,
 * which asks the server nothing. The dialog then asks the server in one request whether those
 * series changed, and reads again only the series that changed or were never read, a few in each
 * request, one request after another. A series on a page that is not shown carries what was kept
 * of it, so the filters count it and Set Order sends it, and a series that was not read yet is sent
 * with the order asked for all of them, which the task answers when it reads the series. A request
 * that gets no answer from Tabularr leaves its series unread, and the reading goes on and says at
 * its end how many series it could not read. The dialog only starts a task, and the task reads
 * every series from the media server again. Each sentence that names the server takes its name
 * from the dialog's `data-set-order-server`, through {@link serverWords}.
 *
 * The dialog for several goes in two steps. In step one, "choose", a person checks the series and
 * chooses each one's order, and a series' arrow opens its episodes in place of the list, the step
 * "detail", where an order tried is that series' new order in the list too. Review moves to step
 * two, "confirm", which lists only the checked series, each from the template its row carries,
 * with Dry Run and Set Order. Back returns to the list at the scroll it had, with every check and
 * choice kept, because the list stays in the dialog, hidden, while another step shows.
 *
 * Preserve Watch History shows once a series the dialog would send can have its watch marks moved,
 * which its read says with `data-set-order-preserve`, or is not read yet, and the sentence that
 * watch history stays shows once none can. The save covers only those series.
 *
 * While a run this tab started is queued and runs, each button that opens the dialog for its
 * series, on a card, in the Metadata panel, or in a menu, is disabled and busy, and the one that
 * opened it stays pressed, through every redraw of the place it stands in. When the run ends, the
 * buttons are ready again, a view of Metadata Matches is drawn again so a card leaves a view it no
 * longer belongs to, and the toast says where the series are listed now.
 */

import {registerActions} from "app/actions";
import {CARDS_EVENT} from "app/review-matches-refill";
import {getComboboxFromElement, initComboboxAuto} from "app/combobox";
import {countText, formatCount} from "app/count-formatter";
import {setInlineStatus} from "app/inline-status";
import {requestJson} from "app/json-request";
import {followJob} from "app/restore-job";
import {spinnerHtml} from "app/spinner";
import {toast} from "app/toast";

const MOUNT = "#task-log-modal-anchor";
const MODAL = "set-episode-order-modal";

/** What the queued and the failed run say, by the dialog. */
const TASK_NAMES = new Map([["set", "Set Episode Order in Media Servers"], ["pin", "Pin to TVDB"], ["undo", "Undo Episode Order"]]);

/** The reading of the open dialog, which a later one, another page, or a close ends. */
let reading = 0;

/**
 * What the next dialog opened shows first: the filter of one series' episodes once they are read,
 * the sentence that says why it opened, as markup, and the Compare Episodes it goes back to with the modal
 * anchor that one is drawn in.
 *
 * @type {{filter: string, note: string, back: string, into: string}}
 */
let opening = {filter: "", note: "", back: "", into: ""};

/**
 * The id of the text box that takes the focus once the dialog is drawn again, the Media Server
 * list's after a pick of another server, so the focus stays on the list the person picked from.
 */
let refocus = "";

/** The parts the server is being asked about. @type {WeakMap<HTMLElement, Promise<void>>} */
const asked = new WeakMap();

/** How long a read of the server runs before its waiting line says why it takes long, in milliseconds. */
export const STILL_READING_AFTER_MS = 4000;

/**
 * The sentences of the dialog that name the media server it is for, such as Plex, Jellyfin, or
 * Emby, which the view puts on the dialog's root as `data-set-order-server`.
 *
 * @param {string} server the name of the server's type
 */
export function serverWords(server) {
    return {
        /** The second line of a waiting line, once a read has run {@link STILL_READING_AFTER_MS}. */
        stillReading: "Tabularr is still reading the series from " + server + ". A series with many episodes takes longer to read.",
        readingNewOrder: "Reading the new order from " + server + "…",
        readingSeries: "Reading the series from " + server + "…",
        readingSeriesAgain: "Reading the series from " + server + " again…",
        readingFrom: "Reading from " + server + "…",
        checking: "Checking " + server + " for changes",
        notReadYet: "Not read from " + server + " yet. The task reads it before it sets the order.",
        /** @param {number} count */
        unanswered: (count) => "Tabularr could not read the current order of " + formatCount(count) + " series from " + server + ". "
            + (count === 1 ? "It is" : "They are") + " still set to the order you choose.",
        /** @param {string} these */
        setsBack: (these) => server + " sets " + these + " back to the order each had before Tabularr changed it.",
        /** @param {string} these */
        sets: (these) => server + " sets " + these + " to the new order.",
    };
}

/**
 * The sentences for the dialog an element is in, by the server its root names.
 *
 * @param {Element|null|undefined} element
 */
function wordsOf(element) {
    const root = element?.closest("[data-set-order]");
    return serverWords(root instanceof HTMLElement && root.dataset.setOrderServer ? root.dataset.setOrderServer : "the media server");
}

/** @returns {HTMLElement|null} the open dialog */
function dialog() {
    return document.querySelector("#" + MODAL + " [data-set-order]");
}

/**
 * The series of the dialog, one part each. The view of one series that its arrow opened is not one
 * of them, because the series' row in the list stands for it.
 *
 * @param {HTMLElement} root @returns {HTMLElement[]}
 */
function parts(root) {
    return /** @type {HTMLElement[]} */ ([...root.querySelectorAll("[data-set-order-series]")].filter((part) => part.closest("[data-set-order-detail]") === null));
}

/** @param {HTMLElement} root @returns {HTMLElement|null} the view of the series whose arrow opened it */
function detailPart(root) {
    return root.querySelector("[data-set-order-detail-body] > [data-set-order-series]");
}

/** @param {HTMLElement} root @param {HTMLElement} part @returns {HTMLElement|null} the row of the list for a series */
function listPartOf(root, part) {
    return parts(root).find((one) => one.dataset.setOrderSeries === part.dataset.setOrderSeries) ?? null;
}

/**
 * Whether the dialog for several chooses one series at a time, which it does until a person turns
 * on Choose Several: the list has no boxes, Review stands only on a series' page, and it sends that
 * series alone.
 *
 * @param {HTMLElement} root @returns {boolean}
 */
function picksOne(root) {
    return root.dataset.setOrderPick === "one";
}

/** @param {HTMLElement} root @returns {string} the step the dialog for several is at */
function stepOf(root) {
    return root.dataset.setOrderStep ?? "choose";
}

/**
 * Shows the parts of one step and hides the others, each by the steps its `data-set-order-on` names.
 *
 * @param {HTMLElement} root @param {string} step "choose", "detail", or "confirm"
 */
function showStep(root, step) {
    root.dataset.setOrderStep = step;
    for (const part of root.querySelectorAll("[data-set-order-on]")) {
        if (part instanceof HTMLElement) {
            part.hidden = !String(part.dataset.setOrderOn).split(" ").includes(step);
        }
    }
    // While the dialog chooses one series at a time, Review stands only on a series' page.
    const review = root.querySelector("[data-set-order-review]");
    if (review instanceof HTMLElement && picksOne(root) && step === "choose") {
        review.hidden = true;
    }
}

/** @param {HTMLElement} root @returns {HTMLElement|null} the dialog's body, which scrolls */
function scroller(root) {
    return root.querySelector(".modal-body");
}

/** @param {HTMLElement} root @param {number} top */
function scrollTo(root, top) {
    const box = scroller(root);
    if (box) {
        box.scrollTop = top;
    }
}

/** @param {HTMLElement} part @returns {HTMLElement|null} what is known of a series, its row or what was kept of it, null while it was not read */
function answer(part) {
    return part.querySelector("[data-set-order-read]");
}

/** @param {HTMLElement} part @returns {boolean} whether the series is drawn whole, not only what was kept of it while its page was not shown */
function drawn(part) {
    const read = answer(part);
    return read !== null && !("setOrderSummary" in read.dataset);
}

/** @param {HTMLElement} part @returns {boolean} whether the last request for the series got no answer */
function unanswered(part) {
    return "setOrderUnanswered" in part.dataset;
}

/**
 * Says in a series' own place, while it was not read, whether it is being read, with the busy
 * spinner beside the words, or got no answer.
 *
 * @param {HTMLElement} part @param {boolean} unread whether the last request got no answer
 */
function sayWaiting(part, unread) {
    const waiting = /** @type {HTMLElement|null} */ (part.querySelector("[data-set-order-waiting]"));
    if (waiting) {
        waiting.innerHTML = (unread ? "" : spinnerHtml()) + "<span></span>";
        /** @type {HTMLElement} */ (waiting.lastElementChild).textContent = unread ? "Tabularr could not read this series." : String(waiting.dataset.setOrderWaiting);
        // A row of the list stays one line high, and a list reads its series a few at a time.
        if (!unread && part.tagName !== "TBODY") {
            sayStillReadingLater(waiting);
        }
    }
}

/**
 * Adds the second line to a waiting line once the read has gone on for a few seconds, so a person
 * knows that a long series is still being read rather than stuck. Nothing is added once the line
 * left the page or says something else, such as that the series could not be read.
 *
 * @param {HTMLElement} line
 */
function sayStillReadingLater(line) {
    const spinner = line.querySelector(".spinner");
    window.setTimeout(() => {
        if (spinner === null || !spinner.isConnected || !line.contains(spinner) || line.querySelector(".so-still-reading")) {
            return;
        }
        const later = document.createElement("span");
        later.className = "so-still-reading";
        later.textContent = wordsOf(line).stillReading;
        line.append(later);
    }, STILL_READING_AFTER_MS);
}

/**
 * Lays a cover with the busy spinner over what is shown while another order of it is read, so the
 * old table stays in sight, dimmed, until the new one takes its place. A row of the list is dimmed
 * without a cover, because a table part holds only rows.
 *
 * @param {HTMLElement|null} target
 * @param {string} [note] the words beside the spinner, which say that the new order is read unless given
 * @returns {() => void} what takes the cover away again
 */
function coverWhileReading(target, note) {
    if (!target) {
        return () => {};
    }
    note ??= wordsOf(target).readingNewOrder;
    target.setAttribute("aria-busy", "true");
    target.classList.add("so-busy");
    const cover = document.createElement("div");
    if (target.tagName !== "TBODY") {
        cover.className = "so-loading";
        cover.setAttribute("role", "status");
        cover.innerHTML = "<span class=\"so-loading__note\">" + spinnerHtml() + "<span></span></span>";
        /** @type {HTMLElement} */ (cover.querySelector(".so-loading__note > span:last-child")).textContent = note;
        target.append(cover);
        sayStillReadingLater(/** @type {HTMLElement} */ (cover.querySelector(".so-loading__note")));
    }
    return () => {
        target.removeAttribute("aria-busy");
        target.classList.remove("so-busy");
        cover.remove();
    };
}

/** @param {HTMLElement} part @returns {HTMLInputElement|null} */
function checkboxOf(part) {
    return part.querySelector("input[data-set-order-check]");
}

/**
 * The series of each run this tab started that has not ended, by its job, with the order the button
 * that opened its dialog asked for, which marks that button as the pressed one, and the key of the
 * media server's connection it sets, '' where it is not known.
 *
 * @type {Map<string, {titles: Set<string>, wish: string, connection: string}>}
 */
const runs = new Map();

/** The order the button that opened the dialog asked for, '' for the best. */
let openedFor = "";

/** @param {HTMLElement} button @returns {string[]} The series a button opens the dialog for. */
function titlesOf(button) {
    return String(button.dataset.setOrderTitles ?? "").split(",").filter((id) => id !== "");
}

/**
 * Marks each button that opens the dialog for series a run sets as disabled and busy, and the one
 * that opened it as pressed, and makes ready each button whose run ended. A button that names a
 * media server, such as a server's cell on a card, is marked only by a run on that server, so a run
 * on Emby leaves Plex's and Jellyfin's cells of the series as they are. It runs again after every
 * swap, so a card, a panel, or a menu drawn again while the run goes on shows it too.
 *
 * @param {ParentNode} [scope]
 */
export function markRunning(scope = document) {
    for (const button of scope.querySelectorAll(".btn[data-action='set-episode-order.open-dialog']")) {
        if (!(button instanceof HTMLButtonElement)) {
            continue;
        }
        const titles = titlesOf(button);
        const server = button.dataset.setOrderConnection ?? "";
        const run = titles.length === 0 ? undefined : [...runs.values()].find((one) => titles.every((id) => one.titles.has(id))
            && (server === "" || one.connection === "" || one.connection === server));
        const marked = button.dataset.setOrderRunning !== undefined;
        if (run && !marked) {
            button.dataset.setOrderRunning = button.disabled ? "disabled" : "";
            button.disabled = true;
            button.setAttribute("aria-busy", "true");
            button.setAttribute("aria-pressed", String((button.dataset.setOrderWish ?? "") === run.wish));
            button.insertAdjacentHTML("afterbegin", spinnerHtml());
        } else if (!run && marked) {
            button.disabled = button.dataset.setOrderRunning === "disabled";
            delete button.dataset.setOrderRunning;
            button.removeAttribute("aria-busy");
            button.removeAttribute("aria-pressed");
            button.querySelector(":scope > .spinner")?.remove();
        }
    }
}

/**
 * Says where the series of a run that ended are listed now, '' when Tabularr cannot say.
 *
 * @param {Set<string>} titles
 * @returns {Promise<string>}
 */
async function listedNow(titles) {
    const answer = await requestJson("/ui/episode-orders/listed?titles=" + [...titles].join(","), {method: "GET"});
    return answer.ok ? String(answer.data?.data?.sentence ?? "") : "";
}

/**
 * Opens a dialog for series or for a Metadata Matches group.
 *
 * Compare Episodes opens it on one order with `filter` "change", a `note` that says why, as markup
 * whose order name is in its own element, the address of the Compare Episodes that Back goes back
 * to, and `into`, the modal anchor Compare Episodes is drawn in, so a Compare Episodes stacked over
 * the Task Monitor leaves it open.
 *
 * @param {{mode?: string, titles?: Array<number|string>, group?: string, wish?: string, connection?: string, checked?: string[], filter?: string, note?: string, back?: string, into?: string}} options
 * @returns {Promise<void>} settled once the dialog is drawn or could not be opened
 */
export function openEpisodeOrder({mode = "set", titles = [], group = "", wish = "", connection = "", checked = [], filter = "", note = "", back = "", into = ""}) {
    if (!window.htmx) {
        return Promise.resolve();
    }
    reading++;
    openedFor = wish;
    const target = into === "" ? MOUNT : into;
    opening = {filter, note, back, into: target};
    const values = {mode, titles: titles.join(","), group, wish, connection};
    return Promise.resolve(/** @type {any} */ (window.htmx).ajax("POST", "/partials/set-episode-order", {
        target,
        swap: "innerHTML",
        values: checked.length > 0 ? {...values, checked: checked.join(",")} : values,
    })).catch(() => toast.error("The episode orders could not be opened."));
}

/** @param {HTMLElement} root @param {string} message @param {import("app/inline-status").StatusContentOptions} [options] */
function say(root, message, options = {}) {
    const status = root.querySelector("[data-set-order-status]");
    setInlineStatus(status, message, options);
    // It is below the list, which is long for a group.
    status?.scrollIntoView?.({block: "nearest"});
}

/**
 * Asks for one series and draws its part again. A part that is being asked about is asked once
 * more when its answer is of another order.
 *
 * @param {HTMLElement} root
 * @param {HTMLElement} part
 * @param {string} wish
 * @returns {Promise<void>}
 */
function readOne(root, part, wish) {
    part.dataset.setOrderWish = wish;
    const running = asked.get(part) ?? readUntilWished(root, part).finally(() => asked.delete(part));
    asked.set(part, running);
    return running;
}

/**
 * Asks until the answer is of the order the part wishes. A request that fails, or whose answer
 * swaps nothing in, such as an error page from a proxy, marks the part as unanswered and ends.
 *
 * @param {HTMLElement} root @param {HTMLElement} part
 */
async function readUntilWished(root, part) {
    let wish = "";
    do {
        wish = String(part.dataset.setOrderWish);
        delete part.dataset.setOrderUnanswered;
        sayWaiting(part, false);
        const query = new URLSearchParams({
            connection: String(root.dataset.setOrderConnection),
            mode: String(root.dataset.setOrder),
            wish,
            row: part.tagName === "TBODY" ? "1" : "0",
        });
        const url = "/partials/title/" + encodeURIComponent(String(part.dataset.setOrderSeries)) + "/set-episode-order?" + query.toString();
        try {
            // The part is the source too, because htmx keeps one waiting request of a source and drops the others.
            await Promise.resolve(/** @type {any} */ (window.htmx).ajax("GET", url, {source: part, target: part, swap: "innerHTML"}));
        } catch {
            part.dataset.setOrderUnanswered = "";
            break;
        }
        if (wish !== part.dataset.setOrderWish) {
            answer(part)?.removeAttribute("data-set-order-read");
        } else if (!drawn(part)) {
            part.dataset.setOrderUnanswered = "";
        } else {
            showFirst(root, part);
            showFirstShownWrong(part);
        }
    } while (wish !== part.dataset.setOrderWish && dialog() === root);
    if (unanswered(part)) {
        sayWaiting(part, true);
    }
    sync(root);
}

/**
 * Checks a box again that a person checked before the part was drawn again, and leaves every other
 * box unchecked, because every series starts unchecked. A box that is off stays unchecked.
 *
 * @param {HTMLElement} part
 */
function keepChecked(part) {
    const box = checkboxOf(part);
    if (box) {
        box.checked = !box.disabled && "setOrderChecked" in part.dataset;
    }
}

/** @param {HTMLElement} part @returns {boolean} whether the series has a box a person can check */
function checkable(part) {
    const box = checkboxOf(part);
    return box !== null && !box.disabled;
}

/**
 * Keeps the box in the header in step with the series the filter shows on every page: checked when
 * every one that can be set is, mixed when some are, and off when none can be set.
 *
 * @param {HTMLElement} root
 */
function syncCheckAll(root) {
    const master = /** @type {HTMLInputElement|null} */ (root.querySelector("[data-set-order-check-all]"));
    if (!master) {
        return;
    }
    const open = filtered(root).filter(checkable);
    const count = open.filter((part) => "setOrderChecked" in part.dataset).length;
    master.disabled = open.length === 0;
    master.checked = open.length > 0 && count === open.length;
    master.indeterminate = count > 0 && count < open.length;
    master.setAttribute("aria-checked", master.indeterminate ? "mixed" : master.checked ? "true" : "false");
}

/**
 * Checks or unchecks every series the filter shows, on every page, as the box in the header says.
 * A series that cannot be set keeps its box off and unchecked.
 *
 * @param {HTMLElement} master
 */
function checkAll(master) {
    const root = dialog();
    if (!root || !(master instanceof HTMLInputElement)) {
        return;
    }
    for (const part of filtered(root).filter(checkable)) {
        part.toggleAttribute("data-set-order-checked", master.checked);
    }
    sync(root);
}

/**
 * Turns Choose Several on or off. On, the list shows a box before each series and Review sends the
 * checked ones. Off, the boxes keep their checks for the next time it is on, and Review sends the
 * series whose page is open.
 *
 * @param {HTMLElement} root @param {boolean} on
 */
function pickSeveral(root, on) {
    root.dataset.setOrderPick = on ? "several" : "one";
    delete root.dataset.setOrderOne;
    const box = root.querySelector("[data-set-order-pick-several]");
    if (box instanceof HTMLInputElement) {
        box.checked = on;
    }
    showStep(root, stepOf(root));
    sync(root);
}

/**
 * Draws several series of a list at once from one request, each from its kept read or from the server.
 * With `keptOnly` the answer holds only the series with a kept read, and the server is asked nothing.
 * A series the answer leaves out stays as it was, and is marked unanswered when it was to be read.
 *
 * @param {HTMLElement} root @param {HTMLElement[]} chunk @param {boolean} keptOnly
 */
async function readRows(root, chunk, keptOnly) {
    const query = new URLSearchParams({
        connection: String(root.dataset.setOrderConnection),
        mode: String(root.dataset.setOrder),
        kept: keptOnly ? "1" : "0",
        series: chunk.map((part) => part.dataset.setOrderSeries + "=" + (part.dataset.setOrderWish ?? "")).join(","),
    });
    let html = null;
    try {
        const response = await fetch("/partials/set-episode-order/rows?" + query.toString(), {credentials: "same-origin"});
        html = response.ok ? await response.text() : null;
    } catch {
        html = null;
    }
    if (dialog() !== root) {
        return;
    }
    const template = document.createElement("template");
    template.innerHTML = "<table>" + (html ?? "") + "</table>";
    for (const body of template.content.querySelectorAll("tbody[data-set-order-series]")) {
        const part = chunk.find((one) => one.dataset.setOrderSeries === body.getAttribute("data-set-order-series"));
        if (part && part.dataset.setOrderWish === (body.getAttribute("data-set-order-wish") ?? "")) {
            part.innerHTML = body.innerHTML;
            delete part.dataset.setOrderUnanswered;
            initComboboxAuto();
        }
    }
    for (const part of keptOnly ? [] : chunk.filter((one) => !drawn(one))) {
        part.dataset.setOrderUnanswered = "";
        sayWaiting(part, true);
    }
    sync(root);
}

/**
 * Asks the server whether the series drawn from kept reads changed, and takes each that did out of the
 * list of drawn series, so it is read again.
 *
 * @param {HTMLElement} root @param {HTMLElement[]} shown
 * @returns {Promise<boolean>} whether the server answered
 */
async function checkKept(root, shown) {
    const kept = shown.filter((part) => answer(part)?.hasAttribute("data-set-order-kept"));
    if (kept.length === 0) {
        return true;
    }
    root.dataset.setOrderChecking = "";
    sync(root);
    const response = await requestJson("/ui/set-episode-order/check", {json: {
        connection: root.dataset.setOrderConnection,
        titles: kept.map((part) => String(part.dataset.setOrderSeries)),
    }});
    delete root.dataset.setOrderChecking;
    if (!response.ok) {
        say(root, response.message, {tone: "warning"});
        sync(root);
        return false;
    }
    const forgotten = (response.data?.data?.forgotten ?? []).map(String);
    for (const part of kept.filter((one) => forgotten.includes(String(one.dataset.setOrderSeries)))) {
        forget(part);
    }
    sync(root);
    return true;
}

/** Takes a series out of the drawn ones, so the next read asks the server for it. @param {HTMLElement} part */
function forget(part) {
    answer(part)?.removeAttribute("data-set-order-read");
}

/**
 * Draws the shown page: what was kept at once, then whether it still holds, then every series
 * that changed or was never read, a few in each request.
 *
 * @param {HTMLElement} root
 */
async function readPage(root) {
    const mine = ++reading;
    const current = () => mine === reading && dialog() === root;
    const several = parts(root).length > 1;
    const shown = shownParts(root);
    // A series that got no answer before is asked again, as every series of a page is when the page is read.
    shown.forEach((part) => delete part.dataset.setOrderUnanswered);
    sayUnanswered(root, 0);
    if (several) {
        const lacking = shown.filter((part) => !drawn(part));
        if (lacking.length > 0) {
            await readRows(root, lacking, true);
        }
    } else {
        for (const part of shown.filter((one) => !drawn(one))) {
            await readOne(root, part, String(part.dataset.setOrderWish));
        }
    }
    if (!current()) {
        return;
    }
    await checkKept(root, shown);
    const batch = several ? Math.max(1, Number(root.dataset.setOrderReadBatch) || 1) : 1;
    const left = () => shown.filter((part) => !drawn(part) && !unanswered(part));
    while (current() && left().length > 0) {
        const chunk = left().slice(0, batch);
        chunk.forEach((part) => sayWaiting(part, false));
        if (several) {
            await readRows(root, chunk, false);
        } else {
            await readOne(root, chunk[0], String(chunk[0].dataset.setOrderWish));
        }
    }
    if (current()) {
        sayUnanswered(root, shown.filter(unanswered).length);
        sync(root);
    }
}

/**
 * Says how many series got no answer, or takes the sentence away when none did.
 *
 * @param {HTMLElement} root @param {number} count
 */
function sayUnanswered(root, count) {
    if (count === 0) {
        if ("setOrderUnansweredSaid" in root.dataset) {
            delete root.dataset.setOrderUnansweredSaid;
            setInlineStatus(root.querySelector("[data-set-order-status]"), "");
        }
        return;
    }
    root.dataset.setOrderUnansweredSaid = "";
    say(root, wordsOf(root).unanswered(count), {tone: "warning"});
}

/**
 * Whether a series is sent: checked, or read where it has no box, and not blocked.
 *
 * @param {HTMLElement} part @returns {boolean}
 */
function isChosen(part) {
    const read = answer(part);
    const box = checkboxOf(part);
    if (read && "setOrderBlocked" in read.dataset) {
        return false;
    }
    const root = part.closest("[data-set-order-pick]");
    if (root instanceof HTMLElement && picksOne(root)) {
        return part.dataset.setOrderSeries === root.dataset.setOrderOne;
    }
    return box ? box.checked : read !== null;
}

/**
 * Whether the change of a series can move its watch marks. One not read yet may.
 *
 * @param {HTMLElement} part @returns {boolean}
 */
function needsPreserving(part) {
    const read = answer(part);
    return read === null || "setOrderPreserve" in read.dataset;
}

/**
 * The series to send with the order each is to follow.
 *
 * @param {HTMLElement} root
 * @returns {string[]}
 */
function chosen(root) {
    return parts(root)
        .filter(isChosen)
        .map((part) => {
            const read = answer(part);
            const own = part.dataset.setOrderWish === "undo" || part.dataset.setOrderWish === "pin";
            const order = own || !read ? part.dataset.setOrderWish : read.dataset.setOrderOrder;
            return part.dataset.setOrderSeries + "=" + (order || "");
        })
        .filter((text) => !text.endsWith("="));
}

/** Sets the counts, the filters, the page, and the buttons as the dialog stands. @param {HTMLElement} root */
function sync(root) {
    const all = parts(root);
    all.forEach(keepChecked);
    const series = chosen(root);
    const several = all.length > 1;
    const commit = /** @type {HTMLButtonElement|null} */ (root.querySelector("[data-set-order-commit]"));
    const dry = /** @type {HTMLButtonElement|null} */ (root.querySelector("[data-set-order-dry-run]"));
    const label = String(commit?.dataset.setOrderLabel ?? "");
    if (commit) {
        commit.disabled = series.length === 0 || !("setOrderAllowed" in root.dataset);
        commit.textContent = several && !picksOne(root) && series.length > 0 ? label + " for " + countText(series.length, "Series", "Series") : label;
    }
    if (dry) {
        dry.disabled = series.length === 0;
    }
    const review = /** @type {HTMLButtonElement|null} */ (root.querySelector("[data-set-order-review]"));
    if (review) {
        review.disabled = series.length === 0;
        review.textContent = series.length > 0 && !picksOne(root) ? "Review " + countText(series.length, "Series", "Series") : "Review";
    }
    if (several) {
        showFiltered(root);
        syncCheckAll(root);
    }
    syncPreserve(root);
    // The count stands while a series of the shown page waits to be read, and a series that got no answer waits for nothing.
    const shown = shownParts(root);
    const read = shown.filter(drawn);
    const waiting = shown.some((part) => !drawn(part) && !unanswered(part));
    const progress = root.querySelector("[data-set-order-progress]");
    if (progress) {
        progress.textContent = "setOrderChecking" in root.dataset
            ? wordsOf(root).checking
            : waiting && several ? "Read " + formatCount(read.length) + " of " + formatCount(shown.length) + " on this page" : "";
    }
    for (const button of several ? root.querySelectorAll("[data-action='set-episode-order.filter']") : []) {
        if (button instanceof HTMLElement && button.dataset.setOrderFilter !== undefined) {
            const count = button.querySelector(".segmented-control__count");
            if (count) {
                count.textContent = formatCount(all.filter((part) => matches(part, String(button.dataset.setOrderFilter))).length);
            }
        }
    }
}

/** @param {HTMLElement} part @param {string} filter @returns {boolean} */
function matches(part, filter) {
    const read = answer(part);
    switch (filter) {
        case "not-right":
            return Number(read?.dataset.setOrderNotRight ?? 0) > 0;
        case "mixes":
            return Number(read?.dataset.setOrderMixes ?? 0) > 0;
        case "blocked":
            return read !== null && "setOrderBlocked" in read.dataset;
        case "unread":
            return read === null;
        default:
            return true;
    }
}

/** Presses one button of a filter. @param {HTMLElement} button */
function press(button) {
    button.parentElement?.querySelectorAll(".segmented-control__item").forEach((other) => other.setAttribute("aria-pressed", String(other === button)));
}

/** @param {HTMLElement} root @returns {string} the pressed filter */
function filterOf(root) {
    const button = root.querySelector("[data-action='set-episode-order.filter'][aria-pressed='true']");
    return button instanceof HTMLElement ? String(button.dataset.setOrderFilter) : "";
}

/** @param {HTMLElement} root @returns {number} series on one page, every series where the dialog has no pages */
function pageSize(root) {
    return Number(root.dataset.setOrderPageSize) || parts(root).length || 1;
}

/** @param {HTMLElement} root @returns {HTMLElement[]} the series the pressed filter shows */
function filtered(root) {
    const filter = filterOf(root);
    return parts(root).filter((part) => matches(part, filter));
}

/** @param {HTMLElement} root @returns {number} the page shown, from 1, within the pages the filter has */
function pageOf(root) {
    const pages = Math.max(1, Math.ceil(filtered(root).length / pageSize(root)));
    return Math.min(Math.max(1, Number(root.dataset.setOrderPage) || 1), pages);
}

/**
 * The series on the shown page. A series stays on its page while it is read, even when its answer
 * no longer matches the pressed filter, so the page a person reads does not shift under them.
 *
 * @param {HTMLElement} root @returns {HTMLElement[]}
 */
function shownParts(root) {
    if (parts(root).length <= 1) {
        return parts(root);
    }
    const size = pageSize(root);
    const page = pageOf(root);
    return filtered(root).slice((page - 1) * size, page * size);
}

/** Shows the series of the shown page and the pager for it. @param {HTMLElement} root */
function showFiltered(root) {
    const shown = new Set(shownParts(root));
    for (const part of parts(root)) {
        part.hidden = !shown.has(part);
    }
    void drawPager(root);
}

/**
 * Draws the shared pager for the page and the series the filter shows, asking Tabularr only when
 * either changed.
 *
 * @param {HTMLElement} root
 */
async function drawPager(root) {
    const pager = root.querySelector("[data-set-order-pager]");
    const total = filtered(root).length;
    const page = pageOf(root);
    const key = page + "/" + total;
    if (!(pager instanceof HTMLElement) || pager.dataset.setOrderDrawn === key || (pager.dataset.setOrderDrawn === undefined && page === 1 && total === parts(root).length)) {
        return;
    }
    pager.dataset.setOrderDrawn = key;
    try {
        const response = await fetch("/partials/set-episode-order/pager?" + new URLSearchParams({page: String(page), total: String(total)}).toString(), {credentials: "same-origin"});
        if (response.ok && pager.dataset.setOrderDrawn === key) {
            pager.innerHTML = await response.text();
        }
    } catch {
        delete pager.dataset.setOrderDrawn;
    }
}

/** @param {HTMLElement} button */
function filterSeries(button) {
    const root = dialog();
    press(button);
    if (root) {
        root.dataset.setOrderPage = "1";
        showFiltered(root);
        void readPage(root);
    }
}

/** Moves to another page of series and reads it. @param {HTMLElement} button */
function turnPage(button) {
    const root = dialog();
    if (root) {
        root.dataset.setOrderPage = String(Number(button.dataset.setOrderPage) || 1);
        sync(root);
        // The new page opens at the top, where the filters and the reading's progress are.
        root.querySelector(".modal-body")?.scrollTo?.({top: 0});
        void readPage(root);
    }
}

/**
 * Shows the filter the dialog was opened with once its series is read, such as the files that
 * change when Compare Episodes opened it, and only the first time.
 *
 * @param {HTMLElement} root @param {HTMLElement} part
 */
function showFirst(root, part) {
    const filter = root.dataset.setOrderShowFirst ?? "";
    const button = filter === "" ? null : part.querySelector(`[data-action='set-episode-order.episodes'][data-set-order-filter='${filter}']`);
    if (button instanceof HTMLElement) {
        delete root.dataset.setOrderShowFirst;
        filterEpisodes(button);
    }
}

/**
 * Scrolls the first file the server shows as the wrong episode into view, where the series is drawn
 * on the order the server shows it in now, so a person who opened the dialog from that line on an
 * Episode Matching card sees the file at once among every episode.
 *
 * @param {HTMLElement} part
 */
function showFirstShownWrong(part) {
    const row = part.querySelector("[data-set-order-now] tr[data-set-order-shown='1']");
    row?.scrollIntoView?.({block: "center"});
}

/**
 * Chooses the order that fixes the files the server shows as the wrong episode, as the New Order
 * menu would, so the list shows what that order does before a person presses Set Order.
 *
 * @param {HTMLElement} button
 */
function chooseOrder(button) {
    const root = dialog();
    const part = button.closest("[data-set-order-series]");
    const wish = String(button.dataset.setOrderChoose ?? "");
    if (!root || !(part instanceof HTMLElement) || wish === "") {
        return;
    }
    const host = part.querySelector(".so-new");
    const combo = host instanceof HTMLElement ? getComboboxFromElement(host) : null;
    if (host instanceof HTMLElement && combo && combo.getOptions().some((option) => option.value === wish)) {
        combo.setValue(wish, true);
        rowWish(host);
        return;
    }
    const uncover = coverWhileReading(part);
    void readOne(root, part, wish).finally(uncover);
}

/**
 * Takes what the dialog was opened with: the filter to show first, the sentence that says why it
 * opened, and the Compare Episodes its Back goes back to.
 *
 * @param {HTMLElement} root
 */
export function takeOpening(root) {
    const {filter, note, back, into} = opening;
    opening = {filter: "", note: "", back: "", into: ""};
    if (filter !== "") {
        root.dataset.setOrderShowFirst = filter;
    }
    const button = root.querySelector("[data-set-order-to-compare]");
    if (back !== "" && button instanceof HTMLElement) {
        button.dataset.setOrderBackTo = back;
        button.dataset.setOrderBackInto = into;
        button.hidden = false;
        closeToCompare(root, back, into || MOUNT);
    }
    const why = root.querySelector("[data-set-order-why]");
    // The callout's last element is its text, after its icon.
    if (note !== "" && why instanceof HTMLElement && why.lastElementChild) {
        // The note is markup Compare Episodes received, with each order's name in its own element.
        why.lastElementChild.innerHTML = note;
        why.hidden = false;
    }
}

/**
 * Draws again the Compare Episodes that opened the dialog once the dialog closes by any way but
 * Back, which draws it itself: Set Order, Cancel, Close, Escape, or a click beside it. The person
 * is then where they left Compare Episodes, on the same order, with the focus on the button that
 * opened the dialog, or on Compare Episodes itself while a run keeps that button disabled. Back,
 * or another dialog drawn in the dialog's place, leaves the place filled, and a page that left
 * takes the place with it, so neither draws Compare Episodes.
 *
 * @param {HTMLElement} root @param {string} url @param {string} target
 */
function closeToCompare(root, url, target) {
    const backdrop = root.closest("#" + MODAL);
    const place = backdrop?.parentElement;
    if (!backdrop || !place) {
        return;
    }
    const server = root.dataset.setOrderConnection ?? "";
    const watch = new MutationObserver(() => {
        if (backdrop.isConnected) {
            return;
        }
        watch.disconnect();
        if (!place.isConnected || place.childElementCount > 0 || !window.htmx) {
            return;
        }
        reading++;
        place.addEventListener("htmx:afterSettle", () => focusOpener(place, server), {once: true});
        void Promise.resolve(/** @type {any} */ (window.htmx).ajax("GET", url, {target, swap: "innerHTML"}))
            .catch(() => toast.error("Compare Episodes could not be opened again."));
    });
    watch.observe(place, {childList: true});
}

/**
 * Focuses the button of Compare Episodes that opens the dialog on `server`, or Compare Episodes
 * itself when that button is disabled.
 *
 * @param {HTMLElement} place @param {string} server
 */
function focusOpener(place, server) {
    const button = [...place.querySelectorAll("[data-action='episode-compare.set-in-server']")]
        .find((one) => one instanceof HTMLElement && one.dataset.setOrderConnection === server);
    if (button instanceof HTMLButtonElement && !button.disabled) {
        button.focus();
        return;
    }
    const dialog = place.querySelector("[role='dialog']");
    if (dialog instanceof HTMLElement) {
        dialog.tabIndex = -1;
        dialog.focus();
    }
}

/** Goes back to the Compare Episodes the dialog was opened from. @param {HTMLElement} button */
function backToCompare(button) {
    const url = button.dataset.setOrderBackTo ?? "";
    if (url === "" || !window.htmx) {
        return;
    }
    reading++;
    const target = button.dataset.setOrderBackInto || MOUNT;
    void Promise.resolve(/** @type {any} */ (window.htmx).ajax("GET", url, {target, swap: "innerHTML"}))
        .catch(() => toast.error("Compare Episodes could not be opened again."));
}

/**
 * Follows a run another dialog started, such as Set in Plex in Compare Episodes: the buttons of its
 * series show it, and when it ends the toast says where they are listed now and `then` hears how it
 * ended.
 *
 * @param {string} jobId @param {string} title @param {string} wish
 * @param {(status: string, message: string) => void} then
 * @param {string} [connection] the key of the media server's connection the run sets
 */
export function followRun(jobId, title, wish, then, connection = "") {
    const titles = new Set([title]);
    runs.set(jobId, {titles, wish, connection});
    markRunning();
    followJob(jobId, ({status, message}) => {
        void ended(jobId, titles, status, message, "Set Episode Order in Media Servers");
        then(status, message);
    });
}

/** Shows the episodes of one filter. @param {HTMLElement} button */
function filterEpisodes(button) {
    const flag = {change: "setOrderChange", wrong: "setOrderWrong", mix: "setOrderMix", shown: "setOrderShown"}[String(button.dataset.setOrderFilter)] ?? "";
    press(button);
    for (const row of button.closest("[data-set-order-series]")?.querySelectorAll("tr[data-set-order-change]") ?? []) {
        if (row instanceof HTMLElement) {
            row.hidden = flag !== "" && row.dataset[flag] !== "1";
        }
    }
}

/**
 * Shows the episodes of one library, and has each filter count that library's episodes from the
 * counts of every library it carries.
 *
 * @param {HTMLElement} button
 */
function showLibrary(button) {
    press(button);
    const library = String(button.dataset.setOrderLibrary);
    const series = button.closest("[data-set-order-series]");
    for (const list of series?.querySelectorAll("[data-set-order-of]") ?? []) {
        if (list instanceof HTMLElement) {
            list.hidden = list.dataset.setOrderOf !== library;
        }
    }
    for (const count of series?.querySelectorAll("[data-set-order-counts]") ?? []) {
        /** @type {Record<string, number>} */
        const counts = count instanceof HTMLElement ? JSON.parse(count.dataset.setOrderCounts ?? "{}") : {};
        if (library in counts) {
            count.textContent = formatCount(counts[library]);
        }
    }
}

/**
 * Opens the page of one series in place of the list, its episodes under a crumb back to it, in the
 * order its row shows, and keeps the list's scroll for Back.
 *
 * @param {HTMLElement} button
 */
function openSeries(button) {
    const root = dialog();
    const part = button.closest("[data-set-order-series]");
    if (!root || !(part instanceof HTMLElement)) {
        return;
    }
    root.dataset.setOrderScroll = String(scroller(root)?.scrollTop ?? 0);
    openPage(root, part);
}

/**
 * Draws the page of the series of a row of the list. While the dialog chooses one series at a time,
 * that series is the one its Review sends.
 *
 * @param {HTMLElement} root @param {HTMLElement} part
 */
function openPage(root, part) {
    const body = root.querySelector("[data-set-order-detail-body]");
    if (!(body instanceof HTMLElement)) {
        return;
    }
    if (picksOne(root)) {
        root.dataset.setOrderOne = String(part.dataset.setOrderSeries);
    }
    const one = document.createElement("div");
    one.dataset.setOrderSeries = String(part.dataset.setOrderSeries);
    const waitingLine = document.createElement("p");
    waitingLine.className = "so-detail__waiting";
    waitingLine.dataset.setOrderWaiting = wordsOf(root).readingSeries;
    one.replaceChildren(waitingLine);
    body.replaceChildren(one);
    const crumb = root.querySelector("[data-set-order-crumb]");
    if (crumb) {
        crumb.textContent = part.querySelector(".so-name__text")?.textContent?.trim() ?? "";
    }
    showStep(root, "detail");
    sync(root);
    scrollTo(root, 0);
    void readOne(root, one, answer(part)?.dataset.setOrderOrder || String(part.dataset.setOrderWish ?? ""));
}

/**
 * Back from the page of one series or from step two: the list shows again at the scroll it had, and a
 * series of its page that was taken out of the drawn ones meanwhile is read again. While the dialog
 * chooses one series at a time, Back from step two shows that series' page again.
 */
function back() {
    const root = dialog();
    if (!root) {
        return;
    }
    const page = picksOne(root) && stepOf(root) === "confirm" ? parts(root).find((part) => part.dataset.setOrderSeries === root.dataset.setOrderOne) : undefined;
    if (page) {
        openPage(root, page);
        return;
    }
    delete root.dataset.setOrderOne;
    root.querySelector("[data-set-order-detail-body]")?.replaceChildren();
    showStep(root, "choose");
    scrollTo(root, Number(root.dataset.setOrderScroll) || 0);
    sync(root);
    if (shownParts(root).some((part) => !drawn(part) && !unanswered(part))) {
        void readPage(root);
    }
}

/**
 * Review: step two, which lists only the checked series. A checked series on another page that
 * was kept from an earlier read is drawn whole first from what was kept, which asks the server nothing.
 *
 * @param {HTMLElement} button
 */
async function review(button) {
    const root = dialog();
    if (!root || chosen(root).length === 0) {
        return;
    }
    if (stepOf(root) === "choose") {
        root.dataset.setOrderScroll = String(scroller(root)?.scrollTop ?? 0);
    }
    root.querySelector("[data-set-order-detail-body]")?.replaceChildren();
    /** @type {HTMLButtonElement} */ (button).disabled = true;
    const kept = parts(root).filter((part) => isChosen(part) && !drawn(part) && answer(part) !== null);
    for (let start = 0; start < kept.length; start += 50) {
        await readRows(root, kept.slice(start, start + 50), true);
    }
    if (dialog() !== root) {
        return;
    }
    fillConfirm(root);
    showStep(root, "confirm");
    sync(root);
    scrollTo(root, 0);
}

/**
 * Fills step two with the checked series, each from the template its row carries, and a series that
 * was not read yet with its name and a sentence that says so.
 *
 * @param {HTMLElement} root
 */
function fillConfirm(root) {
    const rows = root.querySelector("[data-set-order-confirm-rows]");
    const sent = parts(root).filter(isChosen);
    rows?.replaceChildren(...sent.map((part) => {
        const line = document.createElement("tr");
        const template = part.querySelector("template[data-set-order-confirm]");
        if (drawn(part) && template instanceof HTMLTemplateElement) {
            line.append(template.content.cloneNode(true));
            return line;
        }
        const name = document.createElement("td");
        name.className = "so-name";
        name.textContent = part.querySelector(".so-name__text")?.textContent?.trim() ?? "";
        const note = document.createElement("td");
        note.colSpan = 3;
        note.className = "data-table__muted";
        note.textContent = wordsOf(root).notReadYet;
        line.append(name, note);
        return line;
    }));
    const text = root.querySelector("[data-set-order-confirm-text]");
    if (text) {
        const these = sent.length === 1 ? "this series" : "these " + formatCount(sent.length) + " series";
        text.textContent = {
            pin: "Tabularr pins " + these + " to the TVDB order each follows today.",
            undo: wordsOf(root).setsBack(these),
        }[String(root.dataset.setOrder)] ?? wordsOf(root).sets(these);
        text.textContent += " No file on your disks changes.";
    }
}

/**
 * Forgets what Tabularr kept of these series, so they are read from the server again.
 *
 * @param {HTMLElement} root @param {HTMLElement[]} chosenParts
 * @returns {Promise<boolean>} whether Tabularr forgot them
 */
async function forgetKept(root, chosenParts) {
    const response = await requestJson("/ui/set-episode-order/forget", {json: {
        connection: root.dataset.setOrderConnection,
        titles: chosenParts.map((part) => String(part.dataset.setOrderSeries)),
    }});
    if (!response.ok) {
        say(root, response.message, {tone: "error"});
        return false;
    }
    chosenParts.forEach(forget);
    return true;
}

/**
 * Fetch Other Orders for one series whose order the dialog cannot list, because Tabularr never
 * fetched the series' other orders, the fetch the series' card makes. It runs only when a person
 * presses the button. The button spins and takes no second press while TMDB and TVDB answer, and
 * the series is then read again in its place, under a cover, with the files the server shows wrong
 * marked. A fetch that fails says why below the list and leaves the button to press again.
 *
 * @param {HTMLElement} button
 */
async function fetchOtherOrders(button) {
    const root = dialog();
    const part = button.closest("[data-set-order-series]");
    if (!root || !(part instanceof HTMLElement)) {
        return;
    }
    const pressed = /** @type {HTMLButtonElement} */ (button);
    const box = button.closest("[data-set-order-unfetched]");
    const busy = (/** @type {boolean} */ on) => {
        pressed.disabled = on;
        for (const element of [pressed, box]) {
            element?.classList.toggle("htmx-request", on);
        }
    };
    busy(true);
    const response = await requestJson("/ui/title/" + encodeURIComponent(String(part.dataset.setOrderSeries)) + "/set-episode-order/fetch-orders", {json: {
        connection: root.dataset.setOrderConnection,
    }});
    if (dialog() !== root) {
        return;
    }
    if (!response.ok) {
        busy(false);
        say(root, response.message || "Tabularr could not fetch the other orders of this series.", {tone: "error"});
        return;
    }
    const list = stepOf(root) === "detail" ? listPartOf(root, part) : null;
    if (!await forgetKept(root, list ? [part, list] : [part])) {
        busy(false);
        return;
    }
    say(root, String(response.data?.data?.message ?? ""));
    const uncover = coverWhileReading(part, wordsOf(root).readingSeries);
    await readOne(root, part, String(part.dataset.setOrderWish)).finally(uncover);
    sync(root);
}

/** Read Again from the server for the shown page. */
async function readAgain() {
    const root = dialog();
    if (root && await forgetKept(root, shownParts(root))) {
        sync(root);
        void readPage(root);
    }
}

/**
 * Read Again from the server for one series. The button turns its arrows and stops taking presses, the
 * words beside it say that the series is being read, and what is shown stays in sight under a
 * cover until the answer takes its place, so a press that takes a few seconds shows that it was
 * taken.
 *
 * @param {HTMLElement} button
 */
async function readOneAgain(button) {
    const root = dialog();
    const part = button.closest("[data-set-order-series]");
    if (!root || !(part instanceof HTMLElement) || !await forgetKept(root, [part])) {
        return;
    }
    const pressed = /** @type {HTMLButtonElement} */ (button);
    const when = button.parentElement?.querySelector(".data-table__muted");
    const before = when?.textContent ?? "";
    pressed.disabled = true;
    button.querySelector("i")?.classList.add("fa-spin");
    if (when) {
        when.textContent = wordsOf(root).readingFrom;
    }
    const uncover = coverWhileReading(part, wordsOf(root).readingSeriesAgain);
    void readOne(root, part, String(part.dataset.setOrderWish)).finally(() => {
        uncover();
        pressed.disabled = false;
        button.querySelector("i")?.classList.remove("fa-spin");
        if (when) {
            when.textContent = before;
        }
    });
}

/**
 * Look for New Orders: for each checked series of the shown page, or the one series of the dialog,
 * Tabularr fetches its orders from TMDB and TVDB again and asks the media server to refresh it. A job does it,
 * because each series asks TMDB, TVDB, and the media server, and its progress line shows in the dialog's status
 * as it goes.
 * When the job ends the dialog says what it did and reads those series from the server again.
 *
 * @param {HTMLElement} button
 */
async function lookForNewOrders(button) {
    const root = dialog();
    if (!root) {
        return;
    }
    // Among the episodes of one series the button looks for that series' orders.
    const detail = stepOf(root) === "detail" ? detailPart(root) : null;
    const several = parts(root).length > 1 && detail === null;
    const chosenParts = detail ? [detail] : several ? shownParts(root).filter(isChosen) : parts(root);
    if (chosenParts.length === 0) {
        say(root, "Check a series on this page first, and Tabularr looks for new orders of the checked series.", {tone: "warning"});
        return;
    }
    /** @type {HTMLButtonElement} */ (button).disabled = true;
    say(root, "Looking for new orders of " + countText(chosenParts.length, "series", "series") + "…", {busy: true});
    const response = await requestJson("/ui/set-episode-order/new-orders", {json: {
        connection: root.dataset.setOrderConnection,
        titles: chosenParts.map((part) => String(part.dataset.setOrderSeries)),
    }});
    if (dialog() !== root) {
        return;
    }
    const jobId = String(response.data?.data?.job_id ?? "");
    if (!response.ok || jobId === "" || jobId === "0") {
        /** @type {HTMLButtonElement} */ (button).disabled = false;
        say(root, response.message || "Tabularr could not start looking for new orders.", {tone: "error"});
        return;
    }
    followJob(jobId, ({status, message}) => {
        if (dialog() !== root) {
            return;
        }
        /** @type {HTMLButtonElement} */ (button).disabled = false;
        for (const part of chosenParts) {
            forget(part);
            const row = detail ? listPartOf(root, part) : null;
            if (row) {
                forget(row);
            }
        }
        const tone = status === "completed" ? "" : status === "completed_with_errors" ? "warning" : "error";
        say(root, message || (status === "canceled" ? "Look for New Orders was canceled." : "Look for New Orders did not finish."), {tone});
        sync(root);
        const reading = several ? readPage(root) : readOne(root, chosenParts[0], String(chosenParts[0].dataset.setOrderWish));
        // The series drawn again push the closing line down, so it comes back into view once they are read.
        void reading.then(() => {
            if (dialog() === root) {
                root.querySelector("[data-set-order-status]")?.scrollIntoView?.({block: "nearest"});
            }
        });
    }, (line) => {
        if (dialog() === root) {
            say(root, line, {busy: true});
        }
    });
}

/**
 * The series whose watch history is saved and put back: those sent whose change can move it,
 * while Preserve Watch History is offered and checked.
 *
 * @param {HTMLElement} root @returns {string[]}
 */
function preserved(root) {
    const box = /** @type {HTMLInputElement|null} */ (root.querySelector("#set-episode-order-preserve"));
    const offered = root.querySelector("[data-set-order-preserve-box]");
    if (!box || !box.checked || !(offered instanceof HTMLElement) || offered.hidden) {
        return [];
    }
    return parts(root).filter((part) => isChosen(part) && needsPreserving(part)).map((part) => String(part.dataset.setOrderSeries));
}

/**
 * Shows Preserve Watch History while a series to send can have its marks moved, and the sentence
 * that watch history stays once every one is read and none can.
 *
 * @param {HTMLElement} root
 */
function syncPreserve(root) {
    const sent = parts(root).filter(isChosen);
    const offered = sent.some(needsPreserving);
    const box = root.querySelector("[data-set-order-preserve-box]");
    const untouched = root.querySelector("[data-set-order-untouched]");
    if (box instanceof HTMLElement) {
        box.hidden = !offered;
    }
    if (untouched instanceof HTMLElement) {
        untouched.hidden = offered || sent.length === 0;
    }
}

/** @param {boolean} dryRun @param {HTMLElement} button */
async function start(dryRun, button) {
    const root = dialog();
    const series = root ? chosen(root) : [];
    if (!root || series.length === 0) {
        return;
    }
    const preserve = preserved(root);
    const writes = root.querySelector("#set-episode-order-preserve")?.getAttribute("data-set-order-writes") === "1";
    const name = TASK_NAMES.get(String(root.dataset.setOrder)) ?? "Set Episode Order in Media Servers";
    /** @type {HTMLButtonElement} */ (button).disabled = true;
    const response = await requestJson("/ui/set-episode-order", {json: {
        connection: root.dataset.setOrderConnection,
        series,
        save_first: preserve.length > 0,
        put_back: preserve.length > 0 && writes,
        preserve,
        dry_run: dryRun,
    }});
    /** @type {HTMLButtonElement} */ (button).disabled = false;
    if (!response.ok) {
        say(root, response.message, {tone: "error"});
        return;
    }
    const jobId = String(response.data?.data?.job_id ?? "");
    const titles = new Set(series.map((pair) => pair.split("=")[0]));
    if (dryRun) {
        say(root, "The dry run is queued. Its result is in the task's log.", {busy: true});
    } else {
        runs.set(jobId, {titles, wish: openedFor, connection: String(root.dataset.setOrderConnection ?? "")});
        close();
        markRunning();
        toast.info(name + " is queued.");
    }
    followJob(jobId, ({status, message}) => {
        if (dryRun && dialog() === root) {
            say(root, message || "The dry run did not finish.", {tone: status === "failed" ? "error" : ""});
            return;
        }
        void ended(jobId, titles, status, message, name);
    });
}

/**
 * Makes the buttons of a run that ended ready again, says how it ended and where its series are
 * listed now, and has the counts follow and the Episode Matching cards of its series drawn again
 * in their places, or a view of Metadata Matches without such cards drawn again in place.
 *
 * @param {string} jobId @param {Set<string>} titles @param {string} status @param {string} message @param {string} name
 */
async function ended(jobId, titles, status, message, name) {
    runs.delete(jobId);
    markRunning();
    if (status === "completed") {
        const listed = await listedNow(titles);
        toast.success(listed === "" ? message : message + " " + listed);
    } else if (status === "canceled") {
        toast.info("The run was canceled.");
    } else {
        toast.error(message || name + " failed.");
    }
    document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true}));
    document.body.dispatchEvent(new CustomEvent(CARDS_EVENT, {bubbles: true, detail: {titleIds: [...titles]}}));
}

/** Closes the dialog and ends its reading. */
function close() {
    reading++;
    const button = document.querySelector("#" + MODAL + " .modal-footer [data-action='modal.remove']");
    if (button instanceof HTMLElement) {
        button.click();
    }
}

/**
 * The order picked in an order list, which is a combobox.
 *
 * @param {HTMLElement} element the list's host
 * @returns {string}
 */
function pickedValue(element) {
    const value = getComboboxFromElement(element)?.getValue();
    return typeof value === "string" ? value : "";
}

/**
 * Draws one series again for the order chosen in its list, under a cover with the busy spinner.
 * Among the episodes of one series opened from the list, the series' row is drawn again too.
 *
 * @param {HTMLElement} element
 */
function rowWish(element) {
    const root = dialog();
    const part = element.closest("[data-set-order-series]");
    const combo = getComboboxFromElement(element);
    const wish = pickedValue(element);
    if (root && part instanceof HTMLElement && wish !== "") {
        combo?.setDisabled(true);
        const uncover = coverWhileReading(part);
        void readOne(root, part, wish).finally(() => {
            uncover();
            combo?.setDisabled(false);
        });
        // An order tried among the episodes of one series is that series' new order in the list too.
        const row = part.closest("[data-set-order-detail]") ? listPartOf(root, part) : null;
        if (row) {
            void readOne(root, row, wish);
        }
    }
}

/**
 * @param {HTMLElement} root @param {Record<string, string>} [overrides] the dialog drawn again with these
 * @returns {Promise<void>}
 */
function reopen(root, overrides = {}) {
    return openEpisodeOrder({
        mode: root.dataset.setOrder,
        titles: String(root.dataset.setOrderTitles).split(",").filter((id) => id !== ""),
        group: root.dataset.setOrderGroup,
        connection: root.dataset.setOrderConnection,
        checked: parts(root).filter((part) => "setOrderChecked" in part.dataset).map((part) => String(part.dataset.setOrderSeries)),
        ...overrides,
    });
}

// A card, a panel, or a menu drawn again while a run goes on shows that run on its buttons too.
document.addEventListener("htmx:afterSettle", () => {
    if (runs.size > 0) {
        markRunning();
    }
});

registerActions({
    "set-episode-order.open-dialog": (button) => void openEpisodeOrder({
        mode: button.dataset.setOrderMode,
        titles: String(button.dataset.setOrderTitles ?? "").split(",").filter((id) => id !== ""),
        group: button.dataset.setOrderGroup,
        wish: button.dataset.setOrderWish,
        connection: button.dataset.setOrderConnection ?? "",
    }),
    "set-episode-order.opened": (root) => {
        takeOpening(root);
        // A dialog drawn again with series checked, as another order for every series draws it, keeps Choose Several on.
        if (picksOne(root) && parts(root).some((part) => "setOrderChecked" in part.dataset)) {
            pickSeveral(root, true);
        } else if (picksOne(root)) {
            showStep(root, stepOf(root));
        }
        sync(root);
        void readPage(root);
        if (refocus !== "") {
            const id = refocus;
            refocus = "";
            // The combo boxes of the redrawn dialog are built once it settles, after its mount.
            requestAnimationFrame(() => document.getElementById(id)?.focus());
        }
    },
    "set-episode-order.connection": (select) => {
        const root = dialog();
        if (root) {
            refocus = "set-episode-order-connection-input";
            void reopen(root, {connection: pickedValue(select), checked: []});
        }
    },
    // Another order for every series draws the dialog again, so the filters count what was kept of
    // each in that order, and the list stays under a cover with the busy spinner until it arrives.
    "set-episode-order.wish": (select) => {
        const root = dialog();
        if (root && pickedValue(select) !== "") {
            const uncover = coverWhileReading(root.querySelector("[data-set-order-table]"));
            void reopen(root, {wish: pickedValue(select)}).finally(uncover);
        }
    },
    "set-episode-order.row-wish": rowWish,
    "set-episode-order.series-wish": rowWish,
    "set-episode-order.checked": (box) => {
        const root = dialog();
        const part = box.closest("[data-set-order-series]");
        if (part instanceof HTMLElement && box instanceof HTMLInputElement) {
            part.toggleAttribute("data-set-order-checked", box.checked);
        }
        if (root) {
            sync(root);
        }
    },
    "set-episode-order.check-all": checkAll,
    "set-episode-order.pick-several": (box) => {
        const root = dialog();
        if (root && box instanceof HTMLInputElement) {
            pickSeveral(root, box.checked);
        }
    },
    "set-episode-order.filter": filterSeries,
    "set-episode-order.page": turnPage,
    "set-episode-order.read-again": () => void readAgain(),
    "set-episode-order.read-one": (button) => void readOneAgain(button),
    "set-episode-order.new-orders": (button) => void lookForNewOrders(button),
    "set-episode-order.fetch-orders": (button) => void fetchOtherOrders(button),
    "set-episode-order.episodes": filterEpisodes,
    "set-episode-order.choose-order": chooseOrder,
    "set-episode-order.library": showLibrary,
    "set-episode-order.open-series": openSeries,
    "set-episode-order.back": back,
    "set-episode-order.to-compare": backToCompare,
    "set-episode-order.review": (button) => void review(button),
    "set-episode-order.start": (button) => void start(false, button),
    "set-episode-order.dry-run": (button) => void start(true, button),
});
