/**
 * Anchoring a popover that has to escape a scrolling ancestor.
 *
 * A popover positioned `absolute` inside `.shared-builder-body`, or any other `overflow:
 * auto` host, is clipped by that host's padding box. No z-index undoes an overflow clip, and
 * the escape is `position: fixed`, whose containing block is the viewport rather than the
 * scroller.
 *
 * `fixed` has one catch: a transformed, filtered or contained ancestor of the POPOVER becomes
 * its containing block instead of the viewport, so a fixed child of a dragged or animated
 * modal resolves against that modal's box. `fixedContainingBlockRect` finds it and
 * `pinPopoverToAnchor` subtracts its origin, so the popover lands where the anchor's viewport
 * rect says even when the anchor and popover are in different branches of the DOM.
 *
 * This module is the one home for that math. The combobox menu, the style builder's color
 * popover and the builder hamburger menus all resolve their fixed origin here.
 */

/** Gap between the anchor and the popover, in px. */
const ANCHOR_GAP = 4;

/** Keep this much clearance from the viewport edges, in px. */
const VIEWPORT_MARGIN = 8;

/** @type {boolean | null} */
let sizeContainersHold = null;

/**
 * Whether a size container holds its fixed descendants, as it does in Chrome before 129 and in
 * Safari 17. The browser reports no `contain` for one, so the answer is measured once.
 *
 * @returns {boolean}
 */
function sizeContainersHoldFixed() {
    if (sizeContainersHold === null) {
        const box = document.createElement("div");
        const probe = document.createElement("div");
        box.style.cssText = "container-type:inline-size;position:absolute;top:37px;left:37px;width:1px;visibility:hidden";
        probe.style.cssText = "position:fixed;top:0;left:0;width:1px;height:1px";
        box.append(probe);
        document.body.append(box);
        sizeContainersHold = Math.abs(probe.getBoundingClientRect().left - box.getBoundingClientRect().left) < 1
            && box.getBoundingClientRect().left !== 0;
        box.remove();
    }
    return sizeContainersHold;
}

/**
 * Returns the viewport rect of the nearest ancestor of `el` that establishes a containing
 * block for a `position: fixed` descendant, or null when there is none.
 *
 * Such an ancestor carries a transform, translate, rotate, scale, perspective, filter,
 * backdrop-filter, will-change or contain that is not its initial value. With none, a fixed
 * coordinate is a plain viewport coordinate.
 *
 * @param {HTMLElement} el
 * @returns {DOMRect | null}
 */
export function fixedContainingBlockRect(el) {
    let node = el.parentElement;
    while (node) {
        const cs = getComputedStyle(node);
        if (
            (cs.transform && cs.transform !== "none") ||
            (cs.translate && cs.translate !== "none") ||
            (cs.rotate && cs.rotate !== "none") ||
            (cs.scale && cs.scale !== "none") ||
            (cs.perspective && cs.perspective !== "none") ||
            (cs.filter && cs.filter !== "none") ||
            (cs.backdropFilter && cs.backdropFilter !== "none") ||
            (cs.willChange && /transform|filter|perspective/.test(cs.willChange)) ||
            (cs.contain && /paint|layout|strict|content/.test(cs.contain))
            || (cs.containerType && cs.containerType !== "normal" && sizeContainersHoldFixed())
        ) {
            return node.getBoundingClientRect();
        }
        node = node.parentElement;
    }
    return null;
}

/**
 * Returns the origin a `position: fixed` child of `el` resolves against, with the viewport
 * edges to clamp to.
 *
 * @param {HTMLElement} el
 * @returns {{left: number, top: number, right: number, bottom: number}}
 */
export function fixedOriginFor(el) {
    const cb = isInTopLayer(el) ? null : fixedContainingBlockRect(el);
    return {
        left: cb ? cb.left : 0,
        top: cb ? cb.top : 0,
        right: cb ? cb.right : window.innerWidth,
        bottom: cb ? cb.bottom : window.innerHeight,
    };
}

/**
 * Whether `el` is an open popover. The top layer resolves a fixed position against the
 * viewport whatever its ancestors are, so a transformed modal around it moves nothing.
 *
 * @param {HTMLElement} el
 * @returns {boolean}
 */
