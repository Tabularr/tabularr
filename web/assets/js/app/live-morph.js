/**
 * Patches an HTMX live region in place, so a refresh changes only the nodes whose markup changed.
 *
 * A region opts in with `data-live-morph`. A swap into it is answered by `app/dom-morph` rather
 * than by replacing the region, so a refresh that a task's start, end, or progress tick causes
 * redraws nothing it leaves the same. The region's own `hx-select` picks from the response as
 * HTMX would. A pick whose one element carries the region's own id is the region again, an
 * `outerHTML` answer, and patches the region itself, and any other pick patches its children.
 * Each `hx-select-oob` part patches the element of its id, and so does each `hx-swap-oob` part
 * the answer carries, such as the top bar's health badge or a page's header line: one marked
 * `true` or `outerHTML` patches the element itself, and one marked `innerHTML` patches its
 * children. A part whose element has another tag replaces it, as HTMX would. An answer for any
 * other target that carries a live region out of band, as a dialog that opens over a page can,
 * has that part patched into the region the same way, and HTMX swaps the rest.
 *
 * An error, a refused swap, and an out-of-band part with no element to patch or a swap style
 * this does not patch, such as `beforeend`, are left to HTMX, which then swaps as before.
 *
 * A patch that takes the control holding the focus, such as the row a Delete removed, moves the
 * focus to that control's nearest neighbor in its list, as `app/focus-place` finds it, rather
 * than letting it fall to the page.
 *
 * A combobox is built by script, so its rendered markup holds only its configuration. It keeps
 * its built inside while its configuration is unchanged, and is replaced whole when it changed.
 * An element marked `data-script-filled`, whose inside a fetch of its own fills, is kept the same way.
 * `app/combobox` closes only a menu whose combobox a patch removed.
 *
 * A list whose container carries `data-combo-sent` keeps itself when its value alone changed, so
 * the focus, an open menu, and a search typed in it stay. The attribute holds the value the request
 * sent for the list, and the answer's value is taken only while the list still holds that value,
 * because a person may have chosen again since, and the request of that choice brings its own answer.
 *
 * A part of a region that scrolls carries `data-holds-place` where a patch must not move what the
 * person looks at: the row that holds the focus stays at its place on the screen, or the first row
 * in view where the focus is elsewhere, also when a row above it grows.
 *
 * HTMX then swaps nothing, and its `htmx:afterSwap` and `htmx:afterSettle` still run on the
 * region, so the scripts that build comboboxes or resync checkboxes after a swap still run. The
 * patch runs in the capture phase, before any `htmx:beforeSwap` listener on the body.
 */

import {MORPH_SAME_ATTRIBUTE, morphChildren, morphElement} from "app/dom-morph";
import {firstControl, markPlace, neighborOf} from "app/focus-place";
import {getComboboxFromElement, followConfigAtRest} from "app/combobox";

/** The attribute a live region carries to be patched rather than replaced. */
export const LIVE_MORPH_ATTRIBUTE = "data-live-morph";

/**
 * The event a live region receives when an answer that drew only some of its rows stood in for a
 * row the region does not hold, so the region reads all of it again, which it names in its
 * `hx-trigger`.
 */
export const LIVE_MORPH_INCOMPLETE_EVENT = "live-morph-incomplete";

/**
 * Elements a script builds or fills the inside of. A `data-script-filled` element holds what a
 * fetch of its own brought, such as a Staged Files row's Changes panel, which the rendered markup
 * holds only a placeholder for.
 */
const MORPH_OPTIONS = {opaque: "[data-combo], [data-combo-ref], [data-sched-combo], [data-script-filled]", follow: followValue};

/** The attribute that names the value the request sent for a list, which lets the list outlive the answer. */
const SENT_ATTRIBUTE = "data-combo-sent";

/**
 * A combobox's rendered configuration without its value, '' for one that cannot be read.
 *
 * @param {Element} element
 * @returns {{value: string, rest: string}}
 */
