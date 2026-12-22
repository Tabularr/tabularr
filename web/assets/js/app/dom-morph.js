/**
 * Patches live markup to match freshly rendered markup, touching only what differs.
 *
 * A node the new markup leaves unchanged stays the same node, so a reader's text selection,
 * an element's scroll position and an opened `<details>` survive the update. Elements pair
 * by id where they carry one, by `data-morph-key` where a list's rows carry one instead, and by
 * position and tag otherwise. A `<details>` keeps the open
 * state the reader gave it, and so does a menu button's `aria-expanded`, because the server never
 * knows either.
 *
 * A script builds the inside of some elements, such as a combobox, so their rendered markup
 * holds only the configuration. Those match `opaque`: one whose attributes besides its class
 * are unchanged keeps its inside, and one whose attributes changed is replaced whole, unless
 * `follow` takes the change into the live element itself and answers true, as `app/live-morph` does
 * for a list whose value alone changed.
 *
 * An element that sends an HTMX request pairs only with one that sends a request too. HTMX keeps
 * the click it bound to the element, and reads an element again only when its new markup has a
 * request, so a button patched into one without a request would still send the old one, and
 * without its question, because `hx-confirm` left with the attributes.
 *
 * A keyed element that matches `keep` and is in the new markup too stays exactly as it is, with
 * the state a reader or a script gave it, such as a row's open Details or a card opened on an
 * order, because the new markup draws it as a fresh page would.
 *
 * A patch writes into `changed`, when given, each element it put in from the new markup and each
 * element whose attributes it changed, because those are all HTMX has to read again after it. An
 * element left as it was keeps what HTMX read from it, so reading every row of a long list after
 * each patch would only cost time.
 *
 * A server that draws only the rows of a list that changed answers each other row with a stand-in,
 * an empty element with the row's key and `data-morph-same`, which keeps the live row where the
 * answer puts it, with its inside and its attributes as they are. The attribute names the classes
 * the server decides by the row's place, such as the first row's, and the stand-in's own classes say
 * which of them the row has, so the patch changes those alone and leaves a class a script gave the
 * row. A stand-in for a row the page does not hold puts nothing in, and its key goes into
 * `missing`, when given, so the caller can read the whole list instead.
 */

/** @typedef {{opaque?: string, follow?: (current: Element, next: Element) => boolean, keep?: string, changed?: Element[], missing?: string[]}} MorphOptions */

/** The attribute a list's rows carry to pair by where they have no id. */
export const MORPH_KEY_ATTRIBUTE = "data-morph-key";

/** The attribute of a stand-in for a live row that stays as it is, which names the classes it decides. */
export const MORPH_SAME_ATTRIBUTE = "data-morph-same";

/**
 * The key an element pairs by, '' for one that pairs by position.
 *
 * @param {Element} element
 * @returns {string}
 */
function keyOf(element) {
    if (element.id !== "") {
        return "#" + element.id;
    }
    const key = element.getAttribute(MORPH_KEY_ATTRIBUTE) ?? "";
    return key === "" ? "" : "@" + key;
}

/** The attributes that make HTMX send a request from the element. */
const REQUEST_ATTRIBUTES = ["get", "post", "put", "patch", "delete"].flatMap((verb) => [`hx-${verb}`, `data-hx-${verb}`]);

/** @param {Element} element */
function sendsRequest(element) {
    return REQUEST_ATTRIBUTES.some((name) => element.hasAttribute(name));
}

/**
 * Whether the live element can be patched into the rendered one: their tags are the same, and no
 * request that HTMX bound to the live element is missing from the rendered one.
 *
 * @param {Element} live
 * @param {Element} rendered
 */
function canBecome(live, rendered) {
    return live.tagName === rendered.tagName && (!sendsRequest(live) || sendsRequest(rendered));
}

/**
 * Makes `current` match `next` in place. Both are elements with the same tag.
 *
 * @param {Element} current The live element.
 * @param {Element} next The rendered element, which this may take nodes from.
 * @param {MorphOptions} [options]
 */
export function morphElement(current, next, options = {}) {
    if (current.isEqualNode(next)) {
        return;
    }
    if (options.opaque && current.matches(options.opaque)) {
        if (!sameAttributesBesidesClass(current, next) && !options.follow?.(current, next)) {
            current.replaceWith(next);
            options.changed?.push(next);
        }
        return;
    }
    if (syncAttributes(current, next)) {
        options.changed?.push(current);
    }
    morphChildren(current, next, options);
}

/**
 * Makes the children of `current` match the children of `next` in place.
 *
 * @param {Element | DocumentFragment} current
 * @param {Element | DocumentFragment} next The rendered parent, which this empties.
 * @param {MorphOptions} [options]
 */