function isInTopLayer(el) {
    try {
        return el.matches(":popover-open");
    } catch {
        return false;
    }
}

/**
 * The right edge a popover may reach: the window's, or the left edge of the help panel while
 * it is open, which app/help-panel publishes as `data-side-panel-width` on the root element.
 * The panel sits above every dialog, so a popover that reached under it would be cut off. A
 * popover inside the panel keeps the whole window.
 *
 * @param {HTMLElement} popover
 * @returns {number}
 */
function usableRight(popover) {
    const doc = popover.ownerDocument;
    const panelWidth = Number(doc.documentElement.dataset.sidePanelWidth || 0);
    if (!(panelWidth > 0) || popover.closest("#help-panel") !== null) {
        return window.innerWidth;
    }

    return Math.max(0, doc.documentElement.clientWidth - panelWidth);
}

/**
 * Whether a menu under this anchor lines its right edge up with the anchor's, which it does
 * when the window has more room to the anchor's left than to its right. A combobox menu and
 * a menu hung from a button both open toward the larger side by this rule.
 *
 * @param {HTMLElement} anchor
 * @returns {boolean}
 */
export function opensTowardStart(anchor) {
    const rect = anchor.getBoundingClientRect();

    return rect.right - VIEWPORT_MARGIN > window.innerWidth - rect.left - VIEWPORT_MARGIN;
}

/**
 * Pins an already visible popover under its anchor, or over it, as a fixed layer, so a
 * scrolling ancestor cannot clip it.
 *
 * The popover is visible when this is called, because its `scrollHeight` decides whether
 * there is room below the anchor or whether it flips above. Sizing is the caller's apart from
 * the `max-height` needed to fit the chosen side, and `minWidth: true` holds the popover at
 * least as wide as its anchor. `above: true` opens it over the anchor wherever it fits there,
 * for an anchor near the bottom of what it serves, such as a bar under a list. `below: true`
 * opens it under the anchor always and lets it scroll inside itself when it is taller than the
 * room there, for an anchor whose popover would cover the page's header if it flipped above,
 * such as the media table's bar. `end: true` lines its right edge up with the anchor's, for an
 * anchor at the end of its row. `side` is the side the popover stands on now, which it keeps
 * while it still fits there, so a popover placed again does not jump over its anchor and back.
 *
 * @param {HTMLElement} anchor  the element the popover belongs to
 * @param {HTMLElement} popover the popover to place
 * @param {{gap?: number, zIndex?: string, minWidth?: boolean, maxHeight?: number, above?: boolean, below?: boolean, end?: boolean, side?: "above" | "below" | null}} [options]
 * @returns {void}
 */
