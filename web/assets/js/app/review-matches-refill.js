/**
 * Metadata Matches draws the page a person is on again in place after a Hide or an Unhide took
 * rows off it, so the later rows move up into their place, and the heading's count and
 * the pager follow. The answer of such an action swaps nothing and raises the body event
 * `review-matches-refill`, and the page is fetched again from the address that draws it without
 * moving the address bar, which `#review-matches-params` holds in `data-refill-url`. The server
 * draws the page before it when the page is now past the last, and the address bar then takes that
 * page's address, `data-page-url`, in place of the one it had, so Back still leaves the view.
 *
 * The answer patches the box in place through `app/live-morph` rather than replacing it, so only
 * the rows that left and the rows that come up from below change. Each row pairs by its
 * `data-morph-key`, or a card by its id, and a row that stays is left exactly as it was, with its
 * open Details and a card still open on an order. The card the action was sent from stands where
 * it stood on the screen after the page is drawn again, and when it left the list, the card that
 * took its place in the list stands there, so the box that scrolls the page, the app's layout rather
 * than the window, never jumps, not even to the top. `holdPlace` keeps that place for every redraw
 * of this page: a refill, a card drawn again, a decided card leaving on a live update, and any other
 * swap inside the page. A redraw nobody acted on, such as a card drawn again when a task ends,
 * keeps the first card on the screen where it stood instead, so a card above the screen that comes
 * back taller never moves what the person reads. A swap inside the page notes the place before
 * anything of it changes, even before `app/live-morph` patches a card, and every swap that is under
 * way at the same time shares that one note, so the swaps agree and the last to settle leaves the
 * page where the person left it. When the element that held the focus left
 * with its row, the focus moves to the same button of the next row, or of the row before where no
 * row follows, so a person who hides one row after another stays in the list.
 *
 * The page the refill fetches holds the heading `#review-matches-head` with its count, so the
 * heading's own request on the count event of the same action is canceled, and so is the one on
 * the live update of that action, which names the title of the row the action was sent from. Each
 * Hide or Unhide then reads the page once, and a count event of any other change still
 * draws the heading again.
 *
 * A decision made in another tab names the titles it took off their views in its live update,
 * and the card of each such title leaves this page, so a card that is already decided never waits
 * here for a second Confirm. A card of Media Server: No Match stays, because a decision of Title
 * Matching does not change what a media server shows. The tab that decided puts a line saying what
 * happened in place of the card, which names no title, so that line stays. The live update can
 * reach that tab before the answer does, so the card a decision is sent from stays until its
 * answer replaces it.
 *
 * A card also names each run that renames files of its series or writes its `.plexmatch` file, in a
 * line the server draws from the run's own record and marks with `data-card-run`, the run's ID. The
 * card is drawn again when that run ends, and the end of any other run leaves it alone. A live update
 * with a `runId` says that a run was started on the series, so an open card in another tab gets the
 * line too. After a rename, a server's cell says Updating until Tabularr has read that server again
 * and is marked `data-reads-waiting`, and the live update of those reads, with `serverReads`, draws
 * only the cards that hold the mark. Both kinds of card are drawn once more when live updates open,
 * because an end that came before that reached no page. The Order tab of a series, which draws the
 * same table on the series' own page, holds the same marks and is drawn again the same way.
 *
 * An Episode Matching card never leaves the page because of what was done on it: a run of Set
 * Episode Order in Plex names the series it set with `redraw`, and a card whose episode order is
 * still being fetched or set in Plex marks its spinner with `data-order-waiting`, and each such
 * card is drawn again in its own place when the run ends or a task ends, the body event
 * `task-run-ended` that app/mercure raises, open on the order it was open on, which its `hx-vals`
 * holds as `card_order`. In the tab that started the run, the dialog draws the card of each series
 * the run set once when it says the run ended, so the run's live update and its task's end leave
 * that card alone, and the card is fetched once, except where the server is still applying the order,
 * which the run's live update says with `applying`, and every tab draws that card into Updating while
 * the run reads the series again. The card is a live region, so the answer patches it in place and the
 * element that held the focus stays. The first card on the screen keeps its place, and a card moves
 * to the view it now belongs to only when the list is loaded again.
 * Until then it says where its series now belongs, from the group of its view, which its `hx-vals`
 * holds as `view_group`. A view with no Episode Matching card, such as the files under Hidden, is
 * drawn again in place instead.
 *
 * Nothing remembers the order a card was open on, so every load of the list draws each card
 * closed. A browser that shows the page again from its back-forward cache shows it as it was left,
 * so on that `pageshow` each open card is drawn again closed.
 */