function configOf(element) {
    try {
        const {value = "", ...rest} = JSON.parse(element.getAttribute("data-combo") || "");
        return {value: String(value), rest: JSON.stringify(rest)};
    } catch {
        return {value: "", rest: ""};
    }
}

/**
 * Takes the answer's value into a live list whose configuration is otherwise the same, see
 * `data-combo-sent` above.
 *
 * @param {Element} current the live container
 * @param {Element} next the rendered one
 * @returns {boolean} false when the container is to be replaced
 */
function followValue(current, next) {
    if (!next.hasAttribute(SENT_ATTRIBUTE) || !current.hasAttribute(SENT_ATTRIBUTE)) {
        return false;
    }
    const combo = getComboboxFromElement(current);
    const before = configOf(current);
    const after = configOf(next);
    if (before.rest === "" || before.rest !== after.rest) {
        return false;
    }
    for (const name of ["data-combo", SENT_ATTRIBUTE]) {
        current.setAttribute(name, next.getAttribute(name) ?? "");
    }
    // A combobox at rest holds the value it was drawn with, because a choice in it builds it.
    if (combo === null) {
        return followConfigAtRest(current);
    }
    if (combo.getValue() === next.getAttribute(SENT_ATTRIBUTE)) {
        combo.setValue(after.value, true);
    }
    return true;
}

/**
 * Notes, for each `data-holds-place` box of a region, where one of its rows stands on the screen,
 * and answers the step that puts it back there after the patch. A row that was wholly in view stays
 * wholly in view, as where a question that appears under the list makes the list shorter.
 *
 * @param {Element} region
 * @returns {() => void}
 */
function holdPlaces(region) {
    const steps = Array.from(region.querySelectorAll("[data-holds-place]")).map((box) => {
        const view = box.getBoundingClientRect();
        const rows = Array.from(box.children);
        const inView = (/** @type {Element} */ row) => row.getBoundingClientRect().bottom > view.top && row.getBoundingClientRect().top < view.bottom;
        const focused = rows.find((row) => row.contains(document.activeElement));
        const row = focused !== undefined && inView(focused) ? focused : rows.find(inView);
        if (row === undefined) {
            return () => {};
        }
        const at = row.getBoundingClientRect();
        const offset = at.top - view.top;
        const whole = at.top >= view.top && at.bottom <= view.bottom;
        return () => {
            if (!row.isConnected) {
                return;
            }
            box.scrollTop += row.getBoundingClientRect().top - box.getBoundingClientRect().top - offset;
            const below = row.getBoundingClientRect().bottom - box.getBoundingClientRect().bottom;
            if (whole && below > 0) {
                box.scrollTop += below;
            }
        };
    });
    return () => steps.forEach((step) => step());
}

/**
 * @typedef {{target?: EventTarget|null, serverResponse?: string, shouldSwap?: boolean, isError?: boolean, selectOverride?: string, swapOverride?: string, liveMorphed?: boolean}} SwapDetail
 */

/**
 * The `hx-select-oob` parts of a response paired with the live elements they patch, or null
 * when one cannot be patched.
 *
 * @param {DocumentFragment} fragment
 * @param {string} selectOob the region's `hx-select-oob`
 * @returns {Array<[Element, Element]>|null}
 */
function outOfBandPairs(fragment, selectOob) {
    /** @type {Array<[Element, Element]>} */
    const pairs = [];
    for (const raw of selectOob.split(",")) {
        const selector = raw.trim();
        if (selector === "") {
            continue;
        }
        if (/:[a-zA-Z]+$/.test(selector) && !selector.endsWith(":outerHTML")) {
            return null;
        }
        const part = fragment.querySelector(selector.replace(/:outerHTML$/, ""));
        if (part === null) {
            continue;
        }
        const live = part.id !== "" ? document.getElementById(part.id) : null;
        if (live === null) {
            return null;
        }
        pairs.push([live, part]);
    }
    return pairs;
}