export function pinPopoverToAnchor(anchor, popover, options = {}) {
    const gap = options.gap ?? ANCHOR_GAP;

    // Take the popover out of normal layout before reading either element. Settings search
    // is rendered as a sibling of the settings page inside a grid; making it visible while
    // it is still in flow briefly creates another grid item and moves the anchor to the
    // bottom-left. Measuring first would then faithfully pin the layer to that transient
    // position even after `fixed` restores the real layout.
    popover.style.position = "fixed";

    const rect = anchor.getBoundingClientRect();
    // Fixed coordinates resolve against the popover's ancestors, not the anchor's. Most
    // menus keep the two together, but Settings search renders its popover beside the page
    // so it can escape the header. Reading the anchor's containing block in that case sends
    // the otherwise viewport-fixed popup toward a corner of the screen.
    const origin = fixedOriginFor(popover);

    // Measure against the popover's natural height rather than one an earlier pin clamped it
    // to, or each repin would make it smaller. Dropping the clamp resets a scrolled popover to
    // its top, so the offset is restored once the clamp is back.
    const scrollTop = popover.scrollTop;
    popover.style.removeProperty("max-height");
    const popoverHeight = popover.scrollHeight;

    // A resize or scroll can move the anchor outside the viewport while its popover stays
    // open. Use the visible edge so the popover keeps its controls inside the window.
    const anchorTop = Math.max(VIEWPORT_MARGIN, Math.min(rect.top, window.innerHeight - VIEWPORT_MARGIN));
    const anchorBottom = Math.max(VIEWPORT_MARGIN, Math.min(rect.bottom, window.innerHeight - VIEWPORT_MARGIN));
    const spaceBelow = Math.max(0, window.innerHeight - anchorBottom - gap - VIEWPORT_MARGIN);
    const spaceAbove = Math.max(0, anchorTop - gap - VIEWPORT_MARGIN);
    const opensUp = options.below
        ? false
        : options.side === "above" && popoverHeight <= spaceAbove
            ? true
            : options.side === "below" && popoverHeight <= spaceBelow
                ? false
                : options.above
                    ? spaceAbove >= popoverHeight || spaceAbove > spaceBelow
                    : spaceBelow < popoverHeight && spaceAbove > spaceBelow;
    const space = opensUp ? spaceAbove : spaceBelow;

    if (options.zIndex) {
        popover.style.zIndex = options.zIndex;
    }

    // A popover with no width of its own is as wide as its text, up to the room to the right of
    // where it stands, so it is measured at the left edge, where the room is the whole window.
    // Measured where it stood before, as in a dialog footer near the right edge, it read narrow,
    // and the text widened it again past the window once it moved. A popover wider than the
    // window is held to the window, less the margin on each side.
    if (popover.dataset.pinnedMaxWidth !== undefined) {
        popover.style.removeProperty("max-width");
        delete popover.dataset.pinnedMaxWidth;
    }
    popover.style.left = `${Math.floor(-origin.left)}px`;
    popover.style.right = "auto";
    const room = usableRight(popover) - 2 * VIEWPORT_MARGIN;
    if (room > 0 && popover.offsetWidth > room) {
        popover.style.maxWidth = `${Math.floor(room)}px`;
        popover.dataset.pinnedMaxWidth = "";
    }

    const left = options.end ? rect.right - popover.offsetWidth : rect.left;
    const clampedLeft = Math.max(
        VIEWPORT_MARGIN,
        Math.min(left, usableRight(popover) - popover.offsetWidth - VIEWPORT_MARGIN),
    );
    popover.style.left = `${Math.floor(clampedLeft - origin.left)}px`;
    popover.style.right = "auto";
    if (options.minWidth) {
        popover.style.minWidth = `${Math.floor(rect.width)}px`;
    }

    if (opensUp) {
        popover.style.top = "auto";
        popover.style.bottom = `${Math.floor(origin.bottom - anchorTop + gap)}px`;
    } else {
        popover.style.top = `${Math.floor(anchorBottom + gap - origin.top)}px`;
        popover.style.bottom = "auto";
    }

    // It clamps only where the viewport constrains the popover, because clamping to its own
    // height forces a scrollbar it does not need.
    const cap = options.maxHeight === undefined ? space : Math.min(options.maxHeight, space);
    if (space > 0 && cap < popoverHeight) {
        popover.style.maxHeight = `${Math.floor(cap)}px`;
        popover.style.overflowY = "auto";
        popover.scrollTop = scrollTop;
    } else {
        popover.style.removeProperty("overflow-y");
    }
}

/**
 * Undo `pinPopoverToAnchor`, returning the popover to its stylesheet position.
 *
 * @param {HTMLElement} popover
 * @returns {void}
 */
export function unpinPopover(popover) {
    for (const prop of ["position", "left", "right", "top", "bottom", "min-width", "max-height", "overflow-y", "z-index"]) {
        popover.style.removeProperty(prop);
    }
    if (popover.dataset.pinnedMaxWidth !== undefined) {
        popover.style.removeProperty("max-width");
        delete popover.dataset.pinnedMaxWidth;
    }
}

/**
 * The side of its anchor a pinned popover stands on, or null for one not pinned yet.
 *
 * @param {HTMLElement} popover
 * @returns {"above" | "below" | null}
 */
function pinnedSide(popover) {
    if (popover.style.position !== "fixed") {
        return null;
    }

    return popover.style.bottom !== "" && popover.style.bottom !== "auto" ? "above" : "below";
}