import {patchLiveRegion} from "app/live-morph";

/** The body event that draws the Episode Matching cards of the titles it names again in place, which Set Episode Order in Media Servers raises when its run ends. */
export const CARDS_EVENT = "episode-order-cards-redraw";

/** The body event a Hide or an Unhide that took rows off the page raises. */
export const REFILL_EVENT = "review-matches-refill";

/**
 * The body event Set Episode Order in Media Servers raises in its own tab when it queues a run,
 * naming the series the run sets. The dialog raises {@link CARDS_EVENT} for them when the run ends.
 */
export const RUN_STARTED_EVENT = "episode-order-run-started";

/**
 * How many runs this tab started that set each series and whose end the dialog has not said yet,
 * by title ID. The card of such a series is drawn once, when the dialog says the run ended, so the
 * run's live update and the end of its task draw nothing of it, and each card is fetched once.
 *
 * @type {Map<string, number>}
 */
const drawnAtRunEnd = new Map();

/**
 * @param {Array<number|string>} titleIds
 * @param {number} step 1 when a run starts, -1 when it ends.
 */
function countRuns(titleIds, step) {
    for (const key of titleIds.map((id) => String(Number(id)))) {
        const runs = (drawnAtRunEnd.get(key) ?? 0) + step;
        if (runs > 0) {
            drawnAtRunEnd.set(key, runs);
        } else {
            drawnAtRunEnd.delete(key);
        }
    }
}

/**
 * @param {Array<number|string>} titleIds
 * @returns {Array<number|string>} The titles whose card no run of this tab draws at its end.
 */
function notDrawnAtRunEnd(titleIds) {
    return titleIds.filter((id) => !drawnAtRunEnd.has(String(Number(id))));
}

/**
 * @typedef {{ajax: (verb: string, url: string, options: object) => Promise<void>}} HtmxAjax
 */

/**
 * The title rows and cards of the page, which a patch leaves exactly as they are where they stay.
 * A series of the files under Hidden is patched instead, because an Unhide takes one file row out of it.
 */
const KEPT_ROW = "[data-match-target]";

/** A row the focus can move between: one with a key, or a card with an id. */
const KEYED_ROW = "[data-morph-key], [data-match-target][id]";

/**
 * @param {Element} row
 * @returns {string} The key a row pairs by, as `app/dom-morph` pairs it.
 */
function keyOf(row) {
    return row.getAttribute("data-morph-key") || (row.id !== "" ? "#" + row.id : "");
}

/**
 * Each keyed row that holds an element, the innermost first, with the keys of the rows after and
 * before it, nearest first, so the focus can move on when the row leaves: to another file of the
 * same series first, and to another series when the whole series left.
 *
 * @param {Element|null} element
 * @param {HTMLElement} box
 * @returns {Array<{after: string[], before: string[]}>}
 */
function rowsAround(element, box) {
    const around = [];
    let row = element instanceof Element && box.contains(element) ? element.closest(KEYED_ROW) : null;
    while (row !== null && box.contains(row)) {
        const siblings = Array.from(row.parentElement?.children ?? []).filter((one) => keyOf(one) !== "");
        const at = siblings.indexOf(row);
        around.push({after: siblings.slice(at + 1).map(keyOf), before: siblings.slice(0, at).reverse().map(keyOf)});
        row = row.parentElement?.closest(KEYED_ROW) ?? null;
    }
    return around;
}

/**
 * The live row of a key, as {@see keyOf} names it.
 *
 * @param {HTMLElement} box
 * @param {string} key
 * @returns {Element|null}
 */
function rowByKey(box, key) {
    return key.startsWith("#") ? document.getElementById(key.slice(1)) : box.querySelector(`[data-morph-key="${CSS.escape(key)}"]`);
}

/**
 * Moves the focus to the same button in the row nearest the one that left, the next row first.
 *
 * @param {HTMLElement} box
 * @param {Array<{after: string[], before: string[]}>} around
 * @param {Element} left The element that held the focus.
 */