/**
 * The `hx-swap-oob` parts of a response paired with the live elements they patch and how, or
 * null when one cannot be patched. A part that is the region itself, marked because the same view
 * draws it out of band into other answers, is the region's own content and stays in place.
 *
 * @param {DocumentFragment} fragment
 * @param {Element} target the live region
 * @returns {Array<{live: Element, part: Element, inner: boolean}>|null}
 */
function swapOutOfBandParts(fragment, target) {
    /** @type {Array<{live: Element, part: Element, inner: boolean}>} */
    const parts = [];
    for (const part of Array.from(fragment.querySelectorAll("[hx-swap-oob]"))) {
        const style = (part.getAttribute("hx-swap-oob") || "").trim();
        if (!["true", "outerHTML", "innerHTML"].includes(style) || part.id === "") {
            return null;
        }
        const live = document.getElementById(part.id);
        if (live === null) {
            return null;
        }
        if (live === target) {
            part.removeAttribute("hx-swap-oob");
            continue;
        }
        parts.push({live, part, inner: style === "innerHTML"});
    }
    return parts;
}

/**
 * Patches one `hx-swap-oob` part into its live element.
 *
 * @param {{live: Element, part: Element, inner: boolean}} pair
 * @param {object} [options] the morph's options, the region's own when the part rides with its refresh
 */
function patchSwapOutOfBand({live, part, inner}, options = MORPH_OPTIONS) {
    part.removeAttribute("hx-swap-oob");
    if (inner) {
        /** @type {Element[]} */
        const changed = [];
        morphChildren(live, part, {...options, changed});
        processChanged(changed);
        return;
    }
    if (live.tagName !== part.tagName) {
        live.replaceWith(part);
        window.htmx?.process(part);
        return;
    }
    morphElement(live, part, options);
    window.htmx?.process(live);
}

/**
 * Patches `target` to match `html`, the markup a swap into it brought.
 *
 * @param {Element} target the live region
 * @param {string} html the response markup
 * @param {string} [select] the selector that picks the region's content from the response, as `hx-select` does
 * @param {{keep?: string}} [extra] what the patch also leaves as it is, as `app/dom-morph`'s `keep` says
 * @returns {boolean} whether the region was patched, false when the response is left to HTMX
 */
export function patchLiveRegion(target, html, select = "", extra = {}) {
    const options = {...MORPH_OPTIONS, ...extra};
    const template = document.createElement("template");
    template.innerHTML = html;
    const fragment = template.content;
    const swapped = swapOutOfBandParts(fragment, target);
    if (swapped === null) {
        return false;
    }
    swapped.forEach(({part}) => part.remove());
    const outOfBand = outOfBandPairs(fragment, target.getAttribute("hx-select-oob") || "");
    if (outOfBand === null) {
        return false;
    }
    outOfBand.forEach(([, part]) => part.remove());

    let content = fragment;
    if (select !== "") {
        content = document.createDocumentFragment();
        fragment.querySelectorAll(select).forEach((picked) => content.appendChild(picked));
    }
    const elements = Array.from(content.children);
    const textOutside = Array.from(content.childNodes).some((node) => node.nodeType === Node.TEXT_NODE && (node.textContent || "").trim() !== "");
    const self = elements.length === 1 && !textOutside && target.id !== "" && elements[0].id === target.id ? elements[0] : null;
    if (self !== null && self.tagName !== target.tagName) {
        return false;
    }

    const held = heldFocus([target, ...swapped.map(({live}) => live), ...outOfBand.map(([live]) => live)]);
    const putPlacesBack = holdPlaces(target);
    swapped.forEach((pair) => patchSwapOutOfBand(pair, options));
    outOfBand.forEach(([live, part]) => patchSwapOutOfBand({live, part, inner: false}, options));
    /** @type {string[]} */
    const missing = [];
    if (self === null) {
        /** @type {Element[]} */
        const changed = [];
        morphChildren(target, content, {...options, changed, missing});
        processChanged(changed);
    } else {
        // A patch writes every attribute of the response, so the opt-in rides along with it, and
        // HTMX reads the region again only when the answer changed its attributes.
        self.setAttribute(LIVE_MORPH_ATTRIBUTE, "");
        morphElement(target, self, {...options, missing});
        window.htmx?.process(target);
    }
    putPlacesBack();
    keepFocusNear(held);
    readWholeWhenIncomplete(target, missing);
    return true;
}