export function morphChildren(current, next, options = {}) {
    /** @type {Map<string, Element>} */
    const byId = new Map();
    for (const child of Array.from(current.children)) {
        if (keyOf(child) !== "") {
            byId.set(keyOf(child), child);
        }
    }
    const incomingIds = new Set(Array.from(next.children).map(keyOf).filter((key) => key !== ""));
    /** @type {ChildNode | null} */
    let cursor = current.firstChild;
    for (const incoming of Array.from(next.childNodes)) {
        // Blank text only lays out the markup. A page's first markup can start with one that a
        // refresh of the same part does not have, and an element that met it would pair with
        // nothing, and neither would any element after it.
        while (incoming instanceof Element && cursor instanceof Text && cursor.data.trim() === "") {
            const blank = cursor;
            cursor = cursor.nextSibling;
            blank.remove();
        }
        const match = matchFor(incoming, cursor, byId);
        const standIn = incoming instanceof Element && keyOf(incoming) !== "" && incoming.hasAttribute(MORPH_SAME_ATTRIBUTE);
        if (standIn && match === null) {
            options.missing?.push(keyOf(incoming));
            continue;
        }
        // When only text and keyed elements the new markup no longer holds lie between the cursor
        // and the match, they leave rather than the match moving back to the cursor, because a
        // move takes the element out of the page for a moment, which takes the focus off it in
        // a browser.
        if (match !== null && match !== cursor && onlyLeavingBefore(cursor, match, incomingIds)) {
            while (cursor !== null && cursor !== match) {
                const stale = cursor;
                cursor = cursor.nextSibling;
                stale.remove();
            }
        }
        if (match === null) {
            current.insertBefore(incoming, cursor);
            if (incoming instanceof Element) {
                options.changed?.push(incoming);
            }
            continue;
        }
        if (match === cursor) {
            cursor = cursor.nextSibling;
        } else {
            current.insertBefore(match, cursor);
        }
        if (standIn && match instanceof Element) {
            takePlaceClasses(match, /** @type {Element} */ (incoming));
            continue;
        }
        if (match instanceof Element && incoming instanceof Element && options.keep && keyOf(match) !== "" && match.matches(options.keep)) {
            continue;
        }
        if (match instanceof Element && incoming instanceof Element) {
            morphElement(match, incoming, options);
        } else if (match.nodeValue !== incoming.nodeValue) {
            match.nodeValue = incoming.nodeValue;
        }
    }
    while (cursor !== null) {
        const stale = cursor;
        cursor = cursor.nextSibling;
        stale.remove();
    }
}

/**
 * The live node that answers `incoming`, or null when it is new.
 *
 * @param {ChildNode} incoming
 * @param {ChildNode | null} cursor The next live node not yet paired.
 * @param {Map<string, Element>} byId The live element children by their key.
 * @returns {ChildNode | null}
 */
function matchFor(incoming, cursor, byId) {
    if (incoming instanceof Element && keyOf(incoming) !== "") {
        const keyed = byId.get(keyOf(incoming)) ?? null;
        byId.delete(keyOf(incoming));
        return keyed !== null && canBecome(keyed, incoming) ? keyed : null;
    }
    if (cursor === null || cursor.nodeType !== incoming.nodeType) {
        return null;
    }
    if (cursor instanceof Element) {
        return keyOf(cursor) === "" && incoming instanceof Element && canBecome(cursor, incoming) ? cursor : null;
    }
    return cursor;
}

/**
 * Whether `match` follows `cursor` with nothing between them but text and keyed elements the new
 * markup no longer holds.
 *
 * @param {ChildNode | null} cursor
 * @param {ChildNode} match
 * @param {Set<string>} incomingIds
 */
function onlyLeavingBefore(cursor, match, incomingIds) {
    for (let node = cursor; node !== null; node = node.nextSibling) {
        if (node === match) {
            return true;
        }
        if (node instanceof Element && (keyOf(node) === "" || incomingIds.has(keyOf(node)))) {
            return false;
        }
    }
    return false;
}

/**
 * Gives a live row the classes its stand-in decides, which the stand-in's attribute names, as the
 * stand-in has them, and changes no other class, so a row whose classes are already right is not
 * touched and the browser styles nothing again.
 *
 * @param {Element} live
 * @param {Element} standIn
 */
function takePlaceClasses(live, standIn) {
    for (const name of (standIn.getAttribute(MORPH_SAME_ATTRIBUTE) ?? "").split(/\s+/)) {
        if (name !== "" && live.classList.contains(name) !== standIn.classList.contains(name)) {
            live.classList.toggle(name, standIn.classList.contains(name));
        }
    }
}

/** @param {Element} current @param {Element} next */
function sameAttributesBesidesClass(current, next) {
    const names = (/** @type {Element} */ element) => Array.from(element.attributes).map((attribute) => attribute.name).filter((name) => name !== "class");
    const own = names(current);
    return own.length === names(next).length && own.every((name) => current.getAttribute(name) === next.getAttribute(name));
}

/**
 * Whether the attribute holds a state the reader gave the element, which the server never knows:
 * the open state of a `<details>`, and whether a menu button's menu is open.
 *
 * @param {Element} element
 * @param {string} name
 */
function readerState(element, name) {
    return (name === "open" && element.tagName === "DETAILS")
        || (name === "aria-expanded" && element.hasAttribute("aria-haspopup"));
}

/**
 * Writes the attributes of `next` on `current`.
 *
 * @param {Element} current @param {Element} next
 * @returns {boolean} whether an attribute changed
 */
function syncAttributes(current, next) {
    let changed = false;
    for (const {name} of Array.from(current.attributes)) {
        if (!next.hasAttribute(name) && !readerState(current, name)) {
            current.removeAttribute(name);
            changed = true;
        }
    }
    for (const {name, value} of Array.from(next.attributes)) {
        if (current.getAttribute(name) !== value && !readerState(current, name)) {
            current.setAttribute(name, value);
            changed = true;
        }
    }
    return changed;
}