function focusNearest(box, around, left) {
    const action = left.getAttribute("data-row-action");
    for (const key of around.flatMap((level) => [...level.after, ...level.before])) {
        const row = rowByKey(box, key);
        if (row === null || !box.contains(row)) {
            continue;
        }
        const same = action !== null ? row.querySelector(`[data-row-action="${CSS.escape(action)}"]`) : null;
        const target = same ?? row.querySelector("button:not([disabled]), a[href]");
        if (target instanceof HTMLElement) {
            target.focus({preventScroll: true});
            return;
        }
    }
}

/**
 * Patches the page box to match the page the server drew, leaving every row that stays as it is.
 * A response the patch cannot take, such as one with out-of-band parts, replaces the box's inside.
 *
 * @param {HTMLElement} box
 * @param {string} html
 */
export function patchPage(box, html) {
    const focused = document.activeElement;
    const around = rowsAround(focused, box);
    if (!patchLiveRegion(box, html, "", {keep: KEPT_ROW})) {
        box.innerHTML = html;
        /** @type {{htmx?: {process: (element: Element) => void}}} */ (/** @type {unknown} */ (window)).htmx?.process(box);
    }
    if (around.length > 0 && focused instanceof Element && !focused.isConnected) {
        focusNearest(box, around, focused);
    }
}

/**
 * @param {string} name The data attribute's name in camel case.
 * @returns {string} The value `#review-matches-params` holds, or '' when no view of the page is shown.
 */
function param(name) {
    const params = document.getElementById("review-matches-params");
    return params instanceof HTMLElement ? params.dataset[name] ?? "" : "";
}

/**
 * The nearest box around an element that scrolls, or the document's own scroller when none does.
 *
 * @param {HTMLElement} element
 * @returns {Element}
 */
export function scrollerOf(element) {
    for (let node = element.parentElement; node !== null; node = node.parentElement) {
        if (/(auto|scroll)/.test(getComputedStyle(node).overflowY)) {
            return node;
        }
    }
    return document.scrollingElement ?? document.documentElement;
}

/**
 * The top of the box that scrolls the page on the screen, 0 for the document's own scroller.
 *
 * @param {Element} scroller
 * @returns {number}
 */
function screenTopOf(scroller) {
    return scroller === document.scrollingElement || scroller === document.documentElement ? 0 : scroller.getBoundingClientRect().top;
}

/**
 * The key a card of the page keeps across a redraw: its id, its morph key, or its title.
 *
 * @param {Element} card
 * @returns {string}
 */
function cardKeyOf(card) {
    return keyOf(card) || "title-" + (card.getAttribute("data-match-title") ?? "");
}

/**
 * Notes where a card of the page stands on the screen, and answers the step that puts the page
 * back so it stands there again after a redraw, whatever the redraw did to the scroll. The step
 * measures the card again each time it runs, so running it more than once puts the page in the
 * same place. The card is the one an action was sent from, or the first card the screen shows where
 * nobody acted on one.
 * When that card left the list, the card that took its place in the list stands there instead, and
 * a page that has no card left keeps the scroll it had.
 *
 * @param {HTMLElement} box The page's box, `#review-matches`.
 * @param {Element|null} [acted] An element of the card the action was sent from.
 * @returns {() => void}
 */
export function holdPlace(box, acted = null) {
    const scroller = scrollerOf(box);
    const top = scroller.scrollTop;
    const cards = [...box.querySelectorAll(KEPT_ROW)];
    const actedCard = acted instanceof Element ? acted.closest(KEPT_ROW) : null;
    const anchor = actedCard !== null && box.contains(actedCard)
        ? actedCard
        : cards.find((card) => card.getBoundingClientRect().bottom > screenTopOf(scroller)) ?? null;
    if (anchor === null) {
        return () => {
            if (scroller.scrollTop !== top) {
                scroller.scrollTop = top;
            }
        };
    }
    const index = cards.indexOf(anchor);
    const key = cardKeyOf(anchor);
    const offset = anchor.getBoundingClientRect().top - screenTopOf(scroller);
    return () => {
        const now = [...box.querySelectorAll(KEPT_ROW)];
        const same = now.find((card) => cardKeyOf(card) === key) ?? now[Math.min(index, now.length - 1)] ?? null;
        if (same === null) {
            scroller.scrollTop = top;
            return;
        }
        const moved = same.getBoundingClientRect().top - screenTopOf(scroller) - offset;
        if (moved !== 0) {
            scroller.scrollTop += moved;
        }
    };
}