/**
 * Has the region read all of itself again when the answer stood in for a row it does not hold,
 * because the row's place stays empty until then. A stand-in inside a part the patch put in
 * whole, which no live row paired with, is taken out the same way.
 *
 * @param {Element} target the live region
 * @param {string[]} missing the keys of the stand-ins no live row answered
 */
function readWholeWhenIncomplete(target, missing) {
    const strays = Array.from(target.querySelectorAll(`[${MORPH_SAME_ATTRIBUTE}]`));
    strays.forEach((stray) => stray.remove());
    if (missing.length > 0 || strays.length > 0) {
        target.dispatchEvent(new CustomEvent(LIVE_MORPH_INCOMPLETE_EVENT));
    }
}

/**
 * Patches each `hx-swap-oob` part of an answer for another target into the live region its id
 * names, and returns the answer without those parts, for HTMX to swap the rest. An answer that
 * opens a dialog can carry a page's live region out of band, as turning on a Title Tags sync
 * carries the app cards, and the region is patched in place as a refresh into it would be.
 * The answer is returned unchanged when no part aims at a live region.
 *
 * @param {string} html the response markup
 * @returns {string}
 */
export function patchOutOfBandLiveRegions(html) {
    if (!html.includes("hx-swap-oob")) {
        return html;
    }
    const template = document.createElement("template");
    template.innerHTML = html;
    /** @type {Array<{live: Element, part: Element, inner: boolean}>} */
    const parts = [];
    for (const part of Array.from(template.content.querySelectorAll("[hx-swap-oob]"))) {
        const style = (part.getAttribute("hx-swap-oob") || "").trim();
        const live = part.id !== "" ? document.getElementById(part.id) : null;
        if (live === null || !live.hasAttribute(LIVE_MORPH_ATTRIBUTE) || !["true", "outerHTML", "innerHTML"].includes(style)) {
            continue;
        }
        parts.push({live, part, inner: style === "innerHTML"});
    }
    if (parts.length === 0) {
        return html;
    }
    const held = heldFocus(parts.map(({live}) => live));
    for (const pair of parts) {
        pair.part.remove();
        if (!pair.inner) {
            pair.part.setAttribute(LIVE_MORPH_ATTRIBUTE, "");
        }
        patchSwapOutOfBand(pair);
    }
    keepFocusNear(held);
    return template.innerHTML;
}

/**
 * The control that holds the focus before a patch, with its place in its list and the region
 * of `regions` it sits in.
 *
 * @typedef {{element: HTMLElement, place: import("app/focus-place").FocusPlace|null, region: Element|null}} HeldFocus
 * @param {Element[]} regions the elements the patch writes
 * @returns {HeldFocus|null}
 */
function heldFocus(regions) {
    const active = document.activeElement;
    if (!(active instanceof HTMLElement) || active === document.body) {
        return null;
    }
    return {element: active, place: markPlace(active), region: regions.find((region) => region.contains(active)) ?? null};
}

/**
 * Gives the focus to the nearest neighbor of the control that held it when the patch took that
 * control and the focus fell to the page, else to the first control of the region it sat in,
 * for a control that sat in no list, such as Edit Group in a Title Tags pane that now shows
 * another view.
 *
 * @param {HeldFocus|null} held
 */