/**
 * Keep a pinned popover glued to its anchor while it is open: scrolling the
 * page or the modal body, resizing the window, and dragging the modal all move
 * the anchor out from under a fixed layer that was placed once.
 *
 * A popover whose content grows or shrinks while it is open, such as a folder picker that opens
 * a folder or a list that a typed filter narrows, is placed again by the same rules once a
 * frame, so it never runs off the window. Each time it keeps the side it stands on while it
 * still fits there, so browsing does not make it jump above and below its anchor, and a
 * clamped popover keeps where its own scrolling left it.
 *
 * `afterPin` runs after each reposition, for a popover that adjusts the pin it was handed.
 * The help tooltip is the one that does: it recenters on its trigger's midpoint, and without
 * the hook it would recenter once and then be left-aligned again on the first scroll.
 *
 * A scroll inside the popover does not move its anchor, so it is ignored. Repinning on it
 * would fight the user's own scrolling of a clamped popover.
 *
 * A page can also move the anchor with no scroll and no resize, such as a row that grows above
 * the field under an open calendar, and no event reports a move. So the anchor's place is read
 * once a frame while the popover is tracked, and the popover follows when the place changed.
 *
 * @param {HTMLElement} anchor
 * @param {HTMLElement} popover
 * @param {{gap?: number, zIndex?: string, minWidth?: boolean, maxHeight?: number, above?: boolean, below?: boolean, end?: boolean, afterPin?: () => void}} [options]
 * @returns {() => void} call to stop tracking
 */
export function trackAnchor(anchor, popover, options = {}) {
    /** @param {Event} [event] */
    const reposition = (event) => {
        if (!anchor.isConnected || popover.hidden) {
            return;
        }
        if (event?.type === "scroll" && event.target instanceof Node && popover.contains(event.target)) {
            return;
        }
        pinPopoverToAnchor(anchor, popover, {...options, side: pinnedSide(popover)});
        if (options.afterPin) {
            options.afterPin();
        }
    };

    // A size change is placed once a frame, after layout. Placing it inside the observer's own
    // callback changes the size it observes in the same frame, which the browser reports as a
    // loop.
    let frame = 0;
    const resized = () => {
        if (frame === 0) {
            frame = requestAnimationFrame(() => {
                frame = 0;
                reposition();
            });
        }
    };
    const sizeObserver = typeof ResizeObserver === "function" ? new ResizeObserver(resized) : null;
    sizeObserver?.observe(popover);

    // One read of the anchor's box a frame costs no layout the frame does not already do, and
    // a hidden page draws no frames, so the check stops while nobody looks.
    const placeOf = () => {
        const box = anchor.getBoundingClientRect();
        return `${box.left} ${box.top} ${box.width} ${box.height}`;
    };
    let place = placeOf();
    let watch = 0;
    const follow = () => {
        // A field and a popover that have both left the page, as when a dialog is swapped or
        // closed under an open calendar, have nobody left to stop the tracking, so it stops itself.
        if (!anchor.isConnected && !popover.isConnected) {
            stop();
            return;
        }
        watch = requestAnimationFrame(follow);
        if (!anchor.isConnected || popover.hidden) {
            return;
        }
        const now = placeOf();
        if (now !== place) {
            place = now;
            reposition();
        }
    };
    watch = requestAnimationFrame(follow);

    const scrollHost = anchor.closest(".app-layout, .shared-builder-body, .modal-body, [data-scroll-host]");
    window.addEventListener("resize", reposition);
    window.addEventListener("scroll", reposition, {passive: true, capture: true});
    window.addEventListener("modaloffsetchange", reposition);
    if (scrollHost) {
        scrollHost.addEventListener("scroll", reposition, {passive: true});
    }

    const stop = () => {
        sizeObserver?.disconnect();
        cancelAnimationFrame(watch);
        if (frame !== 0) {
            cancelAnimationFrame(frame);
            frame = 0;
        }
        window.removeEventListener("resize", reposition);
        window.removeEventListener("scroll", reposition, {capture: true});
        window.removeEventListener("modaloffsetchange", reposition);
        if (scrollHost) {
            scrollHost.removeEventListener("scroll", reposition);
        }
    };

    return stop;
}