/**
 * Fetches the page shown again into its box, holding the card acted on, or the first card on the
 * screen, where it stood.
 *
 * @param {HtmxAjax} htmx
 * @param {Element|null} [acted] An element of the card the action that took rows off was sent from.
 * @returns {Promise<void>|null} The redraw, or null when there is no page to draw.
 */
export function refillPage(htmx, acted = null) {
    const url = param("refillUrl");
    const box = document.getElementById("review-matches");
    if (url === "" || !(box instanceof HTMLElement)) {
        return null;
    }
    const restore = holdPlace(box, acted);
    const handler = (/** @type {Element} */ _target, /** @type {{xhr: {status: number, responseText: string}}} */ info) => {
        if (info.xhr.status >= 200 && info.xhr.status < 300) {
            patchPage(box, info.xhr.responseText);
        }
    };
    return Promise.resolve(htmx.ajax("GET", url, {target: box, swap: "none", source: box, handler})).then(() => {
        const address = param("pageUrl");
        if (address !== "" && address !== window.location.pathname + window.location.search) {
            history.replaceState(history.state, "", address);
        }
        restore();
    });
}

/**
 * A value an Episode Matching card's `hx-vals` holds: `card_order`, the order it is open on, or
 * `view_group`, the group of the view it stands in, or ''.
 *
 * @param {HTMLElement} card
 * @param {"card_order"|"view_group"} name
 * @returns {string}
 */
function cardValOf(card, name) {
    try {
        const vals = JSON.parse(card.getAttribute("hx-vals") || "{}");
        return typeof vals[name] === "string" ? vals[name] : "";
    } catch {
        return "";
    }
}

/**
 * The order an Episode Matching card is open on, which its `hx-vals` holds as `card_order`, or ''.
 *
 * @param {HTMLElement} card
 * @returns {string}
 */
function cardOrderOf(card) {
    return cardValOf(card, "card_order");
}

/**
 * Draws an Episode Matching card again in its own place, open on the order it was open on. The card
 * carries the group of its view, so the card drawn again says where its series moved. The card is a
 * live region (`data-live-morph`), so the answer patches it rather than replacing it, and the
 * element that held the focus, its open panels, and what a script filled in stay as they were.
 * Nobody acted on the card, because a task's end, a live update, or the back-forward cache draws
 * it again, so the swap is sent from the card itself, and the hook every swap inside the page
 * passes through keeps the first card on the screen where it stood.
 *
 * @param {HtmxAjax} htmx
 * @param {HTMLElement} card
 * @returns {Promise<void>}
 */
export function redrawCard(htmx, card) {
    const id = Number(card.dataset.matchTitle);
    // htmx adds the card's hx-vals, the order it is open on and the group of its view, to a request sent from the card, so the URL carries neither.
    return Promise.resolve(htmx.ajax("GET", `/partials/title/${id}/episode-order-card`, {target: card, swap: "outerHTML show:none", source: card}));
}

/**
 * Draws every open Episode Matching card on the page again closed.
 *
 * @param {HtmxAjax} htmx
 */
export function closeOpenCards(htmx) {
    for (const card of episodeCards()) {
        if (cardOrderOf(card) !== "") {
            card.setAttribute("hx-vals", JSON.stringify({card_order: "", view_group: cardValOf(card, "view_group")}));
            void redrawCard(htmx, card);
        }
    }
}

/**
 * The Episode Matching cards on the page, of the titles given or of every title.
 *
 * @param {Array<number|string>|null} titleIds
 * @returns {HTMLElement[]}
 */
function episodeCards(titleIds = null) {
    const box = document.getElementById("review-matches");
    if (!(box instanceof HTMLElement)) {
        return [];
    }
    const wanted = titleIds === null ? null : new Set(titleIds.map((id) => String(Number(id))));
    return [...box.querySelectorAll("[data-episode-card][data-match-title]")].filter((card) => card instanceof HTMLElement && (wanted === null || wanted.has(card.dataset.matchTitle ?? "")));
}

/**
 * Draws the Episode Matching cards of these titles again in place, or the whole page in place on
 * a view that shows no such card.
 *
 * @param {HtmxAjax} htmx
 * @param {Array<number|string>} titleIds
 */
export function redrawTitles(htmx, titleIds) {
    const cards = episodeCards(titleIds);
    if (cards.length > 0) {
        redrawCards(htmx, cards);
    } else if (episodeCards().length === 0) {
        void refillPage(htmx);
    }
}