function keepFocusNear(held) {
    if (held === null || held.element.isConnected) {
        return;
    }
    const active = document.activeElement;
    if (active !== null && active !== document.body && active.isConnected) {
        return;
    }
    const region = held.region;
    const next = neighborOf(held.place) ?? (region instanceof HTMLElement && region.isConnected ? firstControl(region) : null);
    next?.focus({preventScroll: true});
}

/**
 * Has HTMX read the `hx-*` attributes inside `region`, and never the region's own.
 *
 * HTMX reads an element again when any of its attributes changed, and the classes it puts on a
 * request's element during the swap count. Reading again forgets the element's request in
 * flight and every request `hx-sync` queued behind it, so the region is left alone.
 *
 * @param {Element} region
 */
export function processInside(region) {
    for (const child of Array.from(region.children)) {
        window.htmx?.process(child);
    }
}

/**
 * Has HTMX read the elements a patch put in or changed the attributes of, each once with what it
 * holds, and nothing the patch left as it was, because HTMX keeps what it read from an element
 * whose attributes stay the same. Reading every row of a 500-row list again after each patch took
 * 37 ms in Chrome, and the region itself is never among them, as {@see processInside} says why.
 *
 * @param {Element[]} changed what `app/dom-morph` wrote into its `changed` option
 */
function processChanged(changed) {
    const set = new Set(changed);
    for (const element of set) {
        // HTMX reads an element with all it holds, so one inside another of them is read with it.
        let inside = false;
        for (let parent = element.parentElement; parent !== null && !inside; parent = parent.parentElement) {
            inside = set.has(parent);
        }
        if (!inside && element.isConnected) {
            window.htmx?.process(element);
        }
    }
}

/**
 * Whether the element that sent the request asks HTMX to swap nothing, as a button inside a live
 * region that only queues a job does with `hx-swap="none"`. Its answer is not the region's, so the
 * region keeps its rows, and HTMX swaps nothing.
 *
 * @param {SwapDetail & {requestConfig?: {elt?: Element}, elt?: Element}} detail
 * @returns {boolean}
 */
function swapsNothing(detail) {
    if (detail.swapOverride) {
        return detail.swapOverride.trim().startsWith("none");
    }
    const sender = detail.requestConfig?.elt ?? detail.elt;
    const swap = sender instanceof Element ? sender.closest("[hx-swap]")?.getAttribute("hx-swap") ?? "" : "";

    return swap.trim().startsWith("none");
}

/**
 * The `htmx:beforeSwap` listener. A swap into an opted-in region is patched, and HTMX is told
 * to swap nothing. A swap into any other target has its out-of-band parts that aim at a live
 * region patched, and HTMX swaps the rest.
 *
 * @param {Event} event
 */
export function onLiveMorphBeforeSwap(event) {
    const detail = /** @type {SwapDetail} */ (/** @type {CustomEvent} */ (event).detail || {});
    const target = detail.target;
    if (!(target instanceof Element)) {
        return;
    }
    if (detail.shouldSwap === false || detail.isError === true || typeof detail.serverResponse !== "string") {
        return;
    }
    if (!target.hasAttribute(LIVE_MORPH_ATTRIBUTE)) {
        detail.serverResponse = patchOutOfBandLiveRegions(detail.serverResponse);
        return;
    }
    if (swapsNothing(detail)) {
        return;
    }
    const select = detail.selectOverride || target.getAttribute("hx-select") || "";
    if (!patchLiveRegion(target, detail.serverResponse, select)) {
        return;
    }
    detail.serverResponse = "";
    detail.swapOverride = "none";
    detail.liveMorphed = true;
}

let installed = false;

/** Installs the one capture-phase listener. A second call does nothing. */
export function installLiveMorph() {
    if (installed || typeof document === "undefined") {
        return;
    }
    installed = true;
    document.addEventListener("htmx:beforeSwap", onLiveMorphBeforeSwap, true);
}

installLiveMorph();
