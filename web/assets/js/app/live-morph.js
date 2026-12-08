/**
 * Patches an HTMX live region in place, so a refresh changes only the nodes whose markup changed.
 *
 * A region opts in with `data-live-morph`. A swap into it is answered by `app/dom-morph` rather
 * than by replacing the region, so a refresh that a task's start, end, or progress tick causes
 * redraws nothing it leaves the same. The region's own `hx-select` picks from the response as
 * HTMX would. A pick whose one element carries the region's own id is the region again, an
 * `outerHTML` answer, and patches the region itself, and any other pick patches its children.
 * Each `hx-select-oob` part patches the element of its id.
 *
 * An error, a refused swap, a response with `hx-swap-oob` parts, and an out-of-band part with no
 * element to patch or a swap style of its own are left to HTMX, which then swaps as before.
 *
 * A combobox is built by script, so its rendered markup holds only its configuration. It keeps
 * its built inside while its configuration is unchanged, and is replaced whole when it changed.
 * An element marked `data-script-filled`, whose inside a fetch of its own fills, is kept the same way.
 * `app/combobox` closes only a menu whose combobox a patch removed.
 *
 * HTMX then swaps nothing, and its `htmx:afterSwap` and `htmx:afterSettle` still run on the
 * region, so the scripts that build comboboxes or resync checkboxes after a swap still run. The
 * patch runs in the capture phase, before any `htmx:beforeSwap` listener on the body.
 */

import {morphChildren, morphElement} from "app/dom-morph";

/** The attribute a live region carries to be patched rather than replaced. */
export const LIVE_MORPH_ATTRIBUTE = "data-live-morph";

/**
 * Elements a script builds or fills the inside of. A `data-script-filled` element holds what a
 * fetch of its own brought, such as a Staged Files row's Changes panel, which the rendered markup
 * holds only a placeholder for.
 */
const MORPH_OPTIONS = {opaque: "[data-combo], [data-combo-ref], [data-sched-combo], [data-script-filled]"};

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
        if (live === null || live.tagName !== part.tagName) {
            return null;
        }
        pairs.push([live, part]);
    }
    return pairs;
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
    if (fragment.querySelector("[hx-swap-oob]")) {
        return false;
    }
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

    outOfBand.forEach(([live, part]) => {
        morphElement(live, part, options);
        window.htmx?.process(live);
    });
    if (self === null) {
        morphChildren(target, content, options);
        processInside(target);
        return true;
    }
    // A patch writes every attribute of the response, so the opt-in rides along with it, and
    // HTMX reads the region again only when the answer changed its attributes.
    self.setAttribute(LIVE_MORPH_ATTRIBUTE, "");
    morphElement(target, self, options);
    window.htmx?.process(target);
    return true;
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
 * The `htmx:beforeSwap` listener. A swap into an opted-in region is patched, and HTMX is told
 * to swap nothing.
 *
 * @param {Event} event
 */
export function onLiveMorphBeforeSwap(event) {
    const detail = /** @type {SwapDetail} */ (/** @type {CustomEvent} */ (event).detail || {});
    const target = detail.target;
    if (!(target instanceof Element) || !target.hasAttribute(LIVE_MORPH_ATTRIBUTE)) {
        return;
    }
    if (detail.shouldSwap === false || detail.isError === true || typeof detail.serverResponse !== "string") {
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