/**
 * Draws each of these cards again in its own place.
 *
 * @param {HtmxAjax} htmx
 * @param {HTMLElement[]} cards
 */
function redrawCards(htmx, cards) {
    for (const card of cards) {
        void redrawCard(htmx, card);
    }
}

/**
 * Draws again each Episode Matching card and each Order tab of these titles, or of every title, that
 * `follows` answers true for. An Order tab that draws itself again when any task ends, which its
 * `hx-trigger` says, is left to that.
 *
 * @param {HtmxAjax} htmx
 * @param {(element: HTMLElement) => boolean} follows
 * @param {Array<number|string>|null} [titleIds]
 */
function redrawFollowers(htmx, follows, titleIds = null) {
    const cards = episodeCards(notDrawnAtRunEnd(titleIds ?? episodeCards().map((card) => card.dataset.matchTitle ?? "")));
    redrawCards(htmx, cards.filter(follows));
    const wanted = titleIds === null ? null : new Set(titleIds.map((id) => String(Number(id))));
    for (const tab of document.querySelectorAll("[data-episode-orders-tab]:not([hx-trigger])")) {
        const id = tab instanceof HTMLElement ? tab.dataset.episodeOrdersTab ?? "" : "";
        if (tab instanceof HTMLElement && (wanted === null || wanted.has(id)) && follows(tab)) {
            void htmx.ajax("GET", `/partials/title/${Number(id)}/episode-orders`, {target: tab, swap: "outerHTML show:none", source: tab});
        }
    }
}

/**
 * The data attribute a card carries while a decision sent from it waits for its answer, as
 * `data-deciding`.
 */
const DECIDING = "deciding";

/**
 * The card of Metadata Matches an htmx request is sent from, or null for any other request.
 *
 * @param {Event} event An htmx request event, whose `detail.elt` is the element that sent it.
 * @returns {HTMLElement|null}
 */
function cardOf(event) {
    const source = event instanceof CustomEvent && event.detail ? event.detail.elt : null;
    const card = source instanceof Element ? source.closest("#review-matches [data-match-title]") : null;
    return card instanceof HTMLElement ? card : null;
}

/**
 * Whether a card stands on Media Server: No Match, whose group, which its `hx-vals` holds as
 * `view_group`, starts with `server-`.
 *
 * @param {Element} card
 * @returns {boolean}
 */
function isServerCard(card) {
    return card instanceof HTMLElement && cardValOf(card, "view_group").startsWith("server-");
}

/**
 * Takes away the cards of the titles a decision took off their views, except a card whose own
 * decision still waits for its answer, and a card of Media Server: No Match, whose view a decision
 * of Title Matching or an Undo under Set in Tabularr does not change.
 *
 * @param {Event} event The body event `provider-matches-changed`, whose live form names the titles.
 */
export function dropDecidedCards(event) {
    const detail = event instanceof CustomEvent ? event.detail : null;
    const titleIds = detail && Array.isArray(detail.titleIds) ? detail.titleIds : [];
    const box = document.getElementById("review-matches");
    if (titleIds.length > 0 && detail.redraw === true && (detail.serverReads === true || Number(detail.runId) > 0)) {
        const htmx = /** @type {{htmx?: HtmxAjax}} */ (/** @type {unknown} */ (window)).htmx;
        const mark = detail.serverReads === true ? "[data-reads-waiting]" : `[data-card-run="${Number(detail.runId)}"]`;
        // The end of the reads draws the cards that wait for them, and the start of a run the cards that do not name it yet.
        if (htmx) {
            redrawFollowers(htmx, (card) => (card.querySelector(mark) !== null) === (detail.serverReads === true), titleIds);
        }
        return;
    }
    if (titleIds.length === 0 || !(box instanceof HTMLElement)) {
        return;
    }
    if (detail.redraw === true) {
        const htmx = /** @type {{htmx?: HtmxAjax}} */ (/** @type {unknown} */ (window)).htmx;
        // A series whose server is still applying the order its run set is drawn in this tab too, so
        // its card says Updating while the run reads it, a minute at most before the run ends.
        const drawn = detail.applying === true ? titleIds : notDrawnAtRunEnd(titleIds);
        if (htmx && drawn.some((id) => box.querySelector(`[data-match-title="${Number(id)}"]`) !== null)) {
            redrawTitles(htmx, drawn);
        }
        return;
    }
    const restore = holdPlace(box);
    for (const id of titleIds) {
        for (const card of box.querySelectorAll(`[data-match-title="${Number(id)}"]`)) {
            if ((!(card instanceof HTMLElement) || card.dataset[DECIDING] === undefined) && !isServerCard(card)) {
                card.remove();
            }
        }
    }
    restore();
}

/**
 * How long a noted place stays shared with the swaps that start after it, in milliseconds. A swap
 * settles 20 ms after it starts, so a note this old belongs to a swap that never settled, such as
 * one a later listener canceled.
 */
const HELD_FOR_MS = 1000;

/**
 * The place the htmx answers swapped into the cards and rows of the page put back, and the targets
 * of the swaps under way, or null when no swap is. The first swap notes the place before anything
 * changes, and a swap that starts while another is under way shares that note, because measuring
 * again would take the change of the earlier swap for the person's own place. Each swap puts the
 * place back as soon as it is swapped in and again once it settles, so the page never shows the
 * jump, and the note is let go when the last swap settled.
 *
 * @type {{restore: () => void, targets: Set<Element>, since: number}|null}
 */
let held = null;

/**
 * Notes the place before a swap into a card or a row of the page, ahead of every other listener of
 * the swap, because `app/live-morph` patches a live region in its own capture listener on the
 * document, and the window hears the event first. The card is the one the person acted on when the
 * swap was sent from an element of it, such as its Set in Tabularr or its Undo, and the first card
 * on the screen otherwise, such as for a card drawn again by script, which sends the swap from the
 * card itself, or a part of a card that loads itself. A swap of the whole box, such as the other
 * half of the switch or another page, starts at its top as a new list does, and an answer that
 * swaps nothing, such as an error, is left alone.
 */
window.addEventListener("htmx:beforeSwap", (event) => {
    const detail = event instanceof CustomEvent ? event.detail : null;
    const target = detail?.target;
    const box = document.getElementById("review-matches");
    if (!(target instanceof Element) || !(box instanceof HTMLElement) || target === box || !box.contains(target) || detail.shouldSwap === false) {
        return;
    }
    if (held === null || held.targets.size === 0 || Date.now() - held.since > HELD_FOR_MS) {
        const acted = detail.elt instanceof Element && detail.elt !== target && box.contains(detail.elt) ? detail.elt : null;
        held = {restore: holdPlace(box, acted), targets: new Set(), since: Date.now()};
    }
    held.targets.add(target);
}, true);

/**
 * Puts the noted place back after a swap of the page, and once the swap settled, lets the note go
 * when no other swap is under way.
 *
 * @param {Event} event `htmx:afterSwap` or `htmx:afterSettle`, whose `detail.target` is the swap's target.
 * @param {boolean} settled Whether the swap settled, which is the last step of a swap.
 */
function putPlaceBack(event, settled) {
    const target = event instanceof CustomEvent ? event.detail?.target : null;
    if (held === null || !(target instanceof Element) || !held.targets.has(target)) {
        return;
    }
    const note = held;
    if (settled) {
        note.targets.delete(target);
        if (note.targets.size === 0) {
            held = null;
        }
    }
    note.restore();
}

document.addEventListener("htmx:afterSwap", (event) => putPlaceBack(event, false));
document.addEventListener("htmx:afterSettle", (event) => putPlaceBack(event, true));

document.addEventListener("provider-matches-changed", dropDecidedCards);
document.addEventListener("htmx:beforeRequest", (event) => {
    const card = cardOf(event);
    if (card !== null) {
        card.dataset[DECIDING] = "";
    }
});
// A request that failed swaps nothing in, so its card is an ordinary card again.
document.addEventListener("htmx:afterRequest", (event) => {
    const card = cardOf(event);
    if (card !== null && event instanceof CustomEvent && event.detail.failed) {
        delete card.dataset[DECIDING];
    }
});

// A card that waits for an order to be fetched or set is drawn again in its place once a task
// ends, a card that names a run once that run ends, and a row of Set by You that waits draws its
// page again.
document.addEventListener("task-run-ended", (event) => {
    const jobId = Number(event instanceof CustomEvent ? event.detail?.jobId : 0) || 0;
    const htmx = /** @type {{htmx?: HtmxAjax}} */ (/** @type {unknown} */ (window)).htmx;
    if (!htmx) {
        return;
    }
    const waits = (/** @type {HTMLElement} */ card) => card.querySelector(`[data-order-waiting], [data-card-run="${jobId}"]`) !== null;
    redrawFollowers(htmx, waits);
    if (!episodeCards(notDrawnAtRunEnd(episodeCards().map((card) => card.dataset.matchTitle ?? ""))).some(waits) && document.querySelector("#review-matches [data-order-waiting]") !== null) {
        void refillPage(htmx);
    }
});

// A run or a read that ended before this page was live, or while the connection was down, told it nothing.
document.addEventListener("live-updates-opened", () => {
    const htmx = /** @type {{htmx?: HtmxAjax}} */ (/** @type {unknown} */ (window)).htmx;
    if (htmx) {
        redrawFollowers(htmx, (card) => card.querySelector("[data-card-run], [data-reads-waiting]") !== null);
    }
});

document.addEventListener(RUN_STARTED_EVENT, (event) => {
    countRuns(event instanceof CustomEvent && Array.isArray(event.detail?.titleIds) ? event.detail.titleIds : [], 1);
});

document.addEventListener(CARDS_EVENT, (event) => {
    const htmx = /** @type {{htmx?: HtmxAjax}} */ (/** @type {unknown} */ (window)).htmx;
    const titleIds = event instanceof CustomEvent && Array.isArray(event.detail?.titleIds) ? event.detail.titleIds : [];
    countRuns(titleIds, -1);
    if (htmx) {
        redrawTitles(htmx, titleIds);
    }
});

window.addEventListener("pageshow", (event) => {
    const htmx = /** @type {{htmx?: HtmxAjax}} */ (/** @type {unknown} */ (window)).htmx;
    if (htmx && event instanceof PageTransitionEvent && event.persisted) {
        closeOpenCards(htmx);
    }
});

/** The heading of a view, which draws its count again on the count events of Metadata Matches. */
const HEAD = "review-matches-head";

/** The count event a decision raises, in its answer and in its live update. */
const CHANGED_EVENT = "provider-matches-changed";

/**
 * How long after a refill the heading still takes a count event as the refill's own, in
 * milliseconds. The answer's event comes at once and the live update a moment later, so a count
 * event this late belongs to another change.
 */
const CARRIED_FOR_MS = 5000;

/**
 * What the last refill carries to the heading: the count event of its own answer, which names no
 * title, and the titles of the row it was sent from, which the live update of the same change
 * names. Null where no refill is that recent.
 *
 * @type {{plain: boolean, titles: Set<string>, until: number}|null}
 */
let carried = null;

/**
 * Whether the heading's request on a count event is one the refill already carries, and if so
 * marks that event as taken, so each Hide or Unhide reads the page once. A count event
 * that names a title the refill's row is not, or one with no refill before it, still draws the
 * heading again.
 *
 * @param {Event} event The htmx event `htmx:confirm`.
 * @returns {boolean}
 */
export function carriedByRefill(event) {
    const detail = event instanceof CustomEvent ? event.detail : null;
    const source = detail?.elt;
    const trigger = detail?.triggeringEvent;
    if (carried === null || !(source instanceof Element) || source.id !== HEAD || !(trigger instanceof Event) || trigger.type !== CHANGED_EVENT) {
        return false;
    }
    if (Date.now() > carried.until) {
        carried = null;
        return false;
    }
    const named = trigger instanceof CustomEvent && Array.isArray(trigger.detail?.titleIds) ? trigger.detail.titleIds.map((id) => String(Number(id))) : [];
    const taken = named.length === 0 ? carried.plain : named.every((id) => carried?.titles.has(id));
    if (taken) {
        carried.plain = false;
        named.forEach((id) => carried?.titles.delete(id));
    }
    return taken;
}

document.addEventListener("htmx:confirm", (event) => {
    if (carriedByRefill(event)) {
        event.preventDefault();
    }
});

document.addEventListener(REFILL_EVENT, (event) => {
    const htmx = /** @type {{htmx?: HtmxAjax}} */ (/** @type {unknown} */ (window)).htmx;
    const row = event.target instanceof Element ? event.target.closest("[data-match-title]") : null;
    const title = row instanceof HTMLElement ? row.dataset.matchTitle ?? "" : "";
    carried = {plain: true, titles: new Set(title === "" ? [] : [String(Number(title))]), until: Date.now() + CARRIED_FOR_MS};
    if (htmx) {
        void refillPage(htmx, event.target instanceof Element ? event.target : null);
    }
});
